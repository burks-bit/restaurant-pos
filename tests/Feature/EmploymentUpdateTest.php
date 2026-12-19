<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmploymentDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class EmploymentUpdateTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_employment_can_be_updated_with_existing_position_department_and_null_rate(): void
    {
        $employee = Employee::create([
            'employee_code' => 'TEST-' . uniqid(),
            'first_name'    => 'Test',
            'last_name'     => 'Employee',
            'status'        => 'active',
        ]);

        $employment = EmploymentDetail::create([
            'employee_id' => $employee->id,
            'position'    => 'Kitchen Helper',
            'department'  => '',
            'hire_date'   => '2026-11-13',
            'salary'      => null,
            'daily_rate'  => null,
        ]);

        $response = $this->actingAs($this->admin())
            ->put("/admin/employees/{$employee->id}/employment/{$employment->id}/update", [
                'position'    => 'Kitchen Helper',
                'department'  => '',
                'hire_date'   => '2026-11-13',
                'salary'      => '',
                'daily_rate'  => '',
            ]);

        $response->assertSessionMissing('error');

        $this->assertDatabaseHas('employment_details', [
            'id'          => $employment->id,
            'position'    => 'Kitchen Helper',
            'department'  => null,
            'hire_date'   => '2026-11-13',
            'daily_rate'  => null,
        ]);
    }
}
