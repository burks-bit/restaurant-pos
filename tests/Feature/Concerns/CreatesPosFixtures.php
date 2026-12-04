<?php

namespace Tests\Feature\Concerns;

use App\Models\HeadPricingRule;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentMethod;
use App\Models\PricingScheme;
use App\Models\Reservation;
use App\Models\Shift;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\TableSessionHead;
use App\Models\User;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Support\Str;

trait CreatesPosFixtures
{
    public function seedPaymentMethods(): void
    {
        $this->seed(PaymentMethodSeeder::class);
    }

    public function makeShift(): Shift
    {
        $shift = Shift::create([
            'name' => 'Test Shift',
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
        ]);

        $now = now();

        Shift::where('id', '!=', $shift->id)->update([
            'start_time' => $now->copy()->subHour()->format('H:i:s'),
            'end_time' => $now->format('H:i:s'),
        ]);

        return $shift;
    }

    public function makeSession(User $frontdoor, int $qty = 2, float $price = 500): TableSession
    {
        $scheme = PricingScheme::create([
            'name' => 'Test Pricing Scheme',
            'type' => 'regular',
            'is_active' => true,
        ]);

        $rule = HeadPricingRule::create([
            'pricing_scheme_id' => $scheme->id,
            'label' => 'Adult',
            'price' => $price,
            'is_active' => true,
        ]);

        $table = Table::create([
            'name' => 'Test Table ' . Str::upper(Str::random(8)),
            'capacity' => max(4, $qty),
        ]);

        $session = TableSession::create([
            'pricing_scheme_id' => $scheme->id,
            'table_id' => $table->id,
            'pax' => $qty,
            'status' => 'open',
            'frontdoor_id' => $frontdoor->id,
        ]);

        TableSessionHead::create([
            'table_session_id' => $session->id,
            'head_pricing_rule_id' => $rule->id,
            'qty' => $qty,
            'price_snapshot' => $price,
            'subtotal' => $price * $qty,
        ]);

        return $session->fresh(['headCounts.headRule', 'table', 'reservation']);
    }

    public function addHead(TableSession $session, float $price, int $qty): TableSessionHead
    {
        $rule = HeadPricingRule::where('pricing_scheme_id', $session->pricing_scheme_id)->first();

        if (! $rule) {
            $rule = HeadPricingRule::create([
                'pricing_scheme_id' => $session->pricing_scheme_id,
                'label' => 'Adult',
                'price' => $price,
                'is_active' => true,
            ]);
        }

        return $session->headCounts()->create([
            'head_pricing_rule_id' => $rule->id,
            'qty' => $qty,
            'price_snapshot' => $price,
            'subtotal' => $price * $qty,
        ]);
    }

    public function makeReservation(float $fee, ?TableSession $session = null): Reservation
    {
        return Reservation::create([
            'name' => 'Test Reservation',
            'pax' => 2,
            'reservation_datetime' => now(),
            'status' => 'pending',
            'reservation_fee' => $fee,
            'table_session_id' => $session?->id,
        ]);
    }

    public function makeRsvpOrder(User $cashier, Shift $shift, Reservation $reservation, float $amount): Order
    {
        $order = $this->makeOrder($cashier, $shift, $amount, $amount, null, $reservation->id);

        $this->addPayment($order, 'reservation_fee', $amount);

        return $order;
    }

    public function makeOrder(User $cashier, Shift $shift, float $subtotal, float $total, ?int $tableNumber = null, ?int $reservationId = null): Order
    {
        return Order::create([
            'user_id' => $cashier->id,
            'shift_id' => $shift->id,
            'order_no' => 'ORD-' . Str::upper((string) Str::uuid()),
            'subtotal' => $subtotal,
            'total' => $total,
            'table_number' => $tableNumber !== null ? (string) $tableNumber : null,
            'reservation_id' => $reservationId,
            'status' => 'paid',
        ]);
    }

    public function addPayment(Order $order, string $methodCode, float $amount, ?string $remarks = null): OrderPayment
    {
        $method = PaymentMethod::where('code', $methodCode)->firstOrFail();

        return OrderPayment::create([
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            'amount' => $amount,
            'remarks' => $remarks,
        ]);
    }
}
