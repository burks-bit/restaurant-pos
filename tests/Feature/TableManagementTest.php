<?php

namespace Tests\Feature;

use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class TableManagementTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_edit_saves_name_capacity_and_parent(): void
    {
        $main = Table::create(['name' => 'Main ' . uniqid(), 'capacity' => 10]);
        $table = Table::create(['name' => 'Old Name ' . uniqid(), 'capacity' => 4]);

        $this->actingAs($this->admin())
            ->from('/admin/tables')
            ->put("/admin/tables/update/{$table->id}", [
                'name' => 'New Name',
                'capacity' => 6,
                'parent_id' => $main->id,
            ])
            ->assertSessionHas('success', 'Table updated successfully.');

        $table->refresh();
        $this->assertSame('New Name', $table->name);
        $this->assertSame(6, (int) $table->capacity);
        $this->assertSame($main->id, (int) $table->parent_id);

        // Back to a main table.
        $this->actingAs($this->admin())
            ->put("/admin/tables/update/{$table->id}", ['name' => 'New Name', 'capacity' => 6, 'parent_id' => null]);
        $this->assertNull($table->fresh()->parent_id);
    }

    public function test_create_keeps_parent_and_defaults_capacity(): void
    {
        $main = Table::create(['name' => 'Main ' . uniqid(), 'capacity' => 10]);
        $name = 'Sub ' . uniqid();

        $this->actingAs($this->admin())
            ->post('/admin/tables/store', ['name' => $name, 'capacity' => null, 'parent_id' => $main->id])
            ->assertSessionHas('success');

        $created = Table::where('name', $name)->sole();
        $this->assertSame($main->id, (int) $created->parent_id);
        $this->assertSame(4, (int) $created->capacity);
    }

    public function test_parent_rules_are_enforced(): void
    {
        $main = Table::create(['name' => 'Main ' . uniqid(), 'capacity' => 10]);
        $sub = Table::create(['name' => 'Sub ' . uniqid(), 'capacity' => 4, 'parent_id' => $main->id]);
        $other = Table::create(['name' => 'Other ' . uniqid(), 'capacity' => 4]);
        $admin = $this->admin();

        // Own parent.
        $this->actingAs($admin)->from('/admin/tables')
            ->put("/admin/tables/update/{$other->id}", ['name' => $other->name, 'parent_id' => $other->id])
            ->assertSessionHasErrors('parent_id');

        // Parent that is itself a sub-table.
        $this->actingAs($admin)->from('/admin/tables')
            ->put("/admin/tables/update/{$other->id}", ['name' => $other->name, 'parent_id' => $sub->id])
            ->assertSessionHasErrors('parent_id');

        // A main table with sub-tables cannot move under another table.
        $this->actingAs($admin)->from('/admin/tables')
            ->put("/admin/tables/update/{$main->id}", ['name' => $main->name, 'parent_id' => $other->id])
            ->assertSessionHasErrors('parent_id');

        $this->assertNull($other->fresh()->parent_id);
        $this->assertNull($main->fresh()->parent_id);
    }

    public function test_delete_removes_unused_table_but_keeps_tables_with_sessions(): void
    {
        $admin = $this->admin();
        $unused = Table::create(['name' => 'Unused ' . uniqid(), 'capacity' => 4]);

        $this->actingAs($admin)->from('/admin/tables')
            ->delete("/admin/tables/destroy/{$unused->id}")
            ->assertSessionHas('success', 'Table deleted successfully.');
        $this->assertFalse(Table::whereKey($unused->id)->exists());

        $session = $this->makeSession(User::factory()->create(['role' => User::ROLE_FRONTDOOR]));

        $this->actingAs($admin)->from('/admin/tables')
            ->delete("/admin/tables/destroy/{$session->table_id}")
            ->assertSessionHas('error', 'This table has session history and cannot be deleted.');
        $this->assertTrue(Table::whereKey($session->table_id)->exists());
    }
}
