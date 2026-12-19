<?php

namespace Tests\Feature;

use App\Models\AppRoute;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payroll;
use App\Models\PayrollDeduction;
use App\Models\PayrollEarning;
use App\Models\PayrollItem;
use App\Models\PaymentMethod;
use App\Models\Table;
use App\Models\TableSessionAddon;
use App\Models\User;
use App\Models\UserAccess;
use App\Services\OrderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

/**
 * These writes used to be bulk queries that skipped the audit log.
 * Each now saves model by model, so each change leaves an audit row.
 */
class AuditBulkWritesTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    private function logFor(Model $model, string $event): ?AuditLog
    {
        return AuditLog::where('auditable_type', $model->getMorphClass())
            ->where('auditable_id', $model->getKey())
            ->where('event', $event)
            ->latest('id')
            ->first();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_page_access_grants_and_removals_are_logged(): void
    {
        $keep = AppRoute::create(['route_name' => 'Keep ' . Str::random(6), 'route' => '/keep']);
        $drop = AppRoute::create(['route_name' => 'Drop ' . Str::random(6), 'route' => '/drop']);
        $add = AppRoute::create(['route_name' => 'Add ' . Str::random(6), 'route' => '/add']);
        $staff = User::factory()->create(['role' => User::ROLE_CASHIER]);
        $kept = UserAccess::create(['user_id' => $staff->id, 'route_id' => $keep->id]);
        $dropped = UserAccess::create(['user_id' => $staff->id, 'route_id' => $drop->id]);

        $this->actingAs($this->admin())->put("/admin/users/{$staff->id}", [
            'name' => $staff->name, 'email' => $staff->email, 'role' => $staff->role,
            'route_ids' => [$keep->id, $add->id],
        ]);

        $this->assertEqualsCanonicalizing(
            [$keep->id, $add->id],
            UserAccess::where('user_id', $staff->id)->pluck('route_id')->map('intval')->all()
        );
        $this->assertNotNull($this->logFor($dropped, 'deleted'), 'removed access not logged');
        $this->assertTrue(UserAccess::whereKey($kept->id)->exists(), 'unchanged access was recreated');

        $granted = UserAccess::where('user_id', $staff->id)->where('route_id', $add->id)->sole();
        $this->assertNotNull($this->logFor($granted, 'created'), 'granted access not logged');
    }

    public function test_employee_edit_logs_the_login_account_change(): void
    {
        $employee = Employee::create([
            'employee_code' => 'T-' . Str::random(6), 'first_name' => 'Ana', 'last_name' => 'Cruz',
            'status' => 'active', 'access' => User::ROLE_CASHIER, 'branch_id' => 1,
        ]);
        $account = User::factory()->create(['role' => User::ROLE_CASHIER, 'employee_id' => $employee->id, 'name' => 'Ana Cruz']);

        $this->actingAs($this->admin())->put("/admin/employees/edit/{$employee->id}", [
            'first_name' => 'Ana', 'last_name' => 'Reyes', 'middle_name' => null, 'access' => User::ROLE_FRONTDOOR,
        ]);

        $log = $this->logFor($account, 'updated');
        $this->assertNotNull($log, 'login account change not logged');
        $this->assertEquals(User::ROLE_CASHIER, $log->old_values['role']);
        $this->assertEquals(User::ROLE_FRONTDOOR, $log->new_values['role']);
        $this->assertArrayHasKey('name', $log->new_values);
    }

    public function test_seating_a_reservation_is_logged(): void
    {
        $this->seedPaymentMethods();
        $reservation = $this->makeReservation(1000);
        $table = Table::create(['name' => 'Seat ' . Str::random(6), 'capacity' => 4]);
        $frontdoor = User::factory()->create(['role' => User::ROLE_FRONTDOOR]);

        $this->actingAs($frontdoor)->postJson("/frontdoor/table_occupancies/assign/{$table->id}", [
            'guests_count' => 2, 'customer_name' => 'Seat Test', 'reservation_id' => $reservation->id,
        ]);

        $this->assertSame('seated', $reservation->fresh()->status);
        $log = $this->logFor($reservation, 'updated');
        $this->assertNotNull($log, 'seating not logged');
        $this->assertSame('pending', $log->old_values['status']);
        $this->assertSame('seated', $log->new_values['status']);
    }

    public function test_clearing_payroll_earning_and_deduction_lines_is_logged(): void
    {
        $employee = Employee::create([
            'employee_code' => 'P-' . Str::random(6), 'first_name' => 'Pay', 'last_name' => 'Roll',
            'status' => 'active', 'access' => User::ROLE_CASHIER, 'branch_id' => 1,
        ]);
        $payroll = Payroll::create(['cutoff_start' => '2026-11-26', 'cutoff_end' => '2026-12-10', 'status' => 'draft']);
        $item = PayrollItem::create(['payroll_id' => $payroll->id, 'employee_id' => $employee->id]);
        $earning = PayrollEarning::create(['payroll_item_id' => $item->id, 'earning_type' => 'bonus', 'amount' => 500]);
        $deduction = PayrollDeduction::create(['payroll_item_id' => $item->id, 'deduction_type' => 'loan', 'amount' => 300]);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/payroll/{$payroll->id}/earnings", [
            'payroll_item_id' => $item->id, 'employee_id' => $employee->id, 'amounts' => ['bonus' => 0],
        ]);
        $this->actingAs($admin)->post("/admin/payroll/{$payroll->id}/deductions", [
            'payroll_item_id' => $item->id, 'employee_id' => $employee->id, 'amounts' => ['loan' => 0],
        ]);

        $this->assertFalse(PayrollEarning::whereKey($earning->id)->exists());
        $this->assertFalse(PayrollDeduction::whereKey($deduction->id)->exists());
        $this->assertEquals(500, $this->logFor($earning, 'deleted')?->old_values['amount']);
        $this->assertEquals(300, $this->logFor($deduction, 'deleted')?->old_values['amount']);
    }

    public function test_cancelling_an_order_logs_each_item(): void
    {
        $cashier = User::factory()->create(['role' => User::ROLE_CASHIER]);
        $order = $this->makeOrder($cashier, $this->makeShift(), 200, 200);
        $item = OrderItem::create([
            'order_id' => $order->id, 'item_name' => 'Rice', 'quantity' => 2,
            'price' => 100, 'subtotal' => 200, 'cancelled' => false,
        ]);

        $this->actingAs($cashier);
        app(OrderService::class)->destroy($order);

        $this->assertTrue((bool) $item->fresh()->cancelled);
        $log = $this->logFor($item, 'updated');
        $this->assertNotNull($log, 'item cancellation not logged');
        $this->assertTrue((bool) $log->new_values['cancelled']);
    }

    public function test_checkout_logs_each_billed_addon(): void
    {
        $this->seedPaymentMethods();
        $frontdoor = User::factory()->create(['role' => User::ROLE_FRONTDOOR]);
        $cashier = User::factory()->create(['role' => User::ROLE_CASHIER]);
        $this->makeShift();
        $session = $this->makeSession($frontdoor, 2, 500);
        $category = InventoryCategory::create(['name' => 'Addon Cat ' . Str::random(6), 'description' => 'x', 'status' => true]);
        $soda = InventoryItem::create([
            'name' => 'Soda ' . Str::random(4), 'category_id' => $category->id, 'type' => 'consumable',
            'unit' => 'pc', 'current_quantity' => 10, 'unit_price' => 50, 'is_dry' => 0,
        ]);
        $addon = TableSessionAddon::create([
            'table_session_id' => $session->id, 'inventory_item_id' => $soda->id, 'item_name' => 'Soda', 'quantity' => 1,
            'unit_price' => 50, 'subtotal' => 50, 'is_billed' => false, 'is_void' => 0,
        ]);
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        $this->actingAs($cashier)->postJson('/cashier/orders/store', [
            'table_session_id' => $session->id,
            'heads' => $session->headCounts->map(fn ($h) => ['id' => $h->id, 'qty' => $h->qty])->all(),
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 1050]],
            'total_discount' => 0,
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertTrue((bool) $addon->fresh()->is_billed);
        $log = $this->logFor($addon, 'updated');
        $this->assertNotNull($log, 'billing the add-on not logged');
        $this->assertTrue((bool) $log->new_values['is_billed']);
    }
}
