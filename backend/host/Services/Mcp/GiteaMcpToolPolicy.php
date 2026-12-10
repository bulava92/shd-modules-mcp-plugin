<?php

declare(strict_types=1);

namespace App\Services\Mcp;

final class GiteaMcpToolPolicy
{
    /** @param array<string, mixed>|null $arguments */
    public function requiresRepositoryCode(string $tool, ?array $arguments = null): bool
    {
        $tool = preg_replace('/^shd_gitea_/', '', $tool);
        if (in_array($tool, ['get_file_contents', 'get_dir_contents', 'get_repository_tree', 'get_commit', 'list_commits', 'create_or_update_file', 'delete_file'], true)) {
            return true;
        }

        return $tool === 'pull_request_read' && $arguments !== null
            && in_array($arguments['method'] ?? null, ['get_diff', 'get_files'], true);
    }

    private const READ_TOOLS = [
        'actions_config_read',
        'actions_run_read',
        'attachment_read',
        'get_commit',
        'get_dir_contents',
        'get_file_contents',
        'get_gitea_mcp_server_version',
        'get_latest_release',
        'get_me',
        'get_repository',
        'get_release',
        'get_repository_tree',
        'get_tag',
        'get_user_orgs',
        'issue_read',
        'label_read',
        'list_branches',
        'list_commits',
        'list_issues',
        'list_my_repos',
        'list_org_repos',
        'list_pull_requests',
        'list_releases',
        'list_tags',
        'milestone_read',
        'notification_read',
        'package_read',
        'pull_request_read',
        'search_issues',
        'search_org_teams',
        'search_repos',
        'search_users',
        'timetracking_read',
        'wiki_read',
    ];

    private const WRITE_TOOLS = [
        'actions_config_write',
        'actions_run_write',
        'create_branch',
        'create_or_update_file',
        'create_release',
        'create_tag',
        'create_repo',
        'delete_branch',
        'delete_file',
        'delete_issue',
        'delete_release',
        'delete_tag',
        'fork_repo',
        'issue_write',
        'label_write',
        'milestone_write',
        'notification_write',
        'package_write',
        'pull_request_review_write',
        'pull_request_write',
        'timetracking_write',
        'wiki_write',
    ];

    /** @param array<string, mixed> $arguments */
    public function operationFor(string $tool, array $arguments = []): ?string
    {
        $existing = [
            'shd_upload_gitea_issue_attachment' => 'gitea.manage',
            'shd_assign_gitea_issue_project' => 'gitea.manage',
            'shd_move_gitea_project_issue' => 'gitea.manage',
            'shd_render_gitea_widget' => 'gitea.read',
            'shd_render_gitea_board_widget' => 'gitea.read',
        ];
        if (isset($existing[$tool])) {
            return $existing[$tool];
        }

        if (! str_starts_with($tool, 'shd_gitea_')) {
            return null;
        }

        $name = substr($tool, strlen('shd_gitea_'));
        if (in_array($name, self::READ_TOOLS, true)) {
            return 'gitea.read';
        }
        if (! in_array($name, self::WRITE_TOOLS, true)) {
            return null;
        }

        $method = trim((string) ($arguments['method'] ?? ''));
        if ($this->isAdminOperation($name, $method)) {
            return 'gitea.admin';
        }

        return 'gitea.manage';
    }

    private function isAdminOperation(string $tool, string $method): bool
    {
        if (in_array($tool, [
            'actions_run_write',
            'create_branch',
            'create_or_update_file',
            'create_release',
            'create_tag',
            'create_repo',
            'delete_branch',
            'delete_file',
            'delete_issue',
            'delete_release',
            'delete_tag',
            'fork_repo',
            'package_write',
        ], true)) {
            return true;
        }

        return match ($tool) {
            'actions_config_write' => str_contains($method, 'secret'),
            'issue_write' => false,
            'label_write' => str_starts_with($method, 'delete_'),
            'milestone_write' => $method === 'delete',
            'pull_request_review_write' => in_array($method, ['delete', 'dismiss', 'resolve_thread', 'unresolve_thread'], true),
            'pull_request_write' => $method === 'merge',
            'wiki_write' => $method === 'delete',
            default => false,
        };
    }
}
