---
name: leaves
description: الإجازات — implement one task (L0–L6) of the 2027 annual-leave entitlement rework (foundation, calculator, service wiring, notice date, HR carry-over choice, rollout report, display) from docs/annual-leave-2027-tasks-ar.md. Use when the user says "/leaves L2", "نفّذ مهمة الإجازات L3", or asks to work on the 2027 annual leave calculation.
---

# leaves (الإجازات 2027)

Argument: a task id `L0`–`L6` (`/leaves L2`; a bare digit means the same). If missing or invalid, list the seven tasks (id, name, branch, depends on) from section 4 of the doc and ask which one.

## Steps

1. **Read the source.** Read `docs/annual-leave-2027-tasks-ar.md` in full. If it is not in the working tree, run `git fetch origin` then `git show origin/feature/annual-leave-2027:docs/annual-leave-2027-tasks-ar.md`. Extract:
   - the rules R1–R17 (section 1) and the examples E1–E16 (section 2): they are the spec and the acceptance tests,
   - the shared names (section 3): a contract between tasks, never renamed,
   - the task's row in section 4 (branch, depends on, files it touches) and the shared-file notes,
   - the shared-context block and the task's prompt (`### Prompt Lx`) in section 5: replace its `[الصق السياق المشترك]` line with the shared block,
   - the assumptions A1–A4 (section 6).

2. **Check the dependencies.** For each task in "تعتمد على", confirm it is merged into `origin/feature/annual-leave-2027` by looking for what it creates:
   - L0: a migration adding `leave_notice_at` to `contracts`, and `config/leave.php` with `annual.new_rules_from`.
   - L1: `app/Services/Leave/AnnualEntitlementCalculator.php`.
   - L2: `LeaveBalanceService::continuityWith`.
   - L3: `leave_notice_at` on `ContractForm`.
   - L4: `leave_carry_over` on `ContractForm`.
   If one is missing, stop and say which. L3 and L4 may start after L0 alone, as section 4 and their prompts describe.

3. **Branch.** Check `git status`. If there are tracked changes, stop and tell the user; never stash or discard them. Then `git fetch origin`.
   - If `origin/feature/annual-leave-2027` does not exist (only L0 or L1, the first wave, can meet this), create it locally from `origin/main`, tell the user, and ask before pushing it.
   - Create the task's branch from `origin/feature/annual-leave-2027` (`git checkout -b <branch> origin/feature/annual-leave-2027`). If the branch already exists, switch to it instead. Never work on `main`, on the integration branch itself, or on another task's branch.

4. **Read CLAUDE.md and the code the prompt names** before changing anything, in particular `app/Services/LeaveBalanceService.php` and `app/Models/LeaveBalance.php`. Use the repo's skills where relevant (`laravel-best-practices`, `livewire-development`, `fluxui-development`, `testing-best-practices`, `laravel-excel` for L5).

5. **Plan first for L2, L4 and L5:** show a short plan (files, approach, which E-examples become which tests, any assumption from section 6) and wait for approval. For L0, L1, L3 and L6 proceed directly.

6. **Implement** exactly the task's scope. Do not touch files outside it; the shared-file notes in section 4 say who owns what. Only L0 adds a migration, with a timestamp after the latest one in `database/migrations`. Add EN and AR translation keys together. Never change how a contract starting before `2027-01-01` is priced. Pin dates in every test (`Carbon::setTestNow` or explicit dates).

7. **Test.** Turn each E-example the prompt lists into a test with its exact number, then run `php artisan test --filter=<RelatedTests>`, then `composer test`, then `./vendor/bin/pint`. If a check fails, fix the cause; never change an expected number from section 2 to make a test pass. If an example looks wrong, stop and ask. Verify UI changes in the preview (Arabic and English).

8. **Report** in Arabic: what was built, which tests and checks ran with their results, what was not verified, and every assumption taken (A1–A4 or new). Do not commit, push or open a pull request unless the user asks; when they do, the pull request targets `feature/annual-leave-2027`, not `main`.

## Rules

- One task per run. Another task means a new run, preferably a new session, so several people can work in parallel.
- The rules in section 1 win over the colleague's original plan and over the current code's behaviour for 2027 contracts. If the code contradicts a rule in a way the prompt does not cover, stop and ask Mai instead of guessing.
- City scope, roles and salary visibility are never loosened to make a test pass. Reports never include pay figures.
- Never run a recalculation or a report against a real database (MySQL `hr_db` or production) without the user naming that database and confirming a backup.
