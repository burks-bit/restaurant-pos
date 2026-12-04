# Cashier POS Pax Edit + Reservation Refund Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the cashier edit pax per pricing rule in the POS, recompute the bill, and reconcile the reservation fee (collect the balance or refund the excess) with correct reports, cash register, and receipt.

**Architecture:** Persist pax edits to `table_session_heads` through a new POS endpoint. At checkout, derive the reservation fee from the amount actually collected for the linked RSVP order, apply up to the bill, record any excess as a negative `order_payments` row under a dedicated `Refund` method, and net that row in reports, the cash register, and the receipt.

**Tech Stack:** Laravel 11, Inertia 2, Vue 3 `<script setup>`, Tailwind, PHPUnit 11, MySQL, mPDF, Maatwebsite Excel.

**Spec:** `docs/superpowers/specs/2026-12-02-cashier-pos-pax-edit-design.md`

## Global Constraints

- Live local MySQL database `hapag_sa_balai_local`; the migrations table is **not tracked**. Apply only the new migration by path: `php artisan migrate --path=database/migrations/2026_12_02_000001_add_refund_payment_method.php --force`.
- Tests MUST use `Illuminate\Foundation\Testing\DatabaseTransactions`; never `RefreshDatabase`. Do not run the full suite (`ProfileTest` uses `RefreshDatabase`). Run targeted tests with `php artisan test --filter=<TestClass>`.
- `orders.reservation_id`, `orders.reservation_fee_used`, `orders.shift_id`, `order_payments.amount_tendered`, `reservations.reservation_fee`, `reservations.table_session_id`, and the extra `cash_registers` columns already exist in the live DB without tracked migrations. Do not add migrations for them.
- Refunds are always cash. The `Refund` payment method is `is_cash = true` and `is_refund = true`.
- The reservation fee is server-derived from `Reservation::feeAvailable()`. Ignore the client `reservation_fee_used` value for math (keep it in validation for backward compatibility).
- Do not run any `git commit` step unless the human partner explicitly approves committing; the default is to leave changes uncommitted.
- Run `php -l` on every changed PHP file and `npm run build` after frontend changes.
- Keep existing add-on, leftover, voucher, senior/PWD, and package flows working.

## Review Focus

- A reservation fee field edited higher or lower than the amount actually collected must not inflate or hide the refund; the collected amount wins, and the field is only a fallback when no RSVP order exists.
- A session with a zero-qty head row must keep that row, while a total pax of 0 must be rejected.
- A checkout with total 0 and no payment lines must not throw "payment required" and must record the refund.
- A refund larger than the shift's cash sales must floor expected cash on hand at 0 while the payment summary still shows the negative refund.
- A receipt for an order with an applied fee and a refund must show the applied fee, the amount due, and the refund; the amount due must match `orders.total` and `Total Paid` must exclude refund rows.

---

### Task 1: Refund payment method schema + seeder

**Files:**
- Create: `database/migrations/2026_12_02_000001_add_refund_payment_method.php`
- Modify: `app/Models/PaymentMethod.php`
- Modify: `database/seeders/PaymentMethodSeeder.php`
- Create: `tests/Feature/Concerns/CreatesPosFixtures.php`
- Test: `tests/Feature/PaymentMethodRefundTest.php`

**Interfaces:**
- Consumes: existing `payment_methods` table and `PaymentMethod` model.
- Produces: `payment_methods.is_refund` boolean column; `PaymentMethod::$fillable`/`$casts` include `is_refund`; seeder creates `reservation_fee` (13) and `refund` (14); test trait `CreatesPosFixtures` with `seedPaymentMethods()`, `makeShift()`, `makeSession(User $frontdoor, int $qty = 2, float $price = 500)`, `addHead(TableSession $session, float $price, int $qty)`, `makeReservation(float $fee, ?TableSession $session = null)`, `makeRsvpOrder(User $cashier, Shift $shift, Reservation $reservation, float $amount)`, `makeOrder(User $cashier, Shift $shift, float $subtotal, float $total, ?int $tableNumber = null, ?int $reservationId = null)`, `addPayment(Order $order, string $methodCode, float $amount, ?string $remarks = null)`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/PaymentMethodRefundTest.php`:

```php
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
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=PaymentMethodRefundTest`
Expected: FAIL because `payment_methods.is_refund` does not exist.

- [ ] **Step 3: Create the migration**

Create `database/migrations/2026_12_02_000001_add_refund_payment_method.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->boolean('is_refund')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn('is_refund');
        });
    }
};
```

- [ ] **Step 4: Update the model**

In `app/Models/PaymentMethod.php`, add `'is_refund'` to `$fillable` and `'is_refund' => 'boolean'` to `$casts`.

- [ ] **Step 5: Update the seeder**

In `database/seeders/PaymentMethodSeeder.php`, keep the existing 12 methods in order and append:

```php
[
    'name' => 'Reservation Fee',
    'code' => 'reservation_fee',
    'type' => 'digital',
    'requires_reference' => false,
    'is_cash' => false,
    'is_active' => true,
],
[
    'name' => 'Refund',
    'code' => 'refund',
    'type' => 'cash',
    'requires_reference' => false,
    'is_cash' => true,
    'is_active' => true,
    'is_refund' => true,
],
```

- [ ] **Step 6: Apply the migration by path**

Run: `php artisan migrate --path=database/migrations/2026_12_02_000001_add_refund_payment_method.php --force`
Expected: migration `2026_12_02_000001_add_refund_payment_method` ran.

- [ ] **Step 7: Add the test fixture trait**

Create `tests/Feature/Concerns/CreatesPosFixtures.php` with the methods listed in the Interfaces block. Use `App\Models\{HeadPricingRule, Order, OrderPayment, PaymentMethod, PricingScheme, Reservation, Shift, Table, TableSession, TableSessionHead, User}` and `Database\Seeders\PaymentMethodSeeder`. Implement `seedPaymentMethods()` as `$this->seed(PaymentMethodSeeder::class)`. Implement `makeShift()` to create a shift covering `00:00:00`–`23:59:59` for today. Implement `makeSession` to create a scheme, one rule, a table, the session, and one head row (qty/price/subtotal), then return `$session->fresh(['headCounts.headRule', 'table', 'reservation'])`. Implement `makeOrder` to create a paid order with a unique `order_no`, the given `user_id`/`shift_id`/`subtotal`/`total`/`table_number`/`reservation_id`, and `status => 'paid'`. Implement `makeRsvpOrder` to create a paid order with `table_number => null`, `reservation_id`, `shift_id`, then an `OrderPayment` using the `reservation_fee` method. Implement `addPayment` using the method with the given `code`.

- [ ] **Step 8: Run the test to verify it passes**

Run: `php artisan test --filter=PaymentMethodRefundTest`
Expected: PASS.

- [ ] **Step 9: Lint and commit (only if approved)**

Run: `php -l app/Models/PaymentMethod.php` and `php -l database/seeders/PaymentMethodSeeder.php`.
Commit only if the human partner has approved commits.

---

### Task 2: Reservation fee source and cap

**Files:**
- Modify: `app/Models/Reservation.php`
- Test: `tests/Feature/ReservationFeeAvailableTest.php`

**Interfaces:**
- Consumes: `CreatesPosFixtures` from Task 1; `payment_methods.is_refund`; `orders.reservation_id`, `orders.table_number`, `orders.status`; `order_payments.is_void`.
- Produces: `Reservation::feeCollected(): float`, `Reservation::hasRsvpOrder(): bool`, `Reservation::feeAvailable(): float`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/ReservationFeeAvailableTest.php`:

```php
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
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=ReservationFeeAvailableTest`
Expected: FAIL with "Call to undefined method ...feeAvailable()".

- [ ] **Step 3: Implement the methods**

In `app/Models/Reservation.php`, import `Order` and `OrderPayment`, then add:

```php
public function feeCollected(): float
{
    return (float) OrderPayment::whereHas('order', function ($q) {
        $q->where('reservation_id', $this->id)
          ->whereNull('table_number')
          ->where('status', 'paid');
    })
        ->where('is_void', 0)
        ->whereHas('paymentMethod', fn ($q) => $q->where('is_refund', 0))
        ->sum('amount');
}

public function hasRsvpOrder(): bool
{
    return Order::where('reservation_id', $this->id)
        ->whereNull('table_number')
        ->exists();
}

public function feeAvailable(): float
{
    if (!$this->hasRsvpOrder()) {
        return max(0, (float) $this->reservation_fee);
    }

    return $this->feeCollected();
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --filter=ReservationFeeAvailableTest`
Expected: PASS.

- [ ] **Step 5: Lint and commit (only if approved)**

Run: `php -l app/Models/Reservation.php`.
Commit only if approved.

---

### Task 3: Session payload + update heads endpoint

**Files:**
- Modify: `app/Services/TableService.php` (add `updateSessionHeads`, modify `getOpenSessions`)
- Modify: `app/Services/POSService.php` (modify `index`)
- Modify: `app/Http/Controllers/TableController.php` (add `updateSessionHeads`)
- Modify: `routes/web.php` (`$posRoutes`)
- Test: `tests/Feature/TableSessionHeadsTest.php`

**Interfaces:**
- Consumes: `CreatesPosFixtures`, `Reservation::feeAvailable()`, `TableSessionHead`, `TableSession`.
- Produces: `TableService::updateSessionHeads(Request $request, TableSession $tableSession): \Illuminate\Http\JsonResponse`; route `PUT /{role}/pos/table-sessions/{tableSession}/heads` named `pos.table-sessions.heads`; every session payload includes `reservation_fee_available`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/TableSessionHeadsTest.php` with these cases:

```php
public function test_update_session_heads_updates_qty_and_totals(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $session = $this->makeSession($frontdoor, 2, 500);
    $head = $session->headCounts->first();

    $this->actingAs($cashier)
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

    $this->actingAs($cashier)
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

    $session->update(['package_price' => 1000]);
    $this->actingAs($cashier)->put("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 1]],
    ])->assertStatus(422);

    $session->update(['package_price' => null, 'status' => 'closed']);
    $this->actingAs($cashier)->put("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 1]],
    ])->assertStatus(422);

    $session->update(['status' => 'open']);
    $this->actingAs($cashier)->put("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => 999999, 'qty' => 1]],
    ])->assertStatus(422);

    $this->actingAs($cashier)->put("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 0]],
    ])->assertStatus(422);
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
```

Add `use App\Models\User;`, `use Inertia\Testing\AssertableInertia as Assert;`, and the trait.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=TableSessionHeadsTest`
Expected: FAIL with 404 for the new route and missing `reservation_fee_available`.

- [ ] **Step 3: Add the route and controller method**

In `routes/web.php`, inside `$posRoutes`, add:

```php
Route::put('/pos/table-sessions/{tableSession}/heads', [TableController::class, 'updateSessionHeads'])
    ->name('pos.table-sessions.heads');
```

In `app/Http/Controllers/TableController.php`, add the method exactly as shown in design §7.2, including the `Log` import if missing:

```php
public function updateSessionHeads(Request $request, TableSession $tableSession)
{
    $request->validate([
        'heads' => 'required|array|min:1',
        'heads.*.id' => 'required|integer',
        'heads.*.qty' => 'required|integer|min:0',
    ]);

    try {
        return $this->tableService->updateSessionHeads($request, $tableSession);
    } catch (\Throwable $e) {
        \Log::error('TableController@updateSessionHeads failed: ' . $e->getMessage());
        return response()->json(['message' => $e->getMessage()], 422);
    }
}
```

- [ ] **Step 4: Implement `TableService::updateSessionHeads`**

Add the method exactly as shown in design §7.2. It must lock the session, reject non-open/checked-out/package sessions, require the exact set of the session's head ids, keep zero-qty rows, reject total pax 0, update each head's `qty`/`subtotal` from `price_snapshot`, update `pax`/`total_amount`, and return the fresh session with `table`, `headCounts.headRule`, `addons`, and `reservation`, plus `reservation_fee_available`.

- [ ] **Step 5: Add `reservation_fee_available` to session payloads**

In `TableService::getOpenSessions()`, map the loaded collection:

```php
$table_sessions->each(function ($session) {
    $session->reservation_fee_available = $session->reservation?->feeAvailable() ?? 0;
});
```

In `POSService::index()`, apply the same `each()` after the query. In `updateSessionHeads`, set the attribute on the fresh session before returning.

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test --filter=TableSessionHeadsTest`
Expected: PASS.

- [ ] **Step 7: Lint and commit (only if approved)**

Run: `php -l app/Services/TableService.php`, `php -l app/Services/POSService.php`, `php -l app/Http/Controllers/TableController.php`, `php -l routes/web.php`.
Commit only if approved.

---

### Task 4: Checkout math and refund recording

**Files:**
- Modify: `app/Services/OrderService.php` (`store`)
- Test: `tests/Feature/OrderServiceReservationRefundTest.php`

**Interfaces:**
- Consumes: `CreatesPosFixtures`, `Reservation::feeAvailable()`, `PaymentMethod` refund method, existing `OrderService::store`.
- Produces: checkout with `payments` nullable; server-derived `$feeCollected`; `$appliedFee`; `$refundAmount`; `orders.reservation_fee_used = $appliedFee`; negative `order_payments` refund row with remark `Reservation fee refund`; zero-payment checkout when `total = 0`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/OrderServiceReservationRefundTest.php` with these tests:

```php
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

    $order = Order::where('table_session_id', $session->id)->latest('id')->firstOrFail();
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

    $order = Order::where('table_session_id', $session->id)->latest('id')->firstOrFail();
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

    $order = Order::where('table_session_id', $session->id)->latest('id')->firstOrFail();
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

    $order = Order::where('table_session_id', $session->id)->latest('id')->firstOrFail();
    $this->assertEquals(5000.0, (float) $order->total);
    $this->assertEquals(5000.0, (float) $order->reservation_fee_used);
    $this->assertDatabaseHas('order_payments', ['order_id' => $order->id, 'amount' => 5000, 'remarks' => 'Reservation fee applied']);
    $this->assertDatabaseMissing('order_payments', ['order_id' => $order->id, 'remarks' => 'Reservation fee refund']);
}
```

Add `use App\Models\Order;`, `use App\Models\PaymentMethod;`, `use App\Models\TableSession;`, `use App\Models\User;`, and the trait.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=OrderServiceReservationRefundTest`
Expected: FAIL because checkout still requires payments and uses the forged fee.

- [ ] **Step 3: Update `OrderService::store`**

Implement the changes in design §7.2a and §7.3:

1. Load the session with `reservation`: add `'reservation'` to the existing `with([...])` array.
2. Change `'payments' => 'required|array|min:1'` to `'payments' => 'nullable|array'`.
3. Replace the fee/total block with:

```php
$billBeforeFee = max($subtotal - $totalDiscount, 0);
$feeCollected  = $tableSession->reservation?->feeAvailable() ?? 0;
$appliedFee    = min($feeCollected, $billBeforeFee);
$refundAmount  = max($feeCollected - $billBeforeFee, 0);
$total         = max($billBeforeFee - $feeCollected, 0);

$payments = collect($request->payments ?? []);

if ($total > 0 && $payments->isEmpty()) {
    throw new \Exception('At least one payment method is required.');
}

if ($total <= 0) {
    $payments = collect();
}
```

4. Set the order's `reservation_fee_used => $appliedFee` and `reservation_id => $tableSession->reservation?->id ?? $request->reservation_id`.
5. Change the applied-fee block condition to `if ($appliedFee > 0)` and use `$appliedFee` for `amount`/`amount_tendered`.
6. Add the refund row after the applied-fee block:

```php
if ($refundAmount > 0) {
    $refundMethod = PaymentMethod::where('code', 'refund')->firstOrFail();

    OrderPayment::create([
        'order_id'          => $order->id,
        'payment_method_id' => $refundMethod->id,
        'amount'            => -$refundAmount,
        'amount_tendered'   => -$refundAmount,
        'remarks'           => 'Reservation fee refund',
        'received_by'       => auth()->id(),
        'is_void'           => false,
    ]);
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --filter=OrderServiceReservationRefundTest`
Expected: PASS.

- [ ] **Step 5: Lint and commit (only if approved)**

Run: `php -l app/Services/OrderService.php`.
Commit only if approved.

---

### Task 5: Reports net refunds

**Files:**
- Modify: `app/Services/ReportService.php` (`buildSalesSummaryData`, `getSalesReportData`)
- Modify: `app/Exports/SalesSummaryExport.php`
- Test: `tests/Feature/ReportRefundTest.php`

**Interfaces:**
- Consumes: `CreatesPosFixtures`, `payment_methods.is_refund`, existing report queries.
- Produces: `buildSalesSummaryData()` returns `lessRefunds`; `totalAmountOfSales = totalSales + plusDP - lessDP - lessRefunds`; `getSalesReportData()` returns `totalRefunds` and `totalCashSales` net of refunds; `SalesSummaryExport` accepts `$lessRefunds` after `$lessDP` and renders a `Less Refunds` row.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/ReportRefundTest.php`:

```php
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
    $summary = $method->invoke($service, $today, $today, null, null);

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
    $data = $method->invoke($service, $today, $today, null, null, null);

    $this->assertEquals(5000.0, (float) $data['totalRefunds']);
    $this->assertEquals(3000.0, (float) $data['totalCashSales']); // 8,000 cash - 5,000 refund
}
```

Add `use App\Models\User;`, `use Tests\Feature\Concerns\CreatesPosFixtures;`, and `DatabaseTransactions`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=ReportRefundTest`
Expected: FAIL because `lessRefunds`/`totalRefunds` are undefined.

- [ ] **Step 3: Update `buildSalesSummaryData()`**

After `$lessDP`, add:

```php
$lessRefunds = (float) $baseOrderQuery()
    ->join('order_payments as ordp', 'ordp.order_id', '=', 'ord.id')
    ->join('payment_methods as pm', 'pm.id', '=', 'ordp.payment_method_id')
    ->where('pm.is_refund', 1)
    ->where('ordp.is_void', 0)
    ->when($hasCashierFilter, fn($q) => $q->whereIn('ord.user_id', $targetUserIds))
    ->sum(DB::raw('ABS(ordp.amount)'));
```

Change the total to:

```php
$totalAmountOfSales = $totalSales + $plusDP - $lessDP - $lessRefunds;
```

Add `'lessRefunds' => $lessRefunds` to the returned array.

- [ ] **Step 4: Update `getSalesReportData()`**

After the `$buildMethodTotal` closure (before `$totalCashSales`), add:

```php
$totalRefunds = (float) DB::table('orders as ord')
    ->join('order_payments as ordp', 'ordp.order_id', '=', 'ord.id')
    ->join('payment_methods as pm', 'pm.id', '=', 'ordp.payment_method_id')
    ->where('pm.is_refund', 1)
    ->where('ordp.is_void', 0)
    ->where('ord.status', 'paid')
    ->when($startDate && $endDate, fn($q) => $q->whereBetween('ord.created_at', [
        $startDate . ' 00:00:00',
        $endDate   . ' 23:59:59',
    ]))
    ->when($hasCashierFilter, fn($q) => $q->whereIn('ord.user_id', $targetUserIds))
    ->when(
        !is_null($shiftId) && $shiftId !== 'All',
        fn($q) => $q->where('ord.shift_id', $shiftId)
    )
    ->sum(DB::raw('ABS(ordp.amount)'));
```

Change `$totalCashSales` to:

```php
$totalCashSales = $buildMethodTotal(1) - $totalRefunds;
```

Add `'totalRefunds' => $totalRefunds` to the `compact(...)` return.

- [ ] **Step 5: Update `SalesSummaryExport`**

Add `protected float $lessRefunds;` and a constructor parameter after `$lessDP`. Add `['Less Refunds', $this->lessRefunds]` to `$leftRows` after `Less DP`. Update `ReportService::exportSalesSummaryReport()` to pass `$summary['lessRefunds']` after `$summary['lessDP']`.

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test --filter=ReportRefundTest`
Expected: PASS.

- [ ] **Step 7: Lint and manual Excel check**

Run: `php -l app/Services/ReportService.php` and `php -l app/Exports/SalesSummaryExport.php`.
Manually export the sales summary for a date with a refund and confirm the `Less Refunds` row appears and `Total Amount of Sales` is net. Commit only if approved.

---

### Task 6: Cash register reconciliation

**Files:**
- Modify: `app/Services/CashRegisterService.php` (`store`, `index`, `fetchCashRegistered`)
- Test: `tests/Feature/CashRegisterRefundTest.php`

**Interfaces:**
- Consumes: `CreatesPosFixtures`, `payment_methods.is_cash`/`is_refund`, existing cash register flow.
- Produces: `store()` nets refunds into `cash_sales`/`expected_cash_on_hand`; `index()` adds `is_cash` to `paymentSummary`, nets `totalCashSales`, and computes stored `over_short` from `expected_cash_on_hand`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/CashRegisterRefundTest.php`:

```php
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
```

Add `use App\Models\User;`, `use Tests\Feature\Concerns\CreatesPosFixtures;`, and `DatabaseTransactions`. The test shift covers the current time (`00:00:00`–`23:59:59`), so `index()` finds it.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=CashRegisterRefundTest`
Expected: FAIL because `store()` ignores the refund and `paymentSummary` has no `is_cash`/net total.

- [ ] **Step 3: Update `CashRegisterService::store()`**

Change the `$cashSales` query's payment-method filter from `->whereHas('paymentMethod', fn($q) => $q->where('id', 1))` to `->whereHas('paymentMethod', fn($q) => $q->where('is_cash', true))`. Keep `$gcashSales` as `id = 2`.

- [ ] **Step 4: Update `CashRegisterService::index()`**

Add `pm.is_cash` to the `paymentSummary` select and `groupBy`, and add `'is_cash' => (bool) $row->is_cash` to the map. Replace `$totalCashSales = collect($paymentSummary)->firstWhere('id', 1)['total'] ?? 0;` with:

```php
$totalCashSales = collect($paymentSummary)
    ->where('is_cash', true)
    ->sum('total');
```

In the register map, replace `$cr->over_short = $cr->cash_on_hand - $cr->net_sales;` with `$cr->over_short = $cr->cash_on_hand - $cr->expected_cash_on_hand;`. Apply the same replacement in `fetchCashRegistered()`.

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test --filter=CashRegisterRefundTest`
Expected: PASS.

- [ ] **Step 6: Lint and commit (only if approved)**

Run: `php -l app/Services/CashRegisterService.php`.
Commit only if approved.

---

### Task 7: Receipt and PDF

**Files:**
- Modify: `app/Services/OrderService.php` (`pdfReceipt`)
- Modify: `resources/views/receipts/receipt.blade.php`
- Test: `tests/Feature/ReceiptRefundTest.php`

**Interfaces:**
- Consumes: `CreatesPosFixtures`, `orders.reservation_fee_used`, `order_payments.paymentMethod.is_refund`.
- Produces: `pdfReceipt()` passes `$appliedFee`, `$amountDue`, `$refundAmount`; the receipt shows `Reservation Fee Applied`, `Amount Due`, and `Refund (Cash)`; `Total Paid` excludes refund rows.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/ReceiptRefundTest.php` with a view-render test and a PDF-route test:

```php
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
```

Add `use App\Models\User;`, `use Tests\Feature\Concerns\CreatesPosFixtures;`, and `DatabaseTransactions`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=ReceiptRefundTest`
Expected: FAIL because the view lacks the new rows/variables.

- [ ] **Step 3: Update `pdfReceipt()`**

In `OrderService::pdfReceipt()`, after `$computedTotal`, add:

```php
$appliedFee  = max(0, (float) ($order->reservation_fee_used ?? 0));
$amountDue   = max($computedTotal - $appliedFee, 0);
$refundAmount = abs((float) $order->payments
    ->where('is_void', false)
    ->filter(fn ($p) => (bool) ($p->paymentMethod?->is_refund))
    ->sum(fn ($p) => (float) $p->amount));
```

Pass `'appliedFee'`, `'amountDue'`, and `'refundAmount'` in the `compact(...)`.

- [ ] **Step 4: Update the receipt blade**

In `resources/views/receipts/receipt.blade.php`:

- Replace the existing `grand-total` `TOTAL` row with a `Reservation Fee Applied` row (when `$appliedFee > 0`, value `-₱...`) and an `Amount Due` row (value `₱{{ number_format($amountDue, 2) }}`, bold).
- Change the `$totalPaid` computation to exclude refund rows:

```php
$totalPaid = $validPayments
    ->filter(fn ($payment) => !($payment->paymentMethod?->is_refund))
    ->sum(fn ($payment) => (float) $payment->amount);
```

- Add a `Refund (Cash)` row below `Total Paid` when `$refundAmount > 0`.
- Change the gate-pass `TOTAL` value from `$computedTotal` to `$amountDue`.

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test --filter=ReceiptRefundTest`
Expected: PASS.

- [ ] **Step 6: Lint and commit (only if approved)**

Run: `php -l app/Services/OrderService.php` and `php -l resources/views/receipts/receipt.blade.php`.
Commit only if approved.

---

### Task 8: POS frontend pax editing and refund checkout

**Files:**
- Modify: `resources/js/Composables/pos/usePosIndex.js`
- Modify: `resources/js/Pages/POS/POS.vue`

**Interfaces:**
- Consumes: `reservation_fee_available` from the session payload; `PUT /{role}/pos/table-sessions/{id}/heads`; `refund_amount` checkout field.
- Produces: editable pax inputs; `isSavingHeads`, `updateHeadQty`, `saveHeadQty`; `billBeforeFee`, `appliedReservationFee`, `refundAmount`; zero-payment checkout when total is 0.

- [ ] **Step 1: Update the composable session normalization**

In `normalizeHeadCounts` (around line 95), change:

```js
reservation_fee: Number(session.reservation?.reservation_fee ?? 0),
```

to:

```js
reservation_fee: Number(
  session.reservation_fee_available ?? session.reservation?.reservation_fee ?? 0
),
```

In `activePaymentMethods` (around line 130), change the filter to:

```js
.filter(method => Number(method.is_active) === 1 && !method.is_refund)
```

- [ ] **Step 2: Add pax-save state and actions**

Near `refreshList`/`selectTable`, add:

```js
const isSavingHeads = ref(false)

const updateHeadQty = (head) => {
  head.qty = Math.max(0, Math.floor(Number(head.qty || 0)))
  head.subtotal = head.qty * Number(head.price_snapshot || 0)
}

const saveHeadQty = async () => {
  if (!cart.value.length || isSavingHeads.value) return

  isSavingHeads.value = true
  try {
    const { data } = await axios.put(
      `/${prefix.value}/pos/table-sessions/${cart.value[0].id}/heads`,
      { heads: cart.value[0].head_counts.map((h) => ({ id: h.id, qty: h.qty })) }
    )
    const updated = data.table_session
    cart.value[0].head_counts = updated.head_counts
    cart.value[0].pax = updated.pax
    cart.value[0].total_amount = updated.total_amount
    const index = table_sessions.value.findIndex((s) => Number(s.id) === Number(updated.id))
    if (index !== -1) {
      table_sessions.value[index] = { ...table_sessions.value[index], ...updated }
    }
  } catch (error) {
    showToastMessage(error.response?.data?.message || 'Failed to save pax.')
    await refreshList()
  } finally {
    isSavingHeads.value = false
  }
}
```

Add `isSavingHeads`, `updateHeadQty`, and `saveHeadQty` to the composable's return object.

- [ ] **Step 3: Add the refund computeds**

Near `totalPrice` (around line 781), add:

```js
const billBeforeFee = computed(() =>
  Math.max(0, Number(subtotal.value || 0) - Number(discountAmount.value || 0))
)
const appliedReservationFee = computed(() =>
  Math.min(Number(reservationFee.value || 0), billBeforeFee.value)
)
const refundAmount = computed(() =>
  Math.max(0, Number(reservationFee.value || 0) - billBeforeFee.value)
)
```

Return them from the composable.

- [ ] **Step 4: Update payment validation and checkout payload**

In `validatePayments()`:

```js
if (Number(totalPrice.value || 0) <= 0) return null

const validLines = paymentLines.value.filter((line) => Number(line.amount || 0) > 0)
if (!validLines.length) return 'Please add at least one payment method.'

for (const line of validLines) {
  if (!line.payment_method_id) return 'Please select a payment method.'
  const method = getPaymentMethod(line)
  if (method?.requires_reference && !String(line.reference_no || '').trim()) {
    return `${method.name} reference no. is required.`
  }
}

if (Number(totalPaid.value || 0) < Number(totalPrice.value || 0)) {
  return 'Total payment is insufficient.'
}

return null
```

In `checkoutSelectedTable()`, send only positive payment lines and add `refund_amount`:

```js
payments: paymentLines.value
  .filter((line) => Number(line.amount || 0) > 0)
  .map((line) => ({
    payment_method_id: line.payment_method_id,
    amount: Number(line.amount || 0),
    reference_no: lineRequiresReference(line)
      ? String(line.reference_no || '').trim()
      : null,
    remarks: String(line.remarks || '').trim() || null,
  })),
reservation_fee_used: reservationFee.value,
refund_amount: refundAmount.value,
```

Keep the existing fields unchanged.

- [ ] **Step 5: Update the POS template**

In `resources/js/Pages/POS/POS.vue`, replace the `<p class="text-sm text-gray-500 mt-1">…</p>` block (around line 135) with a number input:

```vue
<div class="flex items-center gap-2">
  <span class="text-sm text-gray-500">₱{{ Number(head.price_snapshot).toFixed(2) }}</span>
  <input
    v-model.number="head.qty"
    type="number"
    min="0"
    step="1"
    class="w-20 border rounded px-2 py-1 text-sm"
    :disabled="isSavingHeads"
    @input="updateHeadQty(head)"
    @change="saveHeadQty"
  />
  <span v-if="isSavingHeads" class="text-xs text-gray-400">Saving...</span>
</div>
```

Replace the single `Reservation Fee (paid)` row with:

```vue
<div v-if="appliedReservationFee > 0" class="flex justify-between text-green-600">
  <span>Reservation Fee (applied)</span>
  <span>-₱{{ Number(appliedReservationFee).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
</div>

<div v-if="refundAmount > 0" class="flex justify-between text-red-600 font-semibold">
  <span>Refund (cash)</span>
  <span>₱{{ Number(refundAmount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
</div>
```

Add the new names to the `usePosIndex()` destructure near the existing `reservationFee`/`totalPrice` entries.

- [ ] **Step 6: Build and verify manually**

Run: `npm run build`
Expected: build succeeds.

Manual checklist:
1. Open `/cashier/pos`, select a scheme session, change a head qty, confirm the subtotal/base total update and the DB row persists after refresh.
2. Checkout with fee < bill: the summary shows the applied fee and the cash balance; the receipt shows the applied fee and amount due.
3. Checkout with fee > bill: the summary shows the refund; checkout succeeds with no payment line; the receipt shows the refund; the cash register shows a negative Refund row and net expected cash.
4. Checkout with fee = bill: no payment required, no refund.
5. Confirm the Refund method is not in the POS payment dropdown.

- [ ] **Step 7: Commit (only if approved)**

Commit only if the human partner has approved commits.

---

## Self-Review

- **Spec coverage:** §7.1 Task 1; §7.2 Task 3; §7.2a Task 2; §7.3 Task 4; §7.4 Task 5; §7.5 Task 6; §7.6 Task 7; frontend §7.2/§7.3 Task 8.
- **Review Focus tests:** edited fee field → Task 2; zero-qty row → Task 3; total 0 no payments → Task 4; refund larger than cash sales → Task 6 (`test_store_floors_expected_cash_when_refund_exceeds_cash_sales` asserts cash sales -4000 and expected cash 0); receipt applied fee/refund → Task 7.
- **Type consistency:** `feeAvailable()` returns `float`; `reservation_fee_available` is numeric in the session payload; `$appliedFee`/`$refundAmount`/`$amountDue` are floats; the composable uses `Number(...)`.
