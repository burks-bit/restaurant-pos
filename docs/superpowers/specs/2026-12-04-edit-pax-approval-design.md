# Edit Pax Approval Design

**Date:** 2026-12-04

## Intent

Prevent cashiers from changing pax counts to manipulate the bill and pocket the
difference. A pax edit must be approved by a team leader or senior account. The
restriction must hold on the server, not only in the POS screen.

## Goals

- Add a per-user `is_edit_pax_pos` flag, default off.
- Let admins set **Allow edit pax?** when creating or editing a user.
- Require approval from a flagged account before the POS Edit Pax form opens.
- Verify the selected approver's password on the server.
- Enforce the same approval on the pax update request so a direct API call
  cannot bypass the screen.
- Record who approved a successful pax edit and when.
- Require a fresh approval for each edit attempt; approval is single-use.

## Non-goals

- No cashier identity check. The cashier computer is shared and one cashier is
  on duty per terminal.
- No time-based expiry.
- No role check beyond the `is_edit_pax_pos` flag. Admins decide which accounts
  are team leaders or seniors by setting the flag.
- No self-approval exclusion. Cashiers are not expected to have the flag.
- No changes to add-ons, leftovers, discounts, or checkout approval.
- No new reports or receipt changes for the approval record.

## Anti-goals

- A screen-only gate that leaves the existing pax update endpoint callable
  without approval.
- Reusing one approval for another table session or for a later edit.
- Storing or logging the approver's plain-text password.
- Letting approval survive Cancel/close and silently apply to a future edit.

## Constraints

- Laravel 11, Inertia 2, Vue 3, Tailwind CSS, MySQL.
- Follow the existing POS modal and manager-password patterns.
- The existing pax update route is
  `PUT /{prefix}/pos/table-sessions/{tableSession}/heads`.
- Package sessions and sessions without head rows remain uneditable.
- Backend tests exist (`tests/Feature/TableSessionHeadsTest.php`), so approval
  enforcement must update those tests rather than only relying on manual checks.
- The grant lives in the Laravel server-side session. It is not visible in the
  browser and cannot be forged from the page.

## Approaches Considered

### Approach 1 — server-side single-use grant plus approval record (chosen)

Successful password verification creates a server-side grant tied to the table
session and approver. The pax update checks and consumes the grant, and records
the approver and timestamp.

- Real enforcement.
- Attributable: there is evidence of who approved.
- Cost: two migrations, three endpoints, service/controller changes, UI flow.

### Approach 2 — server-side grant without approval record

Same enforcement, but does not store who approved.

- Smaller change.
- Weaker for a cash-control feature because a later dispute has no approval
  evidence.
- Rejected in favor of Approach 1.

### Approach 3 — resend approver password with the pax save

The pax update request carries the approver credentials and checks them again.

- Less state to manage.
- Keeps the password in browser memory longer and makes the flow clumsier.
- Rejected.

### Approach 4 — screen-only approval

- Easiest, but the heads endpoint remains callable without approval.
- Rejected because it does not meet the client's goal.

## Decisions Already Made

- Approval is controlled only by `is_edit_pax_pos`; no role restriction.
- Do not validate or bind the grant to the logged-in cashier.
- No expiry.
- The grant is single-use and is cleared on Cancel/close and when starting a new
  Edit Pax attempt, so it cannot become a permanent pass.
- The pax update endpoint must reject requests without a valid grant.

## Data Model

### Users

Add one column:

```text
is_edit_pax_pos  boolean/tinyint  default false
```

Update `App\Models\User`:

- Add `is_edit_pax_pos` to `$fillable`.
- Cast it to `boolean`.

### Table sessions

Add three nullable audit columns:

```text
pax_approved_by       foreignId nullable, references users.id, nullOnDelete
pax_approved_by_name  string nullable (snapshot of the approver name)
pax_approved_at       timestamp nullable
```

The name snapshot keeps the approval evidence readable if the approver account
is later deleted, while `nullOnDelete` avoids blocking user deletion.

Update `App\Models\TableSession`:

- Add the three columns to `$fillable`.
- Cast `pax_approved_at` to `datetime`.
- Optional: add a `paxApprover()` belongs-to relation for future display.

## Admin Users Flow

`resources/js/Pages/Users/Index.vue`:

- Add a checkbox labeled **Allow edit pax?** to both the Add User and Edit User
  forms.
- `newForm.is_edit_pax_pos` defaults to `false`.
- `editUser()` copies `Boolean(user.is_edit_pax_pos)` into `editForm`.

`UserController`:

- `store()` validates `is_edit_pax_pos` as boolean and stores it.
- `update()` validates it as boolean and stores it.
- Missing checkbox values are treated as false with `$request->boolean(...)`.

## POS Approval Flow

```text
Edit Pax
  -> GET flagged users
  -> select approver
  -> enter approver password
  -> POST verify
  -> success: create server-side grant
  -> open existing Edit Pax form
  -> Update Pax
  -> server checks + consumes grant
  -> save pax, record approver and time
```

A new **Edit Pax Approval** modal sits before the existing Edit Pax modal:

1. Cashier clicks **Edit Pax**.
2. Client clears any previous grant and fetches the flagged users.
3. Modal lists flagged accounts by name and role label.
4. Selecting an account reveals the password field.
5. Approve verifies the selected account and password on the server.
6. On success, the approval modal closes and the Edit Pax form opens with the
   current quantities.
7. On failure, the modal stays open with a generic error.
8. If there are no flagged accounts, show an empty-state message and do not open
   the pax form.

Cancel/close of either modal clears the grant. Starting a new Edit Pax attempt
also clears any leftover grant.

## Server Grant

Use one Laravel session key:

```php
session('pos.edit_pax_approval') = [
    'table_session_id' => $tableSessionId,
    'approver_id' => $approverId,
    'approved_at' => now()->toISOString(),
];
```

No expiry. The grant is valid only for the matching table session and only until
it is consumed or cleared.

## Endpoints

Add these to the shared `$posRoutes` definition so every role prefix can use
them:

```text
GET    /{prefix}/pos/edit-pax-users
POST   /{prefix}/pos/verify-edit-pax-password
DELETE /{prefix}/pos/edit-pax-approval
```

### GET edit-pax-users

Returns only flagged accounts:

```json
{
  "users": [
    { "id": 1, "name": "Team Leader", "role_label": "Manager" }
  ]
}
```

Never return password hashes or unnecessary user data.

### POST verify-edit-pax-password

Payload:

```json
{
  "user_id": 1,
  "password": "...",
  "table_session_id": 123
}
```

Checks:

- The user exists and has `is_edit_pax_pos = true`.
- `Hash::check()` passes.
- The table session exists, is open, is not a package session, and has at least
  one head row—the same conditions under which the Edit Pax button is shown.

On success, write the grant and return the approver's id and name. On failure,
return a generic failure message that does not reveal whether the account exists
or is flagged. Throttle this endpoint to reduce password guessing.

### DELETE edit-pax-approval

Forgets the grant. Called on Cancel/close and before starting a new approval.
Returns success even when no grant exists.

## Pax Update Enforcement

In `TableController@updateSessionHeads` / `TableService`:

1. Validate the payload as today.
2. Read `session('pos.edit_pax_approval')`.
3. Reject with HTTP 403 and `{ "message": "Pax edit approval required." }` when:
   - there is no grant,
   - the grant is malformed,
   - the grant's table session id does not match,
   - the approver no longer exists,
   - the approver no longer has `is_edit_pax_pos`.
4. Clear a grant that fails any validity check in step 3, so restoring an
   approver's flag later cannot revive an old approval.
5. Pass the approver id and name into the service.
6. On a successful update, set `pax_approved_by`, `pax_approved_by_name`, and
   `pax_approved_at`.
7. Forget the grant only after a successful save.

If the request fails business validation or the session is closed after a valid
grant was found, keep the grant so the cashier can correct the payload and retry
without re-entering the password.

## Frontend Details

`usePosIndex.js`:

- Add approval-modal state, flagged-user list, selected approver, password,
  errors, and loading flags.
- `openPaxModal()` becomes the start of the approval flow rather than opening the
  pax form directly.
- Add actions to fetch users, verify the approver, and clear the grant.
- On verification success, populate `paxDraft` and open the existing pax modal.
- On save failure with 403, keep the pax modal and the entered draft, show the
  approval-required message, and open the approval modal on top. If re-approval
  succeeds, return to the still-populated pax form. If the cashier cancels
  re-approval, keep the pax form open with the error so the draft is not lost and
  the cashier can retry or cancel explicitly.

`POS.vue`:

- Add the approval modal near the existing Edit Pax modal.
- Keep the existing pax form unchanged except for how it is opened and cleaned
  up.
- Show an empty state when no flagged users exist.
- Clear the grant when either modal closes.

## Testing

Feature tests to add/update:

- Unapproved pax `PUT` returns 403.
- Approved password creates a grant and the pax update succeeds.
- The update records `pax_approved_by` and `pax_approved_at`.
- A grant for table A cannot update table B.
- A grant is consumed after one successful update.
- Starting over or clearing removes the grant.
- Wrong password and unflagged accounts fail with the generic error.
- Removing the flag after approval causes the update to be rejected and clears
  the grant.
- Deleting an approver keeps `pax_approved_by_name` as audit evidence.
- Admin can create/update a user with `is_edit_pax_pos` true and false.

Verification:

- `php artisan test --filter=TableSessionHeadsTest`
- Any new approval feature test
- `npm run build`

Manual browser checks:

- Checkbox appears and persists on Add and Edit user.
- POS shows only flagged accounts.
- Wrong password keeps the approval modal open.
- Correct password opens the pax form.
- Cancel does not open the pax form and clears the grant.
- Update Pax saves and records the approver.
- Direct POST/PUT without approval is rejected.
- No flagged accounts shows the empty state.

## What Is Left to the Builder

- Exact migration file names and column ordering.
- Exact controller/service method placement for grant checks and audit writes.
- Exact throttle rate for password verification.
- Exact modal styling and error copy, following existing POS patterns.
- Whether to expose the approver name in future reports; not part of this change.
