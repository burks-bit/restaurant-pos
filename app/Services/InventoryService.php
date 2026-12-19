<?php

namespace App\Services;

use Illuminate\Http\Request;
use App\Models\InventoryItem;
use App\Models\InventoryCategory;
use App\Models\InventoryMovement;
use App\Models\InventoryDailyRecord;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Mpdf\Mpdf;

class InventoryService
{
    public function index(Request $request)
    {
        $search = $request->input('search');
        $view = $request->input('view') === 'weekly' ? 'weekly' : 'daily';
        $selectedDate = $this->resolveInventoryDate($request->input('date'));
        $weekStart = $this->resolveWeekStart($request->input('week') ?: $selectedDate);
        $items = $this->buildDailySheetRows($selectedDate, $search);
        $weeklyItems = $this->buildWeeklySummaryRows($weekStart);

        $dayStart = Carbon::parse($selectedDate)->startOfDay();
        $dayEnd = $dayStart->copy()->endOfDay();

        $inventoryMovements = InventoryMovement::with(['item.category', 'creator', 'updater'])
            ->whereBetween('created_at', [$dayStart, $dayEnd])
            ->orderBy('id', 'desc')
            ->get();

        $categories = InventoryCategory::where('status', true)->get();

        return Inertia::render('Inventory/Index', [
            'categories' => $categories,
            'items' => $items,
            'weeklyItems' => $weeklyItems,
            'inventoryMovements' => $inventoryMovements,
            'filters' => [
                'search' => $search,
                'date' => $selectedDate,
                'view' => $view,
                'week' => $weekStart,
            ],
        ]);
    }

    private function resolveWeekStart($dateInput): string
    {
        $resolved = $this->resolveInventoryDate($dateInput);

        return Carbon::parse($resolved)->startOfWeek(Carbon::MONDAY)->toDateString();
    }

    private function inventoryItemsQuery(?string $search = null, $categoryId = null, $itemType = null)
    {
        $query = InventoryItem::with('category')
            ->when($search, function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%");
            })
            ->orderBy('current_quantity', 'asc');

        if ($categoryId !== null && $categoryId !== '') {
            $query->where('category_id', $categoryId);
        }

        if ($itemType !== null && $itemType !== '' && $itemType !== 'all') {
            $type = (int) $itemType;

            if ($type === 0) {
                $query->where(function ($query) {
                    $query->where('is_dry', 0)->orWhereNull('is_dry');
                });
            } elseif (in_array($type, [1, 2], true)) {
                $query->where('is_dry', $type);
            }
        }

        return $query;
    }

    private function resolveInventoryDate($dateInput): string
    {
        if ($dateInput && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateInput)) {
            try {
                $parsed = Carbon::createFromFormat('!Y-m-d', $dateInput);
                if ($parsed && $parsed->format('Y-m-d') === $dateInput) {
                    return $parsed->toDateString();
                }
            } catch (\Throwable $e) {
                // Fall back to today for invalid dates.
            }
        }

        return now()->toDateString();
    }

    private function buildDailySheetRows(
        string $selectedDate,
        ?string $search = null,
        $categoryId = null,
        $itemType = null
    ) {
        $dayStart = Carbon::parse($selectedDate)->startOfDay();
        $dayEnd = $dayStart->copy()->endOfDay();
        $noon = $dayStart->copy()->setTime(12, 0, 0);

        $items = $this->inventoryItemsQuery($search, $categoryId, $itemType)->get();

        // All stock movements from the selected date onward are needed to
        // reconstruct that day's opening count by walking backward from the
        // item's current live stock.
        $movementsFromDate = InventoryMovement::query()
            ->whereIn('type', ['stockin', 'stockout'])
            ->where('created_at', '>=', $dayStart)
            ->get()
            ->groupBy('inventory_item_id');

        $dailyRecords = InventoryDailyRecord::query()
            ->whereDate('record_date', $selectedDate)
            ->get()
            ->keyBy('inventory_item_id');

        // Saved Actual Final Counts adjust live stock at the close of their
        // date, so those from the selected date onward are walked back too.
        $adjustmentsFromDate = $this->countAdjustmentsFrom($selectedDate);

        $items->each(function ($item) use ($movementsFromDate, $dailyRecords, $adjustmentsFromDate, $dayStart, $dayEnd, $noon, $selectedDate) {
            $itemMovements = $movementsFromDate->get($item->id, collect());

            $netFromDate = $itemMovements->reduce(function ($carry, $movement) {
                $quantity = (float) $movement->quantity;
                return $carry + ($movement->type === 'stockin' ? $quantity : -$quantity);
            }, 0.0);

            $actualCountAm = round(
                (float) $item->current_quantity - $netFromDate - (float) $adjustmentsFromDate->get($item->id, 0),
                2
            );

            $dayMovements = $itemMovements->filter(function ($movement) use ($dayStart, $dayEnd) {
                $createdAt = Carbon::parse($movement->created_at);
                return $createdAt->greaterThanOrEqualTo($dayStart)
                    && $createdAt->lessThanOrEqualTo($dayEnd);
            });

            $stockInAm = round((float) $dayMovements
                ->filter(fn ($m) => $m->type === 'stockin' && Carbon::parse($m->created_at)->lt($noon))
                ->sum('quantity'), 2);

            $outAm = round((float) $dayMovements
                ->filter(fn ($m) => $m->type === 'stockout' && Carbon::parse($m->created_at)->lt($noon))
                ->sum('quantity'), 2);

            $stockInPm = round((float) $dayMovements
                ->filter(fn ($m) => $m->type === 'stockin' && Carbon::parse($m->created_at)->gte($noon))
                ->sum('quantity'), 2);

            $outPm = round((float) $dayMovements
                ->filter(fn ($m) => $m->type === 'stockout' && Carbon::parse($m->created_at)->gte($noon))
                ->sum('quantity'), 2);

            $totalCountAm = round($actualCountAm + $stockInAm - $outAm, 2);
            $finalCountPm = round($totalCountAm + $stockInPm - $outPm, 2);

            $record = $dailyRecords->get($item->id);

            $item->setAttribute('item_type', $this->itemTypeLabel($item->is_dry));
            $item->setAttribute('actual_count_am', $actualCountAm);
            $item->setAttribute('stock_in_am', $stockInAm);
            $item->setAttribute('out_am', $outAm);
            $item->setAttribute('total_count_am', $totalCountAm);
            $item->setAttribute('out_pm', $outPm);
            $item->setAttribute('stock_in_pm', $stockInPm);
            $item->setAttribute('final_count_pm', $finalCountPm);
            $item->setAttribute('actual_final_count', $record?->actual_final_count !== null ? (float) $record->actual_final_count : null);
            $item->setAttribute('daily_remarks', $record?->remarks);
            $item->setAttribute('record_date', $selectedDate);
        });

        return $items;
    }

    private function buildWeeklySummaryRows(
        string $weekStartInput,
        ?string $search = null,
        $categoryId = null,
        $itemType = null
    ) {
        $weekStartDate = Carbon::parse($weekStartInput)->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekEndDate = $weekStartDate->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
        $weekStart = $weekStartDate->toDateString();
        $weekEnd = $weekEndDate->toDateString();

        $items = $this->inventoryItemsQuery($search, $categoryId, $itemType)->get();

        // Movements from Monday onward let us reconstruct the Monday opening
        // count by walking backward from each item's live stock.
        $movementsFromWeek = InventoryMovement::query()
            ->whereIn('type', ['stockin', 'stockout'])
            ->where('created_at', '>=', $weekStartDate)
            ->get()
            ->groupBy('inventory_item_id');

        $weeklyRecords = InventoryDailyRecord::query()
            ->whereBetween('record_date', [$weekStart, $weekEnd])
            ->get()
            ->groupBy('inventory_item_id');

        $adjustmentsFromWeek = $this->countAdjustmentsFrom($weekStart);

        $items->each(function ($item) use ($movementsFromWeek, $weeklyRecords, $adjustmentsFromWeek, $weekStartDate, $weekEndDate) {
            $itemMovements = $movementsFromWeek->get($item->id, collect());

            $netFromWeekStart = $itemMovements->reduce(function ($carry, $movement) {
                $quantity = (float) $movement->quantity;
                return $carry + ($movement->type === 'stockin' ? $quantity : -$quantity);
            }, 0.0);

            // Opening = last week's closing, including any Actual Final Count
            // carried over. Computed Final Count below is movement-only, so
            // Variance sums this week's count differences and next Monday's
            // opening equals Computed Final Count + Variance.
            $openingCount = round(
                (float) $item->current_quantity - $netFromWeekStart - (float) $adjustmentsFromWeek->get($item->id, 0),
                2
            );

            $weekMovements = $itemMovements->filter(function ($movement) use ($weekStartDate, $weekEndDate) {
                $createdAt = Carbon::parse($movement->created_at);
                return $createdAt->greaterThanOrEqualTo($weekStartDate)
                    && $createdAt->lessThanOrEqualTo($weekEndDate);
            });

            $totalStockIn = round((float) $weekMovements->where('type', 'stockin')->sum('quantity'), 2);
            $totalStockOut = round((float) $weekMovements->where('type', 'stockout')->sum('quantity'), 2);
            $computedFinalCount = round($openingCount + $totalStockIn - $totalStockOut, 2);

            $latestRecord = $weeklyRecords->get($item->id, collect())
                ->filter(fn ($record) => $record->actual_final_count !== null)
                ->sortBy(fn ($record) => Carbon::parse($record->record_date)->toDateString())
                ->last();

            $actualFinalCount = null;
            $actualFinalDate = null;
            $variance = null;
            $weeklyRemarks = null;

            if ($latestRecord) {
                $actualFinalDate = Carbon::parse($latestRecord->record_date)->toDateString();
                $actualFinalCount = round((float) $latestRecord->actual_final_count, 2);
                $weeklyRemarks = $latestRecord->remarks;

                $recordDateEnd = Carbon::parse($actualFinalDate)->endOfDay();
                $netThroughRecord = $itemMovements
                    ->filter(fn ($movement) => Carbon::parse($movement->created_at)->lte($recordDateEnd))
                    ->reduce(function ($carry, $movement) {
                        $quantity = (float) $movement->quantity;
                        return $carry + ($movement->type === 'stockin' ? $quantity : -$quantity);
                    }, 0.0);

                $computedAtRecordDate = round($openingCount + $netThroughRecord, 2);
                $variance = round($actualFinalCount - $computedAtRecordDate, 2);
            }

            $item->setAttribute('item_type', $this->itemTypeLabel($item->is_dry));
            $item->setAttribute('opening_count', $openingCount);
            $item->setAttribute('total_stock_in', $totalStockIn);
            $item->setAttribute('total_stock_out', $totalStockOut);
            $item->setAttribute('computed_final_count', $computedFinalCount);
            $item->setAttribute('actual_final_count', $actualFinalCount);
            $item->setAttribute('actual_final_date', $actualFinalDate);
            $item->setAttribute('variance', $variance);
            $item->setAttribute('weekly_remarks', $weeklyRemarks);
        });

        return $items;
    }

    public function items(Request $request)
    {
        $search = $request->search;

        $items = InventoryItem::with([
            'category',
            'movements' => function ($query) {
                $query->whereDate('created_at', now());
            },
            'creator',
            'updater'
        ])
        ->orderBy('current_quantity', 'asc')
        ->get();

        $categories = InventoryCategory::where('status', true)->get();

        return Inertia::render('Inventory/Items', [
            'items' => $items,
            'categories' => $categories,
            'filters' => [
                'search' => $search
            ]
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'category_id' => 'required|exists:inventory_categories,id',
            'unit' => 'required|string|max:50',
            'current_quantity' => 'required|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'orderable' => 'nullable|boolean',
            'is_dry' => 'nullable|integer|in:0,1,2',
            'remarks' => 'nullable|string|max:1000',
        ]);

        $isDryInput = $request->input('is_dry');
        $value_type = ($isDryInput !== null && $isDryInput !== '')
            ? (int) $isDryInput // 0 = wet, 1 = dry, 2 = vegetable
            : null;

        $unitPrice = $request->filled('unit_price') ? $request->unit_price : null;

        $created_item = InventoryItem::create([
            'name' => $request->name,
            'category_id' => $request->category_id,
            'type' => 'consumable',
            'unit' => $request->unit,
            'current_quantity' => $request->current_quantity,
            'unit_price' => $unitPrice,
            'created_by' => auth()->id(),
            'updated_by' => null,
            'orderable' => $request->orderable,
            'is_dry' => $value_type,
            'remarks' => $request->remarks ?? null,
        ]);

        if ($created_item) {
            InventoryMovement::create([
                'inventory_item_id' => $created_item->id,
                'type' => 'stockin',
                'quantity' => $request->current_quantity,
                'unit_price' => $unitPrice,
                'note' => $request->note,
                'created_by' => auth()->id(),
                'updated_by' => null,
            ]);
        }

        return back()->with('success', 'Inventory item added successfully');
    }

    public function stockIn(Request $request, InventoryItem $item)
    {
        $request->validate([
            'quantity' => 'required|numeric|min:0.01',
            'unit_price' => 'nullable|numeric|min:0',
            'note' => 'nullable|string|max:255',
        ]);

        $item->increment('current_quantity', $request->quantity);

        InventoryMovement::create([
            'inventory_item_id' => $item->id,
            'type' => 'stockin',
            'quantity' => $request->quantity,
            'unit_price' => $request->unit_price ?? $item->unit_price,
            'note' => $request->note,
            'created_by' => auth()->id(),
            'updated_by' => null,
        ]);

        return back()->with('success', 'Stock updated successfully');
    }

    public function stockOut(Request $request, InventoryItem $item)
    {
        $request->validate([
            'quantity' => 'required|numeric|min:0.01',
            'note' => 'nullable|string|max:255',
        ]);

        if ($request->quantity > $item->current_quantity) {
            return back()->withErrors(['quantity' => 'Not enough stock']);
        }

        $item->decrement('current_quantity', $request->quantity);

        InventoryMovement::create([
            'inventory_item_id' => $item->id,
            'type' => 'stockout',
            'quantity' => $request->quantity,
            'unit_price' => $item->unit_price,
            'note' => $request->note,
            'created_by' => auth()->id(),
            'updated_by' => null,
        ]);

        return back()->with('success', 'Stock updated successfully');
    }

    public function inventoryReportIndex()
    {
        $categories = InventoryCategory::where('status', true)->get();

        return Inertia::render('Reports/InventoryReport', [
            'categories' => $categories
        ]);
    }

    public function printGeneralReport(Request $request)
    {
        $view = $request->query('view') === 'weekly' ? 'weekly' : 'daily';
        $search = $request->query('search');
        $categoryId = $request->query('category_id');
        $itemType = $request->query('item_type');

        $mpdf = new \Mpdf\Mpdf([
            'format' => 'A4',
            'orientation' => 'L',
            'margin_top' => 10,
            'margin_bottom' => 10,
            'margin_left' => 8,
            'margin_right' => 8,
        ]);

        if ($view === 'weekly') {
            $weekStart = $this->resolveWeekStart($request->query('week'));
            $weekEnd = Carbon::parse($weekStart)->endOfWeek(Carbon::SUNDAY)->toDateString();

            $reportData = $this->buildWeeklySummaryRows(
                $weekStart,
                $search,
                $categoryId,
                $itemType
            );

            $html = view('inventory.weekly_report_pdf', [
                'reportData' => $reportData,
                'weekStart' => $weekStart,
                'weekEnd' => $weekEnd,
                'user' => auth()->user(),
            ])->render();

            $filename = "weekly_inventory_summary_{$weekStart}.pdf";
        } else {
            $selectedDate = $this->resolveInventoryDate($request->query('date'));

            $reportData = $this->buildDailySheetRows(
                $selectedDate,
                $search,
                $categoryId,
                $itemType
            );

            $html = view('inventory.general_report_pdf', [
                'reportData' => $reportData,
                'date' => $selectedDate,
                'user' => auth()->user(),
            ])->render();

            $filename = "daily_inventory_sheet_{$selectedDate}.pdf";
        }

        $mpdf->WriteHTML($html);

        return response($mpdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    public function getCategories()
    {
        $categories = InventoryCategory::orderBy('id', 'desc')->get();

        return Inertia::render('Inventory/Category', [
            'categories' => $categories
        ]);
    }

    public function storeCategory(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:inventory_categories,name',
            'description' => 'nullable|string',
            'status' => 'required|boolean',
        ]);

        InventoryCategory::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'],
        ]);

        return redirect()->back()->with('success', 'Category created successfully.');
    }

    public function physicalCount(Request $request, InventoryItem $item)
    {
        $request->validate([
            'quantity'        => 'required|numeric|min:0',
            'adjustment_type' => 'required|string',
            'note'            => 'nullable|string',
        ]);

        $item->movements()->create([
            'type'            => 'adjustment',
            'adjustment_type' => $request->adjustment_type, // 'physical_count'
            'quantity'        => $request->quantity,
            'note'            => $request->note,
            'created_by'      => auth()->id(),
        ]);

        return back();
    }

    public function saveDailyRecord(Request $request, InventoryItem $item)
    {
        $validated = $request->validate([
            'record_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'actual_final_count' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string|max:1000',
        ]);

        DB::transaction(function () use ($item, $validated) {
            $lockedItem = InventoryItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            $record = InventoryDailyRecord::query()
                ->where('inventory_item_id', $lockedItem->id)
                ->whereDate('record_date', $validated['record_date'])
                ->first() ?? new InventoryDailyRecord([
                    'inventory_item_id' => $lockedItem->id,
                    'record_date' => $validated['record_date'],
                    'stock_adjustment' => 0,
                ]);

            $record->actual_final_count = $validated['actual_final_count'] ?? null;
            $record->remarks = $validated['remarks'] ?? null;
            $record->save();

            $this->reapplyFinalCountAdjustments($lockedItem, $validated['record_date']);
        });

        return back()->with('success', 'Daily inventory record saved successfully');
    }

    /**
     * Make each saved Actual Final Count the next day's opening count.
     *
     * For every daily record of the item from $fromDate onward (oldest first),
     * the difference between the physical count and the computed Final Count PM
     * is stored as the record's stock_adjustment and applied to the item's live
     * current_quantity. Later records are recalculated too, because changing an
     * earlier count shifts every computed figure after it.
     */
    private function reapplyFinalCountAdjustments(InventoryItem $item, string $fromDate): void
    {
        $records = InventoryDailyRecord::query()
            ->where('inventory_item_id', $item->id)
            ->whereDate('record_date', '>=', $fromDate)
            ->orderBy('record_date')
            ->get();

        foreach ($records as $record) {
            $recordDate = Carbon::parse($record->record_date)->toDateString();
            $oldAdjustment = round((float) $record->stock_adjustment, 2);

            $newAdjustment = 0.0;
            if ($record->actual_final_count !== null) {
                $computedFinal = $this->computedFinalCountPm($item, $recordDate);
                $newAdjustment = round((float) $record->actual_final_count - $computedFinal, 2);
            }

            $delta = round($newAdjustment - $oldAdjustment, 2);
            if ($delta == 0.0) {
                continue;
            }

            $item->current_quantity = round((float) $item->current_quantity + $delta, 2);
            $item->save();

            $record->stock_adjustment = $newAdjustment;
            $record->save();
        }
    }

    /**
     * Final Count PM for a date: live stock walked back past every stock
     * movement after that day and every count adjustment from that day onward
     * (the day's own adjustment applies at its close, after Final Count PM).
     */
    private function computedFinalCountPm(InventoryItem $item, string $date): float
    {
        $dayEnd = Carbon::parse($date)->endOfDay();

        $netAfter = (float) InventoryMovement::query()
            ->where('inventory_item_id', $item->id)
            ->whereIn('type', ['stockin', 'stockout'])
            ->where('created_at', '>', $dayEnd)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'stockin' THEN quantity ELSE -quantity END), 0) AS net")
            ->value('net');

        $adjustmentsFromDate = (float) InventoryDailyRecord::query()
            ->where('inventory_item_id', $item->id)
            ->whereDate('record_date', '>=', $date)
            ->sum('stock_adjustment');

        return round((float) $item->current_quantity - $netAfter - $adjustmentsFromDate, 2);
    }

    /**
     * Sum of Actual Final Count adjustments per item for records dated on or
     * after $date, keyed by inventory_item_id.
     */
    private function countAdjustmentsFrom(string $date)
    {
        return InventoryDailyRecord::query()
            ->whereDate('record_date', '>=', $date)
            ->groupBy('inventory_item_id')
            ->selectRaw('inventory_item_id, SUM(stock_adjustment) AS total')
            ->pluck('total', 'inventory_item_id');
    }

    private function itemTypeLabel($isDry): string
    {
        return match ((int) ($isDry ?? 0)) {
            1 => 'Dry',
            2 => 'Vegetable',
            default => 'Wet',
        };
    }
}