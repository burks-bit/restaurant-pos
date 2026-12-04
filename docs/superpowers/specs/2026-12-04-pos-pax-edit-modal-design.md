# POS Pax Edit Modal — UI Refinement

- **Date:** 2026-12-04
- **Status:** Approved
- **Area:** Cashier POS (`/{role}/pos`) base dine-in card

## 1. Context

The cashier POS currently exposes pax editing as inline number inputs in each
`head_counts` row. The inputs save automatically on change (`@change`), with a
"Saving..." label beside each row. The same screen already uses full-screen
overlay dialogs for Select Table, Add-ons, Leftovers, Void Add-on, and Manager
Approval.

The inline inputs make the base dine-in card noisy, particularly when a session
has several head-pricing rules. There is also no cancel step: an accidental qty
change is persisted immediately.

This design refines the UI introduced in
`2026-12-02-cashier-pos-pax-edit-design.md`. It supersedes only that document's
frontend pax-input UX in section 7.2; the endpoint, service logic, validation,
and all other parts of the prior design stay unchanged.

## 2. Intent and why

Make pax editing quieter and safer:

- The base dine-in card reads as a summary, not a form.
- Pax changes happen in one focused editor.
- Changes are explicit: **Update Pax** saves, **Cancel** discards.
- Accidental qty changes no longer persist on blur or input.

## 3. Goals

- Replace the per-row qty inputs with read-only qty text.
- Add an **Edit Pax** button beside the selected table's **Remove** action.
- Open a modal with one qty input per head-pricing rule.
- Keep edits in draft state until **Update Pax** is pressed.
- Show a live preview of total pax and base subtotal in the modal.
- Validate that total pax is at least 1 and keep the server error visible if the
  save fails.
- Reuse `PUT /{role}/pos/table-sessions/{tableSession}/heads`.
- Disable checkout while the modal save is in flight, preserving the existing
  `isSavingHeads` checkout guard.
- Hide the edit button for package sessions and sessions with no head rows.

## 4. Non-goals

- Backend or API changes.
- Editing package pax; package sessions keep their fixed price and pax.
- Changing the manual `Add'l Pax Charge (₱)` field.
- Extracting a reusable modal component.
- Reworking the other POS dialogs.
- An unsaved-changes confirmation when the modal is cancelled.

## 5. Anti-goals

- Mutating `cart[0].head_counts` while the cashier is still editing the draft.
- Saving on every input event.
- Leaving the modal open after a successful save.
- Showing an edit button for sessions the endpoint rejects (package sessions).
- Silently swallowing a failed save and closing the modal.

## 6. Approaches considered

**Chosen — A. Inline POS modal with draft state.**

Keep the modal markup in `POS.vue`, matching the existing POS overlay dialogs,
and keep the draft/save logic in `usePosIndex.js` beside the current head-save
code. Smallest change, consistent visual language, no new component.

**B. Use the shared `Modal.vue` component.** Rejected: it would give this one
dialog different styling and body-scroll/transition behavior from the other POS
dialogs, for no user-visible benefit.

**C. Extract `PaxEditModal.vue`.** Rejected as overkill for one screen. It would
improve file size but add a component boundary and prop/emit wiring that this
change does not need.

## 7. Design

### 7.1 State and behavior (`resources/js/Composables/pos/usePosIndex.js`)

Add:

- `showPaxModal` — controls the dialog.
- `paxDraft` — array of `{ id, label, price_snapshot, qty }` copied from the
  selected session.
- `paxError` — inline error message.
- `canEditPax` — computed true when the cart has a session, it is not a package,
  and it has at least one `head_counts` row.
- `paxDraftTotalPax` — sum of draft quantities.
- `paxDraftBaseSubtotal` — sum of `qty * price_snapshot`, rounded to 2 decimals.
- `openPaxModal()` — guard with `canEditPax`; copy current head values into
  `paxDraft`; clear `paxError`; open.
- `closePaxModal()` — ignore while `isSavingHeads`; otherwise clear the draft
  and error and close.
- `updatePaxDraftQty(head)` — clamp to integer `>= 0`.
- `savePaxModal()`:
  - Ignore if already saving.
  - If total pax `< 1`, set `paxError = 'At least 1 pax is required.'` and stop.
  - If the draft matches the current saved values, close without a request.
  - Call the existing heads endpoint with every head id and draft qty.
  - On success: update `cart[0].head_counts`, `pax`, and `total_amount` from
    `response.data.table_session`; update the matching `table_sessions` entry;
    show the success toast; close the modal.
  - On failure: keep the modal open, set `paxError` from the server message,
    and leave the draft editable. Do not refresh/overwrite the draft.

Remove the now-unused `updateHeadQty` and `saveHeadQty` unless the
implementation keeps a shared internal helper. The public composable returns
the modal state and actions instead.

`isSavingHeads` remains the shared saving flag used by the modal and the
checkout guard.

### 7.2 UI (`resources/js/Pages/POS/POS.vue`)

**Selected table card**

- Keep the Pax line as a plain summary.
- Put the Edit Pax button in the top-right action group beside **Remove**:

```text
Pax: 4                              [Edit Pax]  Remove
```

- Button is rendered only when `canEditPax`.
- Style both actions as the same small solid button:
  `inline-flex items-center rounded px-2.5 py-1 text-xs font-medium text-white`.
  Edit Pax is blue with a pencil icon; Remove is red with a trash icon, keeping
  the destructive color but matching the Edit Pax shape and size.

**Base Dine-in Details**

- Remove the qty inputs and per-row "Saving..." label.
- Show each head's qty as read-only text, keeping the price and subtotal
  columns.
- The base total row stays unchanged.

**Modal**

```text
Edit Pax

Adult          [ 2 ]   ₱500.00   ₱1,000.00
Child          [ 2 ]   ₱300.00   ₱600.00

Total pax: 4               Base: ₱1,600.00
[error message when present]

[ Cancel ]  [ Update Pax ]
```

- Use the same overlay markup/pattern as the other POS dialogs (`fixed inset-0
  bg-black bg-opacity-50 ... z-50`, white panel, max width around `max-w-md`).
- Each row: label, number input (`min="0"`, `step="1"`), price snapshot, and
  row subtotal.
- Inputs and Cancel/Update disabled while `isSavingHeads`; Update shows
  "Saving...".
- Cancel calls `closePaxModal`; Update calls `savePaxModal`.
- The X/close button behaves like Cancel.
- For package sessions or sessions without head rows, no Edit Pax button is
  shown; the existing package/no-details display is unchanged.

### 7.3 Checkout interaction

`checkoutSelectedTable()` already refuses to run while `isSavingHeads` is true
and the checkout button is already disabled. Keep that behavior; the modal save
sets the same flag.

### 7.4 Error handling

- Client validation covers total pax `< 1` without a request.
- Server errors (session closed, package session, foreign head ids, etc.) stay
  in the modal as `paxError`; the draft remains editable.
- Success closes the modal and updates both the cart and the open-session list.

## 8. Files to change

- `resources/js/Composables/pos/usePosIndex.js`
- `resources/js/Pages/POS/POS.vue`

No backend, route, migration, or test-fixture changes.

## 9. Testing and verification

- `npm run build`.
- Existing backend tests are unaffected; no need to rerun the full suite.
- Manual checks:
  - Edit Pax opens with the current qty.
  - Cancel discards edits and leaves totals unchanged.
  - Update persists qty/pax/base total; header and summary update without a full
    refresh.
  - Total pax 0 shows the inline validation and does not call the API.
  - A failed save stays in the modal with the server message.
  - Package sessions show no Edit Pax button.
  - Checkout is disabled while saving and works afterward.
  - Zero-qty head rows are preserved after saving.

## 10. What is left to the builder

- Exact Tailwind spacing, icon choice, and button styling.
- Whether to show a success toast (recommended: yes, "Pax updated.").
- Whether to focus the first input when the modal opens (nice-to-have; follow
  the existing POS dialogs if they do not).
- The shortest way to remove the old inline-save helpers without leaving unused
  exports in the composable.

## 11. Assumptions

- The existing heads endpoint remains the source of truth and returns the
  refreshed session.
- Only open non-package sessions with head rows are editable.
- Cancelling never partially applies a draft.
- `isSavingHeads` continues to guard checkout.
