<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\TableSession;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class OrderServiceReservationRefundTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    public function test_fee_lower_than_bill_applies_fee_and_requires_balance(): void
    {
        $this->seedPaymentMethods();
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $session = $this->makeSession($frontdoor, 20, 500); // bill 10,000
        $reservation = $this->makeReservation(2000, $session);
        $this->makeRsvpOrder($cashier, $shift, $reservation, 2000);
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        $this->actingAs($cashier)->postJson('/cashier/orders/store', [
            'table_session_id' => $session->id,
            'heads' => $session->headCounts->map(fn ($h) => ['id' => $h->id, 'qty' => $h->qty])->all(),
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 8000]],
            'total_discount' => 0,
            'reservation_fee_used' => 2000,
        ])->assertOk()->assertJsonPath('success', true);

        $order = Order::findOrFail($session->fresh()->order_id);
        $this->assertEquals(8000.0, (float) $order->total);
        $this->assertEquals(2000.0, (float) $order->reservation_fee_used);
        $this->assertDatabaseHas('order_payments', ['order_id' => $order->id, 'amount' => 2000, 'remarks' => 'Reservation fee applied']);
        $this->assertDatabaseMissing('order_payments', ['order_id' => $order->id, 'remarks' => 'Reservation fee refund']);
    }

    public function test_fee_higher_than_bill_records_refund_without_payment(): void
    {
        $this->seedPaymentMethods();
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $session = $this->makeSession($frontdoor, 20, 500); // bill 10,000
        $reservation = $this->makeReservation(15000, $session);
        $this->makeRsvpOrder($cashier, $shift, $reservation, 15000);

        $this->actingAs($cashier)->postJson('/cashier/orders/store', [
            'table_session_id' => $session->id,
            'heads' => $session->headCounts->map(fn ($h) => ['id' => $h->id, 'qty' => $h->qty])->all(),
            'payments' => [],
            'total_discount' => 0,
            'reservation_fee_used' => 15000,
        ])->assertOk()->assertJsonPath('success', true);

        $order = Order::findOrFail($session->fresh()->order_id);
        $this->assertEquals(0.0, (float) $order->total);
        $this->assertEquals(10000.0, (float) $order->reservation_fee_used);
        $this->assertDatabaseHas('order_payments', ['order_id' => $order->id, 'amount' => 10000, 'remarks' => 'Reservation fee applied']);
        $this->assertDatabaseHas('order_payments', ['order_id' => $order->id, 'amount' => -5000, 'remarks' => 'Reservation fee refund']);
    }

    public function test_fee_equal_to_bill_needs_no_payment_and_no_refund(): void
    {
        $this->seedPaymentMethods();
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $session = $this->makeSession($frontdoor, 20, 500); // bill 10,000
        $reservation = $this->makeReservation(10000, $session);
        $this->makeRsvpOrder($cashier, $shift, $reservation, 10000);

        $this->actingAs($cashier)->postJson('/cashier/orders/store', [
            'table_session_id' => $session->id,
            'heads' => $session->headCounts->map(fn ($h) => ['id' => $h->id, 'qty' => $h->qty])->all(),
            'payments' => [],
            'total_discount' => 0,
            'reservation_fee_used' => 10000,
        ])->assertOk();

        $order = Order::findOrFail($session->fresh()->order_id);
        $this->assertEquals(0.0, (float) $order->total);
        $this->assertDatabaseHas('order_payments', ['order_id' => $order->id, 'amount' => 10000, 'remarks' => 'Reservation fee applied']);
        $this->assertDatabaseMissing('order_payments', ['order_id' => $order->id, 'remarks' => 'Reservation fee refund']);
    }

    public function test_forged_reservation_fee_payload_is_ignored(): void
    {
        $this->seedPaymentMethods();
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $session = $this->makeSession($frontdoor, 20, 500); // bill 10,000
        $reservation = $this->makeReservation(15000, $session);
        $this->makeRsvpOrder($cashier, $shift, $reservation, 5000);
        $cash = PaymentMethod::where('code', 'cash')->firstOrFail();

        $this->actingAs($cashier)->postJson('/cashier/orders/store', [
            'table_session_id' => $session->id,
            'heads' => $session->headCounts->map(fn ($h) => ['id' => $h->id, 'qty' => $h->qty])->all(),
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 5000]],
            'total_discount' => 0,
            'reservation_fee_used' => 15000, // forged
        ])->assertOk();

        $order = Order::findOrFail($session->fresh()->order_id);
        $this->assertEquals(5000.0, (float) $order->total);
        $this->assertEquals(5000.0, (float) $order->reservation_fee_used);
        $this->assertDatabaseHas('order_payments', ['order_id' => $order->id, 'amount' => 5000, 'remarks' => 'Reservation fee applied']);
        $this->assertDatabaseMissing('order_payments', ['order_id' => $order->id, 'remarks' => 'Reservation fee refund']);
    }

    public function test_internal_ledger_methods_cannot_be_used_as_normal_payments(): void
    {
        $this->seedPaymentMethods();
        $frontdoor = User::factory()->create(['role' => 3]);
        $cashier = User::factory()->create(['role' => 2]);

        foreach (['refund', 'reservation_fee'] as $code) {
            $session = $this->makeSession($frontdoor, 20, 500); // bill 10,000
            $method = PaymentMethod::where('code', $code)->firstOrFail();

            $this->actingAs($cashier)->postJson('/cashier/orders/store', [
                'table_session_id' => $session->id,
                'heads' => $session->headCounts->map(fn ($h) => ['id' => $h->id, 'qty' => $h->qty])->all(),
                'payments' => [['payment_method_id' => $method->id, 'amount' => 10000]],
                'total_discount' => 0,
            ])->assertStatus(422);

            $this->assertNull(
                $session->fresh()->order_id,
                "No order should be created when using {$code} as a normal payment."
            );
        }
    }
}
