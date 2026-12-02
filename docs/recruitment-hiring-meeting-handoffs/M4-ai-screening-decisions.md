# M4 · Decisions after AI CV screening landed on `main`

Date: 2026-12-02 · For: whoever finishes and merges `feature/recruitment-m4-keywords-top30-shortlist` · Decided by the user in the AI-screening session.

## What changed under M4

AI CV screening is on `main` (merge `0d34862a`, commit `7b9a48ed`). The M4 branch was cut from `1d3fcfb6`, before it, so the two have not met yet.

- `App\Services\Recruitment\Cv\CvRedactor`: strips the name, contacts, address, IDs, links and birth dates before any CV text leaves the server.
- `App\Services\RecruitmentAiScreeningService::screen()`:
  - runs inside `RecruitmentCvAnalysisService::store()`, after a COMPLETED analysis;
  - sends the redacted CV and the vacancy requirements to Gemini (`App\Services\Assistant\GeminiClient`);
  - stores one row per application in `recruitment_ai_screenings`:
    - `score` 0–100;
    - `suggestion` shortlist / review / reject;
    - `reason_code`, `summary`, `strengths_json`, `gaps_json`;
    - `status` completed / failed / skipped;
    - `applied_at` and `applied_by_user_id`;
  - is reached through `RecruitmentApplication::aiScreening()`.
- It is off by default (`RECRUITMENT_AI_SCREENING`). When it is on but Gemini fails (Gemini refuses requests from Syria), the row is FAILED and has no score.
- Applicants list:
  - an "AI" column (`ApplicationTable::aiCell()`, sort key `ai_score`);
  - an `ai_suggestion` filter (`RecruitmentApplicationFilters::aiSuggestion()`);
  - a bulk "apply AI suggestions" action, since removed (see the conflict section below).
- Applicant profile: `partials/ai-screening.blade.php`.
- `recruitment:analyze-cvs --ai` screens CVs that were read before screening was switched on.

## Decisions (user, 2026-12-02)

1. **The ranking score blends both: 60% AI, 40% rules.**
   - `final = round(0.6 × ai_score + 0.4 × rules_score)`.
   - `rules_score` is M4's `MatchScore` exactly as built (keywords 70 / experience 15 / education 15 inside it).
   - Put the two weights in config, e.g. `recruitment.cv.score_blend = ['ai' => 60, 'rules' => 40]`, and bump `recruitment.cv.score_version` to `'2'`.
2. **Outside the top 30: silent automatic archive**, as M4 built it. No change.
3. **The list shows two columns**:
   - "Match" shows the final score, the one that ranks;
   - "AI" shows the AI score and suggestion, as on `main`.
   - Both columns stay sortable and filterable.
4. **Keyword limit: 15**, not 10. Set `recruitment.cv.max_keywords` = 15. The 60-character limit stays.

## What the blend needs (implementation notes, not decisions)

- **No AI score, so rules only.** When screening is off, FAILED, SKIPPED, or there is no row, the final score is `rules_score` at 100%. A Gemini outage must never send a candidate to the archive. Store which formula produced the score: either a separate version (for example `2-rules` / `2-blend`) or the two parts, so an old score can still be explained.
- **Order inside `RecruitmentCvAnalysisService::store()`.** `MatchScore::refresh()` must run *after* `aiScreening->screen()`, otherwise the final score is computed before the AI answer exists. If the AI row is written later (by `--ai` or a re-screen), refresh the score again.
- **Waiting for CVs.** Screening runs in the same step as the analysis, so M4's wait for pending analyses covers it. There is no extra wait for the AI.
- **The decision reason** (`"82/100 · 4/57"`) may stay as the final score. The applicant history could add the two parts.

## Conflict: M4 removed manual screening, and the AI bulk action is manual screening

M4 makes Submitted / UnderReview → Shortlisted / Archived **system-only** (`AUTO_SHORTLIST_DRIVEN`) and leaves no manual rejection from there. On `main`, `applyAiSuggestions()` lets HR move exactly those applications (Submitted / UnderReview → Shortlisted / Rejected) in bulk. After the merge the two cannot both stand.

**Decided (user, 2026-12-02) and already done on `main`:**
- The AI no longer moves anything. Its score feeds the ranking through the blend.
- The bulk "apply AI suggestions" action is **removed from `main`**:
  - `BulkAiSuggestions` and its view;
  - `BULK_AI` in `ApplicationTable`;
  - `applyAiSuggestions()`, `AI_SUGGESTION_APPLICABLE` and `AI_FALLBACK_REASON`; `RecruitmentApplicationStatusService` is back to how it was before the AI work, so M4's rewrite of it merges cleanly;
  - the `access-control.php` entries and the `index.blade.php` mount, both also back to before;
  - its language strings and `RecruitmentAiSuggestionsBulkTest`.
- The AI suggestion, summary, strengths and gaps stay as information in the list and on the profile.
- `recruitment_ai_screenings.applied_at` / `applied_by_user_id` are unused now and stay in the table.

## Files both sides touched (expect merge conflicts)

- `app/Livewire/Recruitment/Applicants/ApplicationTable.php`: both add a column, a sort and a filter. Keep both, and keep both eager loads.
- `app/Services/RecruitmentApplicationFilters.php`: `match` and `ai_suggestion` filters. Keep both.
- `app/Services/RecruitmentCvAnalysisService.php`: M4's `MatchScore::refresh()` and `aiScreening->screen()`. Order: screen first, then refresh.
- `app/Models/RecruitmentApplication.php`: M4's score casts and `aiScreening()`. Keep both.
- `config/recruitment.php`: M4's `cv` block and `ai_screening`. Keep both, then apply decisions 1 and 4.
- `resources/lang/{ar,en}/recruitment-applicant.php`: `match.*` and `ai_screening.*`. Keep both.
- `resources/views/livewire/recruitment/applicants/show.blade.php`: M4's history wording and decision panel, and the AI partial include. Keep both.

## Tests to adjust after the merge

- `RecruitmentAutoShortlistTest` and `tests/Unit/MatchScoreTest.php`: add the blend, the rules-only fallback when there is no AI row, and a re-score after a late AI answer.
- `RecruitmentKeywordLimitTest`: 15.
- `RecruitmentAiScreeningListTest`: still valid for the AI column. Its bulk-apply test is already gone.
- `RecruitmentAiScreeningTest`: unaffected.
