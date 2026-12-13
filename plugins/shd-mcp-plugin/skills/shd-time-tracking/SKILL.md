---
name: shd-time-tracking
description: Use when the user asks to track time, inspect or edit personal time entries, manage weekly timesheets, budgets, billing rates, reports, billing handoffs or opt-in private activity in SHD Time Tracking.
metadata: modules=time-tracking
---

# SHD Time Tracking

Time Tracking (`time-tracking`) is an independent SHD domain. Use the server
resource `shd://modules/time-tracking/guide` for live workflow metadata and the
server prompt `shd_time_tracking_daily_reconciliation` for daily reconciliation.

## Domain boundaries

- **Time Tracking** owns active timers, personal/weekly time entries, timesheet
  submissions/reviews, project/estimate time budgets, hourly billing rates,
  time reports, Finance billing preview/handoff and private opt-in activity
  summaries (#747).
- **Tasks** owns task entities, statuses, checklists and field work reports.
  Legacy Tasks MCP timer writes are unavailable; never route timer writes back
  to Tasks.
- **HR** owns shifts, attendance and payroll. `shd_hr_workday_action` is opt-in
  and timer side effects may be partial — report `timer_warning` separately.
- **Finance** owns invoices and payments. Time Tracking only creates a draft
  Finance billing handoff after preview (`shd_preview_time_billing` →
  `shd_handoff_time_billing` with an idempotency key).
- Do not bypass a permission denial through Tasks, HR or Finance.

## Read-first and confirmation rules

1. Read current state via `shd_get_time_tracking_state` or
   `shd_get_my_day_time_overview` before starting, pausing, stopping, editing
   or deleting time.
2. Require explicit confirmation before deleting an entry
   (`shd_delete_my_time_entry`), discarding an active timer
   (`shd_stop_time_tracker` with `discard=true`), clearing activity
   (`shd_clear_my_activity` with `confirm=true`), or executing a Finance handoff.
3. For opt-in activity tracking (#747), always show `draft_entries` from
   `shd_get_my_activity_summary` and ask for explicit confirmation before
   calling `shd_log_time_entry`.
4. After a lost response, report the unknown outcome, check the verified owner
   receipt via `shd_find_time_operation` with the original `action` and
   `intent_id` (or re-read state with `shd_get_time_tracking_state` /
   `shd_list_my_time_entries`), and preserve the original `intent_id` /
   `idempotency_key` on retry rather than creating a new key.

## Web/API-only exclusions (never propose as MCP)

If the user requests any of the following, explain that it is not available via
MCP and direct them to the safe web UI or canonical API v1 path instead of
guessing a tool or silently dropping fields:

- **Delete budget** → `/time-tracking/budgets` (`DELETE /api/v1/time-tracking/budgets/{budget}`).
- **Delete rate** → `/time-tracking/rates` (`DELETE /api/v1/time-tracking/rates/{rate}`).
- **CSV export** → `/time-tracking/reports` (`GET /api/v1/time-tracking/reports/export.csv`); never present text output as a CSV export.
- **Billing handoffs history** → `/time-tracking/billing` (`GET /api/v1/time-tracking/billing/handoffs`).
- **Unsupported preview fields** (`entry_ids`, `counterparty_id`, `currency`,
  `grouping`) on `shd_preview_time_billing` → use `/time-tracking/billing` or
  `POST /api/v1/time-tracking/billing/preview`.
- **Unsupported handoff fields** (`task_id`, `tax_rate`, `discount_amount`,
  `issued_at`, `due_date`, `only_approved`) on `shd_handoff_time_billing` → use
  `/time-tracking/billing` or `POST /api/v1/time-tracking/billing/handoff`.

See `references/channel-boundaries.md` for the full supported tool and field
matrix.
