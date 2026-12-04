<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosFixtures;
use Tests\TestCase;

class ReportRefundTest extends TestCase
{
    use DatabaseTransactions, CreatesPosFixtures;

    public function test_sales_summary_nets_refunds(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $today = now()->toDateString();

        $reservation = $this->makeReservation(15000);
        $rsvp = $this->makeOrder($cashier, $shift, 15000, 15000, null, $reservation->id);
        $this->addPayment($rsvp, 'reservation_fee', 15000);

        $dineIn = $this->makeOrder($cashier, $shift, 10000, 0, 999, $reservation->id);
        $this->addPayment($dineIn, 'reservation_fee', 10000, 'Reservation fee applied');
        $this->addPayment($dineIn, 'refund', -5000, 'Reservation fee refund');

        $service = new \App\Services\ReportService();
        $method = new \ReflectionMethod($service, 'buildSalesSummaryData');
        $method->setAccessible(true);
        $summary = $method->invoke($service, $today, $today, $shift->id, $cashier->id);

        $this->assertEquals(5000.0, (float) $summary['lessRefunds']);
        $this->assertEquals(10000.0, (float) $summary['totalAmountOfSales']);
    }

    public function test_sales_report_totals_net_refunds(): void
    {
        $this->seedPaymentMethods();
        $cashier = User::factory()->create(['role' => 2]);
        $shift = $this->makeShift();
        $today = now()->toDateString();

        $dineIn = $this->makeOrder($cashier, $shift, 10000, 10000, 999, null);
        $this->addPayment($dineIn, 'cash', 8000);
        $this->addPayment($dineIn, 'refund', -5000, 'Reservation fee refund');

        $service = new \App\Services\ReportService();
        $method = new \ReflectionMethod($service, 'getSalesReportData');
        $method->setAccessible(true);
        $data = $method->invoke($service, $today, $today, 'paid', $cashier->id, $shift->id);

        $this->assertEquals(5000.0, (float) $data['totalRefunds']);
        $this->assertEquals(3000.0, (float) $data['totalCashSales']); // 8,000 cash - 5,000 refund
    }
}
