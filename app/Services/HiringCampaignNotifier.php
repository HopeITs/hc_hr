<?php

namespace App\Services;

use App\Models\HiringCampaign;
use App\Models\PublicRecruitmentLink;
use App\Models\User;
use App\Notifications\RecruitmentRestrictedCampaignLaunched;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sends campaign launch notices without risking the launch itself. */
class HiringCampaignNotifier
{
    public function notifyLaunched(HiringCampaign $campaign): void
    {
        $request = $campaign->vacancy?->createdFromRequest;
        $requester = $request?->actualRequester ?? $request?->requester;
        $position = $request?->actualRequesterPosition ?? $requester?->profile?->latestActiveContract()?->position;
        $managers = $position?->directManager?->activeContracts ?? collect();
        if ($campaign->isInternal() || $campaign->isInvitationOnly()) {
            $managers = $managers->concat($campaign->vacancy?->position?->directManager?->activeContracts ?? []);
        }

        $recipients = $managers->pluck('employee')->filter(fn ($employee) => $employee?->is_active)
            ->pluck('account')->push($requester)->filter();
        $link = $campaign->publicLinks()->where('status', PublicRecruitmentLink::STATUS_ACTIVE)->unexpired()->latest('id')->first();
        $url = $link?->shareUrl() ?? route('recruitment.campaigns.show', ['campaignId' => $campaign->id]);

        $hrSyriaUsers = User::broadcastRecipientsQuery()
            ->whereHas('roles', fn ($roles) => $roles->where('name', 'HR-SYR'))
            ->get();

        $recipients
            ->merge($hrSyriaUsers)
            ->unique(fn (User $user): int => (int) $user->getKey())
            ->each(function (User $user) use ($campaign, $url): void {
                try {
                    $user->notify(new RecruitmentRestrictedCampaignLaunched($campaign, $url));
                } catch (Throwable $exception) {
                    Log::warning('A campaign launch notification could not be sent.', [
                        'campaign_id' => $campaign->getKey(),
                        'user_id' => $user->getKey(),
                        'exception' => $exception->getMessage(),
                    ]);
                }
            });
    }
}
