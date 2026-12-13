<?php

namespace Tests\Feature;

use App\Models\DeductionType;
use App\Models\Employee;
use App\Models\EmployeeDeductionTemplate;
use App\Models\EmploymentDetail;
use App\Models\Payroll;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PayrollDeductionTemplateTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function employeeWithTemplate(float $dailyRate = 800): array
    {
        $employee = Employee::create([
            'employee_code' => 'TEST-' . uniqid(),
            'first_name'    => 'Test',
            'last_name'     => 'Employee' . uniqid(),
            'status'        => 'active',
        ]);

        EmploymentDetail::create([
            'employee_id' => $employee->id,
            'position'    => 'Tester',
            'hire_date'   => '2026-01-01',
            'daily_rate'  => $dailyRate,
        ]);

        $sss       = DeductionType::create(['name' => 'SSS ' . uniqid(), 'status' => true]);
        $pagibig   = DeductionType::create(['name' => 'Pag-ibig ' . uniqid(), 'status' => true]);
        $philhealth = DeductionType::create(['name' => 'PhilHealth ' . uniqid(), 'status' => true]);

        $template = EmployeeDeductionTemplate::create(['employee_id' => $employee->id]);

        $template->details()->createMany([
            ['deduction_type_id' => $sss->id, 'cutoff' => '15th', 'default_value' => 500],
            ['deduction_type_id' => $pagibig->id, 'cutoff' => '15th', 'default_value' => 200],
            ['deduction_type_id' => $sss->id, 'cutoff' => '30th', 'default_value' => 500],
            ['deduction_type_id' => $philhealth->id, 'cutoff' => '30th', 'default_value' => 490.75],
        ]);

        return [$employee, $sss, $pagibig, $philhealth];
    }

    private function postPayroll(string $endDate, Employee $employee): Payroll
    {
        $this->actingAs($this->admin())
            ->post('/admin/payroll/post_payroll', [
                'start_date' => '2026-11-26',
                'end_date'   => $endDate,
                'employees'  => [[
                    'id'             => $employee->id,
                    'total_days'     => 1,
                    'total_hours'    => 8,
                    'overtime_hours' => 0,
                    'total_earnings' => 1000,
                    'total_late'     => 60,
                ]],
            ])
            ->assertOk();

        return Payroll::latest('id')->firstOrFail();
    }

    public function test_posting_payroll_applies_15th_cutoff_template_deductions(): void
    {
        [$employee, $sss, $pagibig] = $this->employeeWithTemplate();

        $payroll = $this->postPayroll('2026-12-10', $employee);
        $item = $payroll->items()->where('employee_id', $employee->id)->firstOrFail();

        // 60 minutes late at 800/day = 100/hr => PHP 100 tardiness.
        $this->assertDatabaseHas('payroll_deductions', [
            'payroll_item_id' => $item->id,
            'deduction_type'  => $sss->name,
            'amount'          => 500,
        ]);
        $this->assertDatabaseHas('payroll_deductions', [
            'payroll_item_id' => $item->id,
            'deduction_type'  => $pagibig->name,
            'amount'          => 200,
        ]);
        $this->assertDatabaseHas('payroll_deductions', [
            'payroll_item_id' => $item->id,
            'deduction_type'  => 'Tardiness',
            'amount'          => 100,
        ]);

        $this->assertEquals(800, (float) $item->fresh()->total_deductions);
        $this->assertEquals(200, (float) $item->fresh()->net_pay);
    }

    public function test_posting_payroll_applies_30th_cutoff_template_deductions(): void
    {
        [$employee, $sss, , $philhealth] = $this->employeeWithTemplate();

        $payroll = $this->postPayroll('2026-12-25', $employee);
        $item = $payroll->items()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertDatabaseHas('payroll_deductions', [
            'payroll_item_id' => $item->id,
            'deduction_type'  => $sss->name,
            'amount'          => 500,
        ]);
        $this->assertDatabaseHas('payroll_deductions', [
            'payroll_item_id' => $item->id,
            'deduction_type'  => $philhealth->name,
            'amount'          => 490.75,
        ]);

        // 500 + 490.75 + 100 tardiness
        $this->assertEquals(1090.75, (float) $item->fresh()->total_deductions);
        $this->assertEquals(-90.75, (float) $item->fresh()->net_pay);
    }

    public function test_posting_payroll_without_template_still_applies_tardiness(): void
    {
        $employee = Employee::create([
            'employee_code' => 'TEST-' . uniqid(),
            'first_name'    => 'No',
            'last_name'     => 'Template' . uniqid(),
            'status'        => 'active',
        ]);
        EmploymentDetail::create([
            'employee_id' => $employee->id,
            'position'    => 'Tester',
            'hire_date'   => '2026-01-01',
            'daily_rate'  => 800,
        ]);

        $payroll = $this->postPayroll('2026-12-10', $employee);
        $item = $payroll->items()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertDatabaseHas('payroll_deductions', [
            'payroll_item_id' => $item->id,
            'deduction_type'  => 'Tardiness',
            'amount'          => 100,
        ]);
        $this->assertEquals(100, (float) $item->fresh()->total_deductions);
        $this->assertEquals(900, (float) $item->fresh()->net_pay);
    }
}
