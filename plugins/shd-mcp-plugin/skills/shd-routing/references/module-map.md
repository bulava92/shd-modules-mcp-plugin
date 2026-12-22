# SHD module map

- Projects and project context → `shd_list_projects`, `shd_get_project`,
  `shd_get_project_context`.
- ProjectBase → `shd_project_db_*`, `shd_project_base_*`.
- AirBase → `shd_airbase_*` for records, schemas, dashboards and AI fields; registered Mac actions use the scoped Omni agent tools. Dashboard queries use the dashboard workflow rather than ordinary record queries.
- Tasks → `shd_list_tasks`, `shd_get_task`, task mutation tools (task metadata, statuses, checklists, dependencies, work reports; legacy Tasks MCP timer writes are unavailable — route personal timer and time-entry workflows to Time Tracking).
- Time Tracking → independent domain (`time-tracking` module; prompt `shd_time_tracking_daily_reconciliation`, resource `shd://modules/time-tracking/guide`, skill `shd-time-tracking`).
  - Supported MCP families (33 tools):
    - State/day/targets/live: `shd_get_time_tracking_state`, `shd_get_my_day_time_overview`, `shd_channel_time_day`, `shd_search_time_targets`, `shd_get_live_team_timers`, `shd_get_estimate_time_fact`.
    - Timer, entries & receipt lookup: `shd_start_time_tracker`, `shd_pause_time_tracker`, `shd_stop_time_tracker` (use `discard=true` to discard), `shd_list_my_time_entries`, `shd_log_time_entry`, `shd_update_my_time_entry`, `shd_delete_my_time_entry`, `shd_find_time_operation`, `shd_channel_time_preview`, `shd_channel_time_apply`.
    - Timesheets: `shd_get_weekly_timesheet`, `shd_upsert_timesheet_cell`, `shd_submit_weekly_timesheet`, `shd_list_team_timesheets`, `shd_review_weekly_timesheet`.
    - Budgets, rates, reports & billing: `shd_get_time_budgets`, `shd_save_time_budget`, `shd_list_time_rates`, `shd_save_time_rate`, `shd_get_time_report`, `shd_preview_time_billing`, `shd_handoff_time_billing`.
    - Opt-in private activity (#747) & HR bridge: `shd_get_my_activity_settings`, `shd_set_my_activity_tracking`, `shd_get_my_activity_summary`, `shd_clear_my_activity`, `shd_hr_workday_action`.
  - Domain boundaries: Time Tracking owns timers, personal/weekly time logs, budgets, rates and draft billing handoffs. Tasks owns task entities/work reports; HR owns shifts/attendance/payroll (`shd_hr_workday_action` is opt-in and timer side effects are separate); Finance owns invoices and payments (Time Tracking only creates a draft billing handoff after preview). Do not retry a denied time command through Tasks, HR or Finance.
  - Lost response recovery: look up the verified owner receipt with `shd_find_time_operation` using the original `action` and `intent_id` (or re-read state via `shd_get_time_tracking_state` / `shd_list_my_time_entries`) and reuse the exact same `intent_id` / `idempotency_key` if retrying — never generate a fresh key for an uncertain retry.
  - Web/API-only exclusions (do NOT propose or invent MCP tools/fields; explain the boundary and direct to the safe web/API path):
    - Delete budget (`DELETE /api/v1/time-tracking/budgets/{budget}`) → web UI `/time-tracking/budgets` or API v1.
    - Delete rate (`DELETE /api/v1/time-tracking/rates/{rate}`) → web UI `/time-tracking/rates` or API v1.
    - CSV report export (`GET /api/v1/time-tracking/reports/export.csv`) → web UI `/time-tracking/reports` or API v1 (never substitute text output as a CSV file).
    - Billing handoff history (`GET /api/v1/time-tracking/billing/handoffs`) → web UI `/time-tracking/billing` or API v1.
    - Unsupported MCP fields on `shd_preview_time_billing`: `entry_ids`, `counterparty_id`, `currency`, `grouping` (MCP accepts only `date_from`, `date_to`, `project_id`, `user_id`, `only_unbilled`, `only_approved`; for entry-level preview use `/time-tracking/billing` or API v1).
    - Unsupported MCP fields on `shd_handoff_time_billing`: `task_id`, `tax_rate`, `discount_amount`, `issued_at`, `due_date`, `only_approved` (MCP accepts only `idempotency_key`, `date_from`, `date_to`, `project_id`, `estimate_id`, `user_id`, `entry_ids`, `grouping`, `title`, `currency`, `counterparty_id`, `note`; for tax/discount/document-date handoffs use `/time-tracking/billing` or API v1).
- Project Client Cabinet → `shd_client_cabinet_get` (tabs: `overview`, `tasks`, `schemes`, `documents`, `airbase`, `agents`, `acceptance`, `finance`), `shd_client_cabinet_get_settings`, `shd_client_cabinet_save_settings`, `shd_client_cabinet_set_subscription`, `shd_client_cabinet_confirm_acceptance`, `shd_client_cabinet_get_field_report`, `shd_client_cabinet_respond_field_report`.
  - Web-only exclusions (do NOT propose MCP tools): guest landing/token exchange/session (`/client-cabinet/access`, `/client-cabinet/guest/{release}*`), binary resource downloads & AirBase view streams (`/p/{project}/client/resources/*`), publisher preview modes (`/p/{project}/client/preview/*`), guest share link management (`/p/{project}/client/link`), and field report evidence images (`/p/{project}/client/field-reports/{report}/evidence/{asset}`).
- Home App → `shd_home_app_*` (prompt `manage_home_app`) for home context, drafts, revisions, publish/rollback, gateway setup, member roles/permissions, scenes/schedules/timers/modes, security/access, cameras/intercoms/audio, maintenance and diagnostics.
  - Web-only exclusions (do NOT propose MCP tools): credential issuance, new membership creation, and ownership admission (`/p/{project}/integrations/app-home-agent/*`).
- Services → `shd_list_services_catalog`, `shd_get_service`, `shd_search_services`, `shd_list_service_versions`, `shd_get_service_usage`, `shd_get_service_audit`, `shd_get_service_reference_snapshot`, `shd_list_service_categories`, `shd_list_services_inventory_items`, lifecycle/publication tools and `shd_upload_service_catalog_images` (prompts `manage_service_catalog`, `publish_service_catalog`; resource `shd://services/catalog`).
  - Web-only exclusions: organization settings/access/defaults/integrations forms and binary image delivery routes (`/services/settings/*`, `/services/catalog-file`, `/services/{service}/versions/{version}/images/{image}/delivery`). Vue 3 is the sole web shell (no `?ui=blade` fallback).
- Estimates → `shd_*_estimate*` (53 tools covering estimates CRUD, revisions/diff/calculate/plan-fact, sections/lines, templates, price lists, Excel import preview/commit/cancel, AI extraction drafts, public links, handoffs to Tasks/Finance/Documents and audit). Separate from Proposals/Terms (`shd_list_proposals`, `shd_list_contracts`).
  - Web-only exclusions: guest public estimate viewer (`/estimates/public/{token}`) and unauthenticated public decision flow.
- Automation → `shd_automation_*` (18 tools covering event/action catalogs, rules CRUD, validate, dry-run, revision diff, lifecycle status, runs/retry, policy/prune, audit and event ingestion `shd_automation_ingest_event`).
  - Canonical API paths: `POST /api/v1/automation/events/ingest` and `GET /api/v1/automation/rules/{rule}/revisions/diff` (do not call manifest-only `/events/dispatch` or `/rules/{rule}/revisions`).
- Files → `shd_list_files` and file action tools.
- Project Edit → `shd_project_edit_*` for allowlisted source, database and service targets.
- Repository Code → `shd_repository_code_*` for read-only allowlisted source inspection.
- Discussions → channel, topic, message search and attachment tools.
- Zulip → `shd_zulip_*` for streams, topics and linked-account messages.
- Documents → document, template, revision, PDF and publication-link tools.
- Organizations and ACL → members, invitations, audit and two-factor policy
  tools.
- Notifications → notification, preference and read-state tools.
- Inventory → stock, asset, procurement, reservation and stocktake tools.
- Agents → controller/user-agent status, diagnostics, tunnels, endpoints and
  network-operation tools.
- Status Page → monitor, history, group and incident tools.
- Realtime and activity → session, event-cursor and audit/activity tools.
- Dashboards → project-scoped dashboards, data sources, metrics/logs, alerting and incident tools.
- Terms and contracts → Terms documents, completeness, revisions and point
  discussion tools.
- Gitea → linked issue, label, comment and attachment tools.
- Finance and CRM → module-specific finance/CRM tools.
- Proposals, terms and document contracts → proposal/terms/document tools.
- Scheduling → `shd_get_scheduling_overview` and scheduling tools.
- Wiki and notes → note-space, page, revision and database tools.
- SHD Knowledge → scoped entries, confirmed context, drafts and review tools.
- Transport and admin → module settings, users, organizations and access tools.
- Unknown or permission-sensitive capability → `shd_capabilities` first.

## Unsupported commands and fields policy

When a user asks for an operation or field listed under web/API-only exclusions
(or absent from the connected server's `tools/list` and tool `inputSchema`):

1. Do **not** fabricate a tool name, silently drop unsupported fields, or claim
   the operation completed.
2. State clearly which part is unsupported over MCP (or restricted by role/scope)
   and explain the exact limitation.
3. Provide the safe web UI or canonical API v1 path from this map so the user
   can complete the step safely.
