<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentEventType;
use App\Enums\RecruitmentRequestStatus as Status;
use App\Enums\RecruitmentRequestType as Type;
use App\Models\Center;
use App\Models\City;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\JobLevel;
use App\Models\Position;
use App\Models\Program;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentRequestNotifiedParty as Party;
use App\Models\User;
use App\Models\Vacancy;
use App\Notifications\RecruitmentAccountantMissing;
use App\Notifications\RecruitmentRequestForInformation;
use App\Services\RecruitmentNotifiedParties;
use App\Services\RecruitmentRequestDraftService;
use App\Services\RecruitmentRequestSubmissionService;
use Database\Seeders\RecruitmentWorkflowSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\BuildsRecruitmentRequests;
use Tests\Concerns\BuildsWorkflowFixtures;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * M3: the accountants of the request's city, and HR Syria, are told about a
 * submitted request without being asked to decide it.
 */
class RecruitmentNotifiedPartiesTest extends TestCase
{
    use BuildsRecruitmentRequests, BuildsWorkflowFixtures, CreatesHrFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Notification::fake();
    }

    public function test_an_accountant_of_the_request_city_is_told_once(): void
    {
        ['request' => $request, 'requester' => $requester] = $this->workflow();
        $accountant = $this->accountant($request->scopeCity);

        $this->inform($request, $requester);
        // A retried click finds the version already told and sends nothing more.
        $this->inform($request, $requester);

        $this->assertSame([$accountant->id => Party::ACCOUNTANT], $this->partiesOf($request));
        Notification::assertSentToTimes($accountant, RecruitmentRequestForInformation::class, 1);
        Notification::assertSentTo($accountant, RecruitmentRequestForInformation::class,
            fn (RecruitmentRequestForInformation $n): bool => $n->party === Party::ACCOUNTANT && $n->request->is($request));
        $this->assertSame(1, $request->events()->where('event_type', RecruitmentEventType::NotifiedPartiesInformed)->count());
        Notification::assertNothingSentTo($requester);
    }

    public function test_an_accountant_of_another_city_is_not_told_and_hr_hears_there_is_none(): void
    {
        ['request' => $request, 'requester' => $requester, 'hr' => $hr] = $this->workflow();
        $elsewhere = $this->accountant($this->makeCity('ALP', '001'));

        $this->inform($request, $requester);

        $this->assertArrayNotHasKey($elsewhere->id, $this->partiesOf($request));
        Notification::assertNotSentTo($elsewhere, RecruitmentRequestForInformation::class);
        Notification::assertSentTo($hr, RecruitmentAccountantMissing::class);
        $this->assertFalse(app(RecruitmentNotifiedParties::class)->isAccountantFor($elsewhere, $request));
    }

    public function test_with_no_accountant_at_all_hr_of_the_city_is_told(): void
    {
        ['request' => $request, 'requester' => $requester, 'hr' => $hr] = $this->workflow();

        $this->inform($request, $requester);

        $this->assertNotContains(Party::ACCOUNTANT, $this->partiesOf($request));
        Notification::assertSentTo($hr, RecruitmentAccountantMissing::class);
    }

    public function test_every_accountant_of_the_city_is_told_including_one_placed_through_a_center(): void
    {
        ['request' => $request, 'requester' => $requester, 'hr' => $hr] = $this->workflow();
        $first = $this->accountant($request->scopeCity);
        $second = $this->accountant($request->scopeCity);
        $viaCenter = $this->accountant($request->scopeCity, throughCenter: true);

        $this->inform($request, $requester);

        $parties = $this->partiesOf($request);
        foreach ([$first, $second, $viaCenter] as $accountant) {
            $this->assertSame(Party::ACCOUNTANT, $parties[$accountant->id] ?? null);
            Notification::assertSentTo($accountant, RecruitmentRequestForInformation::class);
        }
        Notification::assertNotSentTo($hr, RecruitmentAccountantMissing::class);
    }

    public function test_hr_syria_is_told_when_another_hr_is_the_governorate_hr(): void
    {
        ['request' => $request, 'requester' => $requester] = $this->workflow('HMS', 'HR-HMS');
        $hrSyria = $this->makeUser($this->makeCity('SYR', '000'), 'HR-SYR');

        $this->inform($request, $requester);

        $this->assertSame(Party::HR_SYRIA, $this->partiesOf($request)[$hrSyria->id] ?? null);
        Notification::assertSentTo($hrSyria, RecruitmentRequestForInformation::class,
            fn (RecruitmentRequestForInformation $n): bool => $n->party === Party::HR_SYRIA);
    }

    public function test_hr_syria_is_not_told_when_it_is_the_governorate_hr(): void
    {
        ['request' => $request, 'requester' => $requester, 'hr' => $hr] = $this->workflow('SYR', 'HR-SYR');

        $this->inform($request, $requester);

        $this->assertNotContains(Party::HR_SYRIA, $this->partiesOf($request));
        Notification::assertNotSentTo($hr, RecruitmentRequestForInformation::class);
    }

    public function test_a_draft_tells_nobody(): void
    {
        ['request' => $request, 'requester' => $requester] = $this->workflow();
        $accountant = $this->accountant($request->scopeCity);
        $request->forceFill(['status' => Status::Draft])->save();

        $this->inform($request, $requester);

        $this->assertSame([], $this->partiesOf($request));
        Notification::assertNotSentTo($accountant, RecruitmentRequestForInformation::class);
        $this->assertFalse(app(RecruitmentNotifiedParties::class)->isAccountantFor($accountant, $request->fresh()));
    }

    /** Submitting and resubmitting both tell the accountants, once per version. */
    public function test_a_resubmission_tells_the_accountants_again(): void
    {
        $city = $this->makeCity('SYR', '000');
        $manager = $this->makeUser($city, 'manager');
        $manager->givePermissionTo(Permission::findOrCreate('recruitment-requests.submit-without-manager', 'web'));
        $this->seed(RecruitmentWorkflowSeeder::class);
        $contractType = ContractType::query()->create(['name_en' => 'Trial Volunteer Contract', 'name_ar' => 'عقد تطوّع تجريبي']);
        $root = $this->position($city, Department::query()->forceCreate(['name' => 'Operations', 'code' => 'OPS']), grade: 5);
        $this->employ($manager, $root, $contractType);
        $target = $root->replicate();
        $target->fill(['direct_manager_id' => $root->id, 'title_en' => 'Analyst', 'exist_emp' => 0])->save();
        $origin = RecruitmentRequest::query()->create([
            'request_number' => 'ORIGIN', 'requester_user_id' => $manager->id,
            'request_type' => Type::IncreaseHeadcount, 'status' => Status::Applied,
            'target_position_id' => $target->id, 'scope_city_id' => $city->id,
        ]);
        Vacancy::query()->create([
            'position_id' => $target->id, 'created_from_request_id' => $origin->id,
            'status' => 'open', 'needed_count' => 2, 'filled_count' => 0, 'open_at' => now()->subDay(),
        ]);
        $accountant = $this->accountant($city);

        $payload = fn (array $overrides = []): array => array_merge(
            ['request_type' => Type::FillVacancy, 'position_id' => $target->id],
            $this->recruitmentFormDefaults(Type::FillVacancy, ['contract_type_id' => $contractType->id]),
            $overrides,
        );
        $submissions = app(RecruitmentRequestSubmissionService::class);
        $request = $submissions->submit($manager, app(RecruitmentRequestDraftService::class)->create($manager, $payload())->fresh());

        Notification::assertSentToTimes($accountant, RecruitmentRequestForInformation::class, 1);

        $request->forceFill(['status' => Status::ChangesRequested])->save();
        $request->events()->create([
            'event_type' => RecruitmentEventType::ChangesRequested,
            'from_status' => Status::UnderReview, 'to_status' => Status::ChangesRequested,
            'actor_user_id' => $manager->id, 'actor_role' => $manager->myRole(),
            'comment' => 'Explain it better.', 'meta' => ['requested_fields' => ['detailed_explanation']],
        ]);
        app(RecruitmentRequestDraftService::class)->update($manager, $request, $payload(['detailed_explanation' => 'Revised']));
        $submissions->submit($manager, $request->fresh());

        Notification::assertSentToTimes($accountant, RecruitmentRequestForInformation::class, 2);
        $this->assertSame(2, Party::query()->where('request_id', $request->id)->where('user_id', $accountant->id)->count());
        $this->assertSame(2, $request->events()->where('event_type', RecruitmentEventType::NotifiedPartiesInformed)->count());
    }

    private function inform(RecruitmentRequest $request, User $actor): void
    {
        app(RecruitmentNotifiedParties::class)->inform($request->fresh(), $actor);
    }

    /** @return array<int, string> user id => party, for the latest version */
    private function partiesOf(RecruitmentRequest $request): array
    {
        return Party::query()->where('request_id', $request->id)->pluck('party', 'user_id')
            ->mapWithKeys(fn ($party, $userId): array => [(int) $userId => (string) $party])->all();
    }

    /** An employee (no recruitment permission) holding an active finance position in the city. */
    private function accountant(City $city, bool $throughCenter = false): User
    {
        $finance = Department::query()->firstOrCreate(['code' => 'Fin'], ['name' => 'Finance']);
        $user = $this->makeUser($city, 'employee');
        $position = $this->position($city, $finance, $throughCenter);
        $this->employ($user, $position, ContractType::query()->firstOrCreate(['name_en' => 'Annual'], ['name_ar' => 'سنوي']));

        return $user->fresh();
    }

    private function position(City $city, Department $department, bool $throughCenter = false, int $grade = 2): Position
    {
        return Position::query()->forceCreate([
            'program_id' => Program::query()->forceCreate([
                'name' => 'Program '.uniqid(), 'code' => strtoupper(uniqid('P')),
                'slug' => 'program-'.uniqid(), 'start_date' => now()->subYear(), 'is_active' => true,
            ])->id,
            // positions.city_id is required; through a center, the position's own city is another
            // one, so only center.city_id places it in the request's city.
            'city_id' => $throughCenter ? $this->makeCity('LAT', '005')->id : $city->id,
            'center_id' => $throughCenter ? Center::query()->forceCreate(['name_en' => 'Center '.uniqid(), 'name_ar' => 'مركز', 'city_id' => $city->id, 'is_active' => true])->id : null,
            'department_id' => $department->id,
            'job_level_id' => JobLevel::query()->forceCreate(['name_en' => 'Officer', 'name_ar' => 'موظف', 'grade' => $grade])->id,
            'title_en' => 'Position '.uniqid(), 'title_ar' => 'وظيفة',
            'max_emp' => 5, 'exist_emp' => 0, 'is_active' => true,
        ]);
    }

    private function employ(User $user, Position $position, ContractType $contractType): void
    {
        Contract::query()->forceCreate([
            'employee_id' => $user->employee_id, 'position_id' => $position->id,
            'contract_type_id' => $contractType->id,
            'start_date' => now()->subMonth(), 'end_date' => now()->addYear(),
            'currency' => 2, 'salary_per' => 1, 'weekly_hours' => 40, 'is_active' => true,
        ]);
    }
}
