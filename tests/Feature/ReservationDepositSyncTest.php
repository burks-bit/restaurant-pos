<?php

namespace Tests\Feature;

use App\Models\HeadPricingRule;
use App\Models\OrderPayment;
use App\Models\PricingScheme;
use App\Models\Reservation;
use App\Models\User;
use App\Services\ReservationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class ReservationDepositSyncTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    private function updateFee(Reservation $reservation, float $fee)
    {
        $scheme = PricingScheme::create([
            'name' => 'Sync Test Scheme',
            'type' => 'regular',
            'is_active' => true,
        ]);
        $rule = HeadPricingRule::create([
            'pricing_scheme_id' => $scheme->id,
            'label' => 'Adult',
            'price' => 500,
            'is_active' => true,
        ]);

        $request = Request::create('/reservations/' . $reservation->id, 'PUT', [
            'mode' => 'scheme',
            'name' => $reservation->name,
            'reservation_datetime' => now()->format('Y-m-d H:i:s'),
            'contact_number' => '09170000000',
            'status' => 'confirmed',
            'reservation_fee' => $fee,
            'fee_payment_method' => '1',
            'pricing_scheme_id' => $scheme->id,
            'pax' => 2,
            'pax_breakdown' => [[
                'head_pricing_rule_id' => $rule->id,
                'qty' => 2,
                'price_snapshot' => 500,
                'subtotal' => 1000,
            ]],
        ]);

        return app(ReservationService::class)->update($request, $reservation);
    }

    private function depositSetup(float $fee): array
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $this->actingAs($cashier);
        $shift = $this->makeShift();
        $reservation = $this->makeReservation($fee);
        $order = $this->makeRsvpOrder($cashier, $shift, $reservation, $fee);

        return [$reservation, $order, $cashier, $shift];
    }

    public function test_editing_fee_updates_deposit_order_and_payment(): void
    {
        [$reservation, $order] = $this->depositSetup(3000);

        $this->updateFee($reservation, 10000);

        $order->refresh();
        $this->assertEquals(10000, (float) $order->total);
        $this->assertEquals(10000, (float) $order->reservation_fee_used);
        $this->assertSame(1, $order->payments()->where('is_void', false)->count());
        $this->assertSame(10000.0, $reservation->fresh()->feeAvailable());
    }

    public function test_fee_raised_from_zero_creates_deposit_payment(): void
    {
        [$reservation, $order] = $this->depositSetup(3000);
        $order->payments()->delete();

        $this->updateFee($reservation, 5000);

        $this->assertSame(5000.0, $reservation->fresh()->feeAvailable());
    }

    public function test_fee_set_to_zero_voids_deposit_payment(): void
    {
        [$reservation, $order] = $this->depositSetup(3000);

        $this->updateFee($reservation, 0);

        $this->assertSame(0, $order->payments()->where('is_void', false)->count());
        $this->assertSame(1, $order->payments()->where('is_void', true)->count());
        $this->assertSame(0.0, $reservation->fresh()->feeAvailable());
    }

    public function test_fee_cannot_change_after_checkout_used_it(): void
    {
        [$reservation, $order, $cashier, $shift] = $this->depositSetup(3000);
        $this->makeOrder($cashier, $shift, 13000, 10000, 12, $reservation->id);

        $response = $this->updateFee($reservation, 10000);

        $this->assertSame(
            'The reservation fee was already applied at checkout and can no longer be changed.',
            $response->getSession()->get('error')
        );
        $this->assertEquals(3000, (float) $reservation->fresh()->reservation_fee);
        $this->assertSame(3000.0, $reservation->fresh()->feeAvailable());
    }

    public function test_other_edits_after_checkout_leave_deposit_untouched(): void
    {
        [$reservation, $order, $cashier, $shift] = $this->depositSetup(3000);
        // Mismatch like reservation #308: field 10000, deposit 3000.
        $reservation->update(['reservation_fee' => 10000]);
        $this->makeOrder($cashier, $shift, 13000, 10000, 12, $reservation->id);

        $this->updateFee($reservation, 10000);

        $this->assertEquals(3000, (float) $order->fresh()->total);
        $this->assertSame(3000.0, $reservation->fresh()->feeAvailable());
    }
}
