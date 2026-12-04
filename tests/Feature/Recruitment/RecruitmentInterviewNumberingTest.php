<?php

namespace Tests\Feature\Recruitment;

use App\Livewire\Recruitment\Applicants\ApplicationInterviews;
use App\Livewire\Recruitment\Interviews\Form;
use App\Livewire\Recruitment\Interviews\Show;
use App\Models\City;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentInterview;
use App\Models\User;
use App\Services\RecruitmentInterviewSchedulingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use LogicException;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use ReflectionMethod;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * Interviews are numbered per application (Interview 1, 2, 3 …), the number
 * fixed at creation, and carry an optional objective instead of a type.
 */
class RecruitmentInterviewNumberingTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private City $homs;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00', 'Europe/Istanbul'));
        app()->setLocale('en');

        $this->homs = $this->makeCity('HMS', '002');
        $this->hr = $this->makeUser($this->homs, 'HR-HMS', [
            'recruitment-campaigns.view',
            ...array_map(fn (string $action): string => "recruitment-applicants.{$action}", config('access-control.groups.recruitment-applicants')),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** [1] [2] */
    public function test_interviews_of_an_application_are_numbered_one_two_three(): void
    {
        $application = $this->shortlisted();

        $first = $this->schedule($application, ['startsAt' => '2026-10-08T10:00']);
        $second = $this->schedule($application->fresh(), ['startsAt' => '2026-10-09T10:00']);

        $this->assertSame(1, $first->interview_number);
        $this->assertSame(2, $second->interview_number);
        $this->assertSame('Interview 2 · HR evaluation', $second->title());
    }

    /** [3] */
    public function test_another_application_starts_again_at_one(): void
    {
        $this->schedule($this->shortlisted('Candidate One'));
        $this->schedule($this->shortlisted('Candidate One')->fresh(), ['startsAt' => '2026-10-09T10:00']);

        $other = $this->schedule($this->shortlisted('Candidate Two'), ['startsAt' => '2026-10-10T10:00']);

        $this->assertSame(1, $other->interview_number);
    }

    /** [4] The migration numbers existing interviews by creation order within each application and maps the old type. */
    public function test_historical_interviews_are_numbered_in_creation_order(): void
    {
        $a = $this->shortlisted('Candidate A');
        $b = $this->shortlisted('Candidate B');
        // Inserted out of date order and interleaved between applications; placeholder numbers stand in for the NULLs.
        $a1 = $this->legacyRow($a, 'hr', '2026-09-20 10:00:00', 90);
        $b1 = $this->legacyRow($b, 'technical', '2026-09-01 10:00:00', 91);
        $a2 = $this->legacyRow($a, 'final', '2026-09-10 10:00:00', 92);
        $a3 = $this->legacyRow($a, 'lunch', '2026-09-25 10:00:00', 93);

        $migration = require database_path('migrations/2026_12_12_000000_number_recruitment_interviews.php');
        (new ReflectionMethod($migration, 'backfill'))->invoke($migration);

        $rows = DB::table('recruitment_interviews')->get()->keyBy('id');
        $this->assertSame([1, 2, 3], [(int) $rows[$a1]->interview_number, (int) $rows[$a2]->interview_number, (int) $rows[$a3]->interview_number]);
        $this->assertSame(1, (int) $rows[$b1]->interview_number);
        $this->assertSame(['hr_evaluation', 'final_interview', null, 'technical_assessment'], [$rows[$a1]->objective, $rows[$a2]->objective, $rows[$a3]->objective, $rows[$b1]->objective]);
        // The old type is kept as it was, unknown values included.
        $this->assertSame(['hr', 'final', 'lunch'], [$rows[$a1]->interview_type, $rows[$a2]->interview_type, $rows[$a3]->interview_type]);

        // A new interview continues after them.
        $this->assertSame(4, $this->schedule($a->fresh(), ['startsAt' => '2026-10-12T10:00'])->interview_number);
    }

    /** [5] */
    public function test_a_reschedule_keeps_the_number(): void
    {
        $application = $this->shortlisted();
        $this->schedule($application);
        $second = $this->schedule($application->fresh(), ['startsAt' => '2026-10-09T10:00', 'objective' => 'technical_assessment']);

        $moved = $this->update($second, ['startsAt' => '2026-10-15T11:00'], 'Panel unavailable');

        $this->assertSame(1, $moved->reschedules()->count());
        $this->assertSame(2, $moved->interview_number);
        $this->assertSame('technical_assessment', $moved->objective);
    }

    /** [6] Through the screen: the objective changes, the number does not. */
    public function test_an_edit_keeps_the_number_and_can_change_the_objective(): void
    {
        $application = $this->shortlisted();
        $this->schedule($application);
        $second = $this->schedule($application->fresh(), ['startsAt' => '2026-10-09T10:00']);
        $this->actingAs($this->hr);

        Livewire::test(Form::class, ['interviewId' => $second->id])
            ->assertSee('Interview 2')
            ->assertSet('objective', 'hr_evaluation')
            ->set('objective', Form::OBJECTIVE_OTHER)
            ->set('objectiveOther', 'Meeting with the program manager')
            ->call('save')
            ->assertHasNoErrors();

        $second->refresh();
        $this->assertSame(2, $second->interview_number);
        $this->assertSame('Meeting with the program manager', $second->objective);

        // The number itself can never be written over.
        $this->expectException(LogicException::class);
        $second->forceFill(['interview_number' => 7])->save();
    }

    /** [7] [8] */
    public function test_cancelling_renumbers_nothing_and_the_next_interview_takes_the_next_number(): void
    {
        $application = $this->shortlisted();
        $first = $this->schedule($application);
        $second = $this->schedule($application->fresh(), ['startsAt' => '2026-10-09T10:00']);
        $third = $this->schedule($application->fresh(), ['startsAt' => '2026-10-10T10:00']);

        $this->service()->cancel($this->hr, $second->fresh(), $second->status, $second->scheduled_at->toIso8601String(), 'candidate_declined', null);

        $this->assertSame([1, 2, 3], [$first->fresh()->interview_number, $second->fresh()->interview_number, $third->fresh()->interview_number]);
        $this->assertSame(4, $this->schedule($application->fresh(), ['startsAt' => '2026-10-12T10:00'])->interview_number);
    }

    /** [9] */
    public function test_the_objective_is_optional(): void
    {
        $application = $this->shortlisted();
        $this->actingAs($this->hr);

        Livewire::test(Form::class, ['applicationId' => $application->id])
            ->assertSee('Interview 1')
            ->assertSet('objective', null)
            // The select sends null for "No objective"; choosing a preset and clearing it must still save.
            ->set('objective', 'hr_evaluation')
            ->set('objective', null)
            // "Other" with nothing written is refused rather than silently saved as none.
            ->set('objective', Form::OBJECTIVE_OTHER)
            ->set('startsAt', '2026-10-08T10:30')
            ->set('locationType', 'in_person')
            ->set('locationValue', 'Homs office')
            ->call('save')
            ->assertHasErrors('objective')
            ->set('objective', null)
            ->call('save')
            ->assertHasNoErrors();

        $interview = RecruitmentInterview::query()->sole();
        $this->assertSame(1, $interview->interview_number);
        $this->assertNull($interview->objective);
        $this->assertNull($interview->interview_type);
        $this->assertSame('Interview 1', $interview->title());
    }

    /** [10] */
    public function test_the_number_and_objective_show_in_the_details_and_the_application_list(): void
    {
        $application = $this->shortlisted();
        $interview = $this->schedule($application, ['objective' => 'salary_discussion']);
        $this->actingAs($this->hr);

        Livewire::test(Show::class, ['interviewId' => $interview->id])
            ->assertSee('Interview 1 · Salary discussion')
            ->assertSeeHtml('data-testid="interview-objective"');

        Livewire::test(ApplicationInterviews::class, ['applicationId' => $application->id])
            ->assertSee('Interview 1 · Salary discussion');
    }

    /** [11] An interview from before the numbering, with its old type and no objective, still opens. */
    public function test_historical_interviews_stay_accessible(): void
    {
        $application = $this->shortlisted();
        $legacy = $this->legacyRow($application, 'hr', '2026-09-20 10:00:00', 1);
        $this->actingAs($this->hr);

        Livewire::test(Show::class, ['interviewId' => $legacy])
            ->assertOk()
            ->assertSee('Interview 1');

        $this->assertSame(2, $this->schedule($application->fresh())->interview_number);
    }

    /** [12] Two schedulings that read the same "next number" cannot both store it. */
    public function test_a_duplicate_number_is_refused_by_the_database(): void
    {
        $application = $this->shortlisted();
        $this->schedule($application);

        // What a second request racing the first would try to write: the number it read before the first committed.
        $this->expectException(QueryException::class);
        RecruitmentInterview::query()->forceCreate([
            'application_id' => $application->id,
            'interview_number' => 1,
            'status' => 'scheduled',
            'scheduled_at' => now()->addDays(5),
            'location_type' => 'online',
            'created_by_user_id' => $this->hr->id,
        ]);
    }

    private function service(): RecruitmentInterviewSchedulingService
    {
        return app(RecruitmentInterviewSchedulingService::class);
    }

    private function shortlisted(string $name = 'Candidate One'): RecruitmentApplication
    {
        $existing = RecruitmentApplication::query()->whereHas('applicant', fn ($q) => $q->where('full_name', $name))->first();
        if ($existing !== null) {
            return $existing;
        }

        $application = $this->applyTo($this->makeCampaignIn($this->homs), $this->makeApplicant($name));
        $this->shortlist($application);

        return $application->fresh();
    }

    private function schedule(RecruitmentApplication $application, array $overrides = []): RecruitmentInterview
    {
        return $this->service()->schedule($this->hr, $application, array_merge([
            'objective' => 'hr_evaluation',
            'startsAt' => '2026-10-08T10:00',
            'duration' => 60,
            'locationType' => 'in_person',
            'locationValue' => 'Homs office',
            'participants' => [],
        ], $overrides), false);
    }

    private function update(RecruitmentInterview $interview, array $overrides, ?string $reason): RecruitmentInterview
    {
        $interview = $interview->fresh();

        return $this->service()->update($this->hr, $interview, $interview->status, $interview->scheduled_at->toIso8601String(), array_merge([
            'startsAt' => $interview->scheduled_at->format('Y-m-d\TH:i'),
            'duration' => 60,
            'locationType' => $interview->location_type,
            'locationValue' => $interview->location_value,
            'participants' => [],
        ], $overrides), $reason, false)->fresh();
    }

    /** A row as the old screen wrote it: a type, no objective. */
    private function legacyRow(RecruitmentApplication $application, string $type, string $at, int $number): int
    {
        return DB::table('recruitment_interviews')->insertGetId([
            'application_id' => $application->id,
            'interview_number' => $number,
            'interview_type' => $type,
            'status' => 'completed',
            'scheduled_at' => $at,
            'location_type' => 'in_person',
            'location_value' => 'Homs office',
            'created_by_user_id' => $this->hr->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
