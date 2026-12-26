---
name: shd-active-projects
description: Use when the user asks for all active SHD projects, project deadlines, project statuses, or a project register sorted by the nearest completion date.
metadata: modules=projects-core
---

# SHD active projects

## Workflow

1. Call `shd_list_projects` with `archived: false`, `limit: 100`, and `offset: 0` (or the requested `offset`).
   The server returns `data.projects`, `data.total`, `data.limit`, and `data.offset`.
2. If the user supplied a search term, pass it as `q`; preserve `q`, `archived`, and `offset` across refreshes.
3. If the user asks for all projects and `offset + data.projects.length < data.total`, continue paginating with `offset += limit` (preserving `q` and `archived`) until all pages up to `total` are loaded, without calling `shd_get_project` per row.
4. Sort projects with a non-null `deadline` in ascending order. Put projects
   without a deadline after dated projects; do not invent a date.
5. If the user is in a UI-capable MCP host, call `shd_render_projects_widget`
   after the data call, passing up to 100 normalized `data.projects` rows per render and the page metadata (`total`, `limit`, `offset`, `q`, `archived`). When rendering succeeds, keep the project
   rows inside the widget and give only a short confirmation in the final
   response; do not repeat the rows as prose or a Markdown table.
6. If the UI host is unavailable or the render tool returns an error, return
   the compact fallback table:

   `Проект | Дата завершения | Статус`

7. Preserve the server's project name/code and status. If a deadline is a
   datetime, format it with its returned timezone when available; otherwise
   keep the value unmodified and state that timezone data was unavailable.

## Boundaries

- “Активные” defaults to non-archived projects (`archived: false`). If the user
  means a particular business status rather than archive state, ask which
  status or report the returned statuses without filtering them locally.
- Do not use task due dates as project completion dates.
- If the server indicates more records (`offset + count < total`), display the
  shown range and state that the list is partial. Absence of a project on the
  first page NEVER authorizes creating a duplicate project.
- Never write or mutate based on an ambiguous project title alone; resolve the
  exact `project_code` / `id` first.
- This workflow is read-only and must not update, archive or delete projects.

See `references/project-widget.md` for the data/render boundary.
