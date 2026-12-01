<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * The manager who requested a position sees the pay of its job offer once the
 * offer was sent to the candidate (RecruitmentJobOfferPolicy::viewSalary): the
 * policy has always had the path, but the permission it needs was held by no
 * role, so the manager read every term of the offer except the figure he
 * himself had proposed (hiring run P5, 2026-11-27).
 *
 * Only this one permission is added to the manager role, so grants and
 * removals made from Access Management stay as they are.
 */
return new class extends Migration
{
    private const NAME = 'recruitment-applicants.view-offer-salary';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate(self::NAME, 'web');

        Role::query()->where('name', 'manager')->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left in place: a role may have been given it from Access Management.
    }
};
