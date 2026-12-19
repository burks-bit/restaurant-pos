# Daily Inventory Sheet Design

## Goal
Make the system replace the daily Google Sheet inventory workflow with a per-date inventory sheet that supports Dry / Wet / Vegetable item types, decimal quantities, AM/PM stock movement split, and automatic carryover of Final Count PM into the next day's opening count.

## Approved Decisions
- Stock-out cutoff: **noon**. `created_at < 12:00:00` is Out AM; `created_at >= 12:00:00` is Out PM.
- The existing **Inventory Summary** page (`/{role}/inventory`) becomes the daily sheet with a date picker.
- Tomorrow's opening count uses the saved **Actual Final Count** when one exists; otherwise it uses the computed **Final Count PM**. (Changed 2026-12-18: saving an Actual Final Count stores `stock_adjustment = actual - Final Count PM` on the daily record and applies it to `current_quantity`; later records are recalculated. Counts cannot be saved for future dates.)
- Item types use existing `inventory_items.is_dry` values extended as: `0 = Wet`, `1 = Dry`, `2 = Vegetable` (null treated as Wet).
- Inventories continue to store quantities in `decimal(15,2)`.

## Daily Sheet Columns
`Item Name | Type | Unit | Actual Count AM | Stock In AM | Out AM | Total Count AM | Out PM | Stock In PM | Final Count PM | Actual Final Count | Remarks`

Formulas:
- `Actual Count AM` = previous day's `Actual Final Count` if saved, else its `Final Count PM` (derived from live `current_quantity` minus net movements and count adjustments from the selected date onward).
- `Total Count AM = Actual Count AM + Stock In AM - Out AM`
- `Final Count PM = Total Count AM + Stock In PM - Out PM`
- `Actual Final Count` and `Remarks` are stored per item per date in `inventory_daily_records`.
