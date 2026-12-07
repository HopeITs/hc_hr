<?php

namespace App\Providers;

use App\Http\Middleware\ActiveLivewirePermissionMiddleware;
use App\Listeners\ApplyNotificationPreferences;
use App\Listeners\CopyToLeaveCover;
use App\Listeners\ForgetPushDeviceOnLogout;
use App\Livewire\Features\SupportToasts;
use App\Models\ApplicationForm;
use App\Models\Badge;
use App\Models\Center;
use App\Models\Contract;
use App\Models\ContractAmendment;
use App\Models\DefaultDeliverable;
use App\Models\Employee;
use App\Models\HiringCampaign;
use App\Models\JobPost;
use App\Models\LeaveRequest;
use App\Models\NotificationPreference;
use App\Models\Position;
use App\Models\ProbationReview;
use App\Models\PublicRecruitmentLink;
use App\Models\RecruitmentApplicant;
use App\Models\RecruitmentApplicantFile;
use App\Models\RecruitmentApplicantNote;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentApplicationReview;
use App\Models\RecruitmentCampaignInvite;
use App\Models\RecruitmentHiringConversion;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentInterviewEvaluation;
use App\Models\RecruitmentJobOffer;
use App\Models\RecruitmentRequest;
use App\Models\RecruitmentRequestEvent;
use App\Models\RecruitmentTag;
use App\Models\RecruitmentWorkflowInstanceStep;
use App\Models\User;
use App\Models\Vacancy;
use App\Notifications\Messages\BrandedMailMessage;
use App\Observers\ContractObserver;
use App\Observers\EmployeeObserver;
use App\Observers\RecruitmentApplicantObserver;
use App\Observers\RecruitmentApplicationObserver;
use App\Observers\RecruitmentCampaignInviteObserver;
use App\Policies\ApplicationFormPolicy;
use App\Policies\BadgePolicy;
use App\Policies\CenterPolicy;
use App\Policies\ContractPolicy;
use App\Policies\DefaultDeliverablePolicy;
use App\Policies\DigitalIdPolicy;
use App\Policies\EmployeePolicy;
use App\Policies\HiringCampaignPolicy;
use App\Policies\JobPostPolicy;
use App\Policies\LeaveRequestPolicy;
use App\Policies\PositionPolicy;
use App\Policies\ProbationReviewPolicy;
use App\Policies\PublicRecruitmentLinkPolicy;
use App\Policies\RecruitmentApplicantFilePolicy;
use App\Policies\RecruitmentApplicantNotePolicy;
use App\Policies\RecruitmentApplicantPolicy;
use App\Policies\RecruitmentApplicationPolicy;
use App\Policies\RecruitmentApplicationReviewPolicy;
use App\Policies\RecruitmentCampaignInvitePolicy;
use App\Policies\RecruitmentHiringConversionPolicy;
use App\Policies\RecruitmentInterviewEvaluationPolicy;
use App\Policies\RecruitmentInterviewPolicy;
use App\Policies\RecruitmentJobOfferPolicy;
use App\Policies\RecruitmentRequestEventPolicy;
use App\Policies\RecruitmentRequestPolicy;
use App\Policies\RecruitmentTagPolicy;
use App\Policies\RecruitmentWorkflowInstanceStepPolicy;
use App\Policies\VacancyPolicy;
use App\Services\ActivityLogger;
use App\Services\Assistant\ChatModel;
use App\Services\Assistant\ModelRouter;
use App\Services\Monitoring\SecurityMonitor;
use App\Services\Notifications\MinishlinkPushClient;
use App\Services\Notifications\NotificationPreferenceGate;
use App\Services\Notifications\PushClient;
use App\Services\Recruitment\Privacy\ConfiguredRetentionPolicy;
use App\Services\Recruitment\Privacy\RetentionPolicy;
use App\Services\Recruitment\Scanning\ClamdScanner;
use App\Services\Recruitment\Scanning\DisabledScanner;
use App\Services\Recruitment\Scanning\RecruitmentFileScanner;
use App\Services\RecruitmentIndicatorRules;
use App\Services\SalaryCipher;
use App\Support\Permissions\PermissionCacheGeneration;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ActivityLogger::class, function ($app) {
            return new ActivityLogger;
        });

        // Its dedupe counters live in the cache, so one instance is plenty.
        $this->app->singleton(SecurityMonitor::class);

        // Remembers each person's groups for one request (or one queued job), never longer:
        // joining or leaving a group must take effect on the next request.
        $this->app->scoped(\App\Services\Folders\FolderAccess::class);

        // One catalogue lookup per request: every "add to dashboard" button on a page shares it.
        $this->app->scoped(\App\Support\Dashboard\DashboardLayout::class);

        // The seam for the organization's retention decision: bind another
        // RetentionPolicy here once the periods are confirmed.
        $this->app->bind(RetentionPolicy::class, ConfiguredRetentionPolicy::class);
        // Critical positions: the AI re-ranking layer is a no-op unless a real one is bound.
        $this->app->bind(\App\Contracts\CandidateAiRanker::class, \App\Services\CriticalPositions\NullCandidateAiRanker::class);

        $this->app->bind(RecruitmentFileScanner::class, fn () => config('recruitment-uploads.scanner.driver') === 'clamd'
            ? new ClamdScanner
            : new DisabledScanner);
        $this->app->singleton(RecruitmentIndicatorRules::class);

        // Singleton so the Encrypter - and the "this host cannot read the
        // figures" warning that goes with it - is built once per request
        // rather than once per contract row rendered.
        $this->app->singleton(SalaryCipher::class);

        // The assistant asks whichever configured AI provider answers first.
        $this->app->bind(ChatModel::class, ModelRouter::class);

        // Notification preferences (docs/notifications/architecture.md): the
        // gate caches each person's row for one request / queued job; the
        // push client is the network edge the tests replace with a fake.
        $this->app->scoped(NotificationPreferenceGate::class);
        $this->app->bind(PushClient::class, MinishlinkPushClient::class);

        // Sends or flashes the toasts raised through WithFeedback::toast().
        // Registered while booting, not in boot(): Livewire attaches the hooks
        // it knows about during its own boot, so one added afterwards is never
        // called, and this one has to run ahead of Livewire's event hook.
        $this->app->booting(fn () => Livewire::componentHook(SupportToasts::class));
    }

    public function boot(): void
    {
        // Set here, not in bootstrap/app.php: that callback runs before .env is loaded.
        if ($trustedProxies = config('app.trusted_proxies')) {
            \Illuminate\Http\Middleware\TrustProxies::at($trustedProxies === '*' ? '*' : explode(',', $trustedProxies));
        }

        // A new account on the organisation's domain joins the all-staff mail list as
        // pending (MailList::queueNewAccount). It must never stop an account being made.
        User::created(function (User $user): void {
            try {
                \App\Models\MailList::queueNewAccount($user);
            } catch (Throwable $e) {
                report($e);
            }
        });

        // The rest of a person's lists follow the same way, by the rules of the lists (MailListSync):
        // a hire (an account or a contract) queues them as pending on the lists they belong on, and
        // leaving (the employee turned inactive) flags them for removal at the control panel.
        // Nothing here may stop a hire or a departure.
        $lists = fn (callable $work) => function ($model) use ($work): void {
            try {
                $work($model, app(\App\Services\MailListSync::class));
            } catch (Throwable $e) {
                report($e);
            }
        };

        User::created($lists(fn ($user, $sync) => $user->profile && $sync->queueForPerson($user->profile, auth()->id())));

        // A bulk import or command would queue hundreds at once: the check page does that on demand.
        Contract::created($lists(fn ($contract, $sync) => ! app()->runningInConsole() && $contract->is_active
            && $contract->employee && $sync->queueForPerson($contract->employee, auth()->id())));

        Employee::updated($lists(function ($employee, $sync): void {
            if (! $employee->wasChanged('is_active')) {
                return;
            }

            $employee->is_active ? $sync->unflagLeaving($employee) : $sync->flagLeaving($employee);
        }));

        // Spatie forgets its cache key on every grant or revocation; User drops
        // its memoized roles and permissions when the generation moves on.
        Event::listen(function (KeyForgotten $event): void {
            if ($event->key === config('permission.cache.key')) {
                PermissionCacheGeneration::bump();
            }
        });

        // A device calls about every 30 seconds and posts its log in bursts: generous per device,
        // and by address when it does not say who it is.
        RateLimiter::for('iclock', fn (Request $request) => Limit::perMinute(300)
            ->by((string) ($request->query('SN') ?? $request->query('sn') ?? $request->ip())));
        // The agent calls every ten minutes, in a few batches. Per key (or per address when it sends none).
        RateLimiter::for('attendance-agent', fn (Request $request) => Limit::perMinute(60)
            ->by(sha1((string) ($request->bearerToken() ?: $request->ip()))));
        RateLimiter::for('careers-view', fn (Request $request) => Limit::perMinute(60)
            ->by($request->ip()));
        // Asking "is this address invited?" tells the asker, so it is the one
        // question on the public page that has to be slowed down.
        RateLimiter::for('careers-invitation', fn (Request $request) => [
            Limit::perMinute(6)->by($request->ip().'|'.hash('sha256', (string) $request->route('token'))),
            Limit::perHour(40)->by($request->ip()),
        ]);
        RateLimiter::for('careers-submit', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip().'|'.hash('sha256', (string) $request->route('token'))),
            Limit::perHour(30)->by($request->ip()),
        ]);

        // Applies wherever Rules\Password::defaults() is used (registration,
        // reset, and the settings screen).
        //
        // 12 characters rather than 8: length is what defeats offline cracking,
        // and a passphrase is easier to remember than a short string with
        // symbol requirements bolted on. No character-class rules, which push
        // users toward predictable substitutions; uncompromised() checks the
        // password against the Have I Been Pwned k-anonymity range API instead,
        // which catches the passwords that are actually being sprayed.
        PasswordRule::defaults(fn () => $this->app->isProduction()
            ? PasswordRule::min(12)->max(255)->uncompromised()
            : PasswordRule::min(12)->max(255));

        Gate::policy(Badge::class, BadgePolicy::class);
        Gate::policy(Center::class, CenterPolicy::class);
        Gate::policy(Contract::class, ContractPolicy::class);
        Gate::policy(ProbationReview::class, ProbationReviewPolicy::class);
        // An amendment is part of its contract: the same policy decides both.
        Gate::policy(ContractAmendment::class, ContractPolicy::class);
        Gate::policy(DefaultDeliverable::class, DefaultDeliverablePolicy::class);
        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(LeaveRequest::class, LeaveRequestPolicy::class);
        Gate::policy(Position::class, PositionPolicy::class);
        Gate::policy(RecruitmentRequest::class, RecruitmentRequestPolicy::class);
        Gate::policy(RecruitmentApplicantFile::class, RecruitmentApplicantFilePolicy::class);
        Gate::policy(RecruitmentApplicant::class, RecruitmentApplicantPolicy::class);
        Gate::policy(RecruitmentApplication::class, RecruitmentApplicationPolicy::class);
        Gate::policy(RecruitmentApplicationReview::class, RecruitmentApplicationReviewPolicy::class);
        Gate::policy(RecruitmentTag::class, RecruitmentTagPolicy::class);
        Gate::policy(RecruitmentApplicantNote::class, RecruitmentApplicantNotePolicy::class);
        Gate::policy(RecruitmentWorkflowInstanceStep::class, RecruitmentWorkflowInstanceStepPolicy::class);
        Gate::policy(Vacancy::class, VacancyPolicy::class);
        Gate::policy(HiringCampaign::class, HiringCampaignPolicy::class);
        Gate::policy(JobPost::class, JobPostPolicy::class);
        Gate::policy(ApplicationForm::class, ApplicationFormPolicy::class);
        Gate::policy(PublicRecruitmentLink::class, PublicRecruitmentLinkPolicy::class);
        Gate::policy(RecruitmentRequestEvent::class, RecruitmentRequestEventPolicy::class);
        Gate::policy(RecruitmentCampaignInvite::class, RecruitmentCampaignInvitePolicy::class);
        // Team 2 (Phase 2 Task 7)
        Gate::policy(RecruitmentInterview::class, RecruitmentInterviewPolicy::class);
        // Team 2 (Phase 2 Task 8)
        Gate::policy(RecruitmentInterviewEvaluation::class, RecruitmentInterviewEvaluationPolicy::class);
        // Team 2 (Phase 2 Task 9)
        Gate::policy(RecruitmentJobOffer::class, RecruitmentJobOfferPolicy::class);
        // Team 2 (Phase 2 Task 10)
        Gate::policy(RecruitmentHiringConversion::class, RecruitmentHiringConversionPolicy::class);

        // Public digital-ID card management (access-policy.md §9 A2D-Q5).
        Gate::define('digital-id.view', [DigitalIdPolicy::class, 'view']);
        Gate::define('digital-id.manage', [DigitalIdPolicy::class, 'manage']);
        Gate::define('digital-id.report-lost', [DigitalIdPolicy::class, 'reportLost']);

        // D3 / DEC-08: in-app feedback is read by the IT team only.
        Gate::define('feedback.read', fn (User $user): bool => $user->canReadFeedback());

        Livewire::setUpdateRoute(function ($handle) {
            return Route::post('/livewire/update', $handle)
                ->middleware(['web', ActiveLivewirePermissionMiddleware::class])
                ->prefix(LaravelLocalization::setLocale());
        });

        Blade::directive('glyph', function ($expr) {
            return '<?php echo app(\App\Support\Arabic::class)->glyphs('.$expr.'); ?>';
        });

        Builder::macro('whereLikeAny', function ($fields, string $search) {
            $fields = Arr::wrap($fields);
            if ($search === '' || $search === null) {
                return $this;
            }

            return $this->where(function ($q) use ($fields, $search) {
                foreach ($fields as $field) {
                    $q->orWhere($field, 'like', "%{$search}%");
                }
            });
        });

        Builder::macro('search', function ($fields, $string) {
            if (! $string) {
                return $this;
            }

            $fields = Arr::wrap($fields);

            return $this->where(function ($query) use ($fields, $string) {
                foreach ($fields as $field) {
                    $query->orWhere($field, 'like', '%'.$string.'%');
                }

            });

        });
        Builder::macro('findBySlug', function ($fields, $string) {
            if (! $string) {
                return $this;
            }

            $fields = Arr::wrap($fields);

            return $this->where(function ($query) use ($fields, $string) {
                foreach ($fields as $field) {
                    $query->orWhere($field, 'like', '%'.$string.'%');
                }

            });

        });

        Blade::if('activerole', function (...$roles) {
            $user = auth()->user();

            return $user?->activeRoleIs(...$roles) ?? false;
        });

        Blade::if('notactiverole', function (...$roles) {
            return auth()->check() && ! auth()->user()->activeRoleIs(...$roles);
        });

        Blade::if('activepermission', function (string $permission) {
            return auth()->user()?->hasActivePermission($permission) ?? false;
        });

        Contract::observe(ContractObserver::class);
        Employee::observe(EmployeeObserver::class);

        // The Policies folder: a file added, renamed or deleted there is a
        // policy added, renamed or deleted (PolicySync). "Added" waits for
        // the file itself to be stored, which MediaHasBeenAddedEvent marks.
        Event::listen(fn (\Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent $event) => app(\App\Services\Policies\PolicySync::class)->added($event->media));
        \Spatie\MediaLibrary\MediaCollections\Models\Media::updated(function (\Spatie\MediaLibrary\MediaCollections\Models\Media $media): void {
            if ($media->wasChanged('name')) {
                app(\App\Services\Policies\PolicySync::class)->renamed($media);
            }
        });
        \Spatie\MediaLibrary\MediaCollections\Models\Media::deleted(fn (\Spatie\MediaLibrary\MediaCollections\Models\Media $media) => app(\App\Services\Policies\PolicySync::class)->deleted($media));

        // Team 2 (Phase 2): rules that must hold for every path that writes
        // these records — Team 1's public form included — without that code
        // being modified. Phone-duplicate hint; submission audit; a used
        // invite is final.
        RecruitmentApplicant::observe(RecruitmentApplicantObserver::class);
        RecruitmentApplication::observe(RecruitmentApplicationObserver::class);
        RecruitmentCampaignInvite::observe(RecruitmentCampaignInviteObserver::class);

        // Preferences are applied around the notification classes, which stay
        // untouched. Registered here by method name (not handle()), so event
        // discovery does not register them a second time.
        // First: NotificationSending stops at the first listener that answers, and the
        // preferences listener answers false when the manager turned the bell off.
        Event::listen(NotificationSending::class, [CopyToLeaveCover::class, 'copy']);
        Event::listen(NotificationSending::class, [ApplyNotificationPreferences::class, 'apply']);
        Event::listen(Logout::class, [ForgetPushDeviceOnLogout::class, 'forget']);

        // A preference saved mid-request must count for the rest of it.
        $forgetPreference = fn (NotificationPreference $preference) => $this->app->make(NotificationPreferenceGate::class)
            ->forget((int) $preference->user_id);
        NotificationPreference::saved($forgetPreference);
        NotificationPreference::deleted($forgetPreference);

        $this->brandAuthEmails();
    }

    /**
     * Laravel's password-reset and verify-email messages, rebuilt from the
     * lang files with the security note the branded template shows. The
     * links are the ones Laravel would build itself.
     */
    private function brandAuthEmails(): void
    {
        ResetPassword::toMailUsing(fn (object $notifiable, string $token) => (new BrandedMailMessage)
            ->subject(__('mail.reset_password.subject'))
            ->preheader(__('mail.reset_password.preheader'))
            ->line(__('mail.reset_password.intro', ['app' => config('app.name')]))
            ->action(__('mail.reset_password.action'), url(route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false)))
            ->line(trans_choice('mail.reset_password.expires', (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire')))
            ->notice(__('mail.reset_password.notice')));

        VerifyEmail::toMailUsing(fn (object $notifiable, string $url) => (new BrandedMailMessage)
            ->subject(__('mail.verify_email.subject'))
            ->preheader(__('mail.verify_email.preheader'))
            ->line(__('mail.verify_email.intro'))
            ->action(__('mail.verify_email.action'), $url)
            ->line(trans_choice('mail.verify_email.expires', (int) config('auth.verification.expire', 60)))
            ->notice(__('mail.verify_email.notice', ['app' => config('app.name')])));
    }
}
