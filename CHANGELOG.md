# Changelog

All notable changes to the SchedulerPlugin will be documented in this file.

## 1.2.0 — 2026-12-19

- Agents can preview and run the sweep on one project, read the log, change the sweep rules and opt a project in or out, through McpServer 0.7.0. The master switch stays with a person.
- A sweep keeps the time of day a task was due. Outside UTC it used to shift by the UTC offset on every move.
- Run now and Preview leave out tasks the admin may not update, when a custom project role limits them to assigned tasks.
- `scheduler:run --project` leaves a closed project alone, as the daily sweep already did.
- A second request that repeats installation now skips existing tables and indexes.

## 1.1.1 — 2026-12-11

- The project sidebar toggle is a plain row, not a bordered button.
- Run now is a red button beside Preview.

## 1.1.0 — 2026-11-30

### Changed
- Scheduler settings use the Harbor settings kit when Harbor is installed.
- Run now asks for confirmation before rescheduling tasks. Preview remains a dry run.

## [1.0.1] - 2026-11-25

### Fixed
- Web-cron: two concurrent page requests could both see "not run today" and both run the
  sweep. The day is now claimed with an atomic conditional update (SQLite, MariaDB, Postgres),
  so only one request sweeps.
- Web-cron: an exception in the sweep no longer breaks the page render of the request that
  triggered it; it is logged as an error.

## [1.0.0] - 2026-07-07

### Added
- Daily sweep that rolls overdue, still-open tasks forward, per **opt-in project**.
- Policy pipeline: skip tasks with open blockers (DependencyPlugin), snap to today,
  shift off weekends/holidays (working-days), and de-clump days over a threshold.
- Three triggers wrapping one `SchedulerRunner`: lazy web-cron (guarded once/day),
  an admin **Run now** button with **dry-run preview**, and `./cli scheduler:run`.
- Audit: `scheduler_runs` + `scheduler_moves` tables with an admin **log page**,
  plus one clearly-automated per-run **activity-stream summary** (system actor).
- **Calendar auto-moved badge** via CalendarPlugin's `calendarEventDecorators` hook.
- Admin settings page (master switch, target hour, working days, holidays, de-clump
  threshold, badge window, respect-blocks, post-to-activity) and per-project toggle.
