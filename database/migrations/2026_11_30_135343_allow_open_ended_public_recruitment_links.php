<?php

use App\Models\JobPostVersion;
use App\Services\RecruitmentJobPostService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('public_recruitment_links', 'follows_campaign_end')) {
            Schema::table('public_recruitment_links', function (Blueprint $table): void {
                $table->dateTime('expires_at')->nullable()->change();
                $table->boolean('follows_campaign_end')->default(false);
            });
        }

        $posts = app(RecruitmentJobPostService::class);
        JobPostVersion::query()->where('status', 'published')->with('jobPost.campaign')->eachById(function (JobPostVersion $version) use ($posts): void {
            $payload = $version->public_payload_json ?? [];
            if (isset($payload['context'])) {
                return;
            }
            $payload['context'] = $posts->announcementContext($version->jobPost->campaign, [
                'city' => mb_strtoupper(trim($payload['city'] ?? '')),
                'program' => mb_strtoupper(trim($payload['program'] ?? '')),
            ]);
            $version->updateQuietly(['public_payload_json' => $payload]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Restore the previous 30-day link policy when rolling back an open-ended link.
        Illuminate\Support\Facades\DB::table('public_recruitment_links')->whereNull('expires_at')->update(['expires_at' => now()->addDays(30)->endOfDay()]);
        Schema::table('public_recruitment_links', function (Blueprint $table): void {
            $table->dateTime('expires_at')->nullable(false)->change();
            $table->dropColumn('follows_campaign_end');
        });
    }
};
