<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * recruitment-applicants.endorse was added in 2026_10_01_000004 for the
 * endorsement shortlist feature. M7 (automatic hiring selection) retired the
 * endorsement flow entirely and removed the permission from the catalog
 * (config/access-control.php). This migration removes it from the database so
 * the catalog and the permissions table stay in sync. Deleting the row also
 * removes all role_has_permissions and model_has_permissions entries via cascade.
 */
return new class extends Migration
{
    private const PERMISSION = 'recruitment-applicants.endorse';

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
     * Recreates the permission row only. The role grants from the original
     * migration are not restored: on 2026-12-12 the endorsement feature was
     * already retired and no role relied on the permission for active work.
     */
    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate(self::PERMISSION, 'web');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
