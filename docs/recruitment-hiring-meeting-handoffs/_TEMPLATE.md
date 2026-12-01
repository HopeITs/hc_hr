# Handoff · MN · <title>

Branch: `task/<clickup id>-<slug>` · Commit: `<hash>` · Model: <model id> · Date: <yyyy-mm-dd> · Status: done | in progress

This file is the integration contract for the tasks that come after this one. The chat and the ClickUp comment are not: a later session reads only this file and the code on `main`.

## Delivered (exactly as on the branch)
Class names with namespace, public method signatures and return types, enum cases and values, table and column names, config keys, permission names, route names, language groups. Copy the real signatures from the code, not a paraphrase.

## Decisions taken with the user
Each open question of the prompt: the question, the answer, and the date. Include numbers (limits, weights, defaults).

## Deviations from the prompt
Each one: what, why, and who approved it. An empty list is the goal.

## Tests
Files added or updated, and the pasted summary line of the test run. Name every test that fails or was skipped, with the reason.

## Migrations and commands
Names, what `up` and `down` do, pre-checks, and whether it was run on a real database (never without the user's word).

## For downstream tasks
- MN: what it can now rely on, and how to call it.

## Not verified
What was not checked (a screen not opened in the browser, a locale, dark mode, MySQL).

## Follow-ups (not done here)
- …

## In progress (only when the session stopped early)
What is done, what is next, and which test is red.
