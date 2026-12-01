---
description: Run one hiring-meeting task (M1–M7) and close it with a handoff file
argument-hint: M1|M2|M3|M4|M5|M6|M7
---
You are starting hiring-meeting task `$ARGUMENTS`.

1. Read `CLAUDE.md`, then `docs/recruitment-hiring-meeting-prompts.md`: the sections "Rules shared by every prompt", "Start state", "Finish: the handoff", and the section of task `$ARGUMENTS` only. Do not read the other tasks' sections.
2. Check that the session's model matches the task's **Model setup** block. If it does not, say which model the task asks for and wait for the user to switch or to tell you to continue.
3. Run the **Start state** checks. If the task depends on another one, its handoff file in `docs/recruitment-hiring-meeting-handoffs/` must exist with `Status: done` and its work must be on `main`. If any check fails, report exactly what failed and stop.
4. Read every upstream handoff the task names. Rely on what it says was delivered, and verify the signatures against the code.
5. Enter plan mode and present the plan, with the task's open questions listed as `Q1…Qn`, each with your recommended answer. Do not edit files before approval.
6. Do the work on the task branch as the prompt says.
7. Finish as "Finish: the handoff" says: write `docs/recruitment-hiring-meeting-handoffs/$ARGUMENTS.md` from `_TEMPLATE.md` and commit it with the task.

If `$ARGUMENTS` is not one of M1–M7, list the tasks from the table in the prompts file and stop.
