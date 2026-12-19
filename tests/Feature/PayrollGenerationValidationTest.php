<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmploymentDetail;
use App\Models\Payroll;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PayrollGenerationValidationTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function employee(string $lastName, ?float $dailyRate = 800): Employee
    {
        $employee = Employee::create([
            'employee_code' => 'TEST-' . uniqid(),
            'first_name'    => 'Test',
            'last_name'     => $lastName,
            'status'        => 'active',
        ]);

        EmploymentDetail::create([
            'employee_id' => $employee->id,
            'position'    => 'Tester',
            'hire_date'   => '2026-01-01',
            'daily_rate'  => $dailyRate,
        ]);

        return $employee;
    }

    private function postPayroll(Employee $employee, array $overrides = [])
    {
        return $this->actingAs($this->admin())
            ->postJson('/admin/payroll/post_payroll', [
                'start_date' => '2026-11-26',
                'end_date'   => '2026-12-10',
                'employees'  => [array_merge([
                    'id'             => $employee->id,
                    'total_days'     => 1,
                    'total_hours'    => 8,
                    'overtime_hours' => 0,
                    'total_earnings' => 1000,
                    'total_late'     => 0,
                ], $overrides)],
            ]);
    }

    public function test_payroll_summary_sorts_employees_by_last_name_and_flags_missing_daily_rate(): void
    {
        $zulu = $this->employee('Zulu');
        $mike = $this->employee('Mike');
        $alpha = $this->employee('Alpha', null);

        $response = $this->actingAs($this->admin())
            ->getJson('/admin/payroll/summary?start_date=2026-12-01&end_date=2026-12-15&branch_id=all')
            ->assertOk();

        $rows = collect($response->json());
        $position = fn (Employee $employee) => $rows->search(fn ($row) => $row['id'] === $employee->id);

        $this->assertLessThan($position($mike), $position($alpha));
        $this->assertLessThan($position($zulu), $position($mike));

        $alphaRow = $rows->firstWhere('id', $alpha->id);
        $zuluRow = $rows->firstWhere('id', $zulu->id);

        $this->assertFalse($alphaRow['has_daily_rate']);
        $this->assertTrue($zuluRow['has_daily_rate']);
    }

    public function test_posting_payroll_rejects_selected_employee_without_daily_rate(): void
    {
        $employee = $this->employee('No Rate', null);

        $this->postPayroll($employee)
            ->assertStatus(422)
            ->assertJsonPath('message', 'The following employees have no daily rate in employment details, define first and regenerate this payroll.');

        $this->assertDatabaseMissing('payroll_items', ['employee_id' => $employee->id]);
    }

    public function test_posting_payroll_rejects_selected_employee_with_zero_computed_pay(): void
    {
        $employee = $this->employee('No Attendance');

        $this->postPayroll($employee, [
            'total_days'     => 0,
            'total_hours'    => 0,
            'total_earnings' => 0,
        ])->assertStatus(422);

        $this->assertDatabaseMissing('payroll_items', ['employee_id' => $employee->id]);
    }

    public function test_payroll_index_lists_newest_payrolls_first(): void
    {
        $older = Payroll::create([
            'cutoff_start' => '2099-03-01',
            'cutoff_end'   => '2099-03-10',
            'status'       => 'posted',
        ]);
        $newer = Payroll::create([
            'cutoff_start' => '2099-01-01',
            'cutoff_end'   => '2099-01-10',
            'status'       => 'posted',
        ]);

        $older->forceFill(['created_at' => '2099-01-10 00:00:00'])->save();
        $newer->forceFill(['created_at' => '2099-02-10 00:00:00'])->save();

        $this->actingAs($this->admin())
            ->get('/admin/payroll/list')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Payrolls/PayrollIndex')
                ->where('payrolls.0.id', $newer->id)
                ->where('payrolls.1.id', $older->id));
    }
}
