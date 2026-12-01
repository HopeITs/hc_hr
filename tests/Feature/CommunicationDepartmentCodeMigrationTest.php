<?php

namespace Tests\Feature;

use App\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** The Communication department's code becomes "CT", in place. */
class CommunicationDepartmentCodeMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_comm_becomes_ct_in_place_and_back(): void
    {
        $department = Department::query()->forceCreate(['name' => 'Communication', 'code' => 'Comm']);

        $this->migration()->up();
        $this->assertSame('CT', $department->fresh()->code);
        $this->assertSame($department->id, Department::query()->where('code', 'CT')->value('id'));

        $this->migration()->down();
        $this->assertSame('Comm', $department->fresh()->code);
    }

    public function test_nothing_happens_when_already_ct_or_absent(): void
    {
        $this->migration()->up();
        $this->assertFalse(Department::query()->where('code', 'CT')->exists());

        $ct = Department::query()->forceCreate(['name' => 'Communication', 'code' => 'CT']);
        $this->migration()->up();
        $this->assertSame('CT', $ct->fresh()->code);
    }

    public function test_both_codes_present_is_refused_and_changes_nothing(): void
    {
        $comm = Department::query()->forceCreate(['name' => 'Communication', 'code' => 'Comm']);
        Department::query()->forceCreate(['name' => 'Communication team', 'code' => 'CT']);

        try {
            $this->migration()->up();
            $this->fail('Expected a refusal.');
        } catch (RuntimeException) {
            $this->assertSame('Comm', $comm->fresh()->code);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_09_000001_rename_communication_department_code.php');
    }
}
