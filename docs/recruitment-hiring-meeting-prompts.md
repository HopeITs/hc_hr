# Recruitment: hiring-meeting prompts (M1–M7)

Seven self-contained prompts that implement the decisions of the last hiring meeting.
Each one is written to be pasted into (or pointed at from) a fresh Claude Code session in this repository.
The matching ClickUp tasks live in the list **HR System** and are named `M1` … `M7`; they link back to this file.

## How to use a prompt

1. Open a new Claude Code session in the repository root.
2. Set the model and effort named in the prompt's **Model setup** block before the first message.
3. Send `/hiring M<n>`. It reads the shared rules and that task's section only, checks the start state, plans, builds, and closes the task with a handoff file. (`/clickup-task-runner M<n>` does the same work and also writes the ClickUp report and moves the status; it must still finish with the handoff.)
4. One prompt per session. Do not chain two prompts in one session: the context of the first crowds out the second.
5. A task is finished when its handoff file exists in `docs/recruitment-hiring-meeting-handoffs/`, not when the chat says so.

## Order and dependencies

| ID | Title | Size | Max duration | Model | Effort | Depends on |
|---|---|---|---|---|---|---|
| M1 | Job ad shows city + job title only | Small | 4 h | `claude-sonnet-5-5` | medium | none |
| M2 | Job offer fully prefilled, still editable | Small | 4 h | `claude-sonnet-5-5` | medium | none |
| M3 | Remove finance approval; notify accountant and HR Syria with notes | Medium, sensitive | 16 h | `claude-opus-5-5` | high | none |
| M4 | Limited keywords, match score, top-30 shortlist | Medium | 16 h | `claude-opus-5-5` | high | none |
| M5 | Center Keeper: campaign with no application stage | Medium | 16 h | `claude-opus-5-5` | high | M4 |
| M6 | Red/green evaluation indicators replace yes / maybe / no | Large | 32 h | `claude-fable-5-2` | high | none |
| M7 | Automatic selection after interviews | Medium | 12 h | `claude-opus-5-5` | high | M6 |

Suggested order: M1 → M2 → M3 → M4 → M5 → M6 → M7. M1, M2, M3, M4 and M6 are independent and may run in parallel sessions, each on its own branch.

## Rules shared by every prompt

Read these once; each prompt assumes them.

- Read `CLAUDE.md` first. It is the source of truth for architecture, security-critical rules and the brand.
- The file paths and line numbers quoted below were correct on 2026-12-01. Verify each one before editing; if the code has moved, follow the code, not this file.
- `docs/recruitment-current-implementation-ar.md` is out of date (it says the ATS, interviews and offers are not built; they are). Do not rely on it.
- Authorization is permission + policy + scope (`docs/recruitment-authorization.md`). Every query goes through `visibleTo()`. A UI check is never the only guard.
- City scoping goes through `Position::scopeInCity` and nothing else.
- Test fixture roles hold only the permissions passed to `makeUser`; they do not get the automatic grants.
- Livewire 4 tests: a `ModelNotFoundException` inside a component call is a 404, so assert `->assertNotFound()`.
- Brand: no new hue. Statuses are icon + words + fill shape, through `<x-status>`, `<x-tag>`, `<x-button>`, `<x-card>`. Use the semantic utilities; never `dark:` pairs. `IdentityComponentsTest` must pass.
- Every user-facing string exists in Arabic and English (`resources/lang/{ar,en}`), and every screen is checked in RTL.
- Migrations are forward-safe on MySQL and on SQLite `:memory:` (the test database). Never use `change()` on a table that others cascade from under SQLite.
- A product decision the prompt leaves open is not yours to take: ask the user one short question with the options, then continue.
- Finish with: the nearest tests, then `./vendor/bin/pint --dirty`. Report failing tests honestly.
- Commit on a task branch only. Never push, merge or open a PR unless the user asks in the conversation.

## Start state (run before planning)

1. `git status` is clean, or the work goes into a separate worktree; never stash or discard the user's changes. Branch from `origin/main` as `task/<clickup id>-<slug>`.
2. For each task under **Depends on**: its handoff `docs/recruitment-hiring-meeting-handoffs/M<n>.md` exists with `Status: done`, and what it lists under "Delivered" is present on `main`. Run the test files it names; they must pass.
3. If a check fails, report exactly what failed and stop. Never stub, fake or rebuild an upstream task.

## Finish: the handoff

The handoff file is how a finished task is handed to the next session. A later session does not see this chat.

1. The task's **Done when** is met, with the real test output.
2. Write `docs/recruitment-hiring-meeting-handoffs/M<n>.md` from `_TEMPLATE.md` in that folder. Copy signatures, names and config keys from the code as it is on the branch. Record every answer the user gave to an open question, and every deviation from the prompt with its reason.
3. Commit the handoff in the same commit as the task's work.
4. The final chat message is short: what changed, the branch and commit, the test result, what was not verified, and the path of the handoff file.
5. If the session runs out of context before the task is done, stop: write what is done, what is next and which test is red under "In progress", set `Status: in progress`, and tell the user to resume in a new session with `/hiring M<n>`.

---

## M1 — Job ad shows city + job title only

### Model setup

- **Model:** `claude-sonnet-5-5`. **Effort:** medium. **Max duration:** 4 hours.
- **Why this model:** a contained view and string change with no schema work and no security surface. A larger model adds cost, not quality.
- **Skills to load:** `tailwindcss-development`, `livewire-development`.
- **Working style:** no plan mode needed. Read the four files named below, then edit. Verify in the browser preview, because the poster is visual and tests cannot judge its layout.
- **Escalate to `claude-opus-5-5` if:** a migration turns out to be needed, or published versions stop rendering.

### Context

Source: hiring meeting, stage 2. Decision: the published job ad contains only the city and the job title under the heading "We Are Hiring".

Current state:
- `resources/views/components/recruitment/hope-center-job-post-svg.blade.php` draws city, program and job title. The PNG export (story and post formats) lives in `resources/views/livewire/recruitment/job-posts/editor.blade.php`.
- `app/Services/RecruitmentJobPostService.php` builds the titles ("We're Hiring — {title}" / "مطلوب متطوع — {title}") and a body from `required_skills` and `required_experience_years`.
- `app/Livewire/Recruitment/JobPosts/Editor.php` requires city, program and job title to publish.
- `resources/views/recruitment/careers/show.blade.php` shows weekly hours, contract type, period, deadline, age range, responsibilities and qualifications, fed by `RecruitmentApplicationFormService::formContext`.

### Do

1. Poster and ad: show only "We Are Hiring", the city and the job title, in both export formats and both locales. Remove the program line and rebalance the layout so no empty gap is left.
2. Publishing: program is no longer required and no longer shown. Do not drop columns and do not rewrite stored `job_post_versions`; versions published earlier must still render.
3. Stop generating the ad body from skills and experience; new versions carry no body.
4. Careers page: the header shows city + job title only. Remove the details block (hours, contract, period, age, responsibilities, qualifications, deadline). The application form is unchanged and the campaign closing date is still enforced on the server.
5. Remove `formContext` keys that nothing reads any more; keep every key the form wizard still needs.
6. Update the language files and delete strings that became unused.

### Constraints

No migration is expected. If you find one is needed, stop and say why before writing it.

### Tests

Extend the nearest job-post and careers tests under `tests/Feature/Recruitment`:
- publishing succeeds without a program;
- the careers page shows city and title and none of the removed details;
- an older published version still renders.

### Done when

The tests pass, the poster renders correctly in Arabic and English in both formats (checked in the editor page in the browser), and the report lists what was removed.

### Depends on

None.

---

## M2 — Job offer fully prefilled, still editable

### Model setup

- **Model:** `claude-sonnet-5-5`. **Effort:** medium. **Max duration:** 4 hours.
- **Why this model:** small in size, one form and one support class. The only risk is the pay-figure rules, which are spelled out below.
- **Skills to load:** `livewire-development`, `laravel-best-practices`.
- **Working style:** before any edit, read the "Pay figures (security-critical)" section of `CLAUDE.md` in full and restate to yourself the three rules in Constraints. Then read the form, the support class and the service.
- **Escalate to `claude-opus-5-5` if:** the change needs to touch `EncryptedSalary`, `SalaryCipher` or `preserveHiddenPay` themselves rather than only call them.

### Context

Source: hiring meeting, stage 5. Decision: every field of the job offer is filled in automatically and stays editable.

Current state:
- `app/Support/Recruitment/ApprovedRequestTerms.php` prefills, on create only, from the approved request's latest position detail: salary, currency, salaryPer, contractTypeId, employmentType (service contracts only), place (from `volunteer_type`), weeklyHours, startDate, endDate.
- Typed by hand today: `probationDays` (required in `RecruitmentJobOfferService::validateTerms`), notes, employmentType for trial contracts, and place when the request has none. Nothing is prefilled when the vacancy has no request.
- Form: `app/Livewire/Recruitment/Offers/Form.php`, `Revise.php`, `resources/views/livewire/recruitment/offers/form.blade.php`.

### Do

1. Prefill the remaining fields on create: probation days, employment type for every contract type, and place. Take each value from the most specific source that exists: the approved request's position detail, then the vacancy's `Position` (and its center and city), then the contract type's own default.
2. Find how the contract module already derives a probation period and reuse that rule. Only if none exists, add `config('recruitment.offer.default_probation_days')` and ask the user for the number.
3. A vacancy with no request (direct opening) gets the same prefill from the position and the contract type.
4. Every prefilled field stays editable. The existing "differs from the request" marker covers the newly prefilled fields too.
5. Edit and revise keep loading from the current version, not from the request.
6. Show one short hint on the form saying the values came from the request and can be changed.

### Constraints (security-critical)

- Salary is encrypted with `EncryptedSalary`.
- `User::canViewSalary()` decides who sees a figure. A role that may not see figures gets them withheld on load and preserved on save; a figure is never sent to a browser that may not see it.
- A figure that could not be decrypted is never overwritten.

### Tests

Extend the offer tests under `tests/Feature/Recruitment`:
- every field is prefilled when a request exists;
- prefill for a direct opening;
- an edited value is saved and marked as differing;
- a salary-blind role saves without losing the figure.

Also run `php artisan test tests/Feature/Access tests/Feature/Lifecycle`.

### Done when

A new offer for a normal request opens with no empty required field, and the tests pass.

### Depends on

None.

---

## M3 — Remove finance approval; notify accountant and HR Syria with notes

### Model setup

- **Model:** `claude-opus-5-5`. **Effort:** high. **Max duration:** 16 hours (2 days).
- **Why this model:** the approval workflow is in production use. The task changes a versioned workflow, migrates requests in flight, and widens who may view a request. A mistake strands a request or leaks one.
- **Skills to load:** `laravel-best-practices`, `database-migrations`, `laravel-security`, `livewire-development`, `testing-best-practices`.
- **Working style:**
  - Start in plan mode. Map every reference to the finance step before touching one (use an `Explore` subagent with breadth "very thorough" on `FinanceApproval`, `approve-finance` and `finance_approver_position_title`).
  - Ask the two open questions (below) before coding.
  - Write the in-flight migration test first; it is the part most likely to go wrong.
  - Before finishing, run `/security-review` on the branch and fix what it finds.
- **Do not downgrade the model** for this task.

### Context

Source: hiring meeting, stage 1. Decisions already taken by the product owner:
- The approval order stays: direct manager, then governorate HR.
- The organisation-wide finance approval step is removed (the head of accountants is covered as a governorate accountant).
- Two new notify-only parties: the governorate accountant and HR Syria. Each may add a note that everyone concerned with the request can see.
- The governorate accountant is whoever actively holds a position whose department is the financial department, in the request's city.

Current state:
- Steps are seeded by `database/seeders/RecruitmentWorkflowSeeder.php` (run from a migration): ManagerApproval, FinanceApproval, GovernorateHrApproval, plus HrSyriaDirectOpenApproval for direct openings. Keys are in `app/Enums/WorkflowStepKey.php`.
- The finance approver is the holder of the position titled `config('recruitment.finance_approver_position_title')`, falling back to the person-level permission `recruitment-requests.approve-finance`; resolved in `RecruitmentApproverResolver` and `RecruitmentScopeResolver`.
- Finance logic is also referenced in `RecruitmentWorkflowInstanceService`, `RecruitmentApprovalTrack`, `RecruitmentApproverEligibility`, `RecruitmentEditableFields`, `RecruitmentRequestChangeClassifier` and `RecruitmentDirectOpenService`.
- Notifications are sent from `app/Services/RecruitmentNotifier.php`. Every step is an approval with exactly one approver; there is no notify-only concept.
- `recruitment_request_comments` exists (`RecruitmentCommentType`: General, DecisionReason) and renders read-only in `resources/views/livewire/recruitment/requests/details.blade.php`, but no code creates a comment.

### Open questions (ask before coding)

1. Are the two notifications sent when the request is submitted (assumed) or after the final approval?
2. Which department record is "the financial department"? Store its stable key in `config/recruitment.php`.

### Do

1. Remove the finance approval from new requests by publishing a new workflow definition version without it. Never edit a version that instances already used. Remove the finance special cases listed above, including the organisation-wide visibility the finance approver had. Finished finance steps on old requests still show in the approval track.
2. Requests in flight: a request waiting on the finance step must not be stranded. In the migration, mark that step as skipped by the system with a recorded event, advance to governorate HR and notify the new assignee. Idempotent, and safe on SQLite and MySQL.
3. Notify-only parties, sent on submission and again on resubmission, never blocking the flow:
   - governorate accountants: all active holders of financial-department positions in the request's city, resolved through `Position::scopeInCity`; if there are none, tell HR the same way `MissingRecruitmentApprover` does;
   - HR Syria (`HR-SYR`): skipped when HR-SYR is already the governorate HR approver of this request, so nobody is notified twice.
4. Give the notified parties view access to that request through `RecruitmentScopeResolver` (policy and scope). Show them in the approval track as "notified" with `<x-status>`. They have no approve or reject action.
5. Notes: the notified parties, the approvers and the requester can write a General comment on the request page. Everyone who can open the request sees all notes with author, role and time. Notes are append-only. Adding one notifies the requester and the current approver.
6. Retire `recruitment-requests.approve-finance` and `finance_approver_position_title` once nothing reads them. The permission is removed in a migration with a working `down()`.
7. New notification classes follow the existing ones.

### Constraints

Everything that changes state runs in a transaction and writes a `recruitment_request_events` row.

### Tests

Under `tests/Feature/Recruitment`:
- a new request has two approval steps in the right order;
- accountant resolution by city through `scopeInCity`: in the city, in another city, none, several;
- HR-SYR is not notified twice for a request whose governorate HR is HR-SYR;
- an in-flight finance step is skipped and the request advances;
- a notified user can view and add a note but cannot approve;
- a user outside the request cannot see the note;
- the direct-opening flow still works.

Run `php artisan test tests/Feature/Recruitment tests/Feature/Access tests/Feature/Lifecycle`.

### Done when

The tests pass, no reference to the finance approval remains outside history rendering, and the report states how many in-flight requests the migration would move on the current database (count them read-only; do not run the migration on a live database without the user's word).

### Depends on

None.

---

## M4 — Limited keywords, match score, top-30 shortlist

### Model setup

- **Model:** `claude-opus-5-5`. **Effort:** high. **Max duration:** 16 hours (2 days).
- **Why this model:** a scoring formula, a ranking run that must be idempotent under concurrency, and a status move that must stay silent. The correctness is in the edge cases.
- **Skills to load:** `laravel-best-practices`, `database-migrations`, `livewire-development`, `testing-best-practices`.
- **Working style:**
  - Start in plan mode. Write down the score formula and the ranking algorithm in plain words and confirm the keyword limit with the user before coding.
  - Build in this order: keyword input → stored score → list sorting → automatic run. Each step is testable on its own.
  - Write the idempotency and tie-break tests before the ranking code.
- **Escalate to `claude-fable-5-2` if:** the CV analyzer itself (`app/Services/Recruitment/Cv/**`) needs restructuring rather than a lowered cap.

### Context

Source: last hiring meeting. Decisions: keywords per vacancy are limited in number; at most the 30 best-matching CVs are shortlisted; the others are archived silently, with no rejection notice.

Current state:
- Skill keywords come from the free-text `required_skills` on the request's position detail (`RecruitmentCvAnalysisService`), split and capped at 30 terms in `app/Services/Recruitment/Cv/CvAnalyzer.php`. No request screen writes `required_skills`.
- A CV gets a per-facet result (experience, education, skills `{outcome, matched, total, items}`) in `RecruitmentCvAnalysis.comparison_json`. There is no overall score. The analysis job runs after the virus scan.
- `app/Livewire/Recruitment/Applicants/ApplicationTable.php` sorts by `submitted_at` descending; the indicator column is computed per page and cannot be sorted.
- Status moves: `app/Services/RecruitmentApplicationStatusService.php`. Campaign close and expiry: `HiringCampaignService`, `ExpireDueHiringCampaigns`, `SyncRecruitmentCampaignStates`.

### Open question (ask before coding)

The maximum number of keywords per vacancy. Proposed: 10.

### Do

1. Keywords: add a keyword input (chips) to the request form, stored in `required_skills` through `RecruitmentRequestDraftService`. Limits from config: `recruitment.cv.max_keywords` and 60 characters each. Validate on the server; trim and de-duplicate. Lower the analyzer's cap to the same config value. Existing requests with more terms keep working (the analyzer takes the first N).
2. Match score: one score per application, computed from the stored analysis. Keyword match is the main part; the experience and education outcomes are the smaller part. Weights live in `config/recruitment.php`, the formula is documented in a short docblock, and the score is stored with the criteria version so an old score stays explainable. No CV or an unreadable CV scores 0.
3. Applicants list: show the score and allow sorting and filtering by it (a stored column, no per-page computation).
4. Automatic shortlist when a campaign closes or expires: rank the applications that are still unscreened, move the top `recruitment.cv.shortlist_limit` (30) to Shortlisted and the others to Archived. A tie at the cut is broken by the earlier `submitted_at`. Each move is recorded as a system decision with a reason, in one transaction per campaign, under a lock, and idempotent.
5. Silent archive: the Archived move dispatches no `SendRecruitmentRejectionNotice` and no mail. Prove it with a test.
6. Do not rank while analyses are pending: if any CV of the campaign is still in scan or analysis, wait and retry from the scheduled command. After a bounded wait, rank with what exists and log which CVs were missing.
7. HR can bring an archived applicant back to the shortlist by hand (add the manual move if it does not exist). Applications HR already moved by hand are never touched by the automatic run.
8. A campaign with fewer than 30 applicants: shortlist everyone with a score above zero; leave zero-score applications for HR instead of archiving them, and say so on the campaign page.

### Constraints

- Privacy and retention rules of the recruitment module are unchanged (`SweepRecruitmentRetention`).
- The 500-row bulk limit in the status service must not silently truncate the automatic run.

### Tests

- keyword limit validation;
- the score formula against fixtures;
- ranking, tie-break and idempotency;
- the wait on pending analyses;
- no rejection notice on archive;
- manual restore;
- applications moved by HR are untouched.

Run `php artisan test tests/Feature/Recruitment`.

### Done when

The tests pass, a second run of the ranking changes nothing, and the handoff states the formula, the weights and limits chosen, and how a campaign is excluded from the automatic run (M5 needs it).

### Depends on

None.

---

## M5 — Center Keeper: campaign with no application stage

### Model setup

- **Model:** `claude-opus-5-5`. **Effort:** high. **Max duration:** 16 hours (2 days).
- **Why this model:** a new campaign mode cuts across publishing rules, the public endpoint, identity matching, file scanning and every screen that assumes an application has form answers.
- **Skills to load:** `laravel-best-practices`, `laravel-security`, `livewire-development`, `testing-best-practices`.
- **Working style:**
  - Start in plan mode. First list every place that reads form answers, CV analysis or matching indicators of an application (use an `Explore` subagent); each one must cope with an application that has none.
  - Read the handoff `docs/recruitment-hiring-meeting-handoffs/M4.md` and confirm M4 is on `main` before branching; this task edits the same files and must exclude the new mode from M4's ranking, through whatever M4's handoff names for that.
  - Check the careers page and the add-candidate form in the browser in both locales.

### Context

Source: hiring meeting. Decision: for the Center Keeper post the application stage is dropped. The vacancy is announced, then candidates are interviewed, because candidates come informally from the neighbourhood and acquaintances.

Current state:
- Modes in `app/Enums/RecruitmentCampaignLinkMode.php`: internal, public_open, invitation_only. Every mode needs a published application form (`HiringCampaignService::assertPublishable` / `assertReadyToOpen`); the audience is locked once set.
- Applications are created only by `PublicRecruitmentApplicationService` from the public controller. Nothing in `app/Livewire/Recruitment/Applicants/**` adds an applicant by hand.
- Status moves start at Submitted; interviews require Shortlisted (`RecruitmentApplicationStatusService`).
- "Center Keeper" appears only in seed data, never in recruitment logic.

### Do

1. Add a campaign mode with no application stage (for example `no_application`). Such a campaign needs a published job post but no form, no public link and no invites. Opening and closing work as for the other modes.
2. Preselect this mode when the vacancy's position title is in `config('recruitment.no_application_position_titles')`, seeded with the Center Keeper title as it exists in the positions data, in both locales. HR can choose the mode for any vacancy and can change the preselection until the audience is locked. No title is hard-coded in a service.
3. The careers page of such a campaign shows the ad (city + title) and no form. A direct POST to the apply endpoint is refused with the existing generic error.
4. "Add candidate" on the applicants list of such a campaign, for HR of the scope only (a new permission or the existing manage one, enforced in policy and scope): name, phone, optional email, optional CV, optional note.
   - Reuse `RecruitmentApplicantIdentityService` so a returning person is matched, not duplicated.
   - The same person cannot be added twice to one campaign.
   - An uploaded CV goes through the same quarantine and scan as public uploads (`RecruitmentApplicantFileService`).
5. The application is created directly as Shortlisted, with a decision record naming the actor and the source "added by HR", so interviews can be scheduled at once. It has no form answers: every screen that reads answers, CV analysis or matching indicators renders cleanly without them.
6. Exclude these campaigns from the automatic top-30 ranking and the silent archive of M4.
7. The funnel report (`RecruitmentFunnelReport`) counts manually added candidates under their own source.
8. The new mode label uses the shared components.

### Constraints

The privacy audit and the retention sweep apply to manually added applicants like any other.

### Tests

- a campaign of the new mode publishes without a form;
- the apply endpoint is refused;
- add candidate: a new person, a returning person, a duplicate in the same campaign, an HR user outside the scope;
- an interview can be scheduled straight away;
- M4's ranking skips the campaign;
- the other three modes are unchanged.

Run `php artisan test tests/Feature/Recruitment tests/Feature/Access`.

### Done when

The tests pass and a Center Keeper vacancy can go from announcement to a scheduled interview without any application form.

### Depends on

M4.

---

## M6 — Red/green evaluation indicators replace yes / maybe / no

### Model setup

- **Model:** `claude-fable-5-2`. **Effort:** high. **Max duration:** 32 hours (4 days).
- **Why this model:** the largest task of the set. New tables, a resolver, a rebuilt evaluation form, a settings screen, a new summary, and old evaluations that must keep rendering exactly as they were. It needs design judgement across data model and UI at once.
- **Skills to load:** `laravel-best-practices`, `database-migrations`, `livewire-development`, `fluxui-development`, `hc-ui-ux`, `testing-best-practices`.
- **Working style:**
  - Start in plan mode and get the plan approved by the user: data model, how history is preserved, and the screen list.
  - Split the work into commits in this order, each with its tests: (1) catalogue tables, seed and resolver; (2) evaluation form and storage; (3) flags panel on the catalogue; (4) summary and the totals method for M7; (5) settings screen.
  - Parts 3 and 5 are independent of part 2 once part 1 is in; they may go to subagents with a precise brief. Review their diffs yourself before committing.
  - Use `hc-ui-ux` for the form and the summary: the brand has no green, so the green/red meaning must be carried by icon, word and fill shape.
  - Before finishing, run `/code-review` on the branch.
- **Do not downgrade the model** for this task.

### Context

Source: meeting on candidate evaluation indicators (red/green flags). Decisions: the yes / maybe / no recommendation is replaced by a set of indicators, each marked green or red with a note; indicators are recorded both inside and outside the interview.

Programme mapping confirmed by the product owner: "أكاديمية الأطفال" is the existing programme Children University; "تمكين" is the existing Leadership Empowerment & Achievement Program (LEAP); "المشاريع الصغيرة" is Micro Project.

Indicator catalogue to seed (Arabic and English labels):

| Scope | Applies when | Indicators |
|---|---|---|
| General | always | mission alignment (الانسجام مع رسالة المؤسسة), effective communication (التواصل الفعّال), availability (التفرّغ), willingness to learn (الاستعداد للتعلّم), technical skills (مهارات تقنية) |
| Leadership | managerial posts: `job_levels.grade` 1, 3 or 5 | leadership (القيادة) |
| Children University | the position's programme | child protection (حماية الطفل), interactive teaching (التعليم التفاعلي), managing a group of children (إدارة مجموعة أطفال), effective communication with parents (تواصل فعال مع الأهل), study support and progress tracking (الدعم الدراسي وتتبع التطور) |
| Micro Project | the position's programme | field work (عمل ميداني), financial and commercial sense (حس مالي وتجاري), follow-up and documentation (المتابعة والتوثيق), neutrality and fairness (الحياد والعدالة) |
| LEAP | the position's programme | mentoring and accompaniment (إرشاد ومرافقة), labour-market knowledge (معرفة سوق العمل), session facilitation (تيسير جلسات), entrepreneurial thinking (تفكير ريادي) |
| Department | a position with a department and no programme | confidentiality and data protection (السرية وحماية البيانات), accuracy (الدقة), analysis and documentation (تحليل وتوثيق) |
| Center Keeper | by position title | safety (السلامة), cleanliness (النظافة), honesty (الأمانة) |

Current state:
- Evaluation: `app/Livewire/Recruitment/Interviews/EvaluationForm.php` and `evaluation-form.blade.php`; one required recommendation (yes / maybe / no, `RecruitmentEvaluationRecommendation`) and optional pros, cons and notes. `RecruitmentInterviewEvaluationService` validates, bumps `version` and writes a revision; `summary()` only counts recommendations. `RecruitmentInterviewEvaluationNote` is HR's comment on someone else's evaluation, not the evaluator's own note.
- Flags: `RecruitmentApplicationFlag` (green/red, a fixed category and reason, a note), added by HR in `ApplicationFlags.php` through `RecruitmentApplicationFlagService`; not tied to interviews.
- The automatic matching indicators (`RecruitmentMatchingIndicators`, `RecruitmentIndicatorRules`) are a different thing (form and CV rules). Do not merge them with this catalogue, and choose UI wording that keeps the two apart.

### Do

1. Catalogue: new tables and models for evaluation indicators with a scope (general, leadership, programme → `program_id`, department, position title), a bilingual label, an order and an active flag. Seed it from the table above in a migration. Resolve programmes by their existing records; if one is missing, report it and continue rather than fail.
2. Resolver service: given a vacancy's position, return the applicable indicators (general + leadership if managerial + the programme's + the department set if there is no programme + the title-specific set). One place, unit-tested. The managerial grades come from the config the recruitment module already uses, not a new constant. The Center Keeper title comes from the same config list as M5 if it exists, otherwise from a catalogue rule on the title.
3. Evaluation form: for each applicable indicator the evaluator picks green, red or "not observed", with an optional note per indicator. A note is required when the mark is red. The overall free-text notes stay. New evaluations have no yes / maybe / no.
4. History: each answer stores the indicator key and a snapshot of its label, so a later catalogue edit never rewrites a submitted evaluation. Revisions keep working (`RecruitmentInterviewEvaluationRevision`). Old evaluations keep their recommendation and render read-only exactly as before in the summary and history partials.
5. Outside the interview: HR records the same indicators on an application through the existing flags panel, choosing from the catalogue instead of the fixed categories. Old flags stay readable with their old category.
6. Summary (`EvaluationSummary` and its views): per candidate, a table of indicators with the count of green and red across evaluators and outside-interview records, the notes, and the totals. Expose the totals through one service method that M7 will call: green count, red count, and whether any general indicator is red.
7. Settings screen for the catalogue, with the same access as the matching-indicator rules screen: add, rename, reorder, deactivate. An indicator that has answers is never hard-deleted. Changes are audited through `ActivityLogger`.
8. Presentation: "green" and "red" are rendered with icon + word + fill shape through `<x-status>` / `<x-tag>`. Check dark mode and RTL.
9. Update the exports and the privacy export (`RecruitmentApplicantExporter`) if they list evaluations or flags.

### Constraints

- The policies of evaluations and flags are unchanged: an evaluator edits only their own; HR tags within its scope.
- This task changes no application status.

### Tests

- the resolver for each scope combination: general only, managerial, each programme, department, Center Keeper;
- form validation (red needs a note);
- the snapshot survives a catalogue rename;
- an old evaluation still renders;
- flags chosen from the catalogue;
- summary totals;
- settings authorization.

Run `php artisan test tests/Feature/Recruitment tests/Feature/Access` and the identity test. Check the form and the summary in the browser in both locales and in dark mode.

### Done when

The tests pass, an evaluator can complete an evaluation with indicators only, an evaluation written before this change still reads as it did, and the totals method M7 needs exists, with its exact signature and return shape written in the handoff under "For downstream tasks".

### Depends on

None. M7 depends on this task.

---

## M7 — Automatic selection after interviews

### Model setup

- **Model:** `claude-opus-5-5`. **Effort:** high. **Max duration:** 12 hours (1.5 days).
- **Why this model:** the rule is short, but it fires without a human, must be idempotent, and must refuse to decide in every doubtful case. The value of the work is in the cases where it does nothing.
- **Skills to load:** `laravel-best-practices`, `livewire-development`, `testing-best-practices`.
- **Working style:**
  - Read the handoff `docs/recruitment-hiring-meeting-handoffs/M6.md` and confirm M6 is on `main`. Use the totals method it lists under "Delivered"; do not recompute indicator counts here.
  - Start in plan mode. Write the decision table (clear winner, excluded top scorer, tie, nobody eligible, several seats, legacy evaluations, revised evaluation) and confirm the assumption below with the user.
  - Write one test per row of that table before the service.

### Context

Source: hiring meeting, stage 4. Decision: the selection is made automatically, without HR pressing the decision button.

Rule given by the product owner: a candidate is selected if they have no red general indicator and have the largest number of green indicators among those interviewed for the vacancy.

Current state:
- `RecruitmentInterviewSchedulingService::syncApplication` moves an application to Interviewed (or back to Finalist) when its last open interview closes.
- HR then moves by hand Interviewed → Finalist → Selected through the decision panel (`app/Livewire/Recruitment/Applicants/Show.php::changeStatus`, `show.blade.php`), with a mandatory note and the `recruitment-applicants.accept` permission for Selected. `RecruitmentFinalistService` has a "select the single finalist" shortcut.
- Transitions and the manual-move list are in `RecruitmentApplicationStatusService`.
- M6 provides the indicator totals per candidate (green count, red count, red in general) from interviews and outside-interview records.

### Assumption to confirm before coding

On a tie at the cut, or when every candidate has a red general indicator, nobody is selected automatically and the decision stays with HR.

### Do

1. Trigger: when every interview of the vacancy is closed and every required evaluation is submitted (the existing notion of required participants), run the decision once for that vacancy, in a transaction with a lock.
2. Rule: among the interviewed candidates, drop anyone with at least one red general indicator from any source. Of the rest, the one with the most green indicators is selected. A vacancy with several open seats selects that many, in order.
3. No automatic choice on a tie at the cut or when nobody is eligible: leave the applications as they are, notify HR of the scope with the reason, and let the existing decision panel handle it.
4. Record the move as a system decision (`RecruitmentApplicationDecision`) with a generated bilingual reason listing the counts, without a human note and without the `accept` permission. The move goes through `RecruitmentApplicationStatusService` as a system-driven transition, never by writing the status directly.
5. Candidates who were not selected are not rejected automatically. They stay where they are until HR decides, and this task sends no rejection notice.
6. When a selection was made automatically, notify HR of the scope and the requester's manager, with a link to the application.
7. The decision panel stays as the fallback and for overrides. The application page shows that the selection was automatic and why. HR may reverse it by hand as long as no offer has been sent (the existing transitions decide).
8. Idempotent: a second trigger changes nothing. If an evaluation is revised after the automatic selection, the result is not flipped; HR is flagged instead.
9. A vacancy whose candidates have no M6 indicators at all (old evaluations with yes / maybe / no only) is not decided automatically.

### Constraints

Every move leaves a decision row and an activity log entry. The authorization and scope of the manual path are unchanged.

### Tests

- a single clear winner;
- a red general indicator excludes the top scorer;
- a tie → no selection, HR notified;
- several seats;
- a pending evaluation blocks the run;
- idempotency;
- an evaluation revised after selection only flags;
- legacy evaluations are skipped;
- the manual override still works.

Run `php artisan test tests/Feature/Recruitment tests/Feature/Access`.

### Done when

The tests pass and a vacancy with a clear winner reaches Selected with no HR click, with a readable reason on the application page.

### Depends on

M6.
