<?php

namespace Tests\Feature\Recruitment;

use App\Enums\RecruitmentRequestStatus as Status;
use App\Enums\RecruitmentRequestType as Type;
use App\Models\Contract;
use App\Models\ContractType;
use App\Models\Department;
use App\Models\JobLevel;
use App\Models\Position;
use App\Models\Program;
use App\Models\RecruitmentRequest;
use App\Models\User;
use App\Models\Vacancy;
use App\Services\Recruitment\Cv\CvAnalyzer;
use App\Services\RecruitmentRequestChangeClassifier;
use App\Services\RecruitmentRequestDraftService;
use App\Services\RecruitmentRequestSubmissionService;
use Database\Seeders\RecruitmentWorkflowSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsRecruitmentRequests;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * M4: the vacancy's keywords — limited, cleaned and frozen as required_skills,
 * and the CV analyzer reads no more of them than the limit.
 */
class RecruitmentKeywordLimitTest extends TestCase
{
    use BuildsRecruitmentRequests, CreatesHrFixtures, RefreshDatabase;

    private User $manager;

    private Position $root;

    private Position $target;

    private ContractType $contractType;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');

        $city = $this->makeCity('SYR', '000');
        $this->manager = $this->makeUser($city, 'manager');
        $this->manager->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate(
            'recruitment-requests.submit-without-manager',
            'web',
        ));
        $this->seed(RecruitmentWorkflowSeeder::class);
        $this->contractType = ContractType::query()->create([
            'name_en' => 'Trial Volunteer Contract',
            'name_ar' => 'عقد تطوّع تجريبي',
        ]);

        $this->root = Position::query()->create([
            'city_id' => $city->id,
            'program_id' => Program::query()->create(['name' => 'Finance', 'code' => 'FIN', 'slug' => 'finance', 'start_date' => now(), 'is_active' => true])->id,
            'department_id' => Department::query()->create(['name' => 'Finance', 'code' => 'FIN'])->id,
            'job_level_id' => JobLevel::query()->create(['name_en' => 'Manager', 'name_ar' => 'مدير', 'grade' => 5])->id,
            'title_en' => 'Manager', 'title_ar' => 'مدير',
            'is_active' => true, 'max_emp' => 5, 'exist_emp' => 0,
        ]);

        Contract::query()->create([
            'employee_id' => $this->manager->employee_id, 'position_id' => $this->root->id,
            'contract_type_id' => $this->contractType->id,
            'start_date' => now()->subMonth(), 'end_date' => now()->addYear(),
            'currency' => 2, 'salary_per' => 1, 'weekly_hours' => 40, 'is_active' => true,
        ]);

        $this->target = $this->root->replicate();
        $this->target->fill(['direct_manager_id' => $this->root->id, 'title_en' => 'Analyst', 'exist_emp' => 0])->save();
        $origin = RecruitmentRequest::create([
            'request_number' => 'ORIGIN', 'requester_user_id' => $this->manager->id,
            'request_type' => Type::IncreaseHeadcount, 'status' => Status::Applied,
            'target_position_id' => $this->target->id, 'scope_city_id' => $city->id,
        ]);
        Vacancy::create([
            'position_id' => $this->target->id, 'created_from_request_id' => $origin->id,
            'status' => 'open', 'needed_count' => 2, 'filled_count' => 0, 'open_at' => now()->subDay(),
        ]);
    }

    public function test_keywords_are_trimmed_deduplicated_and_frozen_one_per_line(): void
    {
        $request = $this->submit($this->draft($this->complete() + [
            'skills' => ['  Excel ', 'excel', '', 'Child   protection', 'محاسبة'],
        ]));

        $this->assertSame(['Excel', 'Child protection', 'محاسبة'], $request->draft_payload_json['skills']);
        $this->assertSame("Excel\nChild protection\nمحاسبة", $request->versions()->sole()->positionDetail->required_skills);
    }

    public function test_keywords_are_optional(): void
    {
        $request = $this->submit($this->draft($this->complete() + ['skills' => ['', '  ']]));

        $this->assertNull($request->draft_payload_json['skills'] ?? null);
        $this->assertNull($request->versions()->sole()->positionDetail->required_skills);
    }

    public function test_more_keywords_than_the_limit_are_refused(): void
    {
        $skills = array_map(fn (int $i): string => 'skill '.$i, range(1, 11));

        try {
            $this->draft($this->complete() + ['skills' => $skills]);
            $this->fail('Eleven keywords should be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.skills', $exception->errors());
        }

        $this->draft($this->complete() + ['skills' => array_slice($skills, 0, 10)]);
        $this->assertSame(1, RecruitmentRequest::query()->where('status', Status::Draft)->count());
    }

    public function test_the_limit_follows_the_config(): void
    {
        config(['recruitment.cv.max_keywords' => 3]);

        $this->expectException(ValidationException::class);
        $this->draft($this->complete() + ['skills' => ['a1', 'b2', 'c3', 'd4']]);
    }

    public function test_a_keyword_longer_than_sixty_characters_is_refused(): void
    {
        try {
            $this->draft($this->complete() + ['skills' => ['Excel', str_repeat('x', 61)]]);
            $this->fail('A 61-character keyword should be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.skills.1', $exception->errors());
        }
    }

    public function test_a_keyword_that_is_not_text_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->draft($this->complete() + ['skills' => 'Excel, Word']);
    }

    public function test_editing_the_keywords_is_recorded_as_a_descriptive_change(): void
    {
        $changes = app(RecruitmentRequestChangeClassifier::class)->payloadChanges(
            ['skills' => ['Excel']],
            ['skills' => ['Excel', 'Word']],
        );

        $this->assertSame([
            'category' => RecruitmentRequestChangeClassifier::DESCRIPTIVE,
            'from' => 'Excel',
            'to' => 'Excel, Word',
        ], $changes['skills']);
        $this->assertSame([], app(RecruitmentRequestChangeClassifier::class)->payloadChanges(
            ['skills' => ['Excel']],
            ['skills' => ['Excel']],
        ));
    }

    public function test_the_analyzer_reads_no_more_terms_than_the_limit(): void
    {
        $required = implode("\n", array_map(fn (int $i): string => 'tool'.$i, range(1, 14)));
        $cv = implode(' ', array_map(fn (int $i): string => 'tool'.$i, range(1, 14)));

        $skills = (new CvAnalyzer)->compare($cv, ['experience' => ['years' => null]], null, null, $required)['skills'];

        $this->assertSame(10, $skills['total']);
        $this->assertSame(10, $skills['matched']);
        $this->assertSame('tool10', $skills['items'][9]['term']);
    }

    /** @return array<string, mixed> */
    private function complete(int $type = Type::FillVacancy): array
    {
        return $this->recruitmentFormDefaults($type, ['contract_type_id' => $this->contractType->id]);
    }

    /** Exactly what is passed, so a test can deliberately leave fields out. */
    private function draft(array $payload, int $type = Type::FillVacancy): RecruitmentRequest
    {
        return app(RecruitmentRequestDraftService::class)->create($this->manager, array_merge([
            'request_type' => $type,
            'position_id' => $this->target->id,
        ], $payload));
    }

    /** A full, valid payload — update() re-validates everything, not a diff. */
    private function payload(array $overrides = [], int $type = Type::FillVacancy): array
    {
        return array_merge([
            'request_type' => $type,
            'position_id' => $this->target->id,
        ], $this->complete($type), $overrides);
    }

    private function submit(RecruitmentRequest $request): RecruitmentRequest
    {
        return app(RecruitmentRequestSubmissionService::class)->submit($this->manager, $request->fresh());
    }
}
