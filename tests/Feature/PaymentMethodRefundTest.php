<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentMethodRefundTest extends TestCase
{
    use DatabaseTransactions;

    public function test_payment_methods_have_is_refund_column_and_refund_method(): void
    {
        $this->assertTrue(Schema::hasColumn('payment_methods', 'is_refund'));

        $this->seed(PaymentMethodSeeder::class);

        $reservationFee = PaymentMethod::where('code', 'reservation_fee')->first();
        $refund = PaymentMethod::where('code', 'refund')->first();

        $this->assertNotNull($reservationFee);
        $this->assertNotNull($refund);
        $this->assertFalse((bool) $reservationFee->is_refund);
        $this->assertTrue((bool) $refund->is_refund);
        $this->assertTrue((bool) $refund->is_cash);
    }
}
