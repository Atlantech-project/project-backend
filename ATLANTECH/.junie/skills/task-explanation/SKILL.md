---
name: task-explanation
description: Explain an ATLANTECH backend task that is not built yet, before or during planning, so the lead understands why it exists, what will be built and how the pieces will connect, where it sits in the larger process, what it unblocks, its benefits and impacts, in right-to-left Egyptian Arabic with English technical terms. Use when the user says "اشرح لي التاسك", "task explanation", "التاسك دي هنعمل فيها إيه", "مش فاهم البلان", or asks what a task ID (P3-I2, P4-K4 …) will do. Not for code that already exists (use code-explanation), and not for planning, reviewing or changing code.
---

# Task explanation (a task that is still to be built)

The user wants to understand a task **before** it is built: the problem, the pieces that will be made, how they will connect, and what changes around them. `code-explanation` traces code that exists; this skill explains work that does not exist yet, so every planned name must be marked as planned.

Follow `context-rules` for reading. This skill reads and explains; it never edits, commits or runs anything that writes.

## 1. Read before you write

- If `docs/tasks/<ID>.md` exists, it is the main source: done-when, design, steps and modes, other teams, conflicts, answers. Otherwise run `node docs/reference/lookup.mjs <ID>` and read only the lines it names (task row, roadmap entry, linked CT, DEC, AIBD, tables). If there is no plan and the task needs real design choices, say so and offer `backend-task-plan`; explain only what the documents already fix.
- Open the code the task builds on (the modules, services, enums, config and tests it will use or change) so the explanation is anchored on real files. Cite `file:line` for existing code and `file:lines` for documents.
- Find the neighbours: the tasks it waits for and the tasks it unblocks (`← unblocks`), and what each of them will do with this task's output.
- Never invent behaviour. A name the plan does not fix is "proposed"; a step the documents do not cover is "not decided yet".

## 2. Calibrate to the reader (the lead's own rules)

- **Do not define general technology** the lead already knows: JSON, HTTP, Redis basics, queues in general, Laravel basics, what a contract or a schema is.
- **Do explain every project-specific name the first time it appears**: domain terms (Part 2, trigger, REPLAN, BAPLIE, terminal recommendation …), queue names, tables, columns, classes, commands, contract and decision IDs. For each one say in a few words what it is, where it lives (file, table, contract section) and who writes or reads it.
- **Never drop a bare name.** If a sentence mentions `queue:ai-results` or `solver_runs`, the same sentence or the next one says what it is and how it connects to the rest.
- **Show the links, not definitions**: X is made by A, passed to B, read by C, and leads to D. A one-line flow (`event ← builder ← publish ← worker`) helps.
- **Mark existence** on every class, table, column, config key and queue: EXISTS today (with its file), NEW in this task, or from task `<ID>` (not built yet).
- Use real example values (request 1548, run 2302, user 41) in a short scenario, and say where example values come from.

## 3. Write the answer

Language: Egyptian Arabic with English technical terms, inside `<div dir="rtl"> ... </div>` (code blocks stay left to right). Every Arabic line that starts with an English word or a backticked identifier begins with an RLM mark (U+200F). No markdown tables: use numbered or bulleted lists.

Sections, in this order (skip one only when it is truly empty, and say so):

1. **ليه محتاجينها**: the problem today, anchored on what exists now (for example "`AiBridge` has only two commands; nothing writes to Redis"), and the decision or contract that asks for this task.
2. **هيتبني إيه، وكل حتة بتودّي على إيه**: each planned piece (config, enums, classes, commands, migrations, endpoints, tests) with its planned file, what it takes, what it produces and who uses it next. End with the one-line flow.
3. **إحنا فين في الـ process الكبيرة**: the whole process as numbered steps, each marked done (with its task), this task, or a later task with its ID or the team that owns it.
4. **هتفيد في إيه بعد كده**: the tasks it unblocks and how their code will call this task's output (a two-to-four-line snippet is fine, marked as future code).
5. **الفوايد**: what this design protects against or makes easier, each tied to a rule (`CT-nn`, `DEC-nn`, `FR-…`) when there is one.
6. **الـ impacts**: new dependencies, config or env keys, test infrastructure, contract artefacts, other teams, things the lead must update or report.
7. **هنعمل إيه بالترتيب**: the steps with their modes (from the plan), and the open questions that still block it.
8. **سيناريو قصير**: one concrete case end to end with real example values, marking which lines are this task and which are other tasks.

## 4. Style rules

- Long explanations go in phases across replies: give the map of phases first, then one phase per reply, and end each with "قولّي كمّل" or a question about what is unclear.
- Short paragraphs, bold labels, lists. Plain and concrete, no filler, no recap at the end.
- When the user says a part is too basic, drop that level of detail for the rest of the conversation; when they say they did not understand, go back to the links between pieces, not to definitions.
- Offer `code-explanation` once the task is built, for a line-by-line trace of the real code.
