# Preview-only read smoke for #904 (review candidate)

This file and `PreviewFixtureSmokePolicy` do **not** register a handler, grant
a capability, or issue a lease. The deployed `mcppv_` catalog-only path is
unchanged. Never route that token prefix through this policy.

## Exact proposed scope

One named DEV preview `mcp904-synthetic`, currently approved generation
only, with a separate role and unique synthetic project code
`mcp904-smoke-<generation>`. A future host grant must be root-owned,
single-generation, opt-in and issued locally to the already authorized
Codex Unix peer; neither the CLI nor HTTP caller chooses any ID, tool schema,
role, org or audience. Without this independent grant, deny.

Actor and organization must be purpose-created synthetic rows private to the
approved, no-egress preview DB (not any current catalog actor or cloned
identity). Give only the domain reads the handler checks (both proven in the
matched HTTP-kernel fixture: `api.read`, `mcp.read`, `projects-core.read`,
`notes.read`, eligible modules and viewer membership in the exact project
and space); no `mcp.manage`, edit/owner/admin, controller, terminal, SFTP,
or production paths. Use a dedicated temporary bearer prefix `mcpps_`,
strictly separate client ID, at most 120 seconds, no refresh and audit/revoke
only that lease. Do not disclose bearer values, URLs with query secrets or
session cookies. A blocked generation must fail during FPM shutdown too.

The policy checks both exact credential/HTTP admission and independent
fixture rows before dispatch:
- `shd_get_project({project_code: <exact fixture code>})` only. Do not offer
  generic list, resource reads, indirect facade calls, widgets, arbitrary
  parameters, project alias selection or pagination on this credential.
- `shd_list_note_quick_notes({project_code: <exact fixture code>, module: "notes"})`
  only. Exclude `airbase`: it may create a space through `ensureProjectSpace`
  even though the tool advertises read-only. Exclude `base_public_id` and
  omitted modules. The actual project/Notes space lookups are not enough on
  their own: check across the whole isolated DB that the generation-derived
  code matches one project and one space, then verify both org/IDs and the
  existing Notes project-index registration.
- The observed row proof must come from the actual DB, including stable
  synthetic markers, not from decoded token claims, input fields, or an
  asserted test context. Enforce same private DB and same root state as the
  credential. Do not fall back to another auth chain for reserved prefixes.
- No batch, duplicate JSON keys, queries, org header, alternate origin,
  alternate route, noncompact JSON, schema coercion or additional args.
  Ordinary invalid args are checked by the isolated HTTP-kernel fixture
  separately. A live transport rejection does not prove handler validation.

## Required proof before and after separate activation approval

Current pin evidence uses host `6c9a8fabb`, actual mounted Notes
`3e26f784` and MCP module `f26b8fe`: ordinary viewer synthetic HTTP kernel
tests with network disabled, strict invalid arguments and no change to
project/Notes/receipt rows. Full live fixture scenario is still separate.
The old Notes create scenario on mounted `3e26f784` is not green: the task
Notes candidate `50a26bc` supplies a missing QuickNotesController import.
That path is excluded here.

A complete proposal must also stage the separate issuance/fixture integration
with root active-state and verified row lookups, leave the existing catalogue
lease unchanged, and obtain exact scope approval for any deployed module,
runtime or fixture change. Validate one synthetic project and pre-existing
Notes result; snapshot only synthetic rows; deny wrong project, wrong
mode/generation and write method before dispatch; check immediate revocation.
Do not use real cloned project data and do not imply whole-catalog business
smoke success.
