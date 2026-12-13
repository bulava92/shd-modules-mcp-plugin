# Time Tracking channel boundaries (MP-04 / MP-05 / TC-15)

## Supported MCP tools (33)

| Family | MCP tools | Required capability |
|---|---|---|
| State, day & targets | `shd_get_time_tracking_state`, `shd_get_my_day_time_overview`, `shd_channel_time_day`, `shd_search_time_targets`, `shd_get_live_team_timers`, `shd_get_estimate_time_fact` | `time-tracking.read` (`tasks.read` for target search) |
| Timer lifecycle | `shd_start_time_tracker`, `shd_pause_time_tracker`, `shd_stop_time_tracker` (`discard=true` for discard) | `time-tracking.edit` |
| Time entries, receipts & channel writes | `shd_list_my_time_entries`, `shd_log_time_entry`, `shd_update_my_time_entry`, `shd_delete_my_time_entry`, `shd_find_time_operation`, `shd_channel_time_preview`, `shd_channel_time_apply` | `time-tracking.read` / `time-tracking.edit` |
| Weekly timesheets | `shd_get_weekly_timesheet`, `shd_upsert_timesheet_cell`, `shd_submit_weekly_timesheet`, `shd_list_team_timesheets`, `shd_review_weekly_timesheet` | `time-tracking.read` / `.edit` / `.approve` / `.reports` |
| Budgets & rates | `shd_get_time_budgets`, `shd_save_time_budget`, `shd_list_time_rates`, `shd_save_time_rate` | `time-tracking.read` / `.rates` / `.approve` / `.billing` |
| Reports & billing | `shd_get_time_report`, `shd_preview_time_billing`, `shd_handoff_time_billing` | `time-tracking.read` / `.reports` / `.billing` |
| Private activity (#747) & HR bridge | `shd_get_my_activity_settings`, `shd_set_my_activity_tracking`, `shd_get_my_activity_summary`, `shd_clear_my_activity`, `shd_hr_workday_action` | `time-tracking.read` / `.edit` / `hr.self` |

- Server prompt: `shd_time_tracking_daily_reconciliation`
- Server resource: `shd://modules/time-tracking/guide`

## Supported vs API-only fields on billing tools

| Tool | Supported MCP fields | API/web-only fields (NOT in MCP; do not drop silently) | Safe web / API path |
|---|---|---|---|
| `shd_preview_time_billing` | `date_from`, `date_to`, `project_id`, `user_id`, `only_unbilled`, `only_approved` | `entry_ids`, `counterparty_id`, `currency`, `grouping` | `/time-tracking/billing` · `POST /api/v1/time-tracking/billing/preview` |
| `shd_handoff_time_billing` | `idempotency_key`, `date_from`, `date_to`, `project_id`, `estimate_id`, `user_id`, `entry_ids`, `grouping`, `title`, `currency`, `counterparty_id`, `note` | `task_id`, `tax_rate`, `discount_amount`, `issued_at`, `due_date`, `only_approved` | `/time-tracking/billing` · `POST /api/v1/time-tracking/billing/handoff` |

## Web/API-only actions (no MCP tool)

| Action | API v1 route | Safe web path | Policy |
|---|---|---|---|
| Delete budget | `DELETE /api/v1/time-tracking/budgets/{budget}` | `/time-tracking/budgets` | Explain exclusion; never invent MCP tool |
| Delete billing rate | `DELETE /api/v1/time-tracking/rates/{rate}` | `/time-tracking/rates` | Explain exclusion; never invent MCP tool |
| Billing handoffs history | `GET /api/v1/time-tracking/billing/handoffs` | `/time-tracking/billing` | Explain exclusion; never invoke `shd_list_billing_handoffs` |
| CSV export | `GET /api/v1/time-tracking/reports/export.csv` | `/time-tracking/reports` | Explain exclusion; never substitute text summary for CSV |
| Project time summary | `GET /api/v1/time-tracking/projects/{project}/summary` | `/p/{project}/time-tracking` | Use `shd_get_time_budgets` + `shd_get_time_report` or web UI |
| Activity heartbeat ping | `POST /api/v1/time-tracking/activity/ping` | `/time-tracking` | Browser client heartbeat only |
