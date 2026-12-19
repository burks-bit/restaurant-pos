# Weekly Inventory Summary Design

## Goal
Add a weekly summary view to the Daily Inventory Sheet page so the user can review Monday–Sunday inventory movements and compare the computed Final Count with the latest manually entered Actual Final Count to tally daily physical inventory.

## Approved Decisions
- Shown on the existing Inventory Summary page (`/{role}/inventory`) as a **Daily Sheet / Weekly Summary** tab toggle.
- Week boundaries are **Monday to Sunday** (app timezone `Asia/Manila`). The user can pick a week and use Previous / Next week buttons.
- Uses the existing Type and Category filters, search, and decimal quantities.
- PDF export is **A4 landscape**, titled `Weekly Inventory Summary`, with the week range in the header.
- Weekly report is read-only; no new tables or migrations.

## Weekly Columns
`Item Name | Type | Unit | Opening Count | Total Stock In | Total Stock Out | Computed Final Count | Actual Final Count | Variance | Remarks`

## Formulas
- `Opening Count` = live `current_quantity` minus net stock movements (`stockin`/`stockout`) from Monday 00:00 onward.
- `Total Stock In` = sum of `stockin` movements Monday–Sunday.
- `Total Stock Out` = sum of `stockout` movements Monday–Sunday.
- `Computed Final Count = Opening Count + Total Stock In - Total Stock Out`.
- `Actual Final Count` = `actual_final_count` from the latest `inventory_daily_records` row with a non-null actual count inside the week, with its record date and remarks.
- `Variance = Actual Final Count - Computed Final Count for that same record date`.
- If no actual count was saved in the week, Actual Final Count, Actual Final Count date, and Variance are `null`/blank.

## Files
- `app/Services/InventoryService.php`: `index()` passes `weeklyItems`, weekly filters, and new `printGeneralReport()` weekly branch using shared item filtering and week computations.
- `resources/js/Composables/inventory/useInventorySummary.js`: week state, active view, weekly filtered rows, week reload/navigation, weekly PDF URL.
- `resources/js/Pages/Inventory/Index.vue`: tab toggle, weekly controls, weekly table, PDF button uses active view.
- `resources/views/inventory/weekly_report_pdf.blade.php`: landscape weekly PDF template.
- `tests/Feature/WeeklyInventorySummaryTest.php`: feature tests for weekly calculations, latest actual selection/variance, and weekly PDF.
