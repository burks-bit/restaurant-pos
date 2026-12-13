<?php

namespace Tests\Feature;

use App\Models\TableSession;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class EditPaxApprovalTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    public function test_user_edit_pax_flag_defaults_to_false(): void
    {
        $user = User::factory()->create();

        $this->assertFalse($user->is_edit_pax_pos);
    }

    public function test_admin_can_set_and_clear_the_edit_pax_flag(): void
    {
        $admin = User::factory()->create(['role' => 0]);

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Team Leader',
            'email' => 'leader@example.com',
            'password' => 'password',
            'role' => 1,
            'is_edit_pax_pos' => true,
        ])->assertRedirect();

        $leader = User::where('email', 'leader@example.com')->firstOrFail();
        $this->assertTrue($leader->is_edit_pax_pos);
        $this->assertSame(1, $leader->role);

        $this->actingAs($admin)->put("/admin/users/{$leader->id}", [
            'name' => $leader->name,
            'email' => $leader->email,
            'role' => 1,
            'route_ids' => [],
            'is_edit_pax_pos' => false,
        ])->assertRedirect();

        $this->assertFalse($leader->fresh()->is_edit_pax_pos);
    }

    public function test_non_admin_cannot_create_or_flag_accounts(): void
    {
        $cashier = User::factory()->create(['role' => 2, 'is_edit_pax_pos' => false]);

        $this->actingAs($cashier)->post('/admin/users', [
            'name' => 'Fake Leader',
            'email' => 'fake-leader@example.com',
            'password' => 'password',
            'is_edit_pax_pos' => true,
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'fake-leader@example.com']);

        $this->actingAs($cashier)->put("/admin/users/{$cashier->id}", [
            'name' => $cashier->name,
            'email' => $cashier->email,
            'role' => 1,
            'route_ids' => [],
            'is_edit_pax_pos' => true,
        ])->assertForbidden();

        $cashier->refresh();
        $this->assertFalse($cashier->is_edit_pax_pos);
        $this->assertSame(2, $cashier->role);
    }

    public function test_registration_creates_a_non_admin_account(): void
    {
        $this->post('/register', [
            'name' => 'New Cashier',
            'email' => 'new-cashier@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertRedirect();

        $this->assertSame(User::ROLE_CASHIER, User::where('email', 'new-cashier@example.com')->firstOrFail()->role);
    }

    public function test_edit_pax_users_lists_only_flagged_accounts(): void
    {
        $cashier = User::factory()->create(['role' => 2]);
        $leader = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $unflagged = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => false]);
        $expectedCount = User::where('is_edit_pax_pos', true)->count();

        $this->actingAs($cashier)
            ->getJson('/cashier/pos/edit-pax-users')
            ->assertOk()
            ->assertJsonCount($expectedCount, 'users')
            ->assertJsonFragment([
                'id' => $leader->id,
                'name' => $leader->name,
                'role_label' => 'Manager',
            ])
            ->assertJsonMissing(['id' => $unflagged->id]);
    }

    public function test_verify_creates_a_grant_for_the_matching_table_session(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create([
            'role' => 1,
            'is_edit_pax_pos' => true,
            'password' => Hash::make('secret123'),
        ]);
        $session = $this->makeSession($frontdoor, 2, 500);

        $response = $this->actingAs($cashier)->postJson('/cashier/pos/verify-edit-pax-password', [
            'user_id' => $approver->id,
            'password' => 'secret123',
            'table_session_id' => $session->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('approver.id', $approver->id)
            ->assertJsonPath('approver.name', $approver->name)
            ->assertSessionHas('pos.edit_pax_approval');
    }

    public function test_verify_rejects_wrong_passwords_unflagged_accounts_and_uneditable_sessions(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create([
            'role' => 1,
            'is_edit_pax_pos' => true,
            'password' => Hash::make('secret123'),
        ]);
        $unflagged = User::factory()->create([
            'role' => 1,
            'is_edit_pax_pos' => false,
            'password' => Hash::make('secret123'),
        ]);
        $session = $this->makeSession($frontdoor, 2, 500);

        foreach ([
            ['user_id' => $approver->id, 'password' => 'wrong', 'table_session_id' => $session->id],
            ['user_id' => $unflagged->id, 'password' => 'secret123', 'table_session_id' => $session->id],
        ] as $payload) {
            $this->actingAs($cashier)
                ->postJson('/cashier/pos/verify-edit-pax-password', $payload)
                ->assertOk()
                ->assertJsonPath('success', false)
                ->assertJsonPath('message', 'Invalid approver account or password.')
                ->assertSessionMissing('pos.edit_pax_approval');
        }

        $session->update(['package_price' => 1000]);

        $this->actingAs($cashier)
            ->postJson('/cashier/pos/verify-edit-pax-password', [
                'user_id' => $approver->id,
                'password' => 'secret123',
                'table_session_id' => $session->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertSessionMissing('pos.edit_pax_approval');
    }

    public function test_verify_rejects_malformed_payloads_without_creating_a_grant(): void
    {
        $cashier = User::factory()->create(['role' => 2]);

        $this->actingAs($cashier)
            ->postJson('/cashier/pos/verify-edit-pax-password', [])
            ->assertStatus(422)
            ->assertSessionMissing('pos.edit_pax_approval');
    }

    public function test_clear_removes_an_existing_grant(): void
    {
        $cashier = User::factory()->create(['role' => 2]);

        $response = $this->actingAs($cashier)
            ->withSession(['pos.edit_pax_approval' => [
                'table_session_id' => 1,
                'approver_id' => 1,
                'approved_at' => now()->toDateTimeString(),
            ]])
            ->deleteJson('/cashier/pos/edit-pax-approval');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertSessionMissing('pos.edit_pax_approval');
    }

    public function test_unapproved_pax_update_is_rejected_and_changes_nothing(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();

        $this->actingAs($cashier)
            ->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
                'heads' => [['id' => $head->id, 'qty' => 3]],
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Pax edit approval required.');

        $this->assertDatabaseHas('table_session_heads', ['id' => $head->id, 'qty' => 2]);
        $this->assertDatabaseHas('table_sessions', ['id' => $session->id, 'pax' => 2]);
    }

    public function test_grant_for_another_table_is_rejected_and_cleared(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $other = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();

        $response = $this->withSession([
            'pos.edit_pax_approval' => [
                'table_session_id' => $other->id,
                'approver_id' => $approver->id,
                'approved_at' => now()->toDateTimeString(),
            ],
        ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
            'heads' => [['id' => $head->id, 'qty' => 3]],
        ]);

        $response->assertForbidden()
            ->assertJsonPath('message', 'Pax edit approval required.')
            ->assertSessionMissing('pos.edit_pax_approval');
    }

    public function test_removing_the_flag_after_approval_rejects_and_clears_the_grant(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();
        $approver->update(['is_edit_pax_pos' => false]);

        $response = $this->withSession([
            'pos.edit_pax_approval' => [
                'table_session_id' => $session->id,
                'approver_id' => $approver->id,
                'approved_at' => now()->toDateTimeString(),
            ],
        ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
            'heads' => [['id' => $head->id, 'qty' => 3]],
        ]);

        $response->assertForbidden()
            ->assertSessionMissing('pos.edit_pax_approval');
    }

    public function test_deleting_the_approver_after_approval_rejects_and_clears_the_grant(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();
        $approver->delete();

        $response = $this->withSession([
            'pos.edit_pax_approval' => [
                'table_session_id' => $session->id,
                'approver_id' => $approver->id,
                'approved_at' => now()->toDateTimeString(),
            ],
        ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
            'heads' => [['id' => $head->id, 'qty' => 3]],
        ]);

        $response->assertForbidden()
            ->assertSessionMissing('pos.edit_pax_approval');
    }

    public function test_password_approval_then_update_succeeds_and_consumes_grant(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create([
            'role' => 1,
            'is_edit_pax_pos' => true,
            'password' => Hash::make('secret123'),
        ]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();
        $approvedAfter = now()->subSecond();

        $this->actingAs($cashier)->postJson('/cashier/pos/verify-edit-pax-password', [
            'user_id' => $approver->id,
            'password' => 'secret123',
            'table_session_id' => $session->id,
        ])->assertOk()->assertJsonPath('success', true);

        $this->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
            'heads' => [['id' => $head->id, 'qty' => 3]],
        ])->assertOk()->assertSessionMissing('pos.edit_pax_approval');

        $this->assertDatabaseHas('table_sessions', [
            'id' => $session->id,
            'pax' => 3,
            'pax_approved_by' => $approver->id,
            'pax_approved_by_name' => $approver->name,
        ]);

        $session->refresh();
        $this->assertTrue($session->pax_approved_at->between($approvedAfter, now()->addSecond()));
    }

    public function test_successful_update_records_approval_consumes_grant_and_keeps_name_snapshot(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();
        $approvedAt = now()->subMinutes(5)->toDateTimeString();

        $response = $this->withSession([
            'pos.edit_pax_approval' => [
                'table_session_id' => $session->id,
                'approver_id' => $approver->id,
                'approved_at' => $approvedAt,
            ],
        ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
            'heads' => [['id' => $head->id, 'qty' => 3]],
        ]);

        $response->assertOk()
            ->assertSessionMissing('pos.edit_pax_approval');

        $session->refresh();
        $this->assertSame($approver->id, $session->pax_approved_by);
        $this->assertSame($approver->name, $session->pax_approved_by_name);
        $this->assertSame($approvedAt, $session->pax_approved_at->format('Y-m-d H:i:s'));

        $approver->delete();
        $this->assertSame($approver->name, $session->fresh()->pax_approved_by_name);
    }

    public function test_business_validation_failure_keeps_the_grant_for_retry(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();

        $response = $this->withSession([
            'pos.edit_pax_approval' => [
                'table_session_id' => $session->id,
                'approver_id' => $approver->id,
                'approved_at' => now()->toDateTimeString(),
            ],
        ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
            'heads' => [['id' => $head->id, 'qty' => 0]],
        ]);

        $response->assertStatus(422)
            ->assertSessionHas('pos.edit_pax_approval');
    }

    public function test_closed_session_after_approval_keeps_the_grant_for_retry(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();
        $session->update(['status' => 'closed']);

        $response = $this->withSession([
            'pos.edit_pax_approval' => [
                'table_session_id' => $session->id,
                'approver_id' => $approver->id,
                'approved_at' => now()->toDateTimeString(),
            ],
        ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
            'heads' => [['id' => $head->id, 'qty' => 3]],
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Session is no longer open.')
            ->assertSessionHas('pos.edit_pax_approval');
    }

    public function test_malformed_grants_are_rejected_and_cleared(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();

        foreach ([
            'not-an-array',
            ['table_session_id' => $session->id, 'approver_id' => $approver->id],
            ['table_session_id' => $session->id, 'approved_at' => now()->toDateTimeString()],
            ['table_session_id' => $session->id, 'approver_id' => $approver->id, 'approved_at' => ['bad']],
            ['table_session_id' => $session->id, 'approver_id' => $approver->id, 'approved_at' => 'not-a-date'],
            ['table_session_id' => $session->id, 'approver_id' => ['bad'], 'approved_at' => now()->toDateTimeString()],
            ['table_session_id' => [$session->id], 'approver_id' => $approver->id, 'approved_at' => now()->toDateTimeString()],
        ] as $grant) {
            $this->withSession(['pos.edit_pax_approval' => $grant])
                ->actingAs($cashier)
                ->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
                    'heads' => [['id' => $head->id, 'qty' => 3]],
                ])
                ->assertForbidden()
                ->assertJsonPath('message', 'Pax edit approval required.')
                ->assertSessionMissing('pos.edit_pax_approval');
        }
    }

    public function test_failed_verification_clears_a_previous_grant(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $approver = User::factory()->create([
            'role' => 1,
            'is_edit_pax_pos' => true,
            'password' => Hash::make('secret123'),
        ]);
        $session = $this->makeSession($frontdoor, 2, 500);

        $this->withSession(['pos.edit_pax_approval' => [
            'table_session_id' => $session->id,
            'approver_id' => $approver->id,
            'approved_at' => now()->toDateTimeString(),
        ]])->actingAs($cashier)->postJson('/cashier/pos/verify-edit-pax-password', [
            'user_id' => $approver->id,
            'password' => 'wrong',
            'table_session_id' => $session->id,
        ])->assertOk()
            ->assertJsonPath('success', false)
            ->assertSessionMissing('pos.edit_pax_approval');
    }

    public function test_table_occupancy_cannot_change_an_open_sessions_pax(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $session = $this->makeSession($frontdoor, 2, 500);

        $this->actingAs($frontdoor)
            ->postJson("/frontdoor/table_occupancies/{$session->table->id}", [
                'status' => 'occupied',
                'pax' => 7,
            ])
            ->assertOk();

        $this->assertDatabaseHas('table_sessions', [
            'id' => $session->id,
            'pax' => 2,
        ]);
    }
}
