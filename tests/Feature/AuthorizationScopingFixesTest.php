<?php

namespace Tests\Feature;

use App\Livewire\Contract\ContractCreate;
use App\Livewire\Employee\EmployeeProfile;
use App\Livewire\Position\PositionsModule;
use App\Livewire\ProgramManagement\Center\CentersModule;
use App\Models\LeaveRequest;
use App\Policies\ContractPolicy;
use App\Policies\LeaveRequestPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesContractFixtures;
use Tests\TestCase;

/**
 * Regression tests for the four authorization-scoping fixes:
 *
 *   1. LeaveRequestPolicy::isHr() uses activeRoleIs() not str_starts_with()
 *   2. EmployeeProfile::$canEdit mirrors the policy (employees.update required)
 *   3. viewAny gate is called on the Centers and Positions module pages
 *   4. ContractPolicy::create + its Gate::authorize call in ContractCreate
 *
 * Note: HR-SYR is an administrator_role (config/access-control.php) and bypasses
 * all hasActivePermission() checks. Tests that need a user WITHOUT a permission
 * must use HR-ALP or another non-administrator role.
 */
class AuthorizationScopingFixesTest extends TestCase
{
    use CreatesContractFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->syr = $this->makeCity('SYR', '000');
        $this->alp = $this->makeCity('ALP', '001');

        // Ensure permissions exist in the DB (Spatie throws if they don't)
        foreach ([
            'leaves.view', 'leaves.update', 'leaves.decide',
            'employees.view', 'employees.update',
            'positions.view', 'centers.view',
            'contracts.view', 'contracts.create',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
    }

    // ── Fix 1: LeaveRequestPolicy::isHr() uses activeRoleIs() ───────────────
    // Tested via PHP reflection so no LeaveRequest DB row is needed.

    public function test_leave_policy_is_hr_accepts_all_hr_city_variants(): void
    {
        $isHr = new ReflectionMethod(LeaveRequestPolicy::class, 'isHr');
        $policy = new LeaveRequestPolicy;

        foreach (['HR-SYR', 'HR-ALP', 'HR-HMS', 'super-admin'] as $role) {
            $user = $this->makeUser($this->syr, $role);
            $this->assertTrue(
                $isHr->invoke($policy, $user),
                "{$role} should be recognized as HR by isHr()",
            );
        }
    }

    public function test_leave_policy_is_hr_rejects_non_hr_roles(): void
    {
        $isHr = new ReflectionMethod(LeaveRequestPolicy::class, 'isHr');
        $policy = new LeaveRequestPolicy;

        foreach (['manager', 'employee', 'general-manager'] as $role) {
            $user = $this->makeUser($this->syr, $role);
            $this->assertFalse(
                $isHr->invoke($policy, $user),
                "{$role} should NOT pass isHr()",
            );
        }
    }

    // ── Fix 2: EmployeeProfile::$canEdit requires employees.update ──────────

    public function test_employee_profile_can_edit_false_without_employees_update(): void
    {
        // HR-ALP (not an administrator_role) in ALP viewing an ALP employee.
        // City scope is fine, but no employees.update → canEdit = false.
        $employee = $this->makeEmployee($this->alp, 'profile-target-'.uniqid());
        $hr = $this->makeUser($this->alp, 'HR-ALP'); // no employees.update

        Livewire::withoutLazyLoading()
            ->actingAs($hr)
            ->test(EmployeeProfile::class, ['employee' => $employee])
            ->assertSet('canEdit', false);
    }

    public function test_employee_profile_can_edit_true_with_employees_update(): void
    {
        $employee = $this->makeEmployee($this->alp, 'profile-target2-'.uniqid());
        $hr = $this->makeUser($this->alp, 'HR-ALP', ['employees.update']);

        Livewire::withoutLazyLoading()
            ->actingAs($hr)
            ->test(EmployeeProfile::class, ['employee' => $employee])
            ->assertSet('canEdit', true);
    }

    public function test_employee_profile_can_edit_false_for_different_city(): void
    {
        // Employee is in SYR; HR-ALP has employees.update but only for ALP.
        $employee = $this->makeEmployee($this->syr, 'profile-target3-'.uniqid());
        $hr = $this->makeUser($this->alp, 'HR-ALP', ['employees.update']);

        Livewire::withoutLazyLoading()
            ->actingAs($hr)
            ->test(EmployeeProfile::class, ['employee' => $employee])
            ->assertSet('canEdit', false);
    }

    // ── Fix 3: viewAny gates on Centers and Positions pages ─────────────────

    public function test_centers_module_blocked_without_view_permission(): void
    {
        $user = $this->makeUser($this->alp, 'HR-ALP'); // no centers.view

        Livewire::actingAs($user)
            ->test(CentersModule::class)
            ->assertForbidden();
    }

    public function test_centers_module_allowed_with_view_permission(): void
    {
        $user = $this->makeUser($this->alp, 'HR-ALP', ['centers.view']);

        Livewire::actingAs($user)
            ->test(CentersModule::class)
            ->assertOk();
    }

    public function test_positions_module_blocked_without_view_permission(): void
    {
        $user = $this->makeUser($this->alp, 'HR-ALP'); // no positions.view

        Livewire::actingAs($user)
            ->test(PositionsModule::class)
            ->assertForbidden();
    }

    public function test_positions_module_allowed_with_view_permission(): void
    {
        $user = $this->makeUser($this->alp, 'HR-ALP', ['positions.view']);

        Livewire::actingAs($user)
            ->test(PositionsModule::class)
            ->assertOk();
    }

    // ── Fix 4: ContractPolicy::create + city scope in ContractCreate ─────────

    public function test_contract_policy_create_requires_permission(): void
    {
        $policy = new ContractPolicy;
        $user = $this->makeUser($this->alp, 'HR-ALP'); // no contracts.create

        $this->assertFalse($policy->create($user, $this->alp->id));
    }

    public function test_contract_policy_create_allowed_in_own_city(): void
    {
        $policy = new ContractPolicy;
        $user = $this->makeUser($this->alp, 'HR-ALP', ['contracts.create']);

        $this->assertTrue($policy->create($user, $this->alp->id));
    }

    public function test_contract_policy_create_blocked_for_out_of_scope_city(): void
    {
        $policy = new ContractPolicy;
        $user = $this->makeUser($this->alp, 'HR-ALP', ['contracts.create']);

        // HR-ALP only has access to ALP city; SYR should be blocked
        $this->assertFalse($policy->create($user, $this->syr->id));
    }

    public function test_contract_policy_create_allowed_with_null_city(): void
    {
        $policy = new ContractPolicy;
        $user = $this->makeUser($this->alp, 'HR-ALP', ['contracts.create']);

        // null cityId means city not yet set — policy passes (city checked later)
        $this->assertTrue($policy->create($user, null));
    }

    public function test_contract_create_component_blocked_for_out_of_scope_city(): void
    {
        // HR-ALP has the create permission but cannot create contracts in SYR.
        // The gate runs right after applyComposerPayload() reads cityId, so
        // passing only the city is enough to exercise the new guard.
        $hr = $this->makeUser($this->alp, 'HR-ALP', ['contracts.create', 'contracts.view']);

        Livewire::actingAs($hr)
            ->test(ContractCreate::class)
            ->call('submit', ['cityId' => $this->syr->id])
            ->assertForbidden();
    }
}
