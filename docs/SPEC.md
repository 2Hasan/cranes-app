# Build: Workforce, Shifts, Leave, Call Signs, and Points for cranes-app

You are extending an existing Laravel application, **cranes-app**, that is already in production use. This document is the full specification for the new work. Save it in the repository as `docs/SPEC.md` and treat it as the source of truth.

The owner's original requirements, in Arabic, are in `docs/REQUIREMENTS.ar.md`. This spec turns them into an engineering plan and adds what the current codebase changes about them. Where the two disagree on engineering, this spec wins. Where they disagree on business intent, the Arabic requirements win. If you find a conflict, ask instead of choosing silently.

## 0. How to Work

- **Before writing any code**, read:
  - `CLAUDE.md` and every rule it points to (including `.ai/rules` if it exists), and follow them throughout;
  - the skills in `.claude/skills` (`infer-conventions`, `laravel-best-practices`, `testing-best-practices`, `tailwindcss-development`), and activate them whenever you work in their area;
  - the whole existing codebase: models, enums, Filament resources and widgets, services, migrations, seeders, routes, and tests;
  - this spec and `docs/REQUIREMENTS.ar.md`, in full.

  Then reply with:
  1. answers you need from me: every item in §22, plus anything else ambiguous or contradictory;
  2. the proposed folder and namespace structure, inside the existing directories;
  3. the proposed database schema: tables, key columns, relations, unique constraints, and indexes, with a Mermaid ER diagram;
  4. any new package, with its version and why (`CLAUDE.md` forbids dependency changes without my approval);
  5. your approach to the hard parts: effective-dated groups and patterns (§5, §6), roster generation across midnight and immutable approved versions (§7), the shared rest-rule engine (§7), call-sign rotation that advances exactly once per worked shift (§9), the points ledger and its idempotency (§13), crediting المطاط operations to the right employee (§13), the two-way sync between leave and rosters (§11), the employee portal (§17), and the WhatsApp image export (§15).

  Wait for my approval.
- Work in the phases of §21. Stop at the end of each phase, summarize what was done, show the test and Pint results, list what you checked in the browser, and wait for my approval before continuing.
- Keep two files up to date in the repository. I am asking for them explicitly, so the documentation rule in `CLAUDE.md` does not block them:
  - `docs/PROGRESS.md`: what is done, what is next, and known issues;
  - `docs/DECISIONS.md`: every significant technical decision, numbered (`D-001`, `D-002`, …), with a short reason.

  If the session is interrupted, these files and this spec must be enough to resume.
- Work on a branch named `feature/workforce`. Commit after each meaningful step using Conventional Commits (`feat:`, `fix:`, `test:`, `refactor:`, `docs:`). Push at the end of each approved phase. Never force-push.
- **Do not break what exists.** The cranes and المطاط features must keep working exactly as they do now, and every existing test must stay green. Touch existing code only where this spec says so (§16 and §17). The points integration (§13) listens to المطاط records without changing that module's forms, tables, or behavior.
- If something in this spec turns out to be impossible, unsafe, or a bad idea in practice, say so and propose an alternative instead of working around it silently.
- Do not add features that are not in this spec or the Arabic requirements. Keep the system lean where neither asks for more.

---

## 1. What Exists Today

Confirm each point against the code before relying on it.

- **Stack:** Laravel 13, Filament 5 (one panel at `/admin`, branded "متابعة الرافعات", Tajawal font, Teal primary), PHP 8.4, `spatie/laravel-permission` v8, `mpdf/mpdf` for Arabic PDF reports (see `FontOutline` and the `*ReportPdf` services), `laravel-notification-channels/webpush` with a PWA head, PHPUnit (not Pest), Laravel Boost (MCP and skills), Pint, Tailwind 4 with Vite.
- **Locale and time:** `APP_LOCALE=ar`, `APP_TIMEZONE=Asia/Riyadh`. Keep the existing timezone handling. Do not switch this project to UTC storage.
- **Database:** SQLite in `.env.example` and in tests (in-memory). The production engine is unknown (§22). Write code that works on SQLite and MySQL/MariaDB, and avoid engine-specific SQL.
- **Users and roles:** `users` holds login accounts (`name`, `email`, `phone`, `site_id`, `is_active`). Roles are `admin`, `supervisor`, `technician`, and `viewer`, with dotted permissions such as `crane.view` and `tires.transfer`, seeded by `RolePermissionSeeder`. Permission changes for existing installs are shipped as migrations (see `split_tire_permissions`). New accounts are invited through `InvitationLink` and `SetInitialPassword`.
- **Scheduled work:** `alerts:maintenance-digest` runs daily at 07:00.
- **The المطاط module is the "نظام المطاط" of the requirements.** المطاط here means **traffic cones**: the rubber cones placed on a road to close it or organize traffic. They are **not vehicle tyres**, even though the code names the module `Tire*` (`tire_intakes` إضافة مطاط, `tire_transfers` نقل مطاط, `tire_returns` استرجاع, `tire_owner_returns` رجوع للمالك, `tire_damages` تالف). The interface already calls it المطاط everywhere; keep it that way, and never call it tyres or إطارات in any new screen, report, or notification. Keep the existing class and table names; do not rename them.
- The requirements describe this system as a separate database on the same server. It is actually part of this application, so the points integration happens inside the app (§13), not across databases.
- **Gaps that matter for this work:**
  - المطاط records have no approval status.
  - Each المطاط record stores the account that entered it (`created_by`, a user) plus free-text names (`handled_by`, `returned_by`). Do not try to match those names to employees (§13).
  - There is no audit log.
  - There is no Excel import or export.
  - There is no backup.

## 2. Scope

**Add:** employees, groups, work patterns, rosters, smart transfers between groups, call signs, day staff with temporary cover, annual leave, other leave types, the cover and overtime register, points and rewards, reports, the daily share sheet, dashboard widgets, an employee portal, the audit log, settings, and backups.

**Do not add:** any new crane management feature (requirement §20). Crane washing and المطاط returns appear only as point-earning tasks.

**Rules that apply everywhere:**
- Patterns, groups, call signs, leave types, tasks, point values, rewards, rest rules, and staffing minimums are all managed from the panel. Nothing in this list is hardcoded.
- A change to a setting applies from now or from a future date only. It never rewrites an approved roster, a past ledger entry, or a past leave record.
- Nothing that has history is hard-deleted. Records are deactivated, and corrections are new entries.

## 3. Architecture

- Group the work into areas: Employees, Groups and Patterns, Rosters, Call Signs, Day Staff, Leave, Cover and Overtime, Points and Rewards, Reports, Audit, and Settings. Each area keeps its own models, enums, services, Filament resources, permissions, seeders, factories, and tests together, so later areas can be added without rebuilding (requirement §20). Propose the layout within the existing folders; ask before creating a new base folder.
- Domain rules live in services or action classes, not in Filament resources. Filament pages call the services. Every state change that touches more than one row runs in a database transaction.
- Invariants are enforced by the database where possible (unique constraints, foreign keys), not only by form validation. Balance changes use row locks.
- Enums implement `HasLabel` with Arabic labels, as the existing enums do.
- Navigation groups in Arabic: الموظفون، الجداول والنوبات، الإجازات، النقاط والمكافآت، التقارير، الإعدادات. The existing crane and المطاط navigation stays as it is.
- Heavy exports run on the queue (`QUEUE_CONNECTION=database`) and notify the user when ready.
- Tell me in step 0 whether a per-area on/off switch in settings would be worth it. Do not build it unless I approve.

## 4. Employees

A central record for every employee, separate from login accounts.

- **Fields:** employee number (the business key: unique, stored as a string so leading zeros survive), full name, job title, department, section, work type (`shift` or `day`), group, personal pattern override (§6), call sign (§9), status, start date, and notes. Departments and sections are lists managed from the panel.
- **Status:** an enum (for example active, suspended, left). An employee is never hard-deleted; a suspended or departed employee keeps every past record.
- **History:** group membership and pattern overrides are effective-dated (`starts_on`, `ends_on`), so past rosters stay correct after a move. Every change to an employee goes to the audit log (§18) with before and after values.
- **Accounts:** an employee may be linked to at most one `users` row (nullable, unique). Existing users who are also employees (supervisors, technicians) are linked, not duplicated.
- **Panel:** search by name or employee number, filters by group, work type, and status. Shift staff and day staff are listed in separate resources; day staff are never added to shift groups automatically.
- **Excel:** import employees from Excel with a preview, row-level validation errors, and no partial import on failure; export the filtered list.

## 5. Groups

- Unlimited groups (for example المجموعة أ to هـ), each with a name, an active flag, and a base pattern that is effective-dated (§6).
- Members are added and moved through effective-dated assignments. Moves go through the smart transfer flow (§8).
- Each group sets a **minimum staff count per shift type**.
- The panel shows, for each group: its own roster, the member count, and the number **available now** (members on duty excluding approved leave, absence, and other unavailability).
- When a shift falls below its minimum, show a warning in the roster, on the dashboard, and as a push notification to the group's supervisors.

## 6. Work Patterns

- **Shift types:** name (for example نهار، أول ليل، آخر ليل), start time, end time (a shift may cross midnight), and a display color. A shift belongs to the date it starts on (its work date). Color is never the only signal: every shift is also shown by name or short label.
- **Patterns:** a name, an ordered cycle of steps, and an active flag. Each step is either a shift type or an off day with an admin-defined label (راحة، or another label). Examples to seed: 2-2, 3-2, 7-2, and نهار ← أول ليل ← آخر ليل ← راحة.
- Unlimited patterns. A pattern that has been used in an approved roster cannot be edited in place; editing it creates a new version, and old rosters keep the version they were built from.
- **Applying patterns:**
  - Each group has one base pattern with an anchor date (the day the cycle starts), effective from a date.
  - An employee can have a personal override with its own anchor date, effective-dated.
  - On transfer, the employee takes the new group's pattern, unless the supervisor chooses to keep the personal pattern.
  - A group's pattern changes from a future date that the supervisor picks, and never earlier than the last approved roster date. Approved rosters are never changed by it.

## 7. Rosters

### Generation
- Choose a group and a period. The system builds a **draft** with one entry per member per day from the effective pattern of each member on each day (group pattern or personal override), using the right anchor date.
- An approved leave already in the period marks the entry as leave and keeps the planned shift on the entry.
- A period that overlaps an existing approved roster for the same group is refused, or only fills the missing days. Propose which.

### Entries
Each entry stores: the employee, the work date, the planned shift type (or off), the actual status (scheduled, off, leave, absent, cover), start and end date-times, the call sign (§9), and the source (pattern, manual, cover assignment). One employee cannot have two overlapping entries; cover assignments (§10) are checked against this too.

### Manual editing (draft)
Change an employee's shift, swap shifts between two employees, turn a work day into an off day or the reverse, add an employee to the roster, and remove one.

### Rest rules (one engine, used everywhere)
Configured in settings: the minimum rest hours between two shifts, forbidden transitions (for example آخر ليل directly to نهار), and the maximum consecutive working days. The same engine checks roster generation, manual edits, transfers (§8), cover assignments (§10), and leave cancellation. Each finding is either blocking or a warning; a supervisor may override a warning with a written reason, which is logged.

### Approval
1. Create the roster.
2. It stays a draft.
3. The supervisor reviews and edits it.
4. The system checks it: conflicts, rest rules, staffing minimums, and leave.
5. The roster is approved.
6. A frozen copy of the approved roster is kept as version 1.

Any change after approval creates a new version with who made it, when, and why, and keeps the previous version. The roster page shows the differences between versions.

### Views and export
- Daily, weekly, and monthly views; by group and by employee. The current shift and the next shift, correct across midnight in the app's timezone.
- The monthly grid must be readable on a phone: horizontal scroll with the name column fixed.
- Export to Excel and to PDF (mpdf, following the existing report services and their Arabic font handling).

## 8. Smart Transfer Between Groups

1. The supervisor picks the employee, the target group, the effective date, the reason, and whether to keep the personal pattern.
2. The system shows a preview: the last worked shift, the next shift in the old group, the first shift in the new group, the rest gap in hours, approved leave in the window, conflicts with the target group's approved roster, and the new pattern.
3. Rest-rule findings and conflicts are shown as warnings or blocks (§7).
4. Nothing changes until the supervisor confirms.
5. On confirmation, in one transaction: close the old assignment, open the new one, update the employee's future entries from the effective date (approved rosters get a new version), and write the transfer log.

The transfer log keeps: the previous group, the new group, the date, the reason, and who approved it.

## 9. Call Signs

- **Call signs:** a list managed from the panel (for example س1، ش2، س4، ش3), each with a code, an active flag, and an order.
- **Rotation sequences:** an ordered list of call signs, assigned to a group.
- **Modes (settings):** rotation per employee, or one rotation for the whole group. Ask me what "group rotation" means exactly (§22).
- **Pinned call signs:** an employee can be pinned to one call sign (for example always س1), with an on/off switch.

### Rotation rules
- The call sign advances **once per shift the employee actually works**, not once per day. Example: نهار uses س1, أول ليل uses ش2, آخر ليل uses س4, then back to س1.
- It continues from the last call sign the employee actually used.
- Off days, leave, and absence do not advance it.
- Opening, exporting, reviewing, or re-approving a roster never advances it.

### Implementation direction
Propose the details in step 0, starting from this:
- Planned call signs are written on the entries when a roster is approved, so the daily sheet can show them.
- A usage is **committed** only when the shift has been worked (after the shift ends and the entry is not absent). Committed usages live in a table with a unique key on the roster entry, so a usage can never be counted twice.
- When a new roster version changes an entry, its planned call sign is recalculated from the last committed usage. Unchanged entries keep theirs.

### Controls
- Prevent the same call sign on overlapping shifts when the setting for it is on.
- A supervisor can change a call sign by hand; every change is logged.
- Each employee has a full call-sign history.

## 10. Day Staff

A fully separate section for staff on a fixed day schedule.

- **Fields:** employee number, name, job title, start time, end time, working weekdays, rest days, call sign, and status.
- **Features:** their own schedule, a daily attendance register (present or absent), their own leave (the same engine as §11, in a separate view), and monthly and yearly reports. They are never added to shift groups automatically.

### Temporary cover of a shift
1. Choose the employee, the group, the shift (date and shift type), and the reason.
2. The system checks for conflicts with the employee's own day schedule, approved leave, and the rest rules (§7).
3. A supervisor approves it.

After approval:
- The employee appears in that roster as covering (مكلّف بالتغطية).
- The employee's day schedule stays as it is, and their membership does not change.
- The hours go to the cover and overtime register (§12), and the count of cover assignments and call-outs goes up.

## 11. Leave

### Balances
- A balance is a ledger per employee and leave type: opening balance, accruals, deductions for taken leave, manual adjustments with a reason, and reward credits (§13). The remaining balance is always computed from the ledger.
- Leave types have a `has_balance` flag. **Annual leave** has a balance. The requirements say other types do not (§10 there), but approved rewards add days to the **extra leave (إضافية)** balance (§12 there), so extra leave needs a balance too. I will confirm this in §22.

### Requests
- **Fields:** employee, employee number, start date, end date, number of days (or hours), status, notes, and attachments.
- **Statuses:** requested, booked, approved, rejected, cancelled, and taken. A booking becomes taken after its dates pass, automatically, or by hand.
- How days are counted for shift staff (calendar days or scheduled work days) is in §22.

### Calendar and limits
- A yearly and a monthly calendar, who is on leave on any day, and concurrent leave within each group.
- Each group has a maximum number of concurrent leaves.
- Before approval, warn when the leave would put a shift below its minimum or the group over its concurrent limit. A supervisor may approve an exception with a reason.

### Other leave types
- Managed from the panel: name, unit (days or hours), `has_balance`, whether an attachment is required, who approves (supervisor or admin), and a color. Seed: مرضية، وفاة، عارضة، تعويضية، إضافية.
- Attachments are stored on a private disk and served only to authorized users.

### Effect on rosters (all leave types)
- On approval, the employee's entries in the period become leave; the planned shift stays on each entry and in history. An approved roster gets a new version.
- Hourly leave marks part of a shift.
- On cancellation, the planned shifts come back, after a rest-rule check.
- The group's readiness figures reflect the leave immediately.

## 12. Cover and Overtime Register

- One register for every cover and extra assignment, including day staff covering shifts.
- **Fields:** employee, employee number, group, shift, date, hours, reason, approving supervisor, and status.
- **Totals:** overtime hours, call-out counts, and the most-assigned employees, per month and per year.
- **Fair distribution:** when a supervisor looks for cover, suggest candidates ordered by the fewest assignments and hours in the period, who are not on leave and pass the rest rules.

## 13. Points and Rewards

### Tasks
- Managed from the panel: name, description, points, an active flag, and a source (`manual`, or an automatic source such as المطاط returns).
- Changing a task's points affects future entries only. Every ledger entry stores the points value it was created with.

### The ledger
- An append-only `points_ledger`: employee, task, points (snapshot), kind (earn, redeem, adjust, reverse), source type, source id, reference, `idempotency_key` (unique), operation date, status (pending, approved, rejected), approver, approval time, and note.
- The balance is approved earnings minus redemptions, plus or minus adjustments. Entries are never edited or deleted; a correction is a reversal entry.
- Keep these four apart everywhere: points earned, points redeemed, rewards approved, and rewards used.

### المطاط integration
- **Read-only toward the المطاط module:** points code never updates or deletes its records, and its forms and tables stay unchanged. No employee field is added to them, and their free-text names are not matched to employees.
- **Who gets the points:** the employee linked (§4) to the user account that recorded the operation (`created_by`). An operation recorded by an account with no linked employee goes to an "unmatched" list, where a supervisor assigns the employee or rejects the entry. Confirm this rule in §22.
- **Automatic entries:** when a qualifying المطاط operation is created, create a pending points entry with the key `tire_return:{id}` (or the matching key for the chosen source). The unique key makes duplicates impossible, even if the event fires twice or the data is processed again.
- **Safety net:** an idempotent Artisan command (also scheduled) that scans المطاط operations and creates any missing entries with the same keys. It doubles as the backfill for historical records.
- **Edits and deletions:** المطاط records can be edited and deleted (see `TireEditDeleteTest`). A deleted operation reverses its entry automatically. If points depend on quantity (§22), an edit adjusts with a reversal and a new entry.
- **"Approved operations only":** المطاط records have no approval, so automatic entries start as pending and wait for a supervisor, unless a task is set to approve automatically (§22).

### Manual tasks
Crane washing and other tasks are recorded by a supervisor (one or several employees, task, date, note), start as pending, and need approval.

### Rewards
- **Reward rules,** managed from the panel: name, points required, reward type (leave days, or another reward with a value), the number of days or the value, an active flag, and effective dates. Nothing like "10 points = 1 day" is hardcoded; that was only an example.
- When an employee's available balance reaches a rule, show that they are eligible, in their account and to supervisors, and send a notification.
- A supervisor reviews the claim. On approval, in one transaction: a redemption entry deducts the points, and for a leave reward the days are credited to the extra leave balance with the claim as their source.
- **No double payout:** the claim moves through eligible, requested, approved, and paid (or used); unique keys on the claim protect both the redemption entry and the leave credit, and the claim row is locked while it is approved.

### Points dashboard
Top employees, totals per group, points earned this month, employees close to a reward (the threshold is a setting), rewards eligible but not approved, and rewards approved and paid.

## 14. Reports

- **Filters:** employee, employee number, group, work type, leave type, month, year, shift type, and any date range.
- **Employee report:** working days, shift count, working hours, overtime hours, annual leave, sick leave, other leave, the dates behind each figure, cover count, call-sign history, and points and rewards.
- **HR report:** employee number, name, job title, department and section, group, work type, call sign, leave, and overtime.
- **Output:** Excel, PDF, and print, for any period.

## 15. Daily Share Sheet

A page per date, built to be sent on WhatsApp.

- **Contents:** the day and date, the shift supervisor, the three shifts (نهار، أول ليل، آخر ليل), and for each person the name, call sign, and group; then who is on leave and who is covering.
- **Layout:** clear and easy to read on a phone, portrait, sized for an image about 1080px wide.
- **Export:** PDF (mpdf) and PNG.
- **Sharing:** on a phone, share the PNG through the Web Share API, which opens the system share sheet with WhatsApp; elsewhere, download the image. Propose how to make the PNG (in the browser from the DOM, or on the server with a headless browser) with the trade-offs. I lean towards the browser, to avoid a server dependency.

## 16. Dashboard

Add these to the existing dashboard without disturbing the crane and المطاط widgets, each visible only with the right permission:

- employee totals: all, shift staff, and day staff;
- available now and on leave now;
- readiness per group;
- current and next shifts;
- requests waiting for approval;
- understaffed shifts;
- overtime this month;
- the latest changes;
- a summary of points and rewards.

All figures come live from the data.

## 17. Users, Roles, and the Employee Portal

- **Roles:** keep the existing roles and add an `employee` role. Add dotted permissions in the existing style, for example `employees.view`, `employees.manage`, `groups.manage`, `patterns.manage`, `rosters.manage`, `rosters.approve`, `transfers.approve`, `callsigns.manage`, `leave.request`, `leave.approve`, `cover.manage`, `points.manage`, `points.approve`, `rewards.approve`, `reports.view`, `reports.hr`, `audit.view`, and `settings.manage`. Update `RolePermissionSeeder` and ship a migration that grants them on existing installs, as `split_tire_permissions` does.
- **What each role can do:**
  - Admin: everything, including users, permissions, settings, tasks, points, and all approvals.
  - Supervisor: rosters, leave review, cover, the data they are allowed to edit, and the approvals given to them. Whether a supervisor sees all groups or only assigned groups is in §22.
  - Employee: their own schedule, leave, balances, points, and rewards; submit a leave request and follow its status.
- **The employee portal:** employees sign in with their own account and see only their own data. Propose in step 0: a second, phone-first Filament panel (for example `/me`) or the existing panel with a restricted view, the login identifier (employee number or email), and inviting employees through the existing invitation flow. Tests must prove that one employee can never see another employee's data.
- Every action is recorded with the user and the time (§18).

## 18. Audit Log

- Append-only: user, action, subject (polymorphic), before and after values (changed fields only), reason, IP address, and time. Sensitive fields are masked.
- Written by the domain services, so the reason is captured; not only from model events.
- **Covers:** employee changes, transfers, pattern changes, roster edits and approvals, leave decisions and cancellations, point entries and corrections, reward approvals, call-sign changes, and cover approvals.
- The application offers no way to change or delete audit entries. Corrections and cancellations are recorded as new entries.
- An admin page lists the log with filters.
- Propose a small in-app implementation or `spatie/laravel-activitylog` (a new dependency needs my approval).

## 19. Settings, Notifications, and Backups

- **Settings page** (stored in a settings table, with no package unless I approve one): the rest rules, the call-sign mode and duplicate rule, the leave year start and carry-over, the default concurrent-leave limit, the "close to a reward" threshold, and the share sheet's default supervisor label.
- **Notifications** through the existing web push:
  - a leave request is submitted (to its approvers);
  - a leave decision is made (to the employee);
  - a shift is understaffed (to the group's supervisors);
  - a reward becomes due (to the employee and supervisors);
  - a roster is approved (to the group's members who have accounts).

  Nothing more.
- **Backups:** a scheduled daily backup of the database and private files with retention, plus a documented restore. Propose the tool (for example `spatie/laravel-backup`, which needs my approval).

## 20. Engineering Standards

- Follow `CLAUDE.md`: Artisan `make:` commands with `--no-interaction`, `vendor/bin/pint --dirty --format agent` before finishing, Boost `search-docs` before using framework APIs, the existing Filament folder layout (`Resources/X/Pages`, `Schemas`, `Tables`), and the existing mobile table layout (`Split` and `Stack`, as in the المطاط resources under `Tire*`).
- **PHPUnit feature tests for every rule,** at least:
  - pattern generation, including shifts that cross midnight and personal overrides;
  - every rest rule and forbidden transition;
  - approved roster immutability and versioning;
  - transfer warnings and the transfer log;
  - balance arithmetic, and leave approval and cancellation syncing with rosters;
  - call-sign rotation: off days and leave do not advance it, re-approval and export do not advance it, pinned signs, duplicate prevention, and recalculation after a new version;
  - points idempotency: the same event twice, the backfill run twice, and a deleted المطاط operation;
  - no double payout of a reward;
  - permissions, including employee data isolation;
  - smoke tests for every export.
- Every existing test stays green.
- Points and day counts are integers; hours use a fixed precision.
- Eager-load to avoid N+1 queries; index (`employee_id`, `work_date`) and every foreign key used in filters.
- All interface text is Modern Standard Arabic (الفصحى), never colloquial, in a full RTL layout. Western digits (0–9), dates as `Y-m-d`, and the Gregorian calendar throughout.
- **Design:** keep the existing panel identity (Tajawal, Teal, `admin-styles.blade.php`) and stay consistent with the current screens. The result must not look like a generic template or a typical AI-generated dashboard: no rows of identical big-icon cards, no gradients or glows, no decorative clutter. Tables are the main way information is shown. Shift types and statuses use color together with a text label. Every page works on a phone.

## 21. Phases and Checkpoints

1. **Foundation:** audit log, settings, permissions and the `employee` role, departments and sections, employees, groups with effective-dated membership, and employee Excel import and export.
2. **Patterns and drafts:** shift types, versioned patterns, group and personal pattern assignment, draft generation, the roster views, and the rest-rule engine.
3. **Approval and transfers:** review and checks, approval, versions and differences, Excel and PDF export, and the smart transfer.
4. **Leave:** leave types, the balance ledger (annual and extra), requests and approvals, the calendars, the concurrency limits, and the sync with rosters.
5. **Day staff and cover:** day schedules, attendance, cover assignments, the cover and overtime register, and fair suggestions.
6. **Call signs:** the list, sequences, the rotation engine, pinning, duplicate prevention, and history.
7. **Points and rewards:** tasks, the ledger, the المطاط integration, manual entries and approvals, reward rules and claims, and the points dashboard.
8. **Employee portal and notifications.**
9. **Reports, the HR report, the daily share sheet (PDF, PNG, and sharing), and the dashboard widgets.**
10. **Hardening:** a performance pass, a permissions review, backups, and deployment notes in `docs/PROGRESS.md`.

At the end of each phase: stop, summarize, show the test and Pint results, list what you checked in the browser, and wait for my approval.

## 22. Questions to Raise in Step 0

Ask me these together with your own questions:

1. Which المطاط operation earns points: returns (استرجاع, which the requirements name), transfers (نقل), or both? Per operation, or per cone count?
2. Should المطاط points go to the employee whose account recorded the operation (`created_by`), or to someone else?
3. Do المطاط points approve automatically or wait for a supervisor?
4. For shift staff, does a leave day count calendar days or scheduled work days? Which weekdays and public holidays apply to day staff?
5. Is the leave year the calendar year or the hire anniversary? What carries over, and is there a cap?
6. Does extra leave (إضافية) have its own balance, fed by rewards?
7. What exactly does "one rotation for the whole group" mean for call signs?
8. Does a supervisor manage all groups or only assigned ones?
9. How do employees sign in (employee number or email), and does every employee get an account?
10. What database engine and server does production use (this affects locking and backups)?
11. What are the default rest rules: minimum hours, forbidden transitions, and maximum consecutive days?
12. Is the staffing minimum set per shift type or for every shift of the group alike?
13. Which existing users are also employees, so they can be linked?
