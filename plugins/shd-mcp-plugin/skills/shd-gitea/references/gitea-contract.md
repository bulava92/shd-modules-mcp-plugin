# Gitea contract

Use `shd_gitea_list_issues` (and visible repository/label read tools from the
active catalog) for discovery. Supported issue writes are `shd_gitea_issue_write`
and `shd_upload_gitea_issue_attachment` (do not call legacy names such as
`shd_list_gitea_issues`, `shd_create_gitea_issue`, `shd_comment_gitea_issue`, or
`shd_update_gitea_issue_labels`).

Resolve the repository and issue from returned server data, verify the exact
supported action method in the active tool schema before calling, and pass an
idempotency key when the schema supports one. Note that `add_comment` does not
have idempotency protection — on timeout or disconnect, NEVER blindly retry;
read back the issue comments first and confirm whether the comment ID was
created. A Gitea mutation does not mark an SHD task completed. Do not assume
Gitea permissions from SHD project permissions alone.
