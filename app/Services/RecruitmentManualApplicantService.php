<?php

namespace App\Services;

use App\Enums\RecruitmentApplicationStatus;
use App\Exceptions\UnsafeRecruitmentFileException;
use App\Models\HiringCampaign;
use App\Models\RecruitmentApplicantFile;
use App\Models\RecruitmentApplication;
use App\Models\User;
use App\Services\Monitoring\SecurityMonitor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M5: HR adds a candidate to a campaign with no application stage.
 *
 * The Center Keeper is recruited through people the center knows: the
 * vacancy is announced, HR takes a name and a number, and the person goes
 * straight to interview. So the application is created on the shortlist,
 * with a decision naming the HR user, and carries no form, no link and no
 * answers. Everything else is what a public application gets: the person is
 * matched through RecruitmentApplicantIdentityService, a CV goes through the
 * same quarantine and scan, and the privacy sweep and audit see them like
 * any other applicant.
 */
class RecruitmentManualApplicantService
{
    public const SOURCE = 'hr_added';

    public function __construct(
        private readonly HiringCampaignService $campaigns,
        private readonly RecruitmentApplicantIdentityService $identity,
        private readonly RecruitmentApplicantFileService $files,
        private readonly RecruitmentApplicantNoteService $notes,
        private readonly RecruitmentApplicationStatusService $statuses,
    ) {}

    /**
     * @param  array{full_name?: mixed, phone?: mixed, email?: mixed}  $data
     */
    public function add(
        User $actor,
        HiringCampaign $campaign,
        array $data,
        ?UploadedFile $cv = null,
        ?string $note = null,
    ): RecruitmentApplication {
        Gate::forUser($actor)->authorize('addCandidate', $campaign);

        $fullName = trim((string) preg_replace('/\s+/u', ' ', (string) ($data['full_name'] ?? '')));
        // Typed by HR as the candidate said it: "0944 123 456" is the same number.
        $phone = (string) preg_replace('/[\s\-.()]+/u', '', en_digits((string) ($data['phone'] ?? '')));
        $email = $this->identity->normalizeEmail((string) ($data['email'] ?? ''));
        $note = trim((string) $note);

        $errors = array_filter([
            'fullName' => match (true) {
                $fullName === '' => __('recruitment-applicant.add_candidate.name_required'),
                mb_strlen($fullName) > 191 => __('recruitment-applicant.add_candidate.name_too_long'),
                default => null,
            },
            'phone' => preg_match('/\A09[0-9]{8}\z/', $phone) === 1 ? null : __('recruitment-applicant.add_candidate.phone_invalid'),
            'email' => $email === '' || (mb_strlen($email) <= 191 && filter_var($email, FILTER_VALIDATE_EMAIL)) ? null : __('recruitment-applicant.add_candidate.email_invalid'),
            'note' => mb_strlen($note) > RecruitmentApplicantNoteService::MAX_BODY
                ? __('recruitment-applicant.notes.body_too_long', ['max' => RecruitmentApplicantNoteService::MAX_BODY])
                : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        try {
            return DB::transaction(function () use ($actor, $campaign, $fullName, $phone, $email, $cv, $note): RecruitmentApplication {
                $locked = HiringCampaign::query()
                    ->with('vacancy.position')
                    ->lockForUpdate()
                    ->findOrFail($campaign->getKey());

                if (! $locked->isNoApplication()) {
                    throw ValidationException::withMessages(['campaign' => __('recruitment-applicant.add_candidate.wrong_mode')]);
                }

                if (! $this->campaigns->acceptsSubmissions($locked)) {
                    throw ValidationException::withMessages(['campaign' => __('recruitment-applicant.add_candidate.not_open')]);
                }

                $applicant = $this->identity->findOrCreateForHr([
                    'full_name' => $fullName,
                    'email' => $email === '' ? null : $email,
                    'phone' => $phone,
                    'city_id' => $locked->vacancy?->position?->city_id,
                    'source' => self::SOURCE,
                ]);

                if ($applicant->anonymized_at !== null) {
                    throw ValidationException::withMessages(['fullName' => __('recruitment-applicant.add_candidate.anonymized')]);
                }

                if (RecruitmentApplication::query()
                    ->where('campaign_id', $locked->getKey())
                    ->where('applicant_id', $applicant->getKey())
                    ->exists()) {
                    throw ValidationException::withMessages(['fullName' => __('recruitment-applicant.add_candidate.duplicate')]);
                }

                // A new application restarts the retention clock, never an
                // erasure request (as PublicRecruitmentApplicationService).
                if ($applicant->erasure_requested_at === null && $applicant->retention_until !== null) {
                    $applicant->forceFill(['retention_until' => null])->save();
                }

                $application = RecruitmentApplication::query()->create([
                    'applicant_id' => $applicant->getKey(),
                    'campaign_id' => $locked->getKey(),
                    'vacancy_id' => $locked->vacancy_id,
                    'form_version_id' => null,
                    'public_link_id' => null,
                    'email_normalized' => $email === '' ? null : $email,
                    'status' => RecruitmentApplicationStatus::Submitted,
                    'submitted_at' => now(),
                    'added_by_user_id' => $actor->getKey(),
                ]);

                // Straight onto the shortlist, in the same transaction, with
                // the decision that says who added them.
                $this->statuses->applyManualAddition($actor, $application);

                if ($cv !== null) {
                    $this->files->store($application, $cv, RecruitmentApplicantFile::TYPE_CV);
                }

                if ($note !== '') {
                    $this->notes->add($actor, $applicant, $application, $note);
                }

                return $application->fresh();
            }, 3);
        } catch (UnsafeRecruitmentFileException $exception) {
            app(SecurityMonitor::class)->uploadRejected($exception->reason);

            throw ValidationException::withMessages(['cv' => $exception->getMessage()]);
        }
    }
}
