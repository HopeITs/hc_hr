<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * M7 replaced endorsements with the automatic selection, so the permission
 * that allowed casting one no longer guards anything. The endorsement rows
 * themselves are kept as history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Permission::query()->where('name', 'recruitment-applicants.endorse')->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Not restored: nothing checks it any more.
    }
};
