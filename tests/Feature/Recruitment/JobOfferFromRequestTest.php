<?php

namespace Tests\Feature\Recruitment;

use App\Enums\ContractPlace;
use App\Enums\ContractType as EmploymentType;
use App\Enums\Currency;
use App\Enums\RecruitmentApplicationStatus as AppStatus;
use App\Enums\RecruitmentJobOfferStatus as OfferStatus;
use App\Enums\SalaryPer;
use App\Livewire\Recruitment\Offers\Form;
use App\Livewire\Recruitment\Offers\Show;
use App\Models\City;
use App\Models\ContractType;
use App\Models\HiringCampaign;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentJobOffer as Offer;
use App\Models\RecruitmentRequestPositionDetail;
use App\Models\RecruitmentRequestVersion;
use App\Models\User;
use App\Notifications\RecruitmentOfferUpdated;
use App\Services\RecruitmentApplicationStatusService;
use App\Services\RecruitmentJobOfferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsRecruitmentApplications;
use Tests\Concerns\CreatesHrFixtures;
use Tests\TestCase;

/**
 * Scenario P5 (2026-11-27): the offer starts from the approved request and
 * marks what differs (1), offers only the work types the contract type allows
 * (2), prints a letter (3), tells the requester and HR Syria (4), and an
 * accepted offer's seat reads as held, not free (5).
 */
class JobOfferFromRequestTest extends TestCase
{
    use BuildsRecruitmentApplications, CreatesHrFixtures, RefreshDatabase;

    private City $homs;

    private User $hr;

    private ContractType $trial;

    private ContractType $service;

    private HiringCampaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:00:00', 'Europe/Istanbul'));

        $this->homs = $this->makeCity('HMS', '002');
        $this->hr = $this->makeUser($this->homs, 'HR-HMS', [
            'recruitment-campaigns.view',
            ...array_map(fn (string $action): string => "recruitment-applicants.{$action}", config('access-control.groups.recruitment-applicants')),
        ]);
        $this->trial = ContractType::query()->forceCreate(['id' => 3, 'name_en' => 'Trial Volunteer Contract', 'name_ar' => 'عقد تطوع تجريبي']);
        $this->service = ContractType::query()->forceCreate(['id' => 5, 'name_en' => 'Specific Voluntary Service Contract', 'name_ar' => 'عقد خدمة']);
        $this->campaign = $this->makeCampaignIn($this->homs);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_new_offer_starts_from_the_approved_request_and_marks_what_differs(): void
    {
        $application = $this->selected();
        $this->approveRequest($application);
        $this->actingAs($this->hr);

        $page = Livewire::test(Form::class, ['applicationId' => $application->id])
            ->assertSet('salary', '150')
            ->assertSet('currency', Currency::USD)
            ->assertSet('salaryPer', SalaryPer::Month)
            ->assertSet('contractTypeId', $this->service->id)
            ->assertSet('employmentType', EmploymentType::Freelance)
            ->assertSet('place', ContractPlace::Onsite)
            ->assertSet('weeklyHours', 20)
            ->assertSet('startDate', '2027-01-04')
            ->assertSet('endDate', '2027-12-31')
            ->assertSeeHtml('data-testid="offer-from-request"')
            ->assertSeeHtml('data-approved="salary"')
            ->assertDontSeeHtml('data-differs=');

        // HR may change a term: it is marked, saved, and recorded by name only.
        $page->set('salary', '175')
            ->assertSeeHtml('data-differs="salary"')
            ->set('probationDays', 30)
            ->set('notes', 'Three days a week.')
            ->call('save')
            ->assertHasNoErrors();

        $offer = Offer::query()->where('application_id', $application->id)->sole();
        $logged = Activity::query()->where('subject_type', $offer->getMorphClass())->where('subject_id', $offer->id)
            ->where('description', 'recruitment_job_offer.created')->sole();
        $this->assertSame(['salary'], $logged->properties['differs_from_request'] ?? null);
        $this->assertStringNotContainsString('175', json_encode($logged->properties));
    }

    public function test_an_offer_without_an_approved_request_starts_empty(): void
    {
        $application = $this->selected();
        $this->actingAs($this->hr);

        Livewire::test(Form::class, ['applicationId' => $application->id])
            ->assertSet('salary', '')
            ->assertSet('contractTypeId', '')
            ->assertDontSeeHtml('data-testid="offer-from-request"');
    }

    public function test_a_service_contract_offers_only_freelance_and_a_trial_never_offers_it(): void
    {
        $application = $this->selected();
        $this->actingAs($this->hr);

        $page = Livewire::test(Form::class, ['applicationId' => $application->id])
            ->set('employmentType', EmploymentType::FullTime)
            ->set('contractTypeId', $this->service->id)
            ->assertSet('employmentType', EmploymentType::Freelance)
            ->assertViewHas('employmentTypes', [EmploymentType::Freelance])
            ->assertSee(__('recruitment-applicant.offers.service_is_freelance'));

        $page->set('contractTypeId', $this->trial->id)
            ->assertSet('employmentType', '')
            ->assertViewHas('employmentTypes', [EmploymentType::FullTime, EmploymentType::PartTime]);
    }

    public function test_the_requester_and_hr_syria_hear_when_the_offer_is_sent_and_answered(): void
    {
        Notification::fake();
        $application = $this->selected();
        $requester = User::query()->findOrFail($application->vacancy->createdFromRequest->requester_user_id);
        $hrSyria = $this->makeUser($this->homs, 'HR-SYR');
        // Selecting the candidate already told the requester (P4's stage
        // notice); start counting from the offer itself.
        Notification::fake();

        $offer = $this->offers()->create($this->hr, $application, $this->terms())->fresh();
        Notification::assertNothingSent();

        $offer = $this->offers()->send($this->hr, $offer, $offer->current_version_id, null)->fresh();
        foreach ([$requester, $hrSyria] as $user) {
            Notification::assertSentTo($user, RecruitmentOfferUpdated::class, fn ($notice): bool => $notice->event === RecruitmentOfferUpdated::SENT
                && ! str_contains(json_encode($notice->toArray($user)), '1500'));
        }
        Notification::assertNotSentTo($this->hr, RecruitmentOfferUpdated::class);

        $this->offers()->recordResponse($this->hr, $offer, $offer->current_version_id, OfferStatus::Accepted, null);
        Notification::assertSentTo($requester, RecruitmentOfferUpdated::class, fn ($notice): bool => $notice->event === RecruitmentOfferUpdated::ACCEPTED);
    }

    public function test_an_accepted_offer_holds_its_own_seat(): void
    {
        Notification::fake();
        $application = $this->selected();
        $offer = $this->offers()->create($this->hr, $application, $this->terms())->fresh();
        $offer = $this->offers()->send($this->hr, $offer, $offer->current_version_id, null)->fresh();
        $offer = $this->offers()->recordResponse($this->hr, $offer, $offer->current_version_id, OfferStatus::Accepted, null)->fresh();
        $this->actingAs($this->hr);

        Livewire::test(Show::class, ['offerId' => $offer->id])
            ->assertSeeHtml('data-testid="offer-holds-seat"')
            ->assertViewHas('seatsLeft', max(0, (int) $offer->vacancy->needed_count - (int) $offer->vacancy->filled_count - 1));
    }

    public function test_the_letter_is_offered_once_the_offer_is_sent_and_only_to_those_who_see_it(): void
    {
        Notification::fake();
        $application = $this->selected();
        $offer = $this->offers()->create($this->hr, $application, $this->terms())->fresh();
        $this->actingAs($this->hr);

        Livewire::test(Show::class, ['offerId' => $offer->id])->assertDontSeeHtml('data-testid="offer-letter"');
        $this->get(route('recruitment.offers.letter', ['offerId' => $offer->id]))->assertNotFound();

        $offer = $this->offers()->send($this->hr, $offer, $offer->current_version_id, null)->fresh();
        Livewire::test(Show::class, ['offerId' => $offer->id])->assertSeeHtml('data-testid="offer-letter"');

        // The sheet itself: the terms, the pay only for whom may see it.
        $version = $offer->currentVersion()->with('contractType')->first();
        $html = view('pdf.offer-letter', ['offer' => $offer->load('application.applicant', 'position'), 'version' => $version, 'canSeeSalary' => true, 'fileName' => 'x'])->render();
        $this->assertStringContainsString('خطاب عرض عمل', $html);
        $this->assertStringContainsString('1,500.00', $html);
        $hidden = view('pdf.offer-letter', ['offer' => $offer, 'version' => $version, 'canSeeSalary' => false, 'fileName' => 'x'])->render();
        $this->assertStringNotContainsString('1,500', $hidden);

        // Someone else's offer is a 404, as on the page.
        $this->actingAs($this->makeUser($this->makeCity('ALP', '001'), 'HR-ALP', ['recruitment-applicants.view']));
        $this->get(route('recruitment.offers.letter', ['offerId' => $offer->id]))->assertNotFound();
    }

    private function offers(): RecruitmentJobOfferService
    {
        return app(RecruitmentJobOfferService::class);
    }

    private function selected(): RecruitmentApplication
    {
        $application = $this->applyTo($this->campaign, $this->makeApplicant('Rami Test'), ['status' => AppStatus::Interviewed]);
        $statuses = app(RecruitmentApplicationStatusService::class);
        $statuses->change($this->hr, $application, AppStatus::Interviewed, AppStatus::Finalist, null);
        $statuses->change($this->hr, $application->fresh(), AppStatus::Finalist, AppStatus::Selected, null);

        return $application->fresh();
    }

    /** The scenario's request: 150 USD a month, service contract, on site, 20 h, 2027-01-04 → 2027-12-31. */
    private function approveRequest(RecruitmentApplication $application): void
    {
        $request = $application->vacancy->createdFromRequest;
        $version = RecruitmentRequestVersion::query()->forceCreate([
            'request_id' => $request->id, 'version_no' => 1, 'snapshot_json' => [],
            'created_by_user_id' => $request->requester_user_id, 'submitted_at' => now(),
        ]);
        RecruitmentRequestPositionDetail::query()->forceCreate([
            'request_version_id' => $version->id,
            'contract_type_id' => $this->service->id,
            'salary_amount' => 150, 'currency' => Currency::USD, 'salary_per' => SalaryPer::Month,
            'volunteer_type' => 'onsite', 'weekly_hours' => 20,
            'volunteer_period_start_date' => '2027-01-04', 'volunteer_period_end_date' => '2027-12-31',
        ]);
    }

    private function terms(): array
    {
        return [
            'contractTypeId' => $this->trial->id, 'salary' => '1500', 'currency' => Currency::USD, 'salaryPer' => SalaryPer::Month,
            'startDate' => '2026-11-01', 'endDate' => '2027-10-31', 'weeklyHours' => 40,
            'employmentType' => EmploymentType::FullTime, 'place' => ContractPlace::Onsite, 'probationDays' => 90,
            'notes' => 'Transport allowance included.',
        ];
    }
}
