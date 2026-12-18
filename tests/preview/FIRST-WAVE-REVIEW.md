# Isolated Projects-only live candidate (#904)

The only additional RPC capability is `shd_get_project` with the exact
generation-derived synthetic code `mcp904-smoke-<generation>` at canonical
root HTTPS `/mcp` on `mcp904-synthetic.preview.shd.guru`. The ordinary
`mcppv_` catalog lease remains unchanged. `mcpps_` is a distinct 120-second
read-only lease without refresh, admitted only on a live trusted fixture
generation. If root grant, sticky root-owned host metadata, a live state
socket, exact private MySQL, verifier role/tenant/project markers, still
authorized viewer access, or a required DB field is missing, it fails
closed before attaching resource context.

Notes Quick Notes is intentionally not part of this deployment: it exists
on the actual `/notes/mcp` audience only. Exact-driven Offline Notes read
on the mounted code remains valid separate evidence. A read hint does not
make AirBase safe, since Approvals must separate variants that create a
space or call an external service. No Notes or Discussions DB is accessed
by this smoke fixture or token validator. No generic Projects list,
pagination, widgets, aliases, batch, other audience, alternate handler,
arbitrary project code, credentials, controllers, terminal or SFTP.
The code performs no persistent business mutation; setup inserts only the
purpose-created synthetic tenant/member/project/viewer into the private
database. Snapshot checks on handler writes are from offline SQLite.

The root supervisor IPC, fixture CLI and client live in the paired host
change, and require separate per-instance reviewed activation. Baseline
old scope is not widened. Existing code stays unchanged until that
authorized activation; never copy a common launcher or install on PROD.
