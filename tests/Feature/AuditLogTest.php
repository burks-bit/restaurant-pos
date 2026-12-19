<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\InventoryCategory;
use App\Models\Reservation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function reservation(): Reservation
    {
        return Reservation::create([
            'name' => 'Audit Customer',
            'pax' => 4,
            'reservation_datetime' => '2026-12-21 18:00:00',
            'status' => 'pending',
            'reservation_fee' => 3000,
        ]);
    }

    public function test_update_records_only_changed_fields_with_original_and_new_values(): void
    {
        $editor = User::factory()->create(['role' => User::ROLE_CASHIER, 'name' => 'Editing Cashier']);
        $reservation = $this->reservation();

        $this->actingAs($editor);
        $reservation->update([
            'reservation_fee' => 10000,
            'pax' => 4,       // unchanged
            'name' => 'Audit Customer', // unchanged
        ]);

        $log = AuditLog::where('auditable_type', $reservation->getMorphClass())
            ->where('auditable_id', $reservation->id)
            ->where('event', 'updated')
            ->sole();

        $this->assertSame($editor->id, $log->user_id);
        $this->assertSame('Editing Cashier', $log->user_name);
        $this->assertSame('Reservation', $log->module);
        $this->assertSame('Audit Customer', $log->record_label);
        $this->assertSame(['reservation_fee'], array_keys($log->new_values));
        $this->assertEquals(3000, $log->old_values['reservation_fee']);
        $this->assertEquals(10000, $log->new_values['reservation_fee']);
    }

    public function test_create_and_delete_are_recorded_and_saves_without_changes_are_not(): void
    {
        $reservation = $this->reservation();
        $reservation->update(['reservation_fee' => '3000.00']); // same value
        $reservation->delete();

        $events = AuditLog::where('auditable_id', $reservation->id)
            ->where('auditable_type', $reservation->getMorphClass())
            ->orderBy('id')
            ->pluck('event')
            ->all();

        $this->assertSame(['created', 'deleted'], $events);
    }

    public function test_passwords_are_masked(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_CASHIER]);
        $user->update(['password' => bcrypt('another-secret')]);

        $log = AuditLog::where('auditable_type', $user->getMorphClass())
            ->where('auditable_id', $user->id)
            ->where('event', 'updated')
            ->sole();

        $this->assertSame('[hidden]', $log->old_values['password']);
        $this->assertSame('[hidden]', $log->new_values['password']);
    }

    public function test_reservation_edit_records_who_edited(): void
    {
        $creator = User::factory()->create(['role' => User::ROLE_FRONTDOOR]);
        $editor = User::factory()->create(['role' => User::ROLE_CASHIER]);

        $reservation = $this->reservation();
        $reservation->update(['created_by' => $creator->id, 'updated_by' => $creator->id]);

        $this->actingAs($editor);
        $reservation->update(['remarks' => 'Moved to 7PM', 'updated_by' => auth()->id()]);

        $fresh = $reservation->fresh(['creator', 'updater']);
        $this->assertSame($creator->id, $fresh->creator->id);
        $this->assertSame($editor->id, $fresh->updater->id);
    }

    public function test_page_defaults_to_today_and_paginates_by_25(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        AuditLog::query()->delete();

        // Use a module name unique to this test so other activity can't interfere.
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = ['event' => 'updated', 'module' => 'Audit Page Test', 'auditable_type' => 'test',
                'auditable_id' => $i, 'user_name' => 'Tester', 'created_at' => '2026-12-20 09:00:00'];
        }
        $rows[] = ['event' => 'updated', 'module' => 'Audit Page Test', 'auditable_type' => 'test',
            'auditable_id' => 99, 'user_name' => 'Tester', 'created_at' => '2026-12-19 09:00:00'];
        DB::table('audit_logs')->insert($rows);

        $response = $this->actingAs($admin)->get('/admin/audit-logs?module=Audit+Page+Test');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $this->assertSame('2026-12-20', $props['filters']['start_date']);
        $this->assertSame('2026-12-20', $props['filters']['end_date']);
        $this->assertSame(30, $props['logs']['total']); // yesterday's row excluded
        $this->assertCount(25, $props['logs']['data']);

        $second = $this->actingAs($admin)->get('/admin/audit-logs?module=Audit+Page+Test&page=2');
        $this->assertCount(5, $second->original->getData()['page']['props']['logs']['data']);
    }

    public function test_changes_are_returned_as_original_and_new_pairs(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $category = InventoryCategory::create(['name' => 'Audit Cat', 'description' => '', 'status' => true]);

        $this->actingAs($admin);
        $category->update(['name' => 'Audit Cat Renamed']);

        $response = $this->get('/admin/audit-logs?module=Inventory+Category&event=updated');
        $row = collect($response->original->getData()['page']['props']['logs']['data'])
            ->firstWhere('record_id', $category->id);

        $this->assertSame([['field' => 'name', 'old' => 'Audit Cat', 'new' => 'Audit Cat Renamed']], $row['changes']);
    }

    public function test_only_matching_role_can_open_its_audit_page(): void
    {
        foreach (['admin' => User::ROLE_ADMIN, 'manager' => User::ROLE_MANAGER,
                  'finance' => User::ROLE_FINANCE, 'hr' => User::ROLE_HR] as $prefix => $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))
                ->get("/{$prefix}/audit-logs")
                ->assertOk();
        }

        $cashier = User::factory()->create(['role' => User::ROLE_CASHIER]);
        foreach (['admin', 'manager', 'finance', 'hr'] as $prefix) {
            $this->actingAs($cashier)->get("/{$prefix}/audit-logs")->assertForbidden();
        }

        $this->actingAs(User::factory()->create(['role' => User::ROLE_FINANCE]))
            ->get('/admin/audit-logs')
            ->assertForbidden();
    }
}
