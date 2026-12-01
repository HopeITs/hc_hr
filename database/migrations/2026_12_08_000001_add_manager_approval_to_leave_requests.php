<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * T1: an exceptional December leave needs the direct manager AND HR. The
     * manager's approval is recorded here while the request stays pending
     * (nothing deducted); HR's decision then sets status, approved_by and
     * approved_at as for any other request.
     */
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->timestamp('manager_approved_at')->nullable()->after('decided_on_behalf_of');
            $table->unsignedBigInteger('manager_approved_by')->nullable()->after('manager_approved_at');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn(['manager_approved_at', 'manager_approved_by']);
        });
    }
};
