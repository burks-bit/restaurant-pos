<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Concerns\Auditable;
use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\Table;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Checks that the audit log can see every part of the system:
 * - every business table has a model with the Auditable trait, and its
 *   model events are actually wired up;
 * - real requests through several modules leave audit rows naming the user
 *   with the original and new values.
 */
class AuditCoverageTest extends TestCase
{
    use DatabaseTransactions;

    /** Tables that are deliberately not audited, with the reason. */
    private const NOT_AUDITED = [
        'app_routes' => 'static list of routes, filled by the seeder',
        'audit_logs' => 'the audit log itself',
        'reservation_paxes' => 'deleted and recreated on every reservation save',
        'cache' => 'framework', 'cache_locks' => 'framework', 'failed_jobs' => 'framework',
        'job_batches' => 'framework', 'jobs' => 'framework', 'migrations' => 'framework',
        'password_reset_tokens' => 'framework', 'sessions' => 'framework',
    ];

    private function models(): array
    {
        $models = [];

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, Model::class)) {
                $models[(new $class)->getTable()] = $class;
            }
        }

        return $models;
    }

    public function test_every_business_table_has_an_audited_model_with_listeners(): void
    {
        $models = $this->models();
        $tables = array_map(fn ($row) => array_values((array) $row)[0], DB::select('SHOW TABLES'));
        $missing = [];

        foreach ($tables as $table) {
            if (array_key_exists($table, self::NOT_AUDITED)) {
                continue;
            }

            $class = $models[$table] ?? null;

            if (! $class || ! in_array(Auditable::class, class_uses_recursive($class), true)) {
                $missing[] = $table;
                continue;
            }

            new $class; // boots the model and its traits
            $this->assertTrue(
                Event::hasListeners("eloquent.updated: {$class}") && Event::hasListeners("eloquent.deleted: {$class}"),
                "{$class} is not listening for updates and deletions"
            );
        }

        $this->assertSame([], $missing, 'Tables with no audited model: ' . implode(', ', $missing));
    }

    public function test_table_edit_through_the_page_is_logged_with_user_and_values(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Coverage Admin']);
        $table = Table::create(['name' => 'Coverage Table', 'capacity' => 4]);

        $this->actingAs($admin)->put("/admin/tables/update/{$table->id}", [
            'name' => 'Coverage Table 2', 'capacity' => 8,
        ]);

        $log = AuditLog::where('auditable_type', $table->getMorphClass())
            ->where('auditable_id', $table->id)->where('event', 'updated')->sole();

        $this->assertSame('Coverage Admin', $log->user_name);
        $this->assertSame(['name' => 'Coverage Table', 'capacity' => 4], $log->old_values);
        $this->assertSame(['name' => 'Coverage Table 2', 'capacity' => 8], $log->new_values);
        $this->assertStringContainsString('/admin/tables/update/', $log->url);
    }

    public function test_user_account_edit_is_logged(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $staff = User::factory()->create(['role' => User::ROLE_CASHIER, 'name' => 'Before Name']);

        $this->actingAs($admin)->put("/admin/users/{$staff->id}", [
            'name' => 'After Name', 'email' => $staff->email, 'role' => User::ROLE_FRONTDOOR,
        ]);

        $log = AuditLog::where('auditable_type', $staff->getMorphClass())
            ->where('auditable_id', $staff->id)->where('event', 'updated')->sole();

        $this->assertSame('Before Name', $log->old_values['name']);
        $this->assertSame('After Name', $log->new_values['name']);
        $this->assertEquals(User::ROLE_CASHIER, $log->old_values['role']);
        $this->assertEquals(User::ROLE_FRONTDOOR, $log->new_values['role']);
    }

    public function test_inventory_stock_in_and_category_create_are_logged(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $category = InventoryCategory::create(['name' => 'Coverage Cat ' . uniqid(), 'description' => '', 'status' => true]);
        $item = InventoryItem::create([
            'name' => 'Coverage Item', 'category_id' => $category->id, 'type' => 'consumable',
            'unit' => 'Kg', 'current_quantity' => 5, 'unit_price' => 10, 'is_dry' => 0,
        ]);

        $this->actingAs($admin)->post("/admin/items/{$item->id}/stock-in", ['quantity' => 2.5]);

        $log = AuditLog::where('auditable_type', $item->getMorphClass())
            ->where('auditable_id', $item->id)->where('event', 'updated')->sole();
        $this->assertEquals(5, $log->old_values['current_quantity']);
        $this->assertEquals(7.5, $log->new_values['current_quantity']);

        $name = 'Coverage Cat B ' . uniqid();
        $this->actingAs($admin)->post('/admin/inventory/categories', ['name' => $name, 'description' => 'Coverage', 'status' => 1]);

        $created = InventoryCategory::where('name', $name)->sole();
        $this->assertTrue(
            AuditLog::where('auditable_type', $created->getMorphClass())
                ->where('auditable_id', $created->id)->where('event', 'created')
                ->where('user_id', $admin->id)->exists()
        );
    }
}
