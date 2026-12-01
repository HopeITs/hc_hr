<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * recruitment-requests.approve-finance identified the organization's single
 * financial approver. The financial approval step was retired
 * (2026_12_06_000001), so the permission grants nothing any more and is
 * removed rather than left in Access Management as a switch that does nothing.
 * Deleting it also removes its rows in model_has_permissions and
 * role_has_permissions (cascade).
 */
return new class extends Migration
{
    private const PERMISSION = 'recruitment-requests.approve-finance';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::query()
            ->where('name', self::PERMISSION)
            ->where('guard_name', 'web')
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Recreates the permission only. Nobody's grant comes back: on 2026-12-01
     * no user held it (the finance approver was found from the Senior
     * Financial Manager position), so there was nothing to keep.
     */
    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate(self::PERMISSION, 'web');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
