<?php

namespace Tests\Feature;

use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WeeklyInventorySummaryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 18:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function category(): InventoryCategory
    {
        return InventoryCategory::create([
            'name' => 'Weekly Test Category ' . uniqid(),
            'description' => '',
            'status' => true,
        ]);
    }

    private function insertMovement(int $itemId, string $type, float $quantity, string $createdAt): void
    {
        DB::table('inventory_movements')->insert([
            'inventory_item_id' => $itemId,
            'type' => $type,
            'quantity' => $quantity,
            'unit_price' => 10,
            'note' => 'weekly test',
            'created_by' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function weeklyItem(array $overrides = []): InventoryItem
    {
        $category = $this->category();

        return InventoryItem::create(array_merge([
            'name' => 'Weekly Item ' . uniqid(),
            'category_id' => $category->id,
            'type' => 'consumable',
            'unit' => 'Kg',
            'current_quantity' => 21,
            'unit_price' => 10,
            'is_dry' => 1,
        ], $overrides));
    }

    public function test_weekly_summary_computes_monday_to_sunday_totals_and_variance(): void
    {
        $admin = $this->admin();
        $item = $this->weeklyItem(['current_quantity' => 21]);

        // Monday Dec 14 to Wednesday Dec 16 movements inside the week.
        $this->insertMovement($item->id, 'stockin', 5, '2026-12-14 09:00:00');
        $this->insertMovement($item->id, 'stockout', 2, '2026-12-14 13:00:00');
        $this->insertMovement($item->id, 'stockin', 3, '2026-12-15 09:00:00');
        $this->insertMovement($item->id, 'stockout', 4, '2026-12-15 14:00:00');
        $this->insertMovement($item->id, 'stockout', 1, '2026-12-16 10:00:00');

        // After the week ends: affects live stock but not weekly totals.
        $this->insertMovement($item->id, 'stockin', 10, '2026-12-21 08:00:00');

        // Opening Monday = 21 - (5 - 2 + 3 - 4 - 1 + 10) = 10.
        $this->actingAs($admin)->post("/admin/inventory/{$item->id}/daily-record", [
            'record_date' => '2026-12-15',
            'actual_final_count' => 9.80,
            'remarks' => 'Midweek count',
        ])->assertRedirect();

        // Computed final on Dec 17 is 11, so variance = 10.50 - 11 = -0.50.
        $this->actingAs($admin)->post("/admin/inventory/{$item->id}/daily-record", [
            'record_date' => '2026-12-17',
            'actual_final_count' => 10.50,
            'remarks' => 'Final check',
        ])->assertRedirect();

        // A remarks-only record must not replace the latest actual count.
        $this->actingAs($admin)->post("/admin/inventory/{$item->id}/daily-record", [
            'record_date' => '2026-12-18',
            'actual_final_count' => null,
            'remarks' => 'Remarks only',
        ])->assertRedirect();

        $response = $this->actingAs($admin)->get('/admin/inventory?view=weekly&week=2026-12-16');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $this->assertSame('weekly', $props['filters']['view']);
        $this->assertSame('2026-12-14', $props['filters']['week']);

        $row = collect($props['weeklyItems'])->firstWhere('id', $item->id);

        $this->assertNotNull($row);
        $this->assertEquals(10, (float) $row['opening_count']);
        $this->assertEquals(8, (float) $row['total_stock_in']);
        $this->assertEquals(7, (float) $row['total_stock_out']);
        $this->assertEquals(11, (float) $row['computed_final_count']);
        $this->assertEquals(10.50, (float) $row['actual_final_count']);
        $this->assertSame('2026-12-17', $row['actual_final_date']);
        $this->assertEquals(-0.50, (float) $row['variance']);
        $this->assertSame('Final check', $row['weekly_remarks']);
    }

    public function test_weekly_summary_leaves_actual_and_variance_blank_without_records(): void
    {
        $admin = $this->admin();
        $item = $this->weeklyItem(['current_quantity' => 4]);

        $response = $this->actingAs($admin)->get('/admin/inventory?view=weekly&week=2026-12-14');
        $response->assertOk();

        $row = collect(
            $response->original->getData()['page']['props']['weeklyItems']
        )->firstWhere('id', $item->id);

        $this->assertNotNull($row);
        $this->assertEquals(4, (float) $row['opening_count']);
        $this->assertNull($row['actual_final_count']);
        $this->assertNull($row['actual_final_date']);
        $this->assertNull($row['variance']);
    }

    public function test_weekly_inventory_pdf_uses_weekly_columns(): void
    {
        $html = view('inventory.weekly_report_pdf', [
            'reportData' => collect([[
                'name' => 'Test Item',
                'item_type' => 'Dry',
                'unit' => 'Kg',
                'opening_count' => 10,
                'total_stock_in' => 8,
                'total_stock_out' => 7,
                'computed_final_count' => 11,
                'actual_final_count' => 10.50,
                'actual_final_date' => '2026-12-17',
                'variance' => -0.50,
                'weekly_remarks' => 'Final check',
            ]]),
            'weekStart' => '2026-12-14',
            'weekEnd' => '2026-12-20',
            'user' => (object) ['name' => 'Admin'],
        ])->render();

        foreach ([
            'Weekly Inventory Summary',
            'Dec 14, 2026',
            'Dec 20, 2026',
            'Item Name',
            'Type',
            'Unit',
            'Opening Count',
            'Total Stock In',
            'Total Stock Out',
            'Computed Final Count',
            'Actual Final Count',
            'Variance',
            'Remarks',
        ] as $header) {
            $this->assertStringContainsString($header, $html);
        }

        $this->assertStringContainsString('Final check', $html);
        $this->assertStringContainsString('10.50', $html);
        $this->assertStringContainsString('-0.50', $html);

        $response = $this->actingAs($this->admin())
            ->get('/admin/inventory/general-report?view=weekly&week=2026-12-16');

        $response->assertOk();
        $this->assertStringContainsString(
            'application/pdf',
            (string) $response->headers->get('content-type')
        );
    }
}
