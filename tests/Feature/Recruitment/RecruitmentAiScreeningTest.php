<?php

namespace Tests\Feature\Recruitment;

use App\Jobs\AnalyzeRecruitmentCv;
use App\Jobs\ScanRecruitmentApplicantFile;
use App\Models\City;
use App\Models\RecruitmentAiScreening;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentCvAnalysis;
use App\Models\RecruitmentRequestPositionDetail;
use App\Models\RecruitmentRequestVersion;
use App\Services\Recruitment\Cv\CvRedactor;
use App\Services\RecruitmentAiScreeningService;
use App\Services\RecruitmentApplicantFileService;
use App\Services\RecruitmentCvAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

class RecruitmentAiScreeningTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private const CV = <<<'CV'
        Rana Haddad
        Phone: +963 955 000 111
        rana.haddad@example.com
        Address: Al-Hamidiya street, Homs
        Date of birth: 12/03/1995
        linkedin.com/in/rana-haddad
        Experience
        2019 - 2024 Case worker, local NGO, call me on 0955 000 111
        Skills: Excel, psychosocial support
        Education: Bachelor of Social Work
        CV;

    private City $homs;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('recruitment-quarantine');
        Storage::fake('recruitment-files');
        Storage::fake('public');
        $this->homs = $this->makeCity('HMS', '002');

        config([
            'recruitment.ai_screening.enabled' => true,
            'recruitment.cv_analysis.enabled' => true,
            'assistant.gemini.key' => 'test-key',
            'assistant.gemini.model' => 'gemini-test',
            'assistant.gemini.fallback_models' => [],
        ]);
    }

    public function test_only_education_experience_and_skills_leave_the_server(): void
    {
        $this->geminiAnswers(['score' => 82, 'suggestion' => 'shortlist', 'reason_code' => null,
            'summary' => 'خبرة خمس سنوات في إدارة الحالات.', 'strengths' => ['خبرة ميدانية'], 'gaps' => []]);
        $application = $this->application('Rana Haddad', phone: '963955000111');

        $screening = $this->analyze($application);

        $this->assertSame(RecruitmentAiScreening::COMPLETED, $screening->status);
        Http::assertSent(function (Request $request): bool {
            $sent = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            foreach (['Rana', 'Haddad', 'rana.haddad', '955 000 111', '0955', 'Hamidiya', '12/03/1995', 'linkedin'] as $personal) {
                $this->assertStringNotContainsString($personal, $sent, "'{$personal}' was sent to the AI service.");
            }
            // What the decision needs is still there.
            foreach (['2019 - 2024', 'Case worker', 'Excel', 'Bachelor of Social Work', 'Skills required: Excel'] as $kept) {
                $this->assertStringContainsString($kept, $sent);
            }

            return true;
        });
    }

    public function test_the_answer_is_stored_as_a_suggestion_and_decides_nothing(): void
    {
        $this->geminiAnswers("```json\n".json_encode([
            'score' => 82, 'suggestion' => 'shortlist', 'reason_code' => null,
            'summary' => 'خبرة خمس سنوات.', 'strengths' => ['Excel', 'دعم نفسي'], 'gaps' => ['لا رخصة قيادة'],
        ], JSON_UNESCAPED_UNICODE)."\n```");
        $application = $this->application();

        $screening = $this->analyze($application);

        $this->assertSame([82, RecruitmentAiScreening::SUGGEST_SHORTLIST, null], [$screening->score, $screening->suggestion, $screening->reason_code]);
        $this->assertSame(['Excel', 'دعم نفسي'], $screening->strengths_json);
        $this->assertSame(['لا رخصة قيادة'], $screening->gaps_json);
        $this->assertSame('gemini-test', $screening->model);
        $this->assertSame($application->status, $application->fresh()->status);
        $this->assertSame(0, $application->decisions()->count());
    }

    public function test_the_score_bands_overrule_a_bolder_answer_and_other_is_never_a_reason(): void
    {
        // Says shortlist on a weak score, and names "other" — which needs a person's note.
        // Then a score out of range, which is clamped; "review" is always allowed.
        $this->geminiAnswers(
            ['score' => 22, 'suggestion' => 'shortlist', 'reason_code' => 'other', 'summary' => 'x', 'strengths' => [], 'gaps' => []],
            ['score' => 140, 'suggestion' => 'review', 'reason_code' => 'language_requirement'],
        );
        $screening = $this->analyze($this->application());

        $this->assertSame(RecruitmentAiScreening::SUGGEST_REJECT, $screening->suggestion);
        $this->assertSame(RecruitmentAiScreeningService::FALLBACK_REASON, $screening->reason_code);

        $screening = $this->analyze($this->application('Second Applicant'));

        $this->assertSame([100, RecruitmentAiScreening::SUGGEST_REVIEW, null], [$screening->score, $screening->suggestion, $screening->reason_code]);
    }

    public function test_a_provider_failure_is_recorded_and_the_cv_reading_still_completes(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'User location is not supported for the API use.']], 400)]);
        $application = $this->application();

        $screening = $this->analyze($application);

        $this->assertSame(RecruitmentAiScreening::FAILED, $screening->status);
        $this->assertStringContainsString('location is not supported', $screening->error);
        $this->assertNull($screening->suggestion);
        $this->assertSame(RecruitmentCvAnalysis::COMPLETED, RecruitmentCvAnalysis::query()->sole()->status);
    }

    public function test_an_unreadable_answer_is_a_failure_not_a_guess(): void
    {
        $this->geminiAnswers('I think this candidate is great!');

        $screening = $this->analyze($this->application());

        $this->assertSame(RecruitmentAiScreening::FAILED, $screening->status);
        $this->assertNull($screening->score);
    }

    public function test_nothing_is_sent_when_screening_is_off_or_there_is_nothing_to_compare_with(): void
    {
        Http::fake();

        config(['recruitment.ai_screening.enabled' => false]);
        $this->analyze($this->application());
        $this->assertSame(0, RecruitmentAiScreening::query()->count());

        config(['recruitment.ai_screening.enabled' => true, 'assistant.gemini.key' => '']);
        $this->analyze($this->application('Second Applicant'));
        $this->assertSame(0, RecruitmentAiScreening::query()->count());

        config(['assistant.gemini.key' => 'test-key']);
        $this->analyze($this->application('Third Applicant', requirements: []));
        $this->assertSame(RecruitmentAiScreening::SKIPPED, RecruitmentAiScreening::query()->sole()->status);

        Http::assertNothingSent();
    }

    public function test_a_suggestion_hr_already_accepted_is_never_screened_again(): void
    {
        Http::fake();
        $application = $this->application();
        RecruitmentAiScreening::query()->create([
            'application_id' => $application->id, 'status' => RecruitmentAiScreening::COMPLETED, 'score' => 90,
            'suggestion' => RecruitmentAiScreening::SUGGEST_SHORTLIST, 'screened_at' => now(), 'applied_at' => now(),
        ]);

        $screening = $this->analyze($application);

        $this->assertSame(90, $screening->score);
        Http::assertNothingSent();
    }

    public function test_the_command_screens_cvs_read_before_screening_was_switched_on(): void
    {
        config(['recruitment.ai_screening.enabled' => false]);
        $application = $this->application();
        $this->analyze($application);
        $this->assertSame(0, RecruitmentAiScreening::query()->count());

        config(['recruitment.ai_screening.enabled' => true]);
        $this->geminiAnswers(['score' => 60, 'suggestion' => 'review', 'summary' => 'x']);
        $this->artisan('recruitment:analyze-cvs')->assertSuccessful();
        $this->assertSame(0, RecruitmentAiScreening::query()->count());

        $this->artisan('recruitment:analyze-cvs', ['--ai' => true])->assertSuccessful();
        $this->assertSame(60, RecruitmentAiScreening::query()->sole()->score);
    }

    public function test_the_redactor_keeps_years_and_removes_numbers_that_identify(): void
    {
        $out = app(CvRedactor::class)->redact("الاسم: رنا حداد\nالرقم الوطني: 02010123456\nخبرة ٢٠١٩ - ٢٠٢٤ في المحاسبة\nهاتف 0933 123 456\nwww.example.com/cv");

        $this->assertStringNotContainsString('رنا', $out);
        $this->assertStringNotContainsString('02010123456', $out);
        $this->assertStringNotContainsString('0933', $out);
        $this->assertStringNotContainsString('example.com', $out);
        $this->assertStringContainsString('2019 - 2024 في المحاسبة', $out);
    }

    // ------------------------------------------------------------------

    /** One answer per call, in order. @param array<string, mixed>|string ...$answers */
    private function geminiAnswers(array|string ...$answers): void
    {
        $sequence = Http::sequence();
        foreach ($answers as $answer) {
            $sequence->push([
                'candidates' => [[
                    'content' => ['role' => 'model', 'parts' => [['text' => is_string($answer) ? $answer : json_encode($answer, JSON_UNESCAPED_UNICODE)]]],
                    'finishReason' => 'STOP',
                ]],
            ]);
        }

        Http::fake(['*' => $sequence]);
    }

    private function analyze(RecruitmentApplication $application): ?RecruitmentAiScreening
    {
        Process::fake(['*' => Process::result(self::CV)]);
        Bus::fake([ScanRecruitmentApplicantFile::class, AnalyzeRecruitmentCv::class]);
        $service = app(RecruitmentApplicantFileService::class);
        $file = $service->markClean(
            $service->store($application, UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF\n"), 'cv'),
            ['engine' => 'test'],
        );

        app(RecruitmentCvAnalysisService::class)->analyze($file);

        return RecruitmentAiScreening::query()->where('application_id', $application->id)->first();
    }

    /** @param array<string, mixed> $requirements */
    private function application(string $name = 'Rana Haddad', ?string $phone = null, ?array $requirements = null): RecruitmentApplication
    {
        $requirements ??= [
            'required_experience_years' => 3,
            'required_qualifications' => 'Bachelor degree',
            'required_skills' => 'Excel',
        ];

        $campaign = $this->makeCampaignIn($this->homs);
        $request = $campaign->vacancy->createdFromRequest;
        $version = RecruitmentRequestVersion::query()->forceCreate([
            'request_id' => $request->id,
            'version_no' => 1,
            'snapshot_json' => [],
            'created_by_user_id' => $request->requester_user_id,
            'submitted_at' => now(),
        ]);
        RecruitmentRequestPositionDetail::query()->forceCreate(['request_version_id' => $version->id] + $requirements);

        $applicant = $this->makeApplicant($name);
        if ($phone !== null) {
            $applicant->forceFill(['phone_normalized' => $phone])->save();
        }

        return $this->applyTo($campaign, $applicant);
    }
}
