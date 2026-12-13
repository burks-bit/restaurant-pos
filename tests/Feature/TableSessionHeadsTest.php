<?php

namespace Tests\Feature;

use App\Models\HeadPricingRule;
use App\Models\TableSession;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class TableSessionHeadsTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    public function test_update_session_heads_updates_qty_and_totals(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);

        $this->withSession($this->approvalGrant($session, $approver))
            ->actingAs($cashier)
            ->put("/cashier/pos/table-sessions/{$session->id}/heads", [
                'heads' => [['id' => $head->id, 'qty' => 3]],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('table_session_heads', ['id' => $head->id, 'qty' => 3]);
        $this->assertEquals(1500.0, (float) $head->fresh()->subtotal);
        $this->assertDatabaseHas('table_sessions', ['id' => $session->id, 'pax' => 3]);
        $this->assertEquals(1500.0, (float) $session->fresh()->total_amount);
    }

    public function test_update_session_heads_keeps_zero_qty_rows(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $first = $session->headCounts->first();
        $second = $this->addHead($session, 700, 1);
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);

        $this->withSession($this->approvalGrant($session, $approver))
            ->actingAs($cashier)
            ->put("/cashier/pos/table-sessions/{$session->id}/heads", [
                'heads' => [
                    ['id' => $first->id, 'qty' => 0],
                    ['id' => $second->id, 'qty' => 1],
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('table_session_heads', ['id' => $first->id, 'qty' => 0]);
        $this->assertDatabaseHas('table_session_heads', ['id' => $second->id, 'qty' => 1]);
        $this->assertDatabaseHas('table_sessions', ['id' => $session->id, 'pax' => 1]);
    }

    public function test_update_session_heads_rejects_invalid_sessions_and_payloads(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);

        $session->update(['package_price' => 1000]);
        $this->withSession($this->approvalGrant($session, $approver))
            ->actingAs($cashier)->put("/cashier/pos/table-sessions/{$session->id}/heads", [
                'heads' => [['id' => $head->id, 'qty' => 1]],
            ])->assertStatus(422);

        $session->update(['package_price' => null, 'status' => 'closed']);
        $this->withSession($this->approvalGrant($session, $approver))
            ->actingAs($cashier)->put("/cashier/pos/table-sessions/{$session->id}/heads", [
                'heads' => [['id' => $head->id, 'qty' => 1]],
            ])->assertStatus(422);

        $session->update(['status' => 'open']);
        $this->withSession($this->approvalGrant($session, $approver))
            ->actingAs($cashier)->put("/cashier/pos/table-sessions/{$session->id}/heads", [
                'heads' => [['id' => 999999, 'qty' => 1]],
            ])->assertStatus(422);

        $this->withSession($this->approvalGrant($session, $approver))
            ->actingAs($cashier)->put("/cashier/pos/table-sessions/{$session->id}/heads", [
                'heads' => [['id' => $head->id, 'qty' => 0]],
            ])->assertStatus(422);
    }

    public function test_update_session_heads_can_add_a_rule_with_no_prior_pax(): void
    {
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $session = $this->makeSession($frontdoor, 2, 500);
        $head = $session->headCounts->first();
        $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
        $rule = HeadPricingRule::create([
            'pricing_scheme_id' => $session->pricing_scheme_id,
            'label' => 'Child',
            'price' => 700,
            'is_active' => true,
        ]);

        $this->withSession($this->approvalGrant($session, $approver))
            ->actingAs($cashier)
            ->put("/cashier/pos/table-sessions/{$session->id}/heads", [
                'heads' => [
                    ['id' => $head->id, 'qty' => 1],
                    ['head_pricing_rule_id' => $rule->id, 'qty' => 2],
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('table_session_heads', [
            'table_session_id' => $session->id,
            'head_pricing_rule_id' => $rule->id,
            'qty' => 2,
            'subtotal' => 1400,
        ]);
        $this->assertDatabaseHas('table_sessions', [
            'id' => $session->id,
            'pax' => 3,
            'total_amount' => 1900,
        ]);
    }

    public function test_open_sessions_include_reservation_fee_available(): void
    {
        $this->seedPaymentMethods();
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $session = $this->makeSession($frontdoor, 2, 500);
        $reservation = $this->makeReservation(15000, $session);
        $this->makeRsvpOrder($cashier, $shift, $reservation, 5000);

        $this->actingAs($cashier)
            ->getJson('/cashier/pos/table-sessions')
            ->assertOk()
            ->assertJsonPath('table_sessions.0.reservation_fee_available', 5000);
    }

    public function test_pos_index_includes_reservation_fee_available(): void
    {
        $this->seedPaymentMethods();
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $session = $this->makeSession($frontdoor, 2, 500);
        $reservation = $this->makeReservation(15000, $session);
        $this->makeRsvpOrder($cashier, $shift, $reservation, 5000);

        $this->actingAs($cashier)
            ->get('/cashier/pos')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('POS/POS')
                ->where('table_sessions.0.reservation_fee_available', fn ($value) => (float) $value === 5000.0));
    }

    private function approvalGrant(TableSession $session, User $approver): array
    {
        return [
            'pos.edit_pax_approval' => [
                'table_session_id' => $session->id,
                'approver_id' => $approver->id,
                'approved_at' => now()->toDateTimeString(),
            ],
        ];
    }
}
