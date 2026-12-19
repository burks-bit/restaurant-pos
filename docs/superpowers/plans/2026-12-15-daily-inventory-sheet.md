# Daily Inventory Sheet Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the daily Google Sheet inventory with a system daily sheet supporting Dry/Wet/Vegetable types, decimal quantities, noon stock-out split, and automatic Final Count PM carryover.

**Architecture:** Extend existing `inventory_items.is_dry` to 0/1/2, add `inventory_daily_records` for per-date Actual Final Count and Remarks, compute AM/PM columns server-side from timestamped `inventory_movements`, and upgrade the existing Inventory Summary Inertia page to render/save the daily sheet.

**Tech Stack:** Laravel, MySQL, Inertia Vue 3, Vue reactive composables, PHPUnit feature tests.

**Spec:** `docs/superpowers/specs/2026-12-15-daily-inventory-sheet-design.md`

## Global Constraints
- Stock-out AM/PM cutoff is strictly `12:00:00` local app time (Asia/Manila).
- Final Count PM always carries over; Actual Final Count never changes carryover.
- All inventory quantity fields accept 2-decimal values.
- Do not modify unrelated employee/payroll changes already in the workspace.

## Review Focus
- Decimal values below 1 (e.g. `0.25`) must be accepted by stock-in/out validation and persisted as 2 decimals.
- Items with `is_dry = null` must behave as Wet in filters and reports.
- Selecting a past date must compute opening carryover from movements on that date and later, not from today's movements only.
- Saving Actual Final Count/Remarks for one date must not affect another date.
- Vegetable items must be selectable in Add Item, filterable in Inventory Items, and included in inventory report type filtering.

---

### Task 1: Schema, model, and item type/decimal backend

**Files:**
- Create: `database/migrations/2026_12_15_000002_create_inventory_daily_records_table.php`
- Create: `app/Models/InventoryDailyRecord.php`
- Modify: `app/Models/InventoryItem.php`
- Modify: `app/Services/InventoryService.php`
- Modify: `app/Services/ReportService.php`
- Modify: `app/Http/Controllers/InventoryController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/InventoryDailySheetTest.php`

**Interfaces:**
- `InventoryDailyRecord::updateOrCreate(['inventory_item_id', 'record_date'], ['actual_final_count', 'remarks'])`
- `InventoryService::saveDailyRecord(Request $request, InventoryItem $item)`
- Route `inventory.daily-record` -> `POST /inventory/{item}/daily-record`
- `InventoryService::index(Request $request)` returns `items` with `actual_count_am`, `stock_in_am`, `out_am`, `total_count_am`, `stock_in_pm`, `out_pm`, `final_count_pm`, `actual_final_count`, `daily_remarks`, plus `filters.date`.

- [ ] Write failing feature tests for vegetable creation, decimal stock-out, daily sheet calculations/carryover/noon split, and saving daily record.
- [ ] Run tests and verify failures before implementation.
- [ ] Implement migration/model/service/controller/routes.
- [ ] Run tests and verify pass.

### Task 2: Inventory Items types filter and decimal UI

**Files:**
- Modify: `resources/js/Composables/inventory/useInventoryItems.js`
- Modify: `resources/js/Pages/Inventory/Items.vue`

- [ ] Add Wet/Dry/Vegetable type filter in Items page.
- [ ] Add Vegetable option to Add Item modal; use numeric option values 0/1/2.
- [ ] Allow decimal step in stock-in/stock-out/physical-count quantity inputs.

### Task 3: Upgrade Inventory Summary to daily sheet

**Files:**
- Modify: `resources/js/Composables/inventory/useInventorySummary.js`
- Modify: `resources/js/Pages/Inventory/Index.vue`

- [ ] Add date picker loading server daily sheet for selected date.
- [ ] Render AM/PM columns with computed values and editable Actual Final Count/Remarks per row with Save action.
- [ ] Keep search/category/type filters and PDF report action.

### Task 4: Reports type support and verification

**Files:**
- Modify: `resources/js/Pages/Reports/InventoryReport.vue`
- Modify: `resources/js/Composables/reports/useInventoryReport.js`
- Modify: `app/Exports/InventoryReportExport.php`

- [ ] Add Vegetable item type option in Inventory Report; handle type `2` in backend queries/exports.
- [ ] Run migration `2026_12_15_000002_create_inventory_daily_records_table.php`.
- [ ] Run `InventoryDailySheetTest` and `InventoryItemStoreTest`.
- [ ] Run `npm run build`.
