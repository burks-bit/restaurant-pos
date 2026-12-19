<?php

namespace Tests\Feature;

use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryDailySheetTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 18:00:00');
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
            'name' => 'Test Category ' . uniqid(),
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
            'note' => 'test',
            'created_by' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    public function test_vegetable_item_can_be_created_and_keeps_decimal_quantity(): void
    {
        $category = $this->category();
        $name = 'Test Vegetable ' . uniqid();

        $response = $this->actingAs($this->admin())
            ->post('/admin/items', [
                'name' => $name,
                'category_id' => $category->id,
                'unit' => 'Kg',
                'current_quantity' => 2.4,
                'unit_price' => 25,
                'orderable' => 0,
                'is_dry' => 2,
                'remarks' => '',
            ]);

        $response->assertRedirect();
        $response->assertSessionMissing('error');

        $item = InventoryItem::where('name', $name)->firstOrFail();

        $this->assertSame(2, (int) $item->is_dry);
        $this->assertSame('2.40', (string) $item->current_quantity);
    }

    public function test_stock_out_accepts_decimal_quantity(): void
    {
        $category = $this->category();
        $item = InventoryItem::create([
            'name' => 'Decimal Stock ' . uniqid(),
            'category_id' => $category->id,
            'type' => 'consumable',
            'unit' => 'Kg',
            'current_quantity' => 2.4,
            'unit_price' => 10,
            'is_dry' => 0,
        ]);

        $response = $this->actingAs($this->admin())
            ->post("/admin/items/{$item->id}/stock-out", [
                'quantity' => 0.4,
                'note' => 'decimal test',
            ]);

        $response->assertRedirect();
        $response->assertSessionMissing('error');

        $item->refresh();
        $this->assertSame('2.00', (string) $item->current_quantity);
    }

    public function test_daily_sheet_computes_noon_cutoff_and_final_count_carryover(): void
    {
        $category = $this->category();
        $admin = $this->admin();

        $item = InventoryItem::create([
            'name' => 'Daily Sheet Item ' . uniqid(),
            'category_id' => $category->id,
            'type' => 'consumable',
            'unit' => 'Kg',
            'current_quantity' => 10,
            'unit_price' => 10,
            'is_dry' => 1,
        ]);

        // Dec 14 final count = 10 - 2 = 8
        $this->insertMovement($item->id, 'stockin', 10, '2026-12-14 08:00:00');
        $this->insertMovement($item->id, 'stockout', 2, '2026-12-14 14:00:00');

        // Dec 15: opening 8, AM +5 -2 = 11, PM +3 -4 = 10
        $this->insertMovement($item->id, 'stockin', 5, '2026-12-15 09:00:00');
        $this->insertMovement($item->id, 'stockout', 2, '2026-12-15 11:59:59');
        $this->insertMovement($item->id, 'stockin', 3, '2026-12-15 12:00:00');
        $this->insertMovement($item->id, 'stockout', 4, '2026-12-15 13:00:00');

        $response = $this->actingAs($admin)->get('/admin/inventory?date=2026-12-15');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $row = collect($props['items'])->firstWhere('id', $item->id);

        $this->assertEquals(8, (float) $row['actual_count_am']);
        $this->assertEquals(5, (float) $row['stock_in_am']);
        $this->assertEquals(2, (float) $row['out_am']);
        $this->assertEquals(11, (float) $row['total_count_am']);
        $this->assertEquals(3, (float) $row['stock_in_pm']);
        $this->assertEquals(4, (float) $row['out_pm']);
        $this->assertEquals(10, (float) $row['final_count_pm']);

        // Saving Actual Final Count and Remarks persists for selected date only.
        $save = $this->actingAs($admin)->post("/admin/inventory/{$item->id}/daily-record", [
            'record_date' => '2026-12-15',
            'actual_final_count' => 9.5,
            'remarks' => 'Counted by staff',
        ]);
        $save->assertRedirect();
        $save->assertSessionMissing('error');

        $this->assertDatabaseHas('inventory_daily_records', [
            'inventory_item_id' => $item->id,
            'record_date' => '2026-12-15',
            'actual_final_count' => 9.5,
            'remarks' => 'Counted by staff',
        ]);

        // The saved Actual Final Count becomes the next day's opening count.
        $nextDay = $this->actingAs($admin)->get('/admin/inventory?date=2026-12-16');
        $nextRow = collect($nextDay->original->getData()['page']['props']['items'])->firstWhere('id', $item->id);
        $this->assertEquals(9.5, (float) $nextRow['actual_count_am']);

        $previousDay = $this->actingAs($admin)->get('/admin/inventory?date=2026-12-15');
        $previousRow = collect($previousDay->original->getData()['page']['props']['items'])->firstWhere('id', $item->id);
        $this->assertEquals(9.5, (float) $previousRow['actual_final_count']);
        $this->assertSame('Counted by staff', $previousRow['daily_remarks']);
    }

    private function sheetRow(User $admin, int $itemId, string $date): array
    {
        $response = $this->actingAs($admin)->get("/admin/inventory?date={$date}");
        $response->assertOk();

        return collect($response->original->getData()['page']['props']['items'])
            ->firstWhere('id', $itemId);
    }

    public function test_actual_final_count_carries_over_and_syncs_live_stock(): void
    {
        $category = $this->category();
        $admin = $this->admin();

        // Live stock 9: Dec 16 opens at 10, out 3 in the AM, in 2 in the PM.
        $item = InventoryItem::create([
            'name' => 'Carryover Item ' . uniqid(),
            'category_id' => $category->id,
            'type' => 'consumable',
            'unit' => 'Kg',
            'current_quantity' => 9,
            'unit_price' => 10,
            'is_dry' => 0,
        ]);
        $this->insertMovement($item->id, 'stockin', 10, '2026-12-15 08:00:00');
        $this->insertMovement($item->id, 'stockout', 3, '2026-12-16 10:00:00');
        $this->insertMovement($item->id, 'stockin', 2, '2026-12-16 15:00:00');

        $this->assertEquals(10, (float) $this->sheetRow($admin, $item->id, '2026-12-15')['final_count_pm']);
        $this->assertEquals(9, (float) $this->sheetRow($admin, $item->id, '2026-12-16')['final_count_pm']);

        // Counts: 9.5 on Dec 15 (system 10), 8 on Dec 16.
        $this->actingAs($admin)->post("/admin/inventory/{$item->id}/daily-record", [
            'record_date' => '2026-12-16',
            'actual_final_count' => 8,
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post("/admin/inventory/{$item->id}/daily-record", [
            'record_date' => '2026-12-15',
            'actual_final_count' => 9.5,
        ])->assertSessionHasNoErrors();

        $dec16 = $this->sheetRow($admin, $item->id, '2026-12-16');
        $this->assertEquals(9.5, (float) $dec16['actual_count_am']);
        $this->assertEquals(8.5, (float) $dec16['final_count_pm']);
        $this->assertEquals(8, (float) $this->sheetRow($admin, $item->id, '2026-12-17')['actual_count_am']);
        $this->assertEquals(8, (float) $item->fresh()->current_quantity);

        // Days before the first count are untouched.
        $this->assertEquals(10, (float) $this->sheetRow($admin, $item->id, '2026-12-15')['final_count_pm']);

        // Clearing the Dec 16 count falls back to the Dec 15 count + Dec 16 movements.
        $this->actingAs($admin)->post("/admin/inventory/{$item->id}/daily-record", [
            'record_date' => '2026-12-16',
            'actual_final_count' => null,
            'remarks' => 'cleared',
        ])->assertSessionHasNoErrors();
        $this->assertEquals(8.5, (float) $this->sheetRow($admin, $item->id, '2026-12-17')['actual_count_am']);
        $this->assertEquals(8.5, (float) $item->fresh()->current_quantity);

        // Clearing every count restores the movement-only figures.
        $this->actingAs($admin)->post("/admin/inventory/{$item->id}/daily-record", [
            'record_date' => '2026-12-15',
            'actual_final_count' => null,
        ])->assertSessionHasNoErrors();
        $this->assertEquals(9, (float) $item->fresh()->current_quantity);
        $this->assertEquals(10, (float) $this->sheetRow($admin, $item->id, '2026-12-16')['actual_count_am']);
    }

    public function test_actual_final_count_cannot_be_saved_for_a_future_date(): void
    {
        $item = InventoryItem::create([
            'name' => 'Future Count ' . uniqid(),
            'category_id' => $this->category()->id,
            'type' => 'consumable',
            'unit' => 'Kg',
            'current_quantity' => 5,
            'unit_price' => 10,
            'is_dry' => 0,
        ]);

        $this->actingAs($this->admin())
            ->post("/admin/inventory/{$item->id}/daily-record", [
                'record_date' => '2026-12-19',
                'actual_final_count' => 3,
            ])
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('inventory_daily_records', ['inventory_item_id' => $item->id]);
        $this->assertEquals(5, (float) $item->fresh()->current_quantity);
    }

    public function test_daily_inventory_pdf_uses_daily_sheet_columns(): void
    {
        $html = view('inventory.general_report_pdf', [
            'reportData' => collect([[
                'name' => 'Test Item',
                'item_type' => 'Dry',
                'unit' => 'Kg',
                'actual_count_am' => 8,
                'stock_in_am' => 5,
                'out_am' => 2,
                'total_count_am' => 11,
                'out_pm' => 4,
                'stock_in_pm' => 3,
                'final_count_pm' => 10,
                'actual_final_count' => 9.5,
                'daily_remarks' => 'Counted by staff',
            ]]),
            'date' => '2026-12-15',
            'user' => (object) ['name' => 'Admin'],
        ])->render();

        foreach ([
            'Item Name',
            'Type',
            'Unit',
            'Actual Count (AM)',
            'Stock In (AM)',
            'Out (AM)',
            'Total Count (AM)',
            'Out (PM)',
            'Stock In (PM)',
            'Final Count (PM)',
            'Actual Final Count',
            'Remarks',
        ] as $header) {
            $this->assertStringContainsString($header, $html);
        }

        $this->assertStringContainsString('Counted by staff', $html);
        $this->assertStringContainsString('9.50', $html);

        $response = $this->actingAs($this->admin())
            ->get('/admin/inventory/general-report?date=2026-12-15');

        $response->assertOk();
        $this->assertStringContainsString(
            'application/pdf',
            (string) $response->headers->get('content-type')
        );
    }

    public function test_inventory_report_supports_vegetable_item_type_filter(): void
    {
        $category = $this->category();
        $admin = $this->admin();

        $vegetable = InventoryItem::create([
            'name' => 'Report Vegetable ' . uniqid(),
            'category_id' => $category->id,
            'type' => 'consumable',
            'unit' => 'Kg',
            'current_quantity' => 3,
            'unit_price' => 10,
            'is_dry' => 2,
        ]);
        $dry = InventoryItem::create([
            'name' => 'Report Dry ' . uniqid(),
            'category_id' => $category->id,
            'type' => 'consumable',
            'unit' => 'Kg',
            'current_quantity' => 3,
            'unit_price' => 10,
            'is_dry' => 1,
        ]);

        $today = now()->toDateString();

        $response = $this->actingAs($admin)->getJson(
            "/admin/reports/fetch-inventory-report?type=all&item_type=2&start_date={$today}&end_date={$today}"
        );

        $response->assertOk()->assertJsonPath('success', true);

        $names = collect($response->json('data'))->pluck('name');
        $this->assertContains($vegetable->name, $names);
        $this->assertNotContains($dry->name, $names);
    }
}
