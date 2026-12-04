# POS Pax Edit Modal Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the inline pax qty inputs in the cashier POS with an explicit Edit Pax button and modal that saves only when the cashier clicks Update Pax.

**Architecture:** Add draft modal state and save actions to the existing `usePosIndex` composable, then replace the inline head-qty inputs in `POS.vue` with read-only quantities and a POS-style overlay dialog. The existing heads endpoint and `isSavingHeads` checkout guard stay unchanged.

**Tech Stack:** Laravel 11, Inertia 2, Vue 3 `<script setup>`, Tailwind CSS, axios, Vite.

**Spec:** `docs/superpowers/specs/2026-12-04-pos-pax-edit-modal-design.md`

## Global Constraints

- UI-only change: no backend, route, migration, or test-fixture changes.
- Reuse `PUT /${prefix.value}/pos/table-sessions/${cart.value[0].id}/heads`.
- Package sessions and sessions with no `head_counts` rows keep their current display and have no Edit Pax button.
- Changes are applied only after **Update Pax**; Cancel discards the draft.
- `isSavingHeads` remains the shared saving flag and the checkout guard.
- Do not add new npm dependencies.
- Do not commit. The user has not approved commits; keep all edits in the working tree and do not stage or commit unrelated pre-existing changes.
- No JavaScript test runner is configured (`package.json` has only `build` and `dev`). Verification is `npm run build` plus the manual browser checks listed below.
- Follow the existing POS overlay dialog pattern; do not introduce `Modal.vue` or a new component.

## Review Focus

- Cancel after changing quantities must leave the saved cart, header pax, and totals unchanged. Manual check in Task 2.
- A total pax of 0 must show an inline error and make no API request. Manual check in Task 2.
- A failed save must keep the modal open, show the server message, and preserve the draft. Manual check in Task 2.
- Package sessions and sessions with no head rows must not show Edit Pax. Manual check in Task 2.
- Checkout must stay disabled while the modal save is in flight and work again afterward. Manual check in Task 2.

---

### Task 1: Draft state and save flow in the POS composable

**Files:**
- Modify: `resources/js/Composables/pos/usePosIndex.js` (around the existing `isSavingHeads` block and the return object)

**Interfaces:**
- Consumes: existing `cart`, `table_sessions`, `prefix`, `isSavingHeads`, `showToastMessage`, and `axios`.
- Produces (returned by `usePosIndex`): `showPaxModal`, `paxDraft`, `paxError`, `canEditPax`, `paxDraftTotalPax`, `paxDraftBaseSubtotal`, `openPaxModal()`, `closePaxModal()`, `updatePaxDraftQty(head)`, `savePaxModal()`.

- [ ] **Step 1: Add the modal state, computed values, and actions**

Add this after the existing `isSavingHeads = ref(false)` and its current `updateHeadQty`/`saveHeadQty` helpers. Do not remove the old helpers yet; `POS.vue` still references them until Task 2.

```js
const showPaxModal = ref(false)
const paxDraft = ref([])
const paxError = ref('')

const canEditPax = computed(() => {
  if (!cart.value.length) return false
  const session = cart.value[0]
  return !session.is_package && (session.head_counts?.length ?? 0) > 0
})

const paxDraftTotalPax = computed(() =>
  paxDraft.value.reduce((sum, head) => sum + Number(head.qty || 0), 0)
)

const paxDraftBaseSubtotal = computed(() => {
  const total = paxDraft.value.reduce((sum, head) => {
    return sum + Number(head.qty || 0) * Number(head.price_snapshot || 0)
  }, 0)
  return Math.round(total * 100) / 100
})

const openPaxModal = () => {
  if (!canEditPax.value) {
    showToastMessage('Pax cannot be edited for this session.')
    return
  }

  paxDraft.value = cart.value[0].head_counts.map((head) => ({
    id: head.id,
    label: head.head_rule?.label ?? 'Pax',
    price_snapshot: Number(head.price_snapshot || 0),
    qty: Number(head.qty || 0),
  }))
  paxError.value = ''
  showPaxModal.value = true
}

const closePaxModal = () => {
  if (isSavingHeads.value) return
  showPaxModal.value = false
  paxDraft.value = []
  paxError.value = ''
}

const updatePaxDraftQty = (head) => {
  head.qty = Math.max(0, Math.floor(Number(head.qty || 0)))
}

const savePaxModal = async () => {
  if (isSavingHeads.value || !canEditPax.value) return

  if (paxDraftTotalPax.value < 1) {
    paxError.value = 'At least 1 pax is required.'
    return
  }

  const currentHeads = cart.value[0].head_counts
  const unchanged = currentHeads.length === paxDraft.value.length
    && currentHeads.every((head) => {
      const draft = paxDraft.value.find((row) => Number(row.id) === Number(head.id))
      return draft && Number(draft.qty) === Number(head.qty)
    })

  if (unchanged) {
    closePaxModal()
    return
  }

  isSavingHeads.value = true
  paxError.value = ''

  try {
    const { data } = await axios.put(
      `/${prefix.value}/pos/table-sessions/${cart.value[0].id}/heads`,
      { heads: paxDraft.value.map((head) => ({ id: head.id, qty: head.qty })) }
    )

    const updated = data.table_session
    cart.value[0].head_counts = updated.head_counts
    cart.value[0].pax = updated.pax
    cart.value[0].total_amount = updated.total_amount

    const index = table_sessions.value.findIndex(
      (session) => Number(session.id) === Number(updated.id)
    )
    if (index !== -1) {
      table_sessions.value[index] = { ...table_sessions.value[index], ...updated }
    }

    showPaxModal.value = false
    paxDraft.value = []
    showToastMessage('Pax updated.')
  } catch (error) {
    paxError.value = error.response?.data?.message || 'Failed to save pax.'
  } finally {
    isSavingHeads.value = false
  }
}
```

- [ ] **Step 2: Return the new state and actions from the composable**

Add the new names to the existing return object near `isSavingHeads`. Keep `updateHeadQty` and `saveHeadQty` for now.

```js
showPaxModal,
paxDraft,
paxError,
canEditPax,
paxDraftTotalPax,
paxDraftBaseSubtotal,
openPaxModal,
closePaxModal,
updatePaxDraftQty,
savePaxModal,
```

- [ ] **Step 3: Build to verify the composable compiles**

Run: `npm run build`
Expected: Vite build succeeds. No template behavior has changed yet.

---

### Task 2: Replace inline inputs with the Edit Pax button and modal

**Files:**
- Modify: `resources/js/Pages/POS/POS.vue` (selected table card, base dine-in head loop, script imports, and dialog area)
- Modify: `resources/js/Composables/pos/usePosIndex.js` (remove the old inline-save helpers and their returns)

**Interfaces:**
- Consumes: `showPaxModal`, `paxDraft`, `paxError`, `canEditPax`, `paxDraftTotalPax`, `paxDraftBaseSubtotal`, `openPaxModal()`, `closePaxModal()`, `updatePaxDraftQty(head)`, `savePaxModal()` from Task 1, plus the existing `isSavingHeads`, `cart`, and currency display pattern.
- Produces: the user-facing pax summary and modal.

- [ ] **Step 1: Add the Edit Pax button beside Remove**

In the selected table card, keep the Pax paragraph as a plain summary and put
the Edit Pax button in the top-right action group beside Remove:

```vue
<div class="flex items-center gap-2">
  <button
    v-if="canEditPax"
    type="button"
    class="inline-flex items-center rounded bg-blue-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-blue-700"
    @click="openPaxModal"
  >
    <i class="fa fa-pencil mr-1" aria-hidden="true"></i>Edit Pax
  </button>
  <button
    type="button"
    class="inline-flex items-center rounded bg-red-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-red-700"
    @click="removeFromCart(0)"
  >
    <i class="fa fa-trash mr-1" aria-hidden="true"></i>Remove
  </button>
</div>
```

- [ ] **Step 2: Make the base dine-in head rows read-only**

In the `v-for="head in cart[0].head_counts"` block, replace the qty input, disabled state, input/change handlers, and "Saving..." span with read-only text while keeping the price and subtotal:

```vue
<div class="flex items-center gap-2">
  <span class="text-sm text-gray-500">₱{{ Number(head.price_snapshot).toFixed(2) }}</span>
  <span class="text-sm font-medium text-gray-700">×{{ head.qty }}</span>
</div>
```

- [ ] **Step 3: Add the Edit Pax modal**

Add this near the other POS overlays, using the same fixed-overlay pattern:

```vue
<!-- EDIT PAX MODAL -->
<div
  v-if="showPaxModal"
  class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4"
>
  <div class="bg-white rounded-lg w-full max-w-md p-6">
    <div class="flex justify-between items-center mb-4">
      <h2 class="text-xl font-semibold">Edit Pax</h2>
      <button
        type="button"
        class="text-gray-500 hover:text-black"
        :disabled="isSavingHeads"
        @click="closePaxModal"
      >
        <i class="fa fa-times" aria-hidden="true"></i>
      </button>
    </div>

    <div class="space-y-3">
      <div
        v-for="head in paxDraft"
        :key="head.id"
        class="border rounded-lg p-3"
      >
        <div class="flex justify-between items-start gap-3">
          <div>
            <p class="font-medium text-gray-800">{{ head.label }}</p>
            <p class="text-sm text-gray-500">
              ₱{{ Number(head.price_snapshot).toFixed(2) }}
            </p>
          </div>

          <div class="flex items-center gap-2">
            <input
              v-model.number="head.qty"
              type="number"
              min="0"
              step="1"
              class="w-20 border rounded px-2 py-1 text-sm"
              :disabled="isSavingHeads"
              @input="updatePaxDraftQty(head)"
            >
            <span class="font-semibold text-gray-800">
              ₱{{ (Number(head.qty || 0) * Number(head.price_snapshot || 0)).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}
            </span>
          </div>
        </div>
      </div>

      <div class="border-t pt-3 flex justify-between text-sm">
        <span class="text-gray-600">Total pax: <strong>{{ paxDraftTotalPax }}</strong></span>
        <span class="text-gray-800 font-semibold">
          Base: ₱{{ Number(paxDraftBaseSubtotal).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}
        </span>
      </div>

      <p v-if="paxError" class="text-red-600 text-sm">{{ paxError }}</p>
    </div>

    <div class="flex justify-end gap-2 mt-6">
      <button
        type="button"
        class="px-4 py-2 bg-gray-300 rounded disabled:opacity-50"
        :disabled="isSavingHeads"
        @click="closePaxModal"
      >
        Cancel
      </button>
      <button
        type="button"
        class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 disabled:opacity-50"
        :disabled="isSavingHeads"
        @click="savePaxModal"
      >
        <span v-if="isSavingHeads">
          <i class="fa fa-spinner fa-spin mr-1" aria-hidden="true"></i>Saving...
        </span>
        <span v-else>Update Pax</span>
      </button>
    </div>
  </div>
</div>
```

- [ ] **Step 4: Wire the new composable values into `POS.vue`**

In the destructuring from `usePosIndex()`:

- Remove `updateHeadQty` and `saveHeadQty`.
- Add `showPaxModal`, `paxDraft`, `paxError`, `canEditPax`, `paxDraftTotalPax`, `paxDraftBaseSubtotal`, `openPaxModal`, `closePaxModal`, `updatePaxDraftQty`, and `savePaxModal`.
- Keep `isSavingHeads`.

- [ ] **Step 5: Remove the old inline-save helpers from the composable**

In `usePosIndex.js`, delete `updateHeadQty` and `saveHeadQty`, and remove those two names from the return object. Leave the new modal actions and `isSavingHeads` in place.

- [ ] **Step 6: Build and check for stale references**

Run:

```bash
npm run build
rg "updateHeadQty|saveHeadQty" resources/js/Composables/pos/usePosIndex.js resources/js/Pages/POS/POS.vue
```

Expected: the build succeeds; `rg` returns no matches.

- [ ] **Step 7: Manual browser verification**

Start the app with the project's normal dev workflow, open the cashier POS, select an open non-package session, and check:

- Edit Pax shows the current per-head quantities.
- Changing a qty updates the modal's total pax and base preview only.
- Cancel discards changes; the card and totals are unchanged.
- Update Pax saves; the header pax, per-head quantities, base subtotal, and checkout total update.
- Setting all quantities to 0 shows "At least 1 pax is required." and makes no request.
- A forced server error (for example, another user checks out the session) keeps the modal open with the server message.
- Package sessions and sessions with no head rows do not show Edit Pax.
- The Update button shows Saving... and checkout is disabled while the request is in flight.
- Zero-qty rows remain after saving a mix of zero and positive quantities.

Do not commit.
