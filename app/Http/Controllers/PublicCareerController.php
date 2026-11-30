<?php

namespace App\Http\Controllers;

use App\Exceptions\PublicRecruitmentSubmissionException;
use App\Exceptions\PublicRecruitmentUnavailableException;
use App\Models\RecruitmentApplication;
use App\Services\InternalRecruitmentApplicantService;
use App\Services\Monitoring\SecurityMonitor;
use App\Services\PublicRecruitmentApplicationService;
use App\Services\PublicRecruitmentLinkService;
use App\Services\RecruitmentApplicationFormService;
use App\Services\RecruitmentCampaignInviteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

class PublicCareerController extends Controller
{
    public function show(Request $request, string $token, PublicRecruitmentLinkService $service, SecurityMonitor $monitor): Response
    {
        $locale = $this->setLocale($request);

        try {
            $page = $service->publicPage($token);
        } catch (PublicRecruitmentUnavailableException) {
            $monitor->tokenProbe($request, $token);

            return $this->unavailable();
        }

        return response()->view('recruitment.careers.show', [
            ...$page,
            'locale' => $locale,
            'internal' => $this->internalState($request, $token, $service, $locale),
            'invitation' => $this->invitationState($request, $token, $service),
            'submissionError' => null,
            'submissionErrors' => [],
            'submissionKey' => bin2hex(random_bytes(32)),
        ]);
    }

    /**
     * "Sign in to apply" on an internal campaign: HC-HR's own login, then
     * straight back to the vacancy, which now opens with their details.
     */
    public function signIn(Request $request, string $token, PublicRecruitmentLinkService $service, SecurityMonitor $monitor): RedirectResponse|Response
    {
        $locale = $this->setLocale($request);

        try {
            $service->publicPage($token);
        } catch (PublicRecruitmentUnavailableException) {
            $monitor->tokenProbe($request, $token);

            return $this->unavailable();
        }

        $back = route('careers.show', ['token' => $token, 'lang' => $locale]);

        if ($request->user()) {
            return redirect()->to($back);
        }

        return redirect()->setIntendedUrl($back)
            ->to(LaravelLocalization::getLocalizedURL($locale, route('login')));
    }

    /**
     * "Is this address invited?", asked before the form instead of after it.
     *
     * An invitation-only vacancy shows its form only to an address on the list.
     * The verified address is kept in the visitor's session, and read back
     * through the list again on every page view, so cancelling an invitation
     * closes the form even for somebody who already passed this step.
     */
    public function checkInvitation(
        Request $request,
        string $token,
        PublicRecruitmentLinkService $links,
        RecruitmentCampaignInviteService $invites,
        SecurityMonitor $monitor,
    ): RedirectResponse|Response {
        $locale = $this->setLocale($request);

        try {
            $page = $links->publicPage($token);
            $campaign = $links->campaignForPage($token);
        } catch (PublicRecruitmentUnavailableException) {
            $monitor->tokenProbe($request, $token);

            return $this->unavailable();
        }

        if (! $campaign->isInvitationOnly()) {
            return redirect()->route('careers.show', ['token' => $token, 'lang' => $locale], 303);
        }

        $email = Str::lower(trim((string) $request->input('invitee_email')));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $error = __('careers.invitation.invalid_email');
        } elseif (! $invites->hasActiveInvite($campaign, $email)) {
            $error = __('careers.invitation.not_listed');
        } else {
            $request->session()->put($this->invitationSessionKey($token), $email);

            return redirect()->route('careers.show', ['token' => $token, 'lang' => $locale], 303);
        }

        return response()->view('recruitment.careers.show', [
            ...$page,
            'locale' => $locale,
            'internal' => null,
            'invitation' => ['state' => 'check', 'error' => $error],
            'submissionError' => null,
            'submissionErrors' => [],
            'submissionKey' => bin2hex(random_bytes(32)),
        ], 422);
    }

    public function submitted(Request $request, string $token): Response
    {
        $locale = $this->setLocale($request);
        $receipt = $request->session()->get('careers.receipt');
        $application = is_array($receipt) && $receipt['link'] === hash('sha256', $token)
            ? RecruitmentApplication::query()->with('answers', 'formVersion')->find($receipt['id'])
            : null;

        return response()->view('recruitment.careers.submitted', [
            'locale' => $locale,
            'application' => $application,
            'responses' => $application ? app(RecruitmentApplicationFormService::class)->responseSummary($application, $locale) : [],
            'replayed' => $application && $request->session()->get('careers.replayed', false),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(
        Request $request,
        string $token,
        PublicRecruitmentLinkService $links,
        PublicRecruitmentApplicationService $applications,
        SecurityMonitor $monitor,
    ): RedirectResponse|Response {
        $locale = $this->setLocale($request);

        try {
            $result = $applications->submit(
                $token,
                $request->all(),
                $request->ip(),
                $request->userAgent(),
                $request->user(),
            );
        } catch (PublicRecruitmentUnavailableException|PublicRecruitmentSubmissionException $exception) {
            $reason = $exception instanceof PublicRecruitmentSubmissionException ? $exception->reason : 'link_expired';
            $knownDuplicate = $reason === 'duplicate_email' && $this->sameBrowserSubmission($request, $token, $links);
            $reason = $reason === 'duplicate_email' ? 'generic' : $reason;
            $message = __("careers.errors.{$reason}");

            $monitor->submissionFailed($request, $reason, $token);

            try {
                $page = $links->publicPage($token);
            } catch (PublicRecruitmentUnavailableException) {
                return response()->view('recruitment.careers.submission-error', [
                    'locale' => $locale,
                    'submissionError' => $message,
                ], 422);
            }

            $postedAnswers = $request->input('answers');

            return response()->view('recruitment.careers.show', [
                ...$page,
                'locale' => $locale,
                'internal' => $this->internalState($request, $token, $links, $locale),
                'invitation' => $this->invitationState($request, $token, $links),
                'submissionError' => $message,
                'knownDuplicate' => $knownDuplicate,
                'submissionErrors' => $exception instanceof PublicRecruitmentSubmissionException
                    ? collect($exception->errors)->flatten()->unique()->values()->all()
                    : [],
                'retryAnswers' => is_array($postedAnswers)
                    ? array_filter($postedAnswers, fn (mixed $answer): bool => is_scalar($answer))
                    : [],
                'submissionKey' => preg_match('/^[a-f0-9]{64}$/', (string) $request->input('submission_key')) === 1
                    ? Str::lower((string) $request->input('submission_key'))
                    : bin2hex(random_bytes(32)),
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        $application = $result['application'];
        $receipt = ['link' => hash('sha256', $token), 'id' => $application->getKey()];

        if (! $result['idempotent']) {
            $request->session()->put('careers.last-accepted', $receipt);
        }

        if ($request->session()->get('careers.last-accepted') === $receipt) {
            $request->session()->flash('careers.receipt', $receipt);
            $request->session()->flash('careers.replayed', $result['idempotent'] && $this->sameBrowserSubmission($request, $token, $links));
        }

        return redirect()->route('careers.submitted', [
            'token' => $token,
            'lang' => $locale,
        ], 303);
    }

    private function sameBrowserSubmission(Request $request, string $token, PublicRecruitmentLinkService $links): bool
    {
        $receipt = $request->session()->get('careers.last-accepted');
        $email = $request->input('answers.email');

        return is_array($receipt) && $receipt['link'] === hash('sha256', $token) && is_string($email)
            && RecruitmentApplication::query()->whereKey($receipt['id'])
                ->where('email_normalized', $links->normalizeEmail($email))->exists();
    }

    /**
     * What an internal campaign's page shows the visitor: a sign-in prompt,
     * a staff-only notice, "already applied", or the form with their details.
     * Null for any other campaign.
     *
     * @return array<string, mixed>|null
     */
    private function internalState(Request $request, string $token, PublicRecruitmentLinkService $links, string $locale): ?array
    {
        $campaign = $links->campaignForPage($token);
        if (! $campaign->isInternal()) {
            return null;
        }

        $user = $request->user();
        if (! $user) {
            return [
                'state' => 'sign_in',
                'sign_in_url' => route('careers.sign-in', ['token' => $token, 'lang' => $locale]),
            ];
        }

        $staff = app(InternalRecruitmentApplicantService::class);
        $employee = $staff->employeeFor($user);
        if (! $employee) {
            return ['state' => 'not_staff'];
        }

        return [
            'state' => $staff->hasApplied($campaign, $user) ? 'applied' : 'ready',
            'profile' => $staff->profile($user, $employee, $locale),
            'prefill' => $staff->prefill($user, $employee, $locale),
        ];
    }

    /**
     * Where an invitation-only vacancy's visitor stands: still to say which
     * address they were invited with, or let through with it. Null for any
     * other campaign.
     *
     * @return array<string, mixed>|null
     */
    private function invitationState(Request $request, string $token, PublicRecruitmentLinkService $links): ?array
    {
        $campaign = $links->campaignForPage($token);
        if (! $campaign->isInvitationOnly()) {
            return null;
        }

        $email = $request->session()->get($this->invitationSessionKey($token));

        if (is_string($email) && app(RecruitmentCampaignInviteService::class)->hasActiveInvite($campaign, $email)) {
            return ['state' => 'ready', 'email' => $email];
        }

        $request->session()->forget($this->invitationSessionKey($token));

        return ['state' => 'check', 'error' => null];
    }

    /** Hashed, so the token never sits in the session store as it is in the URL. */
    private function invitationSessionKey(string $token): string
    {
        return 'careers.invitee.'.hash('sha256', $token);
    }

    private function setLocale(Request $request): string
    {
        $locale = (string) ($request->input('locale') ?: $request->query('lang', 'en'));
        $locale = in_array($locale, ['en', 'ar'], true) ? $locale : 'en';
        app()->setLocale($locale);

        return $locale;
    }

    private function unavailable(): Response
    {
        return response()->view('recruitment.careers.unavailable', status: 404);
    }
}
