<?php

namespace Tests\Feature\Recruitment;

use App\Notifications\RecruitmentApprovalUnwound;
use App\Services\RecruitmentApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsWorkflowFixtures;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * An approver sending a request back unwinds decisions other people already
 * made, which those people should hear about from the system rather than by
 * noticing later.
 */
class RecruitmentApprovalUnwoundTest extends TestCase
{
    use BuildsWorkflowFixtures, CreatesHrFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    /**
     * Sending a request back tells everybody who already approved it.
     *
     * They approved what it said at the time. Somebody further down has sent
     * it to be rewritten, and finding that out only when it lands in front of
     * them again would mean the record moved under them in silence.
     */
    public function test_earlier_approvers_hear_that_the_request_is_being_rewritten(): void
    {
        Notification::fake();

        ['instance' => $instance, 'manager' => $manager, 'hr' => $hr] = $this->workflow();
        $approvals = app(RecruitmentApprovalService::class);

        $approvals->approve($manager, $this->stepAt($instance, 1), 1);

        // Governorate HR, next in line, sends it back.
        $approvals->requestChanges($hr, $this->stepAt($instance, 2), 1, 'The salary is wrong.', ['salary_amount']);

        // The manager approved already and hears that it is changing.
        Notification::assertSentTo($manager, RecruitmentApprovalUnwound::class);

        // The person who asked already knows; telling them would be noise.
        Notification::assertNotSentTo($hr, RecruitmentApprovalUnwound::class);
    }

    /** Nobody has approved yet, so there is nobody to unwind. */
    public function test_the_first_approver_sending_it_back_tells_no_earlier_approver(): void
    {
        Notification::fake();

        ['instance' => $instance, 'manager' => $manager] = $this->workflow();

        app(RecruitmentApprovalService::class)
            ->requestChanges($manager, $this->stepAt($instance, 1), 1, 'State the hours.', ['weekly_hours']);

        Notification::assertNothingSentTo($manager, RecruitmentApprovalUnwound::class);
    }

    private function stepAt($instance, int $order)
    {
        return $instance->steps()
            ->whereHas('workflowStep', fn ($query) => $query->where('step_order', $order))
            ->with(['workflowStep', 'workflowInstance.requestVersion'])
            ->sole();
    }
}
