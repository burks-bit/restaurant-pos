<?php

namespace Tests\Feature;

use App\Models\InventoryCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class InventoryItemStoreTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_dry_ingredient_can_be_created_without_remarks(): void
    {
        $category = InventoryCategory::create([
            'name' => 'Test Ingredients ' . uniqid(),
            'description' => '',
            'status' => true,
        ]);

        $name = 'Carrot Test ' . uniqid();

        $response = $this->actingAs($this->admin())
            ->post('/admin/items', [
                'name' => $name,
                'category_id' => $category->id,
                'unit' => 'Kg',
                'current_quantity' => 15,
                'unit_price' => 10,
                'orderable' => 0,
                'is_dry' => 1,
                'remarks' => '',
            ]);

        $response->assertRedirect();
        $response->assertSessionMissing('error');

        $this->assertDatabaseHas('inventory_items', [
            'name' => $name,
            'category_id' => $category->id,
            'is_dry' => 1,
            'remarks' => null,
        ]);

        $this->assertDatabaseHas('inventory_movements', [
            'type' => 'stockin',
            'quantity' => 15,
        ]);
    }

    public function test_item_can_be_created_without_unit_price(): void
    {
        $category = InventoryCategory::create([
            'name' => 'No Price Category ' . uniqid(),
            'description' => '',
            'status' => true,
        ]);

        $name = 'No Price Item ' . uniqid();

        $response = $this->actingAs($this->admin())
            ->post('/admin/items', [
                'name' => $name,
                'category_id' => $category->id,
                'unit' => 'Kg',
                'current_quantity' => 3,
                'unit_price' => '',
                'orderable' => 0,
                'is_dry' => 0,
                'remarks' => '',
            ]);

        $response->assertRedirect();
        $response->assertSessionMissing('error');

        $this->assertDatabaseHas('inventory_items', [
            'name' => $name,
            'unit_price' => null,
        ]);

        $this->assertDatabaseHas('inventory_movements', [
            'type' => 'stockin',
            'quantity' => 3,
            'unit_price' => null,
        ]);
    }
}
