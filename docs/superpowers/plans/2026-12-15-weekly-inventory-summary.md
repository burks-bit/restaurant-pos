# Weekly Inventory Summary Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a Monday–Sunday Weekly Inventory Summary view and landscape PDF to the Inventory Summary page.

**Architecture:** `InventoryService` computes weekly rows from live stock and `inventory_movements` / `inventory_daily_records`, passes them as Inertia props, and renders a new weekly PDF blade. The existing Vue page gets a Daily/Weekly tab toggle and week controls, reusing current search/category/type filters.

**Tech Stack:** Laravel, Inertia Vue 3, Tailwind, mPDF, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-15-weekly-inventory-summary-design.md`

## Global Constraints
- Week is Monday–Sunday in app timezone `Asia/Manila`.
- Quantities are decimals rounded to 2 places.
- PDF is A4 landscape.
- Do not modify unrelated employee/payroll changes in the working tree.

## Review Focus
- A week anchor that is a Wednesday still resolves to Monday–Sunday.
- Movements after Sunday do not count in weekly totals but still allow correct Monday opening reconstruction.
- A daily record with blank Actual Final Count (remarks only) is not selected as the latest actual count.
- Variance uses the computed final count for the same date as the selected actual count, not the Sunday computed final.

---

### Task 1: Weekly computation and Inertia props

**Files:**
- Modify: `app/Services/InventoryService.php`
- Test: `tests/Feature/WeeklyInventorySummaryTest.php`

**Interfaces:**
- Produces: `index()` Inertia props `weeklyItems` and `filters.view`, `filters.week`.
- Produces: `buildWeeklySummaryRows(string $weekStart, ?string $search = null, $categoryId = null, $itemType = null)`.

- [ ] **Step 1: Write failing test** `test_weekly_summary_computes_monday_to_sunday_totals_and_variance`
  - Item current_quantity 21 with movements: Dec 14 +5/-2, Dec 15 +3/-4, Dec 16 -1, Dec 21 +10; records Dec 15 actual 9.80, Dec 17 actual 10.50, Dec 18 remarks-only.
  - Request `/admin/inventory?view=weekly&week=2026-12-16`.
  - Assert `filters.week === '2026-12-14'`, opening 10, stock in 8, stock out 7, computed 11, actual 10.50, date 2026-12-17, variance -0.50, remarks from Dec 17.
- [ ] **Step 2: Run test, verify fail.**
- [ ] **Step 3: Implement weekly service logic and pass props.**
- [ ] **Step 4: Run test, verify pass.**

### Task 2: Weekly PDF

**Files:**
- Create: `resources/views/inventory/weekly_report_pdf.blade.php`
- Modify: `app/Services/InventoryService.php`
- Test: `tests/Feature/WeeklyInventorySummaryTest.php`

- [ ] **Step 1: Write failing test** `test_weekly_inventory_pdf_uses_weekly_columns`
  - Render blade with required headers and values; request `/admin/inventory/general-report?view=weekly&week=2026-12-16` and assert `application/pdf`.
- [ ] **Step 2: Run test, verify fail.**
- [ ] **Step 3: Implement weekly branch in `printGeneralReport()` and landscape blade.**
- [ ] **Step 4: Run test, verify pass.**

### Task 3: Weekly UI on Inventory page

**Files:**
- Modify: `resources/js/Composables/inventory/useInventorySummary.js`
- Modify: `resources/js/Pages/Inventory/Index.vue`

- [ ] **Step 1: Add active view, week state, weekly filtered rows, reload/navigation, weekly PDF params.**
- [ ] **Step 2: Add Daily/Weekly tab, week controls, weekly table columns and variance styling.**
- [ ] **Step 3: Run `npm run build` and inventory tests.**

