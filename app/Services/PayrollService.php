<?php

namespace App\Services;

use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\PayrollEarning;
use App\Models\PayrollDeduction;
use App\Models\Employee;
use App\Models\EarningType;
use App\Models\DeductionType;
use App\Models\Branch;
use App\Models\User;
use App\Exports\PayrollExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;

class PayrollService
{
    public function payrollIndex()
    {
        $payrolls = Payroll::withCount('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return Inertia::render('Payrolls/PayrollIndex', [
            'payrolls' => $payrolls
        ]);
    }

    public function postPayroll(Request $request)
    {
        try {
            DB::beginTransaction();

            $request->validate([
                'start_date' => 'required|date',
                'end_date'   => 'required|date',
            ]);

            $payroll = Payroll::create([
                'cutoff_start' => $request->start_date,
                'cutoff_end'   => $request->end_date,
                'status'       => 'posted',
            ]);

            $selectedIds = collect($request->employees)->pluck('id')->all();
            $employeeMap = Employee::with([
                    'latestEmployment',
                    'deductionTemplate.details.deductionType',
                ])
                ->whereIn('id', $selectedIds)
                ->get()
                ->keyBy('id');

            // Never post a selected row that cannot produce a valid payslip.
            // Missing daily rates and rows with no computed pay both result in
            // a zero-gross payroll item.
            $missingRateEmployees = [];
            $uncomputedEmployees = [];

            foreach ($request->employees as $employee) {
                $empModel = $employeeMap->get($employee['id'] ?? null);
                $dailyRate = (float) ($empModel?->latestEmployment?->daily_rate ?? 0);
                $days      = (int) ($employee['total_days'] ?? 0);
                $hours     = (float) ($employee['total_hours'] ?? 0);
                $gross     = (float) ($employee['total_earnings'] ?? 0);

                $row = [
                    'id'            => $employee['id'] ?? null,
                    'name'          => trim(($empModel?->last_name ?? '') . ', ' . ($empModel?->first_name ?? ''), ', '),
                    'employee_code' => $empModel?->employee_code,
                ];

                if ($dailyRate <= 0) {
                    $missingRateEmployees[] = $row;
                }

                if (($days === 0 && $hours == 0) || $gross <= 0) {
                    $uncomputedEmployees[] = $row;
                }
            }

            if ($missingRateEmployees !== []) {
                DB::rollBack();

                return response()->json([
                    'message' => 'The following employees have no daily rate in employment details, define first and regenerate this payroll.',
                    'employees' => $missingRateEmployees,
                ], 422);
            }

            if ($uncomputedEmployees !== []) {
                DB::rollBack();

                return response()->json([
                    'message' => 'The following employees have 0 days and 0 hours or no computed gross pay, uncheck them or regenerate this payroll.',
                    'employees' => $uncomputedEmployees,
                ], 422);
            }

            // Which set of template details applies is derived from the cutoff
            // end date: 15th covers the 26th–10th, 30th covers the 11th–25th.
            $cutoff = (int) \Carbon\Carbon::parse($request->end_date)->format('j') <= 10
                ? '15th'
                : '30th';

            foreach ($request->employees as $employee) {
                $gross = (float) ($employee['total_earnings'] ?? 0);

                $empModel   = $employeeMap->get($employee['id'] ?? null);
                $dailyRate  = (float) ($empModel?->latestEmployment->daily_rate ?? 0);
                $hourlyRate = $dailyRate > 0 ? $dailyRate / 8 : 0;

                // Automatically compute the amount of lates for this cutoff
                // (minutes late converted to hours, multiplied by hourly rate)
                // and record it under the payroll deductions.
                $lateMinutes = max(0, (float) ($employee['total_late'] ?? 0));
                $lateAmount  = $lateMinutes > 0
                    ? round(($lateMinutes / 60) * $hourlyRate, 2)
                    : 0;

                // Seed the deductions with the employee's template defaults for
                // the matching cutoff, then add any computed tardiness.
                $deductions = [];

                foreach ($empModel?->deductionTemplate?->details ?? [] as $detail) {
                    if (($detail->cutoff ?? '15th') !== $cutoff) {
                        continue;
                    }

                    $typeName = $detail->deductionType?->name;
                    $amount   = (float) ($detail->default_value ?? 0);

                    if (! $typeName || $amount <= 0) {
                        continue;
                    }

                    $deductions[$typeName] = round(($deductions[$typeName] ?? 0) + $amount, 2);
                }

                if ($lateAmount > 0) {
                    $deductions['Tardiness'] = round(($deductions['Tardiness'] ?? 0) + $lateAmount, 2);
                }

                $itemTotalDeductions = round(array_sum($deductions), 2);
                $netPay              = round($gross - $itemTotalDeductions, 2);

                $payrollItem = PayrollItem::create([
                    'payroll_id'       => $payroll->id,
                    'employee_id'      => $employee['id'],
                    'days'             => (int) $employee['total_days'],
                    'hours'            => (float) $employee['total_hours'],
                    'overtime_hours'   => (float) $employee['overtime_hours'],
                    'basic_pay'        => $gross,
                    'overtime_pay'     => 0,
                    'allowances'       => 0,
                    'gross_pay'        => $gross,
                    'total_deductions' => $itemTotalDeductions,
                    'net_pay'          => $netPay,
                ]);

                foreach ($deductions as $typeName => $amount) {
                    PayrollDeduction::create([
                        'payroll_item_id' => $payrollItem->id,
                        'deduction_type'  => $typeName,
                        'amount'          => $amount,
                        'remarks'         => $typeName === 'Tardiness' && $lateAmount > 0
                            ? "Tardiness deduction ({$lateMinutes} min late)"
                            : "Deduction template ({$cutoff} cutoff)",
                    ]);
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Payroll posted successfully.',
                'payroll_id' => $payroll->id
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to post payroll.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function viewPayrollDetails(Payroll $payroll)
    {
        $earning_types = EarningType::where('status', true)->get()->toArray();
        $deduction_types = DeductionType::where('status', true)->get()->toArray();

        $payroll->load([
            'items.earnings',
            'items.deductions',
            'items.employee.deductionTemplate.details.deductionType',
            'items.employee.latestEmployment',
            'items.employee.overtimes',
        ]);

        $cutoffStart = $payroll->cutoff_start;
        $cutoffEnd   = $payroll->cutoff_end;

        $payroll->items->each(function ($item) use ($cutoffStart, $cutoffEnd) {
            $rate = (float) ($item->employee?->latestEmployment?->daily_rate ?? 0);

            $otHours = (float) ($item->employee?->overtimes ?? collect())
                ->where('status', 'approved')
                ->whereBetween('ot_date', [$cutoffStart, $cutoffEnd])
                ->sum('total_hours');

            $item->overtime_amount = round(($rate / 8) * 1.25 * $otHours, 2);
        });

        $payroll->setRelation(
            'items',
            $payroll->items->sortBy(fn ($item) => $item->employee?->first_name)->values()
        );

        return Inertia::render('Payrolls/PayrollDetail', [
            'payroll' => $payroll,
            'earning_types' => $earning_types,
            'deduction_types' => $deduction_types,
        ]);
    }

    public function postEmployeeEarnings(Request $request, Payroll $payroll)
    {
        $data = $request->validate([
            'payroll_item_id' => 'required|exists:payroll_items,id',
            'employee_id'     => 'required|exists:employees,id',
            'amounts'         => 'nullable|array',
            'amounts.*'       => 'nullable|numeric|min:0',
        ]);

        $item = PayrollItem::where('payroll_id', $payroll->id)
            ->where('employee_id', $data['employee_id'])
            ->firstOrFail();

        $amounts = $data['amounts'] ?? [];

        foreach ($amounts as $type => $amount) {
            $amount = (float) ($amount ?? 0);

            if ($amount > 0) {
                PayrollEarning::updateOrCreate(
                    [
                        'payroll_item_id' => $item->id,
                        'earning_type'    => $type,
                    ],
                    [
                        'amount' => $amount,
                    ]
                );
            } else {
                // One model at a time so each removed line is audited.
                PayrollEarning::where('payroll_item_id', $item->id)
                    ->where('earning_type', $type)
                    ->get()
                    ->each(fn ($line) => $line->delete());
            }
        }

        $totalEarnings   = $item->earnings()->sum('amount');
        $totalDeductions = $item->deductions()->sum('amount');

        // $item->total_earnings   = $totalEarnings;
        $item->total_deductions = $totalDeductions;
        $item->net_pay          = $item->gross_pay + $totalEarnings - $totalDeductions;
        $item->save();

        return response()->json([
            'message'      => 'Earnings saved successfully.',
            'payroll_item' => $item->load(['earnings', 'deductions']),
        ]);
    }

    public function postEmployeeDeduction(Request $request, Payroll $payroll)
    {
        $data = $request->validate([
            'payroll_item_id' => 'required|exists:payroll_items,id',
            'employee_id'     => 'required|exists:employees,id',
            'amounts'         => 'nullable|array',
            'amounts.*'       => 'nullable|numeric|min:0',
        ]);

        $item = PayrollItem::where('payroll_id', $payroll->id)
            ->where('employee_id', $data['employee_id'])
            ->firstOrFail();

        $amounts = $data['amounts'] ?? [];

        foreach ($amounts as $type => $amount) {
            $amount = (float) ($amount ?? 0);

            if ($amount > 0) {
                PayrollDeduction::updateOrCreate(
                    [
                        'payroll_item_id' => $item->id,
                        'deduction_type'  => $type,
                    ],
                    [
                        'amount' => $amount,
                    ]
                );
            } else {
                // Remove the deduction row if amount was cleared to 0
                PayrollDeduction::where('payroll_item_id', $item->id)
                    ->where('deduction_type', $type)
                    ->get()
                    ->each(fn ($line) => $line->delete());
            }
        }

        $totalEarnings   = $item->earnings()->sum('amount');
        $totalDeductions = $item->deductions()->sum('amount');

        // $item->total_earnings   = $totalEarnings;
        $item->total_deductions = $totalDeductions;
        $item->net_pay          = $item->gross_pay + $totalEarnings - $totalDeductions;
        $item->save();

        return response()->json([
            'message' => 'Deductions saved successfully.',
            'item'    => $item->load(['earnings', 'deductions']),
        ]);
    }

    public function printPayslipSingle(Payroll $payroll, PayrollItem $payrollItem)
    {
        abort_unless($payrollItem->payroll_id === $payroll->id, 404);
        $branch = Branch::where('main', 1)->first();
        $payrollItem->load(['employee.latestEmployment', 'deductions', 'earnings']);
        $cutoff = \Carbon\Carbon::parse($payroll->cutoff_start)->format('F d') . ' - ' . \Carbon\Carbon::parse($payroll->cutoff_end)->format('F d, Y');
        
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 5,
            'margin_right' => 5,
            'margin_top' => 5,
            'margin_bottom' => 5,
        ]);

        $html = view('payroll.payslip-single', [
            'payroll' => $payroll,
            'item' => $payrollItem,
            'branch' => $branch,
            'cutoff' => $cutoff,
            'roles' => User::roles(),
        ])->render();

        $mpdf->WriteHTML($html);

        return response($mpdf->Output("payslip-{$payrollItem->id}.pdf", 'S'))
            ->header('Content-Type', 'application/pdf');
    }

    public function printPayslipSelected(Request $request, Payroll $payroll)
    {
        $ids = $request->input('ids', []);

        if (!is_array($ids) || count($ids) === 0) {
            abort(422, 'No employees selected.');
        }

        // $roleName = User::roles()[$payrollItem->employee->access] ?? 'Unknown Role';
        $roleName = null;
        

        $branch = Branch::where('main', 1)->first();

        $items = PayrollItem::with(['employee.latestEmployment', 'deductions', 'earnings'])
            ->where('payroll_id', $payroll->id)
            ->whereIn('id', $ids)
            ->orderBy('employee_id')
            ->get();

        $cutoff = \Carbon\Carbon::parse($payroll->cutoff_start)->format('F d')
            . ' - '
            . \Carbon\Carbon::parse($payroll->cutoff_end)->format('F d, Y');

        $mpdf = new \Mpdf\Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'margin_left'   => 5,
            'margin_right'  => 5,
            'margin_top'    => 5,
            'margin_bottom' => 5,
        ]);

        $html = view('payroll.payslip-batch', [
            'payroll' => $payroll,
            'items'   => $items,
            'branch'  => $branch,
            'cutoff'  => $cutoff,
            'roles' => User::roles(),
        ])->render();

        $mpdf->WriteHTML($html);

        return response($mpdf->Output("payslips-payroll-{$payroll->id}.pdf", 'S'))
            ->header('Content-Type', 'application/pdf');
    }

    public function exportExcel(Payroll $payroll)
    {
        $payroll->load(['items.earnings', 'items.deductions', 'items.employee']);

        $cutoff = \Carbon\Carbon::parse($payroll->cutoff_start)->format('Y-m-d')
            . ' - ' . \Carbon\Carbon::parse($payroll->cutoff_end)->format('Y-m-d');

        $filename = "payroll_{$payroll->id}_{$cutoff}.xlsx";

        return Excel::download(new PayrollExport($payroll), $filename);
    }

    /**
     * Import a payroll Excel file (the one downloaded from this page) and apply
     * the Earnings / Deductions values back onto the payroll, then recompute
     * net pay for every employee automatically.
     */
    public function importExcel(Request $request, Payroll $payroll)
    {
        // Accept any file (the user may pick any type in the file dialog);
        // the actual Excel readability is validated below.
        $request->validate([
            'file' => ['required', 'file', 'max:20480'],
        ]);

        $file = $request->file('file');

        try {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getRealPath());
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded file could not be read as an Excel file. Please upload the Excel file downloaded from this page.',
            ]);
        }

        $payroll->load(['items.employee', 'items.earnings', 'items.deductions']);

        // Look up payroll items by employee code (column A of each sheet).
        $itemsByCode = [];
        foreach ($payroll->items as $item) {
            $code = strtolower(trim((string) ($item->employee?->employee_code ?? '')));
            if ($code !== '') {
                $itemsByCode[$code] = $item;
            }
        }

        // Case-insensitive type-name maps so header variations still match.
        $earningTypeMap = [];
        foreach (EarningType::all() as $type) {
            $earningTypeMap[strtolower(trim($type->name))] = $type->name;
        }
        $deductionTypeMap = [];
        foreach (DeductionType::all() as $type) {
            $deductionTypeMap[strtolower(trim($type->name))] = $type->name;
        }

        $sheetConfigs = [
            [
                'keyword'   => 'earning',
                'map'       => $earningTypeMap,
                'model'     => PayrollEarning::class,
                'typeField' => 'earning_type',
            ],
            [
                'keyword'   => 'deduction',
                'map'       => $deductionTypeMap,
                'model'     => PayrollDeduction::class,
                'typeField' => 'deduction_type',
            ],
        ];

        $summary = ['employees' => 0, 'earnings' => 0, 'deductions' => 0];
        $matchedSheets = 0;

        DB::beginTransaction();

        try {
            foreach ($spreadsheet->getAllSheets() as $sheet) {
                $title = strtolower(trim($sheet->getTitle()));

                foreach ($sheetConfigs as $config) {
                    if (strpos($title, $config['keyword']) === false) {
                        continue;
                    }
                    $matchedSheets++;

                    // Rows keyed by Excel column letter (A, B, C, ...).
                    $rows = $sheet->toArray(null, true, true, true);
                    if (count($rows) < 2) {
                        continue;
                    }

                    $header = array_shift($rows);

                    // Map header columns to earning/deduction type names.
                    $typeColumns = [];
                    foreach ($header as $colLetter => $label) {
                        $label = strtolower(trim((string) $label));
                        if ($label === '' || in_array($label, ['employee code', 'employee name', 'total'], true)) {
                            continue;
                        }
                        $typeColumns[$colLetter] = $config['map'][$label] ?? trim((string) $header[$colLetter]);
                    }

                    foreach ($rows as $row) {
                        $code = strtolower(trim((string) ($row['A'] ?? '')));
                        if ($code === '' || !isset($itemsByCode[$code])) {
                            continue;
                        }

                        $item = $itemsByCode[$code];
                        $itemChanged = false;

                        foreach ($typeColumns as $colLetter => $type) {
                            // Strip thousand separators / currency symbols, keep digits.
                            $raw = preg_replace('/[^0-9.\-]/', '', (string) ($row[$colLetter] ?? '0'));
                            $amount = (float) ($raw === '' ? 0 : $raw);

                            if ($amount > 0) {
                                $config['model']::updateOrCreate(
                                    [
                                        'payroll_item_id' => $item->id,
                                        $config['typeField'] => $type,
                                    ],
                                    ['amount' => $amount]
                                );
                                $summary[$config['keyword'] === 'earning' ? 'earnings' : 'deductions']++;
                                $itemChanged = true;
                            } else {
                                // Amount cleared to 0/blank => remove the row.
                                // One model at a time so each removed line is audited.
                                $lines = $config['model']::where('payroll_item_id', $item->id)
                                    ->where($config['typeField'], $type)
                                    ->get();
                                $lines->each(fn ($line) => $line->delete());
                                $deleted = $lines->count();
                                if ($deleted) {
                                    $itemChanged = true;
                                }
                            }
                        }

                        if ($itemChanged) {
                            $summary['employees']++;
                        }
                    }
                }
            }

            if ($matchedSheets === 0) {
                DB::rollBack();
                throw ValidationException::withMessages([
                    'file' => 'This file does not look like a payroll export (no Earnings or Deductions sheets found). Please upload the Excel file downloaded from this page.',
                ]);
            }

            // Recompute totals and net pay for every payroll item so the stored
            // values always match the imported earnings/deductions.
            foreach ($payroll->items as $item) {
                $item->refresh();

                $totalEarnings   = (float) $item->earnings()->sum('amount');
                $totalDeductions = (float) $item->deductions()->sum('amount');

                $item->total_deductions = $totalDeductions;
                $item->net_pay          = (float) $item->gross_pay + $totalEarnings - $totalDeductions;
                $item->save();
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return response()->json([
            'message' => 'Payroll Excel imported successfully. Earnings, deductions and net pay have been updated.',
            'summary' => $summary,
        ]);
    }
}