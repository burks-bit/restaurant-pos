# Edit Pax Approval Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Require a flagged team-leader/senior account to approve POS pax edits, enforce that approval on the server, and record who approved each successful edit.

**Architecture:** Add a per-user approval flag, a single-use grant in the Laravel session, three POS endpoints, and audit columns on `table_sessions`. The existing pax `PUT` checks and consumes the grant; the Vue approval modal sits before the existing Edit Pax modal.

**Tech Stack:** Laravel 11, PHP 8.x, MySQL, Inertia 2, Vue 3, Tailwind CSS, PHPUnit feature tests.

**Spec:** `docs/superpowers/specs/2026-12-04-edit-pax-approval-design.md`

## Global Constraints

- The grant lives only in the Laravel server-side session, never in browser storage.
- Never store, log, or return the approver's plain-text password.
- Approval has no expiry, is single-use, and is cleared on Cancel/close and when a new Edit Pax attempt starts.
- Package sessions and sessions without head rows remain uneditable.
- Approval is controlled only by `is_edit_pax_pos`; no role restriction and no cashier binding.
- Use the shared `$posRoutes` closure so every role prefix gets the approval endpoints.
- Do not commit unless the user explicitly approves committing.

## Review Focus

- A direct pax `PUT` without a grant must return 403 and leave pax/totals unchanged.
- A grant for table session A used on table session B must return 403 and be cleared.
- Removing the approver's flag or deleting the approver after approval must not allow the update; the name snapshot from an earlier successful edit must remain readable.
- Wrong-password and unflagged-account attempts must return the same generic failure and create no grant; malformed payloads must be rejected without a grant.
- A 403 during save must preserve the cashier's draft; Cancel must not leave a reusable grant for the next attempt.

---

### Task 1: Add the admin-controlled user flag

**Files:**
- Create: `database/migrations/2026_12_04_000001_add_is_edit_pax_pos_to_users_table.php`
- Modify: `app/Models/User.php:62-71`
- Modify: `app/Http/Controllers/UserController.php:26-75`
- Modify: `resources/js/Pages/Users/Index.vue` (Add form, Edit form, `newForm`, `editForm`, `editUser()`, reset after create)
- Test: `tests/Feature/EditPaxApprovalTest.php`

**Interfaces:**
- Consumes: existing admin `POST /admin/users` and `PUT /admin/users/{id}` routes.
- Produces: `users.is_edit_pax_pos` boolean, default `false`, exposed on `App\Models\User` and editable through the admin forms.

- [ ] **Step 1: Write the failing admin-flag tests**

Create `tests/Feature/EditPaxApprovalTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class EditPaxApprovalTest extends TestCase
{
    use DatabaseTransactions;

    public function test_user_edit_pax_flag_defaults_to_false(): void
    {
        $user = User::factory()->create();

        $this->assertFalse($user->is_edit_pax_pos);
    }

    public function test_admin_can_set_and_clear_the_edit_pax_flag(): void
    {
        $admin = User::factory()->create(['role' => 0]);

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Team Leader',
            'email' => 'leader@example.com',
            'password' => 'password',
            'is_edit_pax_pos' => true,
        ])->assertRedirect();

        $leader = User::where('email', 'leader@example.com')->firstOrFail();
        $this->assertTrue($leader->is_edit_pax_pos);

        $this->actingAs($admin)->put("/admin/users/{$leader->id}", [
            'name' => $leader->name,
            'email' => $leader->email,
            'role' => 1,
            'route_ids' => [],
            'is_edit_pax_pos' => false,
        ])->assertRedirect();

        $this->assertFalse($leader->fresh()->is_edit_pax_pos);
    }
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php artisan test --filter=EditPaxApprovalTest`

Expected: FAIL because `is_edit_pax_pos` is not a column/cast and the controller drops it.

- [ ] **Step 3: Add the migration and model support**

Create `database/migrations/2026_12_04_000001_add_is_edit_pax_pos_to_users_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_edit_pax_pos')->default(false)->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_edit_pax_pos');
        });
    }
};
```

In `app/Models/User.php`, add `'is_edit_pax_pos'` to `$fillable` and add `'is_edit_pax_pos' => 'boolean'` to `$casts`.

- [ ] **Step 4: Persist the flag in `UserController`**

In `store()`, add `'is_edit_pax_pos' => 'sometimes|boolean'` to validation and add `'is_edit_pax_pos' => $request->boolean('is_edit_pax_pos')` to the `User::create()` array.

In `update()`, add the same validation rule and set `$user->is_edit_pax_pos = $request->boolean('is_edit_pax_pos');` before `$user->save()`.

- [ ] **Step 5: Add the checkbox to both admin forms**

In `resources/js/Pages/Users/Index.vue`:

- Add `is_edit_pax_pos: false` to the initial `newForm` and `editForm` objects.
- Add a labeled checkbox binding to `newForm.is_edit_pax_pos` in the Add User form.
- Add a labeled checkbox binding to `editForm.is_edit_pax_pos` in the Edit User form.
- In `editUser()`, set `editForm.is_edit_pax_pos = Boolean(user.is_edit_pax_pos)`.
- Reset `newForm.is_edit_pax_pos` to `false` after a successful create.

Use the label **Allow edit pax?** and follow the existing checkbox/input styling in that file.

- [ ] **Step 6: Run the tests and build**

Run: `php artisan test --filter=EditPaxApprovalTest`

Expected: PASS.

Run: `npm run build`

Expected: build succeeds.

---

### Task 2: Add approval endpoints and the server-side grant

**Files:**
- Create: `database/migrations/2026_12_04_000002_add_pax_approval_fields_to_table_sessions_table.php`
- Modify: `app/Models/TableSession.php:12-37`
- Modify: `app/Services/POSService.php:1-98`
- Modify: `app/Http/Controllers/POSController.php`
- Modify: `routes/web.php:211-216`
- Test: `tests/Feature/EditPaxApprovalTest.php`

**Interfaces:**
- Consumes: `App\Models\User::roles()`, existing POS controller/service pattern.
- Produces:
  - `POSService::editPaxUsers(): \Illuminate\Http\JsonResponse`
  - `POSService::verifyEditPaxPassword(Request $request): \Illuminate\Http\JsonResponse`
  - `POSService::clearEditPaxApproval(Request $request): \Illuminate\Http\JsonResponse`
  - Routes `pos.edit-pax-users`, `pos.verify-edit-pax-password`, `pos.clear-edit-pax-approval`
  - Session grant `pos.edit_pax_approval` with `table_session_id`, `approver_id`, `approved_at`.

- [ ] **Step 1: Write the failing endpoint tests**

Add to `tests/Feature/EditPaxApprovalTest.php`:

```php
use App\Models\TableSession;
use Illuminate\Support\Facades\Hash;

public function test_edit_pax_users_lists_only_flagged_accounts(): void
{
    $cashier = User::factory()->create(['role' => 2]);
    $leader = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
    User::factory()->create(['role' => 1, 'is_edit_pax_pos' => false]);

    $this->actingAs($cashier)
        ->getJson('/cashier/pos/edit-pax-users')
        ->assertOk()
        ->assertJsonCount(1, 'users')
        ->assertJsonPath('users.0.id', $leader->id)
        ->assertJsonPath('users.0.name', $leader->name)
        ->assertJsonPath('users.0.role_label', 'Manager');
}

public function test_verify_creates_a_grant_for_the_matching_table_session(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $approver = User::factory()->create([
        'role' => 1,
        'is_edit_pax_pos' => true,
        'password' => Hash::make('secret123'),
    ]);
    $session = $this->makeSession($frontdoor, 2, 500);

    $response = $this->actingAs($cashier)->postJson('/cashier/pos/verify-edit-pax-password', [
        'user_id' => $approver->id,
        'password' => 'secret123',
        'table_session_id' => $session->id,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('approver.id', $approver->id)
        ->assertJsonPath('approver.name', $approver->name)
        ->assertSessionHas('pos.edit_pax_approval');
}

public function test_verify_rejects_wrong_passwords_unflagged_accounts_and_uneditable_sessions(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $approver = User::factory()->create([
        'role' => 1,
        'is_edit_pax_pos' => true,
        'password' => Hash::make('secret123'),
    ]);
    $unflagged = User::factory()->create([
        'role' => 1,
        'is_edit_pax_pos' => false,
        'password' => Hash::make('secret123'),
    ]);
    $session = $this->makeSession($frontdoor, 2, 500);

    foreach ([
        ['user_id' => $approver->id, 'password' => 'wrong', 'table_session_id' => $session->id],
        ['user_id' => $unflagged->id, 'password' => 'secret123', 'table_session_id' => $session->id],
    ] as $payload) {
        $this->actingAs($cashier)
            ->postJson('/cashier/pos/verify-edit-pax-password', $payload)
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Invalid approver account or password.')
            ->assertSessionMissing('pos.edit_pax_approval');
    }

    $session->update(['package_price' => 1000]);

    $this->actingAs($cashier)
        ->postJson('/cashier/pos/verify-edit-pax-password', [
            'user_id' => $approver->id,
            'password' => 'secret123',
            'table_session_id' => $session->id,
        ])
        ->assertOk()
        ->assertJsonPath('success', false)
        ->assertSessionMissing('pos.edit_pax_approval');
}

public function test_verify_rejects_malformed_payloads_without_creating_a_grant(): void
{
    $cashier = User::factory()->create(['role' => 2]);

    $this->actingAs($cashier)
        ->postJson('/cashier/pos/verify-edit-pax-password', [])
        ->assertStatus(422)
        ->assertSessionMissing('pos.edit_pax_approval');
}

public function test_clear_removes_an_existing_grant(): void
{
    $cashier = User::factory()->create(['role' => 2]);

    $response = $this->actingAs($cashier)
        ->withSession(['pos.edit_pax_approval' => [
            'table_session_id' => 1,
            'approver_id' => 1,
            'approved_at' => now()->toISOString(),
        ]])
        ->deleteJson('/cashier/pos/edit-pax-approval');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertSessionMissing('pos.edit_pax_approval');
}
```

Because these tests need the POS fixtures, also add `use Tests\Feature\Concerns\CreatesPosFixtures;` and add `CreatesPosFixtures` to the class `use` list.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php artisan test --filter=EditPaxApprovalTest`

Expected: FAIL with 404s for the new routes.

- [ ] **Step 3: Add the table-session audit columns and model support**

Create `database/migrations/2026_12_04_000002_add_pax_approval_fields_to_table_sessions_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->foreignId('pax_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('pax_approved_by_name')->nullable();
            $table->timestamp('pax_approved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pax_approved_by');
            $table->dropColumn(['pax_approved_by_name', 'pax_approved_at']);
        });
    }
};
```

In `app/Models/TableSession.php`, add `pax_approved_by`, `pax_approved_by_name`, and `pax_approved_at` to `$fillable`; add `'pax_approved_at' => 'datetime'` to `$casts`; add:

```php
public function paxApprover()
{
    return $this->belongsTo(User::class, 'pax_approved_by');
}
```

- [ ] **Step 4: Implement the service methods**

In `app/Services/POSService.php`, import `App\Models\TableSession`, `App\Models\User`, and `Illuminate\Support\Facades\Hash`. Add:

```php
public function editPaxUsers(): \Illuminate\Http\JsonResponse
{
    $users = User::where('is_edit_pax_pos', true)
        ->orderBy('name')
        ->get(['id', 'name', 'role'])
        ->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'role_label' => User::roles()[$user->role] ?? 'Unknown',
        ]);

    return response()->json(['users' => $users]);
}
```

`verifyEditPaxPassword(Request $request)`:

1. Validate `user_id` as required integer, `password` as required string, and `table_session_id` as required integer. Do not use `exists` rules; failures should stay generic.
2. Find the approver by `user_id` with `is_edit_pax_pos = true`.
3. Return `response()->json(['success' => false, 'message' => 'Invalid approver account or password.'])` when the approver is missing or `Hash::check()` fails.
4. Find `TableSession` by id. Reject the same generic way unless: status is `open`, `order_id` is null, `package_id` is null, `package_price` is not positive, and `headCounts()->exists()` is true.
5. Put `pos.edit_pax_approval` into the session with `table_session_id`, `approver_id`, and `approved_at` (`now()->toISOString()`).
6. Return `response()->json(['success' => true, 'approver' => ['id' => $approver->id, 'name' => $approver->name]])`.

`clearEditPaxApproval(Request $request)` forgets `pos.edit_pax_approval` and returns `response()->json(['success' => true])`.

- [ ] **Step 5: Add controller methods and routes**

In `app/Http/Controllers/POSController.php`, add methods that delegate to the service and use the existing POS controller error style:

```php
public function editPaxUsers()
public function verifyEditPaxPassword(Request $request)
public function clearEditPaxApproval(Request $request)
```

In the shared `$posRoutes` closure in `routes/web.php`, add:

```php
Route::get('/pos/edit-pax-users', [POSController::class, 'editPaxUsers'])
    ->name('pos.edit-pax-users');
Route::post('/pos/verify-edit-pax-password', [POSController::class, 'verifyEditPaxPassword'])
    ->middleware('throttle:10,1')
    ->name('pos.verify-edit-pax-password');
Route::delete('/pos/edit-pax-approval', [POSController::class, 'clearEditPaxApproval'])
    ->name('pos.clear-edit-pax-approval');
```

- [ ] **Step 6: Run the tests**

Run: `php artisan test --filter=EditPaxApprovalTest`

Expected: PASS.

---

### Task 3: Enforce and consume approval on pax update

**Files:**
- Modify: `app/Http/Controllers/TableController.php:146-160`
- Modify: `app/Services/TableService.php:762-823`
- Modify: `tests/Feature/TableSessionHeadsTest.php`
- Test: `tests/Feature/EditPaxApprovalTest.php`

**Interfaces:**
- Consumes: grant from Task 2 and audit columns/model from Task 2.
- Produces: `TableService::updateSessionHeads(Request $request, TableSession $tableSession, User $approver, string $approvedAt): \Illuminate\Http\JsonResponse`.
- Produces: HTTP 403 with `{ "message": "Pax edit approval required." }` for missing/invalid grants.

- [ ] **Step 1: Add a grant helper and update existing successful-update tests**

At the bottom of `tests/Feature/TableSessionHeadsTest.php`, add:

```php
private function approvalGrant(TableSession $session, User $approver): array
{
    return [
        'pos.edit_pax_approval' => [
            'table_session_id' => $session->id,
            'approver_id' => $approver->id,
            'approved_at' => now()->toISOString(),
        ],
    ];
}
```

Import `App\Models\TableSession`. In `test_update_session_heads_updates_qty_and_totals()` and `test_update_session_heads_keeps_zero_qty_rows()`, create a flagged approver and attach the grant to the successful request:

```php
$approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);

$this->withSession($this->approvalGrant($session, $approver))
    ->actingAs($cashier)
    ->put("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 3]],
    ])
    ->assertOk();
```

Keep the assertions unchanged.

In `test_update_session_heads_rejects_invalid_sessions_and_payloads()`, create the approver once and attach a fresh grant to each 422-expecting request so the requests reach business validation.

- [ ] **Step 2: Write the failing enforcement and audit tests**

Add to `tests/Feature/EditPaxApprovalTest.php`:

```php
public function test_unapproved_pax_update_is_rejected_and_changes_nothing(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $session = $this->makeSession($frontdoor, 2, 500);
    $head = $session->headCounts->first();

    $this->actingAs($cashier)
        ->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
            'heads' => [['id' => $head->id, 'qty' => 3]],
        ])
        ->assertForbidden()
        ->assertJsonPath('message', 'Pax edit approval required.');

    $this->assertDatabaseHas('table_session_heads', ['id' => $head->id, 'qty' => 1]);
    $this->assertDatabaseHas('table_sessions', ['id' => $session->id, 'pax' => 2]);
}

public function test_grant_for_another_table_is_rejected_and_cleared(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
    $session = $this->makeSession($frontdoor, 2, 500);
    $other = $this->makeSession($frontdoor, 2, 500);
    $head = $session->headCounts->first();

    $response = $this->withSession([
        'pos.edit_pax_approval' => [
            'table_session_id' => $other->id,
            'approver_id' => $approver->id,
            'approved_at' => now()->toISOString(),
        ],
    ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 3]],
    ]);

    $response->assertForbidden()
        ->assertJsonPath('message', 'Pax edit approval required.')
        ->assertSessionMissing('pos.edit_pax_approval');
}

public function test_removing_the_flag_after_approval_rejects_and_clears_the_grant(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
    $session = $this->makeSession($frontdoor, 2, 500);
    $head = $session->headCounts->first();
    $approver->update(['is_edit_pax_pos' => false]);

    $response = $this->withSession([
        'pos.edit_pax_approval' => [
            'table_session_id' => $session->id,
            'approver_id' => $approver->id,
            'approved_at' => now()->toISOString(),
        ],
    ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 3]],
    ]);

    $response->assertForbidden()
        ->assertSessionMissing('pos.edit_pax_approval');
}

public function test_deleting_the_approver_after_approval_rejects_and_clears_the_grant(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
    $session = $this->makeSession($frontdoor, 2, 500);
    $head = $session->headCounts->first();
    $approver->delete();

    $response = $this->withSession([
        'pos.edit_pax_approval' => [
            'table_session_id' => $session->id,
            'approver_id' => $approver->id,
            'approved_at' => now()->toISOString(),
        ],
    ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 3]],
    ]);

    $response->assertForbidden()
        ->assertSessionMissing('pos.edit_pax_approval');
}

public function test_password_approval_then_update_succeeds_and_consumes_grant(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $approver = User::factory()->create([
        'role' => 1,
        'is_edit_pax_pos' => true,
        'password' => Hash::make('secret123'),
    ]);
    $session = $this->makeSession($frontdoor, 2, 500);
    $head = $session->headCounts->first();

    $this->actingAs($cashier)->postJson('/cashier/pos/verify-edit-pax-password', [
        'user_id' => $approver->id,
        'password' => 'secret123',
        'table_session_id' => $session->id,
    ])->assertOk()->assertJsonPath('success', true);

    $this->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 3]],
    ])->assertOk()->assertSessionMissing('pos.edit_pax_approval');

    $this->assertDatabaseHas('table_sessions', [
        'id' => $session->id,
        'pax' => 3,
        'pax_approved_by' => $approver->id,
        'pax_approved_by_name' => $approver->name,
    ]);
}

public function test_successful_update_records_approval_consumes_grant_and_keeps_name_snapshot(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
    $session = $this->makeSession($frontdoor, 2, 500);
    $head = $session->headCounts->first();

    $response = $this->withSession([
        'pos.edit_pax_approval' => [
            'table_session_id' => $session->id,
            'approver_id' => $approver->id,
            'approved_at' => now()->toISOString(),
        ],
    ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 3]],
    ]);

    $response->assertOk()
        ->assertSessionMissing('pos.edit_pax_approval');

    $session->refresh();
    $this->assertSame($approver->id, $session->pax_approved_by);
    $this->assertSame($approver->name, $session->pax_approved_by_name);
    $this->assertNotNull($session->pax_approved_at);

    $approver->delete();
    $this->assertSame($approver->name, $session->fresh()->pax_approved_by_name);
}

public function test_business_validation_failure_keeps_the_grant_for_retry(): void
{
    $frontdoor = User::factory()->create(['role' => 3]);
    $cashier = User::factory()->create(['role' => 2]);
    $approver = User::factory()->create(['role' => 1, 'is_edit_pax_pos' => true]);
    $session = $this->makeSession($frontdoor, 2, 500);
    $head = $session->headCounts->first();

    $response = $this->withSession([
        'pos.edit_pax_approval' => [
            'table_session_id' => $session->id,
            'approver_id' => $approver->id,
            'approved_at' => now()->toISOString(),
        ],
    ])->actingAs($cashier)->putJson("/cashier/pos/table-sessions/{$session->id}/heads", [
        'heads' => [['id' => $head->id, 'qty' => 0]],
    ]);

    $response->assertStatus(422)
        ->assertSessionHas('pos.edit_pax_approval');
}
```

- [ ] **Step 3: Run the tests to verify they fail**

Run: `php artisan test --filter=TableSessionHeadsTest`

Expected: existing successful-update tests FAIL with 403 until the controller accepts the grant.

Run: `php artisan test --filter=EditPaxApprovalTest`

Expected: new approval tests FAIL because the pax endpoint does not check the grant yet.

- [ ] **Step 4: Enforce the grant in `TableController@updateSessionHeads`**

Keep the existing payload validation first. Then read `$grant = $request->session()->get('pos.edit_pax_approval')`.

Return `response()->json(['message' => 'Pax edit approval required.'], 403)` and forget the grant when any of these is true:

- `$grant` is not an array.
- `table_session_id`, `approver_id`, or `approved_at` is missing.
- `(int) $grant['table_session_id'] !== (int) $tableSession->id`.
- The approver cannot be found by `approver_id`.
- The approver's `is_edit_pax_pos` is false.

For a valid grant, call:

```php
$response = $this->tableService->updateSessionHeads(
    $request,
    $tableSession,
    $approver,
    (string) $grant['approved_at'],
);

if ($response->getStatusCode() === 200) {
    $request->session()->forget('pos.edit_pax_approval');
}

return $response;
```

Keep the existing `try/catch` so exceptions still return 422. Do not forget the grant on a 422 response or exception.

- [ ] **Step 5: Write the audit fields in `TableService::updateSessionHeads`**

Change the signature to:

```php
public function updateSessionHeads(
    Request $request,
    TableSession $tableSession,
    User $approver,
    string $approvedAt
)
```

Inside the existing transaction, extend the successful `$session->update([...])` call with:

```php
'pax_approved_by' => $approver->id,
'pax_approved_by_name' => $approver->name,
'pax_approved_at' => \Carbon\Carbon::parse($approvedAt),
```

Do not add these fields to any early 422 response path.

- [ ] **Step 6: Run both test suites**

Run: `php artisan test --filter=TableSessionHeadsTest`

Expected: PASS.

Run: `php artisan test --filter=EditPaxApprovalTest`

Expected: PASS.

---

### Task 4: Add the POS approval modal and wire the draft-preserving flow

**Files:**
- Modify: `resources/js/Composables/pos/usePosIndex.js` (state near `showPaxModal`, `openPaxModal`, `closePaxModal`, `savePax`, and the returned object)
- Modify: `resources/js/Pages/POS/POS.vue` (destructuring near line 1077, approval modal near the existing Edit Pax modal)
- Test: no JS test runner; verify with `npm run build` and the manual checklist below.

**Interfaces:**
- Consumes: routes from Task 2 and 403 behavior from Task 3.
- Produces from `usePosIndex.js`:
  - `showEditPaxApprovalModal`, `editPaxUsers`, `selectedEditPaxApprover`, `editPaxApprovalPassword`, `editPaxApprovalError`, `isLoadingEditPaxUsers`, `isVerifyingEditPaxPassword`
  - `openPaxModal()`, `closeEditPaxApprovalModal()`, `selectEditPaxApprover(user)`, `verifyEditPaxApproval()`
- Existing `openPaxModal` keeps its name so `POS.vue`'s Edit Pax button does not need a new handler.

- [ ] **Step 1: Replace the direct pax-modal opener with the approval flow**

In `usePosIndex.js`:

- Extract the current `openPaxModal` body that seeds `paxDraft` into a new `populatePaxDraft()` helper.
- Change `openPaxModal` so it:
  1. Returns early unless `canEditPax.value`.
  2. Calls `DELETE /${prefix.value}/pos/edit-pax-approval` (best effort) to clear any leftover grant.
  3. Resets selected approver, password, and error.
  4. Opens the approval modal and fetches users.
- Add `loadEditPaxUsers()` using `GET /${prefix.value}/pos/edit-pax-users`. Store `response.data.users` in `editPaxUsers`; set the loading flag around the request.
- Add `closeEditPaxApprovalModal()` that clears approver/password/error, hides the approval modal, and calls the `DELETE` endpoint. It must not clear `paxDraft` or close the pax modal.
- Add `selectEditPaxApprover(user)` that stores the user, clears the password and error, and lets the template reveal the password field.
- Add `verifyEditPaxApproval()`:
  1. Return an error if no approver or password.
  2. POST `user_id`, `password`, and the current table session id to `/${prefix.value}/pos/verify-edit-pax-password`.
  3. On `success: false`, keep the approval modal open and show `response.data.message`.
  4. On success, close the approval modal, clear the password and `paxError`, and if `paxDraft` is empty call `populatePaxDraft()`.
  5. Open `showPaxModal` so a re-approval returns to the still-populated form.
  6. On a 429, show a generic “Too many attempts, please wait and try again.” message; otherwise show the response message or a generic failure.

- [ ] **Step 2: Preserve the draft on a 403 during save**

In the existing `savePax` catch:

- If `error.response?.status === 403`, set `paxError` to `'Pax edit approval required.'`, keep `showPaxModal` true and `paxDraft` unchanged, then fetch/open the approval modal.
- Do not reset `paxDraft` in that branch.
- Keep `showEditPaxApprovalModal` above the pax modal visually (place its markup after the pax modal or give it `z-[60]`).

Update `closePaxModal` so it calls `DELETE /${prefix.value}/pos/edit-pax-approval` and clears approval fields before closing the pax form. Do not clear the grant while `isSavingHeads` is true.

- [ ] **Step 3: Add the approval modal markup**

In `POS.vue`, add an approval modal near the existing Edit Pax modal:

- Title: **Approve Edit Pax**.
- Helper copy: select a team leader or senior account.
- Loading state while fetching users.
- Empty state: “No accounts are allowed to approve pax edits.”
- List each flagged user as a selectable row showing `user.name` and `user.role_label`.
- When `selectedEditPaxApprover` is set, show a password input bound to `editPaxApprovalPassword` and submit on Enter.
- Show `editPaxApprovalError` below the password input.
- Buttons: **Cancel** calls `closeEditPaxApprovalModal`; **Approve** calls `verifyEditPaxApproval` and is disabled when no approver/password or while verifying.
- Use the existing POS modal backdrop, panel, button, and input classes.

- [ ] **Step 4: Build and run manual checks**

Run: `npm run build`

Expected: build succeeds.

Manual browser checks:

1. Admin Add User and Edit User show **Allow edit pax?** and persist true/false.
2. POS Edit Pax lists only flagged accounts with name and role label.
3. Wrong password keeps the approval modal open and shows the generic error.
4. Correct password opens the pax form with current quantities.
5. Cancel on approval does not open the pax form.
6. Update Pax saves and the database row has `pax_approved_by`, `pax_approved_by_name`, and `pax_approved_at`.
7. A direct unapproved pax `PUT` returns 403.
8. A session with no flagged accounts shows the empty state.
9. Simulate a 403 on save (for example, clear the grant before saving), confirm the draft stays, re-approval returns to it, and Cancel keeps the form/error without losing the draft.

---

## Final Verification

Run:

```bash
php artisan test --filter=TableSessionHeadsTest
php artisan test --filter=EditPaxApprovalTest
npm run build
```

Expected: all commands pass.

Manual checks from Task 4 must be completed by the user because this environment has no browser automation.
