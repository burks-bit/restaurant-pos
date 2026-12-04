# Cashier POS — Edit Pax per Pricing Rule + Reservation Fee Refund

- **Date:** 2026-12-02
- **Status:** Draft for review
- **Area:** Cashier POS (`/{role}/pos`), orders/checkout, sales reports

## 1. Context

The restaurant POS is Laravel 11 + Inertia 2 + Vue 3. The relevant flow today:

1. Frontdoor admits a table. `TableService` creates a `TableSession` plus one
   `TableSessionHead` per head-pricing rule (`head_pricing_rule_id`, `qty`,
   `price_snapshot`, `subtotal`). The session `pax` and `total_amount` are set
   from those rows.
2. If the guest had a reservation, the admission flow that receives
   `reservation_id` sets `reservations.table_session_id` (see
   `app/Services/TableService.php` around the reservation update). The POS
   reads the fee through `TableSession::reservation()` (hasOne on
   `reservations.table_session_id`).
3. The cashier opens `/cashier/pos`. `POSService` returns open sessions with
   `headCounts.headRule`, `addons`, `order`, `reservation`. The POS
   `usePosIndex.js` normalizes `head_counts` and computes `baseSubtotal`,
   `sessionPax`, `perHeadRate`, discounts, `subtotal`, and
   `totalPrice = max(subtotal - discount - reservationFee, 0)`.
4. Checkout posts to `OrderService::store()`. That method **ignores the
   `heads` payload** and recomputes the base from `table_session_heads` in the
   DB. It records `OrderPayment` rows and a `Reservation fee applied` row for
   the full `reservation_fee_used`, then sets the session `cashier_id`,
   `order_id`, `total_amount`, and `pax`.
5. Reports: `ReportService::buildPaymentsBreakdown()` excludes the
   `Reservation fee applied` row from the dine-in bucket and counts RSVP
   collection orders separately. `buildSalesSummaryData()` computes
   `Total Sales + Plus DP - Less DP - Expenses`. `getSalesReportData()` builds
   the sales page data and `totalCashSales` from `payment_methods.id = 1`.

Current gaps this feature addresses:

- The POS base dine-in card is read-only. The cashier cannot correct actual
  pax per rule (reserved 15, actual 10).
- The manual `Add'l Pax Charge (₱)` field only adds a peso amount; it does not
  adjust the per-rule pax breakdown.
- `OrderService::store()` applies the full reservation fee and floors the total
  at 0. If the fee is larger than the corrected bill, the excess is silently
  lost — no refund is recorded and reports do not reflect it.

DB reality checked against the live schema (some columns exist without a
tracked migration): `orders.reservation_id`, `orders.reservation_fee_used`,
and `order_payments.amount_tendered` exist; `payment_methods` has a manually
added `id = 13` (`code = reservation_fee`); there is no refund method.

## 2. Intent and why

The cashier must be able to correct the actual pax per head-pricing rule at
checkout, have the bill recompute from the corrected breakdown, and reconcile
the reservation fee:

- If the fee is less than the corrected bill, the guest pays the balance.
- If the fee is more than the corrected bill, the cashier refunds the excess in
  cash and the refund is recorded so reports show the correct cash movement.

## 3. Goals

- Editable `qty` per head-pricing rule in the POS "Base Dine-in Details" card,
  persisted to `table_session_heads` while the session is open.
- Live recompute of per-row subtotal, base subtotal, session pax, per-head
  rate, discounts, and total in the POS.
- At checkout: `appliedFee = min(fee, bill after discount)`,
  `total = max(bill - fee, 0)`, `refund = max(fee - bill, 0)`.
- Cap the fee by the amount actually collected for the linked reservation's
  RSVP order (fallback to the reservation fee field when no RSVP collection
  exists), so a later fee edit cannot refund more than was paid.
- Record a negative refund payment row with a dedicated Refund method and make
  all reports net it correctly.
- Allow checkout with no payment lines when `total = 0` and a refund is due.
- Reconcile the cash register: net cash refunds from expected cash on hand and
  show the Refund method in the payment summary.
- Update the receipt/PDF to show the applied fee, the cash refund, and the
  final order total.
- Keep existing add-on, leftover, voucher, senior/PWD, and package flows
  working.

## 4. Non-goals

- Editing pax for package sessions (fixed package price; pax does not change
  the price).
- Applying a reservation fee from a different reservation or a different date.
- Credit ledger / carry-over credit for future visits.
- Manager approval workflow for refunds.
- Removing or changing the manual `Add'l Pax Charge (₱)` field.
- Sessions with no `table_session_heads` rows (some walk-ins admitted without a
  rule breakdown). The endpoint requires existing rows; these sessions keep
  showing "No base dine-in details found." and are not editable in this
  version.

## 5. Anti-goals

- Editing only the frontend and not persisting to the DB (the bill and the
  recorded order would disagree).
- Recording the refund as a positive payment row (it would inflate reports).
- Letting the Refund payment method appear in the POS payment dropdown.
- Re-pricing head rules from the current `head_pricing_rules.price`; the
  session's `price_snapshot` is the source of truth.

## 6. Approaches considered

**Chosen: persist edits to session heads + negative refund row.**

1. **Persist pax edits immediately to `table_session_heads` (chosen).** A new
   endpoint updates `qty`/`subtotal` and the session `pax`/`total_amount`.
   Because checkout, add-on posting, and leftover posting all read the session
   from the DB, they automatically see the corrected base. Trade-off: one new
   route and validation; edits are saved before checkout (acceptable for an
   open session).
2. **Apply edits only at checkout.** Send edited heads to `OrderService::store()`
   and update the session inside the checkout transaction. Rejected: add-on and
   leftover endpoints recompute from the DB, so the POS and DB can diverge
   before checkout; it also couples more logic into `OrderService`.
3. **Frontend-only.** Rejected: the backend ignores the `heads` payload today,
   so the order would keep the old bill.

**Refund representation**

- **A. Dedicated Refund payment method + negative `order_payments.amount`
  (chosen).** A `refund` method hidden from the POS dropdown; the refund row is
  negative, so `SUM(amount)` nets naturally. Reports need explicit refund
  subtraction only where they use subtotals instead of payment sums.
- **B. Positive refund row + `is_refund` flag.** Cleaner per-row semantics but
  requires changing every report sum to subtract flagged rows.
- **C. Separate `refunds` table.** Cleanest audit and future approval support,
  but the largest scope; not justified yet.

## 7. Design

### 7.1 Payment method and schema (migration)

New migration `database/migrations/2026_12_02_000001_add_refund_payment_method.php`:

- Add `is_refund` boolean, default `false`, after `is_active` on
  `payment_methods`.
- Do **not** insert the refund row in the migration. Seed data belongs in the
  seeder so a fresh install keeps the existing payment-method ids stable.
- `down()` drops `is_refund`.

Update `app/Models/PaymentMethod.php`:

- Add `is_refund` to `$fillable`.
- Cast `is_refund` to boolean.

Update `database/seeders/PaymentMethodSeeder.php`:

- Keep the existing 12 methods in order.
- Append `Reservation Fee` (`code = reservation_fee`, type `digital`,
  `requires_reference = false`, `is_cash = false`, `is_active = true`) as the
  13th method.
- Append `Refund` (`code = refund`, type `cash`, `requires_reference = false`,
  `is_cash = true`, `is_active = true`, `is_refund = true`) as the 14th method.
- This matches the live DB (`reservation_fee` is already id 13) and keeps the
  hardcoded `id = 1/2/3/13` report lookups valid on a fresh install.
- On the existing live DB, after the migration run:
  `php artisan db:seed --class=PaymentMethodSeeder --force`.

Update `resources/js/Composables/pos/usePosIndex.js`:

- `activePaymentMethods` filters
  `Number(method.is_active) === 1 && !method.is_refund` (the model casts
  `is_active`/`is_refund` to booleans).

Reports identify refunds by `payment_methods.is_refund = 1` (not by a hardcoded
id).

### 7.2 Persist pax edits

**Route** — add inside the `$posRoutes` closure in `routes/web.php` so it is
available under `/frontdoor`, `/cashier`, and `/manager`:

```php
Route::put('/pos/table-sessions/{tableSession}/heads', [TableController::class, 'updateSessionHeads'])
    ->name('pos.table-sessions.heads');
```

**Controller** — `app/Http/Controllers/TableController.php`:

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
        Log::error('TableController@updateSessionHeads failed: ' . $e->getMessage());
        return response()->json(['message' => $e->getMessage()], 422);
    }
}
```

Validation runs before the `try` so validation errors still return 422 with
field errors.

**Service** — `app/Services/TableService.php`:

```php
public function updateSessionHeads(Request $request, TableSession $tableSession)
{
    return DB::transaction(function () use ($request, $tableSession) {
        $session = TableSession::with('headCounts')
            ->lockForUpdate()
            ->findOrFail($tableSession->id);

        if ($session->status !== 'open' || $session->order_id !== null) {
            return response()->json(['message' => 'Session is no longer open.'], 422);
        }

        if ($session->package_id !== null || (float) $session->package_price > 0) {
            return response()->json(['message' => 'Package sessions have a fixed price and pax.'], 422);
        }

        $heads = $session->headCounts->keyBy('id');
        $submitted = collect($request->heads)->keyBy(fn ($row) => (int) $row['id']);

        // Require the exact set of this session's head rows. Validate before
        // writing anything so a bad payload never partially updates the session.
        if ($submitted->keys()->sort()->values()->all() !== $heads->keys()->sort()->values()->all()) {
            return response()->json([
                'message' => 'Submit every head row for this session, and only rows that belong to it.',
            ], 422);
        }

        $updates = [];
        $total = 0.0;
        $pax = 0;

        foreach ($heads as $id => $head) {
            $qty = max(0, (int) $submitted[$id]['qty']);
            $subtotal = round($qty * (float) $head->price_snapshot, 2);

            $updates[$id] = ['qty' => $qty, 'subtotal' => $subtotal];
            $pax += $qty;
            $total += $subtotal;
        }

        if ($pax < 1) {
            return response()->json(['message' => 'At least 1 pax is required.'], 422);
        }

        foreach ($updates as $id => $values) {
            $heads[$id]->update($values);
        }

        $session->update([
            'pax' => $pax,
            'total_amount' => round($total, 2),
        ]);

        return response()->json([
            'success' => true,
            'table_session' => $session->fresh([
                'table', 'headCounts.headRule', 'addons', 'reservation',
            ]),
        ]);
    });
}
```

Rules:

- Keep zero-qty rows (so the cashier can raise them again); do not delete.
- Never re-read `head_pricing_rules.price`; use `price_snapshot`.
- Only open sessions that have not been checked out.
- The submitted head ids must exactly match the session's head ids. This makes
  the request atomic: validate first, then write.
- Reject a total pax of 0.

**Frontend** — `resources/js/Composables/pos/usePosIndex.js`:

- Add `isSavingHeads = ref(false)`.
- `updateHeadQty(head)`: clamp `qty` to `>= 0`, recompute
  `head.subtotal = qty * price_snapshot` locally for instant UI.
- `saveHeadQty()`:
  - `PUT /${prefix.value}/pos/table-sessions/${cart.value[0].id}/heads` with
    `{ heads: cart.value[0].head_counts.map(h => ({ id: h.id, qty: h.qty })) }`.
  - On success: replace `cart.value[0].head_counts`, `pax`, and `total_amount`
    from `response.data.table_session`; update the matching `table_sessions`
    entry.
  - On error: `refreshList()` and show the server message.
- Return `isSavingHeads`, `updateHeadQty`, `saveHeadQty`.

**Frontend** — `resources/js/Pages/POS/POS.vue`:

- In the `head_counts` loop, replace the static `× {{ head.qty }}` with a number
  input (`min="0"`, `step="1"`, `v-model.number="head.qty"`,
  `@input="updateHeadQty(head)"`, `@change="saveHeadQty"`,
  `:disabled="isSavingHeads"`), keeping the price and subtotal display.
- Add a small "pax" label and a saving indicator.
- Package mode is unchanged.
- Optionally show `sessionPax` instead of `cart[0].pax` so the header updates
  live.

### 7.2a Reservation fee source and cap

`reservations.reservation_fee` can be edited after the RSVP payment was
collected (see `ReservationService::update()`), so the field alone is not a safe
refund source. Use the amount actually collected for the linked reservation's
RSVP order; the fee field is only a fallback for legacy reservations that have
no RSVP collection order.

**Reservation model** — `app/Models/Reservation.php`:

- Add `feeCollected(): float`:
  - Sum `order_payments.amount` for the reservation's RSVP collection order(s):
    `orders.reservation_id = reservations.id`, `orders.table_number IS NULL`,
    `orders.status = 'paid'`, `order_payments.is_void = 0`, and the payment
    method is not a refund (`payment_methods.is_refund = 0`).
  - Sum all paid RSVP orders if more than one exists.
- Add `hasRsvpOrder(): bool`:
  - `Order::where('reservation_id', $this->id)->whereNull('table_number')->exists()`.
  - Do not filter by status here; if an RSVP order exists but is not paid, the
    available fee should be 0, not the field.
- Add `feeAvailable(): float`:
  - If `!$this->hasRsvpOrder()`, return
    `max(0, (float) $this->reservation_fee)` (legacy reservation, no RSVP
    collection order).
  - Otherwise return `$this->feeCollected()`. This uses the actual money
    collected, so a later upward fee edit cannot inflate the refund and a later
    downward edit cannot hide an overpayment. It returns 0 when an RSVP order
    exists but its payments were voided, instead of falling back to the field.
- Keep the existing `hasOne(Order)` relation untouched; query the RSVP orders
  explicitly to handle multiple rows.

**Session payload** — `app/Services/POSService.php::index()`,
`app/Services/TableService.php::getOpenSessions()`, and the
`TableService::updateSessionHeads()` response:

- After loading the sessions, map each session and add
  `reservation_fee_available` = `$session->reservation?->feeAvailable() ?? 0`.
- Keep `reservation` in the payload for display. The pax-save response must
  include the same field so the frontend does not fall back to the uncapped
  `reservation.reservation_fee` after a save.

**Frontend** — `resources/js/Composables/pos/usePosIndex.js`:

- In `normalizeSession` (around the `reservation_fee` field), use
  `Number(session.reservation_fee_available ?? session.reservation?.reservation_fee ?? 0)`
  instead of reading `reservation.reservation_fee` directly.
- The summary and the refund math then use this capped value.

**Backend** — `OrderService::store()`:

- Load the session with `reservation`
  (`$tableSession->loadMissing('reservation')`).
- Derive the fee from the reservation, not the client:
  ```php
  $feeCollected = $tableSession->reservation?->feeAvailable() ?? 0;
  ```
- Ignore the `reservation_fee_used` request value (keep the field in the
  validation payload for backward compatibility, but do not use it for math).
- The rest of the math uses `$feeCollected` as above.

### 7.3 Checkout math and refund recording

**Frontend** — `resources/js/Composables/pos/usePosIndex.js`:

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

- `totalPrice` stays `Math.max(0, subtotal - discount - reservationFee)`.
- `validatePayments()`:
  - If `totalPrice <= 0`, return `null` (no payment required).
  - Otherwise ignore empty lines, require at least one valid line, and require
    `totalPaid >= totalPrice`.
- `checkoutSelectedTable()` sends:
  - `payments`: only lines with `amount > 0` (empty array allowed when total is
    0).
  - `reservation_fee_used: reservationFee.value` (the capped/available fee, for
    backward compatibility only; the server derives the authoritative amount
    from the reservation).
  - `refund_amount: refundAmount.value` (for cross-check/display only; the
    server computes the authoritative amount).
  - Existing fields unchanged.
- Summary UI: replace the single "Reservation Fee (paid)" row with:
  - "Reservation Fee (applied)" = `appliedReservationFee`
  - "Refund (cash)" = `refundAmount` when `> 0`, with a clear note that the
    cashier must hand the refund.
- `changeAmount` stays as-is (only cash tendered at checkout; the refund is a
  separate movement).

**Backend** — `app/Services/OrderService.php::store()`:

Validation changes:

- `payments` becomes `nullable|array` (drop `min:1`); keep per-item rules.
- Add `refund_amount` => `nullable|numeric|min:0` (optional cross-check).

After computing `$subtotal` and `$totalDiscount`:

```php
$billBeforeFee = max($subtotal - $totalDiscount, 0);
$feeCollected  = $tableSession->reservation?->feeAvailable() ?? 0; // server-authoritative
$appliedFee    = min($feeCollected, $billBeforeFee);
$refundAmount  = max($feeCollected - $billBeforeFee, 0);
$total         = max($billBeforeFee - $feeCollected, 0); // = billBeforeFee - appliedFee

$payments = collect($request->payments ?? []);

if ($total > 0 && $payments->isEmpty()) {
    throw new \Exception('At least one payment method is required.');
}

if ($total <= 0) {
    $payments = collect(); // no cash-in; the only movement is the refund
}
```

- Keep the existing payment loop for `$total > 0` (`amountApplied =
  min(amountTendered, remainingTotal)`).
- If `$total <= 0`, set `$totalPaid = 0` and `$changeAmount = 0`.
- Record the applied fee row only when `$appliedFee > 0`:

```php
OrderPayment::create([
    'order_id'          => $order->id,
    'payment_method_id' => $reservationFeeMethod->id, // code = reservation_fee
    'amount'            => $appliedFee,
    'amount_tendered'   => $appliedFee,
    'remarks'           => 'Reservation fee applied',
    'received_by'       => auth()->id(),
]);
```

- Record the refund row when `$refundAmount > 0`:

```php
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
```

- Order fields:
  - `total => $total`
  - `reservation_fee_used => $appliedFee` (not the full collected fee)
  - `change_amount => $changeAmount`
  - `reservation_id => $tableSession->reservation?->id ?? $request->reservation_id`
    (prefer the linked reservation so the dine-in order is tied to it even if
    the client omits the id).
- Keep the rest (order heads from session, add-ons, session update).
- `$sessionPax`, `$perHeadRate`, and `$totalPax` already read from the session
  heads, so they reflect the persisted pax edits.

**Money examples**

- Fee 2,000; bill 10,000 → applied 2,000; total 8,000; refund 0; guest pays
  8,000.
- Fee 15,000; bill 10,000 → applied 10,000; total 0; refund 5,000; no payment
  line; cashier hands 5,000.
- Fee 10,000; bill 10,000 → applied 10,000; total 0; refund 0; no payment line.

### 7.4 Reports

**`ReportService::buildPaymentsBreakdown()`**

- The refund row (`remarks = 'Reservation fee refund'`, method `Refund`) is
  included in the dine-in bucket and nets negative. The applied fee row
  (`remarks = 'Reservation fee applied'`) stays excluded from the dine-in
  bucket. No structural change; confirm the exclusion filter only matches the
  applied remark.

**`ReportService::buildSalesSummaryData()`**

- `$lessDP` stays the sum of `Reservation fee applied` rows (now the applied
  amount).
- Add `$lessRefunds` = sum of `ABS(ordp.amount)` for paid rows whose
  `payment_methods.is_refund = 1`, with the same date/shift/cashier filters.
- `$totalAmountOfSales = $totalSales + $plusDP - $lessDP - $lessRefunds`.
- Return `'lessRefunds' => $lessRefunds`.

**`ReportService::getSalesReportData()`**

- Add `$totalRefunds` = sum of `ABS(ordp.amount)` for paid refund rows with the
  same filters.
- `$totalCashSales = $buildMethodTotal(1) - $totalRefunds` (refunds are cash).
- `$grossSales = collect($payments)->sum()` already includes the negative
  refund row, so it stays correct.
- `$totalReservationFees` stays RSVP-collection only (no table, no remarks).
- Optionally return `'totalRefunds' => $totalRefunds` for the UI.

**`SalesReport.vue` / `useSalesReport.js`**

- `paymentBreakdown` and `getOrderPaymentAmount` already sum payment amounts;
  the negative refund row appears under a `Refund` column automatically.
- `paymentMethodColumns` derives from payment method names, so `Refund` is
  included automatically.
- Optionally add a "Refunds" card bound to `totalRefunds`.

**`SalesSummaryExport`**

- Add `protected float $lessRefunds;` and a constructor parameter after
  `$lessDP`.
- Add `['Less Refunds', $this->lessRefunds]` before `Total Amount of Sales`.
- Update `ReportService::exportSalesSummaryReport()` to pass
  `$summary['lessRefunds']`.
- The existing bold-row logic (`$leftEndRow - 2` for Total Amount of Sales)
  still works because the last two rows remain `Less Expenses` and
  `Remaining Cash`.

**`SalesReportExport` (detailed Excel)**

- Payment columns already include negative refund amounts; no structural change
  required.

### 7.5 Cash register reconciliation

**`CashRegisterService::store()`** (`app/Services/CashRegisterService.php`):

- Change the cash-sales query from `paymentMethod.id = 1` to
  `paymentMethod.is_cash = true`. This includes the Cash method and the
  negative Refund rows, so `$cashSales` is the net cash movement for the shift.
- Keep `$gcashSales` as `paymentMethod.id = 2`.
- `$expectedCashOnHand = max(($cashSales + $gcashSales) - $totalExpenses, 0)`
  now nets refunds.
- The stored `cash_sales` is net of refunds; `over_short` is computed against
  the net expected cash.

**`CashRegisterService::index()`**:

- Add `pm.is_cash` to the `paymentSummary` select, `groupBy`, and map
  (`'is_cash' => (bool) $row->is_cash`).
- `$totalCashSales` = sum of `paymentSummary` rows where `is_cash = true`
  (Cash + Refund), instead of `firstWhere('id', 1)`. This keeps the legacy
  prop net of refunds.
- The refund row remains its own `Refund` row in `paymentSummary` (negative),
  so the frontend's `expectedCashOnHand` (which sums all rows) nets it
  automatically.
- Fix the stored-register over/short map in `index()` and
  `fetchCashRegistered()`: use
  `$cr->over_short = $cr->cash_on_hand - $cr->expected_cash_on_hand;`
  (`net_sales` is never populated, so the current line always subtracts 0).

**Frontend** — `resources/js/Composables/cash_register/useCashRegisterIndex.js`:

- `expectedCashOnHand` already sums every `paymentSummary` row minus expenses,
  so the negative Refund row reduces it.
- Pre-existing difference: the modal sums all methods, while `store()` uses
  cash + GCash; the applied fee is merged into GCash for display. If the builder
  wants the modal and the stored register to match exactly, switch the
  composable to `totalCashSales + totalGcashSales - expenses` and compute
  `totalGcashSales` from pm id 2 before the reservation-fee merge. Refund
  netting works either way.
- `resources/js/Pages/CashRegister/Index.vue` already renders every
  `paymentSummary` row, so the `Refund` method appears automatically. Optionally
  style negative rows in red.

**Edge cases**:

- If the refund is larger than the shift's cash sales, `expectedCashOnHand`
  floors at 0 (existing `max(..., 0)` behavior). The negative movement is still
  visible in `paymentSummary`.
- GCash/Maya refunds are still recorded as cash (assumption below); the Refund
  method is `is_cash = true`.

### 7.6 Receipt and PDF

**`OrderService::pdfReceipt()`** (`app/Services/OrderService.php`):

- Keep `$computedTotal` as the bill after discount (before the reservation
  fee). Add:
  ```php
  $appliedFee  = max(0, (float) ($order->reservation_fee_used ?? 0));
  $amountDue   = max($computedTotal - $appliedFee, 0); // == (float) $order->total
  $refundAmount = abs((float) $order->payments
      ->where('is_void', false)
      ->filter(fn ($p) => (bool) ($p->paymentMethod?->is_refund))
      ->sum(fn ($p) => (float) $p->amount));
  ```
  (Use the loaded `payments.paymentMethod` relation; do not re-query.)
- Use `$amountDue` for the final amount so the receipt matches the order.
- Pass `$appliedFee`, `$amountDue`, and `$refundAmount` to the view.

**`resources/views/receipts/receipt.blade.php`**:

- In the totals table, replace the existing `grand-total` row (label `TOTAL`,
  value `$computedTotal`) with:
  - `Reservation Fee Applied` = `-₱{{ number_format($appliedFee, 2) }}` when
    `$appliedFee > 0`.
  - `Amount Due` = `₱{{ number_format($amountDue, 2) }}` (bold, grand-total
    styling).
  - The pre-fee bill is still visible from the subtotal/add-ons/discount rows.
- In the payment details:
  - `$totalPaid` should sum only non-refund payments
    (`$validPayments->filter(fn ($p) => !($p->paymentMethod?->is_refund))->sum(...)`),
    so the applied fee and cash balance count but the refund does not.
  - Keep listing the refund row (negative) for audit.
  - Add a `Refund (Cash)` row = `₱{{ number_format($refundAmount, 2) }}` when
    `$refundAmount > 0`, below `Total Paid`.
- Gate pass (`TOTAL` at the bottom) uses `$amountDue`, not the pre-fee bill.
- Keep the existing `Change` row.
- The payment details already include the applied fee row and the negative
  refund row; no new payment rows are needed.

### 7.7 Validation, permissions, audit

- The new route is inside the role-prefixed POS group; only authenticated staff
  with POS access can call it.
- Only open, not-yet-checked-out, non-package sessions are editable.
- Every submitted head id must belong to the session.
- `price_snapshot` is preserved; current rule prices are not used.
- Zero-qty rows are kept.
- Refund rows record `received_by` and the remark `Reservation fee refund`.
- Errors are logged in the controller following the existing pattern.

## 8. Files to change

Backend:

- `database/migrations/2026_12_02_000001_add_refund_payment_method.php` (new)
- `database/seeders/PaymentMethodSeeder.php`
- `app/Models/PaymentMethod.php`
- `app/Models/Reservation.php` (`feeCollected`, `feeAvailable`)
- `routes/web.php` (`$posRoutes`)
- `app/Http/Controllers/TableController.php`
- `app/Services/TableService.php`
- `app/Services/POSService.php` (`reservation_fee_available`)
- `app/Services/OrderService.php` (`store`, `pdfReceipt`)
- `app/Services/ReportService.php`
- `app/Services/CashRegisterService.php`
- `app/Exports/SalesSummaryExport.php`

Views:

- `resources/views/receipts/receipt.blade.php`

Frontend:

- `resources/js/Composables/pos/usePosIndex.js`
- `resources/js/Pages/POS/POS.vue`
- `resources/js/Composables/reports/useSalesReport.js` (optional `totalRefunds`)
- `resources/js/Pages/Reports/SalesReport.vue` (optional refund card)
- `resources/js/Pages/CashRegister/Index.vue` (optional negative-refund styling)

## 9. Testing

Use PHPUnit feature tests with `DatabaseTransactions` (never `RefreshDatabase`;
`phpunit.xml` has no test DB override). Do not run the full suite.

- `updateSessionHeads`:
  - Updates qty/subtotal/pax/total for an open scheme session.
  - Rejects a package session, a closed/checked-out session, a foreign head id,
    and a total pax of 0.
  - Keeps zero-qty rows.
- `Reservation::feeAvailable`:
  - Field 15,000, collected 5,000 → 5,000.
  - Field 2,000, collected 5,000 → 5,000 (actual money wins).
  - No RSVP order → falls back to the field value.
  - RSVP order exists but its payments are voided/zero → 0 (no fallback).
  - Refund payment rows are excluded from `feeCollected`.
- `OrderService::store`:
  - Fee < bill: applied row = fee, no refund, total = bill - fee, payment
    required.
  - Fee > bill: no payment accepted, applied row = bill, refund row =
    -(fee - bill), order total 0, `reservation_fee_used` = bill.
  - Fee = bill: applied = bill, total 0, no refund, no payment.
  - Fee = 0: unchanged behavior.
  - The fee is derived from the reservation, not from a forged
    `reservation_fee_used` payload.
- Reports:
  - `buildPaymentsBreakdown` includes the negative refund.
  - `buildSalesSummaryData` nets `lessRefunds`.
  - `getSalesReportData` subtracts refunds from `totalCashSales`.
- Cash register:
  - `store` nets the refund into `cash_sales`/`expected_cash_on_hand`.
  - `index` `paymentSummary` includes the negative `Refund` row and
    `totalCashSales` nets it.
- Receipt:
  - `pdfReceipt` shows the applied fee, the amount due, and the refund; the
    amount due matches `orders.total`; `Total Paid` excludes refund rows.
- Manual:
  - Edit pax in the POS, confirm live totals and persisted DB values.
  - Checkout with a balance, with a refund, and with an exact match.
  - Check the sales page and the Excel summary.
- `php -l` on changed PHP files.
- `npm run build`.
- Apply the new migration by path:
  `php artisan migrate --path=database/migrations/2026_12_02_000001_add_refund_payment_method.php --force`.
- Seed the payment methods (adds Reservation Fee if missing and Refund):
  `php artisan db:seed --class=PaymentMethodSeeder --force`.

## 10. What is left to the builder

- Exact Tailwind styling of the pax input and the refund row.
- Whether to show a confirmation prompt before handing a cash refund
  (recommended: a simple confirmation).
- Whether to add a `totalRefunds` card to the sales page.
- Cash register: styling for negative `Refund` rows in the payment summary.
- Receipt: exact placement of the fee/refund rows and whether the main total
  label reads `TOTAL` (bill) with a separate `Amount Due`, or just `Amount Due`.
- Test fixtures: a reservation with a fee linked to an open session, an RSVP
  collection order with a different fee field, and a scheme session with
  multiple head rules.

## 11. Assumptions and open questions

- Refunds are always cash, even if the fee was paid via GCash/Maya.
- The RSVP collection order is identified by `orders.reservation_id`,
  `orders.table_number IS NULL`, and `orders.status = 'paid'`.
- The fee cap uses the amount actually collected; the reservation fee field is
  used only when no RSVP collection order exists (legacy reservations). If an
  RSVP order exists but has no valid payments, the available fee is 0.
- Only the reservation linked to the current session is used; a reservation for
  a different date is not applied.
- No manager approval is required for a refund.
- Cash register `expected_cash_on_hand` keeps the existing "cash + GCash -
  expenses" definition; refunds net against cash because the Refund method is
  `is_cash = true`.
- Editing is allowed only before checkout; after checkout the session is no
  longer listed by `getOpenSessions`.
- The `heads` payload sent to `OrderService::store()` remains for backward
  compatibility but is not authoritative; the persisted session heads are.
- Payment-method ids stay stable because the seeder appends Reservation Fee
  (13) and Refund (14) in order; the migration only adds the `is_refund`
  column. New code looks refunds up by `code = refund`, not by id.
