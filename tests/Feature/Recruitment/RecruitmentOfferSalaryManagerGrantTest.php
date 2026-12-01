<?php

namespace Tests\Feature\Recruitment;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The manager who requested a position sees the pay of its sent offer: the
 * policy had the path, but no role held the permission (hiring run P5,
 * 2026-11-27). The scope stays the policy's: see RecruitmentJobOfferTest.
 */
class RecruitmentOfferSalaryManagerGrantTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSION = 'recruitment-applicants.view-offer-salary';

    public function test_a_new_manager_role_arrives_with_the_permission(): void
    {
        $role = Role::query()->firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);

        $this->assertTrue($role->fresh()->hasPermissionTo(self::PERMISSION));
    }

    public function test_the_migration_grants_it_to_an_existing_manager_role_and_to_no_other(): void
    {
        $manager = Role::query()->firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $employee = Role::query()->firstOrCreate(['name' => 'employee', 'guard_name' => 'web']);
        $manager->revokePermissionTo(self::PERMISSION);
        $employee->revokePermissionTo(self::PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->migration()->up();

        $this->assertTrue($manager->fresh()->hasPermissionTo(self::PERMISSION));
        $this->assertFalse($employee->fresh()->hasPermissionTo(self::PERMISSION));
        $this->assertSame(1, Permission::query()->where('name', self::PERMISSION)->count());
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_06_000001_grant_offer_salary_view_to_managers.php');
    }
}
