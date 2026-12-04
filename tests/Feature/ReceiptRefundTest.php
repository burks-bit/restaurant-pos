<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class ReceiptRefundTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    public function test_receipt_view_shows_applied_fee_amount_due_and_refund(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $order = $this->makeOrder($cashier, $shift, 10000, 0, 999);
        $order->update(['reservation_fee_used' => 10000]);
        $this->addPayment($order, 'reservation_fee', 10000, 'Reservation fee applied');
        $this->addPayment($order, 'refund', -5000, 'Reservation fee refund');

        $html = view('receipts.receipt', [
            'order' => $order->fresh('payments.paymentMethod'),
            'branch' => null,
            'headsSubtotal' => 10000,
            'packagePrice' => 0,
            'addonsSubtotal' => 0,
            'leftoverAmount' => 0,
            'additionalPax' => 0,
            'additionalPaxAmount' => 0,
            'timeExtensionAmount' => 0,
            'computedSubtotal' => 10000,
            'computedTotal' => 10000,
            'discount' => 0,
            'appliedFee' => 10000,
            'amountDue' => 0,
            'refundAmount' => 5000,
        ])->render();

        $this->assertStringContainsString('Reservation Fee Applied', $html);
        $this->assertStringContainsString('Amount Due', $html);
        $this->assertStringContainsString('Refund (Cash)', $html);
        $this->assertStringContainsString('5,000.00', $html);
    }

    public function test_pdf_receipt_returns_pdf_for_order_with_refund(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $order = $this->makeOrder($cashier, $shift, 10000, 0, 999);
        $order->update(['order_no' => 'TEST-' . uniqid(), 'reservation_fee_used' => 10000]);
        $this->addPayment($order, 'reservation_fee', 10000, 'Reservation fee applied');
        $this->addPayment($order, 'refund', -5000, 'Reservation fee refund');

        $this->actingAs($cashier)
            ->get("/cashier/orders/{$order->order_no}/pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }
}
