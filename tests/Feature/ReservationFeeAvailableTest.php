<?php

namespace Tests\Feature;

use App\Models\OrderPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class ReservationFeeAvailableTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    public function test_fee_available_falls_back_to_field_without_rsvp_order(): void
    {
        $reservation = $this->makeReservation(15000);

        $this->assertSame(15000.0, $reservation->fresh()->feeAvailable());
    }

    public function test_fee_available_uses_collected_amount_when_it_is_lower(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $reservation = $this->makeReservation(15000);
        $this->makeRsvpOrder($cashier, $shift, $reservation, 5000);

        $this->assertSame(5000.0, $reservation->fresh()->feeAvailable());
    }

    public function test_fee_available_uses_collected_amount_when_field_is_lower(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $reservation = $this->makeReservation(2000);
        $this->makeRsvpOrder($cashier, $shift, $reservation, 5000);

        $this->assertSame(5000.0, $reservation->fresh()->feeAvailable());
    }

    public function test_fee_available_is_zero_when_rsvp_payments_are_voided(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $reservation = $this->makeReservation(15000);
        $order = $this->makeRsvpOrder($cashier, $shift, $reservation, 5000);
        $order->payments()->update(['is_void' => true]);

        $this->assertSame(0.0, $reservation->fresh()->feeAvailable());
    }

    public function test_refund_rows_are_excluded_from_fee_collected(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $reservation = $this->makeReservation(15000);
        $order = $this->makeRsvpOrder($cashier, $shift, $reservation, 5000);
        $this->addPayment($order, 'refund', -1000);

        $this->assertSame(5000.0, $reservation->fresh()->feeAvailable());
    }
}
