<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class CashRegisterRefundTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    public function test_store_nets_refunds_into_expected_cash(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $order = $this->makeOrder($cashier, $shift, 8000, 3000, 999);
        $this->addPayment($order, 'cash', 8000);
        $this->addPayment($order, 'refund', -5000, 'Reservation fee refund');

        $this->actingAs($cashier)->post('/cashier/cash-registers', [
            'shift_id' => $shift->id,
            'cash_on_hand' => 3000,
        ])->assertRedirect();

        $register = \App\Models\CashRegister::latest('id')->firstOrFail();
        $this->assertEquals(3000.0, (float) $register->cash_sales);
        $this->assertEquals(3000.0, (float) $register->expected_cash_on_hand);
    }

    public function test_store_floors_expected_cash_when_refund_exceeds_cash_sales(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $order = $this->makeOrder($cashier, $shift, 1000, 0, 999);
        $this->addPayment($order, 'cash', 1000);
        $this->addPayment($order, 'refund', -5000, 'Reservation fee refund');

        $this->actingAs($cashier)->post('/cashier/cash-registers', [
            'shift_id' => $shift->id,
            'cash_on_hand' => 0,
        ])->assertRedirect();

        $register = \App\Models\CashRegister::latest('id')->firstOrFail();
        $this->assertEquals(-4000.0, (float) $register->cash_sales);
        $this->assertEquals(0.0, (float) $register->expected_cash_on_hand);
    }

    public function test_index_shows_negative_refund_and_nets_total_cash(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $order = $this->makeOrder($cashier, $shift, 8000, 3000, 999);
        $this->addPayment($order, 'cash', 8000);
        $this->addPayment($order, 'refund', -5000, 'Reservation fee refund');

        $this->actingAs($cashier)->get('/cashier/cash-registers')
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('CashRegister/Index')
                ->where('totalCashSales', fn ($value) => (float) $value === 3000.0)
                ->where('paymentSummary', function ($rows) {
                    return collect($rows)->contains(fn ($row) =>
                        $row['name'] === 'Refund' && (float) $row['total'] === -5000.0
                    );
                }));
    }
}
