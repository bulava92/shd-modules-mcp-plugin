<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Services\Integrations\GiteaService;
use RuntimeException;

final class GiteaMcpApiService
{
    public function __construct(private readonly GiteaService $gitea) {}

    /** @param array<string, mixed> $arguments */
    public function run(string $tool, array $arguments): mixed
    {
        return match ($tool) {
            'actions_config_read' => $this->actionsConfigRead($arguments),
            'actions_config_write' => $this->actionsConfigWrite($arguments),
            'actions_run_read' => $this->actionsRunRead($arguments),
            'actions_run_write' => $this->actionsRunWrite($arguments),
            'attachment_read' => $this->attachmentRead($arguments),
            'create_branch' => $this->api('POST', $this->repoPath($arguments).'/branches', [], [
                'new_branch_name' => $this->required($arguments, 'branch'),
                'old_branch_name' => $this->optional($arguments, 'old_branch'),
            ]),
            'create_or_update_file' => $this->createOrUpdateFile($arguments),
            'create_release' => $this->createRelease($arguments),
            'create_repo' => $this->createRepo($arguments),
            'create_tag' => $this->createTag($arguments),
            'delete_branch' => $this->api('DELETE', $this->repoPath($arguments).'/branches/'.$this->segment($this->required($arguments, 'branch'))),
            'delete_file' => $this->deleteFile($arguments),
            'delete_issue' => $this->deleteIssue($arguments),
            'delete_release' => $this->api('DELETE', $this->repoPath($arguments).'/releases/'.$this->integer($arguments, 'id')),
            'delete_tag' => $this->api('DELETE', $this->repoPath($arguments).'/tags/'.$this->segment($this->required($arguments, 'tag_name'))),
            'fork_repo' => $this->forkRepo($arguments),
            'get_commit' => $this->api('GET', $this->repoPath($arguments).'/git/commits/'.$this->segment($this->required($arguments, 'sha'))),
            'get_dir_contents' => $this->getContents($arguments, false),
            'get_file_contents' => $this->getContents($arguments, true),
            'get_gitea_mcp_server_version' => [
                'implementation' => 'SHD MCP Gitea provider',
                'api_version' => 'v1',
            ],
            'get_latest_release' => $this->api('GET', $this->repoPath($arguments).'/releases/latest'),
            'get_me' => $this->api('GET', '/user'),
            'get_repository' => $this->api('GET', $this->repoPath($arguments)),
            'get_release' => $this->api('GET', $this->repoPath($arguments).'/releases/'.$this->integer($arguments, 'id')),
            'get_repository_tree' => $this->api('GET', $this->repoPath($arguments).'/git/trees/'.$this->segment($this->required($arguments, 'tree_sha')), $this->only($arguments, ['page', 'per_page', 'recursive'])),
            'get_tag' => $this->api('GET', $this->repoPath($arguments).'/tags/'.$this->segment($this->required($arguments, 'tag_name'))),
            'get_user_orgs' => $this->api('GET', '/user/orgs', $this->pageQuery($arguments)),
            'issue_read' => $this->issueRead($arguments),
            'issue_write' => $this->issueWrite($arguments),
            'label_read' => $this->labelRead($arguments),
            'label_write' => $this->labelWrite($arguments),
            'list_branches' => $this->api('GET', $this->repoPath($arguments).'/branches', $this->pageQuery($arguments)),
            'list_commits' => $this->api('GET', $this->repoPath($arguments).'/commits', $this->only($arguments, ['page', 'per_page', 'path', 'sha'])),
            'list_issues' => $this->api('GET', $this->repoPath($arguments).'/issues', $this->only($arguments, ['before', 'labels', 'milestones', 'page', 'per_page', 'since', 'state', 'type'])),
            'list_my_repos' => $this->api('GET', '/user/repos', $this->pageQuery($arguments)),
            'list_org_repos' => $this->api('GET', '/orgs/'.$this->segment($this->required($arguments, 'org')).'/repos', $this->pageQuery($arguments)),
            'list_pull_requests' => $this->api('GET', $this->repoPath($arguments).'/pulls', $this->only($arguments, ['milestone', 'page', 'per_page', 'sort', 'state'])),
            'list_releases' => $this->api('GET', $this->repoPath($arguments).'/releases', $this->only($arguments, ['is_draft', 'is_pre_release', 'page', 'per_page'])),
            'list_tags' => $this->api('GET', $this->repoPath($arguments).'/tags', $this->pageQuery($arguments)),
            'milestone_read' => $this->milestoneRead($arguments),
            'milestone_write' => $this->milestoneWrite($arguments),
            'notification_read' => $this->notificationRead($arguments),
            'notification_write' => $this->notificationWrite($arguments),
            'package_read' => $this->packageRead($arguments),
            'package_write' => $this->packageWrite($arguments),
            'pull_request_read' => $this->pullRequestRead($arguments),
            'pull_request_review_write' => $this->pullRequestReviewWrite($arguments),
            'pull_request_write' => $this->pullRequestWrite($arguments),
            'search_issues' => $this->api('GET', '/repos/issues/search', $this->only($arguments, ['labels', 'owner', 'page', 'per_page', 'query', 'state', 'type'], ['query' => 'q'])),
            'search_org_teams' => $this->searchOrgTeams($arguments),
            'search_repos' => $this->api('GET', '/repos/search', $this->only($arguments, ['isArchived', 'isPrivate', 'keywordInDescription', 'keywordIsTopic', 'ownerID', 'page', 'per_page', 'query', 'sort', 'order'], [
                'isArchived' => 'archived',
                'isPrivate' => 'private',
                'keywordInDescription' => 'includeDesc',
                'keywordIsTopic' => 'topic',
                'ownerID' => 'uid',
                'query' => 'q',
            ])),
            'search_users' => $this->api('GET', '/users/search', $this->only($arguments, ['page', 'per_page', 'query'], ['query' => 'q'])),
            'timetracking_read' => $this->timetrackingRead($arguments),
            'timetracking_write' => $this->timetrackingWrite($arguments),
            'wiki_read' => $this->wikiRead($arguments),
            'wiki_write' => $this->wikiWrite($arguments),
            default => throw new \InvalidArgumentException('Gitea MCP operation is not registered.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function actionsConfigRead(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $org = $this->optional($arguments, 'org');
        if (in_array($method, ['list_org_secrets', 'list_org_variables', 'get_org_variable'], true)) {
            $base = '/orgs/'.$this->segment($org).'/actions';
        } else {
            $base = $this->repoPath($arguments).'/actions';
        }

        return match ($method) {
            'list_repo_secrets', 'list_org_secrets' => $this->api('GET', $base.'/secrets', $this->pageQuery($arguments)),
            'list_repo_variables', 'list_org_variables' => $this->api('GET', $base.'/variables', $this->pageQuery($arguments)),
            'get_repo_variable', 'get_org_variable' => $this->api('GET', $base.'/variables/'.$this->segment($this->required($arguments, 'name'))),
            default => throw new \InvalidArgumentException('Unsupported Actions configuration read method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function actionsConfigWrite(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $orgMethods = ['upsert_org_secret', 'delete_org_secret', 'create_org_variable', 'update_org_variable', 'delete_org_variable'];
        $base = in_array($method, $orgMethods, true)
            ? '/orgs/'.$this->segment($this->required($arguments, 'org')).'/actions'
            : $this->repoPath($arguments).'/actions';
        $name = $this->segment($this->required($arguments, 'name'));

        if (str_contains($method, 'secret')) {
            if (str_starts_with($method, 'delete_')) {
                return $this->api('DELETE', $base.'/secrets/'.$name);
            }

            $value = $this->required($arguments, 'data');
            if (! function_exists('sodium_crypto_box_seal')) {
                throw new RuntimeException((string) tr('Mcp_Gitea_SecretEncryptionUnavailable'));
            }
            $key = $this->api('GET', $base.'/secrets/public-key');
            $publicKey = is_array($key) ? base64_decode((string) ($key['key'] ?? ''), true) : false;
            $keyId = is_array($key) ? trim((string) ($key['key_id'] ?? '')) : '';
            if (! is_string($publicKey) || $publicKey === '' || $keyId === '') {
                throw new RuntimeException((string) tr('Mcp_Gitea_SecretEncryptionUnavailable'));
            }

            return $this->api('PUT', $base.'/secrets/'.$name, [], [
                'encrypted_value' => base64_encode(sodium_crypto_box_seal($value, $publicKey)),
                'key_id' => $keyId,
            ]);
        }

        if (in_array($method, ['delete_repo_variable', 'delete_org_variable'], true)) {
            return $this->api('DELETE', $base.'/variables/'.$name);
        }

        $variable = ['name' => $this->required($arguments, 'name'), 'value' => $this->required($arguments, 'value')];
        return match ($method) {
            'create_repo_variable', 'create_org_variable' => $this->api('POST', $base.'/variables', [], $variable),
            'update_repo_variable', 'update_org_variable' => $this->api('PUT', $base.'/variables/'.$name, [], ['value' => $variable['value']]),
            default => throw new \InvalidArgumentException('Unsupported Actions configuration write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function actionsRunRead(array $arguments): mixed
    {
        $base = $this->repoPath($arguments).'/actions';
        $method = $this->required($arguments, 'method');
        $runId = $this->optionalInt($arguments, 'run_id');
        $jobId = $this->optionalInt($arguments, 'job_id');
        $artifactId = $this->optionalInt($arguments, 'artifact_id');
        $workflow = $this->optional($arguments, 'workflow_id');
        $query = $this->only($arguments, ['page', 'per_page', 'status']);

        return match ($method) {
            'list_workflows' => $this->api('GET', $base.'/workflows', $this->pageQuery($arguments)),
            'get_workflow' => $this->api('GET', $base.'/workflows/'.$this->segment($workflow)),
            'list_runs' => $this->api('GET', $base.'/runs', $query),
            'list_jobs' => $this->api('GET', $base.'/jobs', $query),
            'get_run' => $this->api('GET', $base.'/runs/'.$this->requiredId($runId, 'run_id')),
            'list_run_jobs' => $this->api('GET', $base.'/runs/'.$this->requiredId($runId, 'run_id').'/jobs', $this->pageQuery($arguments)),
            'get_job' => $this->api('GET', $base.'/jobs/'.$this->requiredId($jobId, 'job_id')),
            'get_job_log_preview', 'download_job_log' => $this->jobLog($base, $jobId, $arguments),
            'list_artifacts' => $this->api('GET', $base.'/artifacts', $this->only($arguments, ['page', 'per_page', 'artifact_name'])),
            'list_run_artifacts' => $this->api('GET', $base.'/runs/'.$this->requiredId($runId, 'run_id').'/artifacts', $this->only($arguments, ['page', 'per_page', 'artifact_name'])),
            'get_artifact', 'download_artifact' => $this->api('GET', $base.'/artifacts/'.$this->requiredId($artifactId, 'artifact_id')),
            default => throw new \InvalidArgumentException('Unsupported Actions run read method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function actionsRunWrite(array $arguments): mixed
    {
        $base = $this->repoPath($arguments).'/actions';
        $method = $this->required($arguments, 'method');
        return match ($method) {
            'dispatch_workflow' => $this->api('POST', $base.'/workflows/'.$this->segment($this->required($arguments, 'workflow_id')).'/dispatches', [], [
                'ref' => $this->required($arguments, 'ref'),
                'inputs' => is_array($arguments['inputs'] ?? null) ? $arguments['inputs'] : (object) [],
            ]),
            'cancel_run' => $this->api('POST', $base.'/runs/'.$this->integer($arguments, 'run_id').'/cancel'),
            'rerun_run' => $this->api('POST', $base.'/runs/'.$this->integer($arguments, 'run_id').'/rerun'),
            default => throw new \InvalidArgumentException('Unsupported Actions run write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function attachmentRead(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $base = $this->repoPath($arguments);
        $issue = $this->optionalInt($arguments, 'issue_number');
        $comment = $this->optionalInt($arguments, 'comment_id');
        if ($method === 'list' && $issue !== null) {
            return $this->api('GET', $base.'/issues/'.$issue.'/assets');
        }
        if ($method === 'list' && $comment !== null) {
            return $this->api('GET', $base.'/issues/comments/'.$comment.'/assets');
        }
        if ($method === 'get' && $issue !== null) {
            return $this->api('GET', $base.'/issues/'.$issue.'/assets/'.$this->integer($arguments, 'attachment_id'));
        }
        if ($method === 'get' && $comment !== null) {
            return $this->api('GET', $base.'/issues/comments/'.$comment.'/assets/'.$this->integer($arguments, 'attachment_id'));
        }
        if ($method === 'download') {
            $attachmentId = $this->integer($arguments, 'attachment_id');
            if ($comment !== null) {
                $metadata = $this->api('GET', $base.'/issues/comments/'.$comment.'/assets/'.$attachmentId);
            } else {
                $metadata = $this->api('GET', $base.'/issues/'.$this->integer($arguments, 'issue_number').'/assets/'.$attachmentId);
            }
            $uuid = is_array($metadata) ? trim((string) ($metadata['uuid'] ?? '')) : '';
            $requestedUuid = $this->optional($arguments, 'attachment_uuid');
            if ($uuid === '' || ($requestedUuid !== '' && ! hash_equals($uuid, $requestedUuid))) {
                throw new \InvalidArgumentException('Attachment does not match the selected issue or comment.');
            }

            return $this->gitea->mcpAttachmentDownload($uuid);
        }

        throw new \InvalidArgumentException('Unsupported attachment read request.');
    }

    /** @param array<string, mixed> $arguments */
    private function createOrUpdateFile(array $arguments): mixed
    {
        $payload = [
            'branch' => $this->required($arguments, 'branch_name'),
            'content' => base64_encode($this->required($arguments, 'content')),
            'message' => $this->required($arguments, 'message'),
        ];
        if (($sha = $this->optional($arguments, 'sha')) !== '') {
            $payload['sha'] = $sha;
        }
        if (($branch = $this->optional($arguments, 'new_branch_name')) !== '') {
            $payload['new_branch'] = $branch;
        }

        return $this->api('PUT', $this->repoPath($arguments).'/contents/'.$this->filePath($this->required($arguments, 'path')), [], $payload);
    }

    /** @param array<string, mixed> $arguments */
    private function createRelease(array $arguments): mixed
    {
        return $this->api('POST', $this->repoPath($arguments).'/releases', [], [
            'tag_name' => $this->required($arguments, 'tag_name'),
            'target_commitish' => $this->required($arguments, 'target'),
            'name' => $this->required($arguments, 'title'),
            'body' => $this->optional($arguments, 'body'),
            'draft' => (bool) ($arguments['is_draft'] ?? false),
            'prerelease' => (bool) ($arguments['is_pre_release'] ?? false),
        ]);
    }

    /** @param array<string, mixed> $arguments */
    private function createRepo(array $arguments): mixed
    {
        $body = $this->only($arguments, [
            'auto_init', 'default_branch', 'description', 'gitignores', 'issue_labels', 'license', 'name',
            'object_format_name', 'private', 'readme', 'template', 'trust_model',
        ]);
        $org = $this->optional($arguments, 'organization');

        return $this->api('POST', $org !== '' ? '/orgs/'.$this->segment($org).'/repos' : '/user/repos', [], $body);
    }

    /** @param array<string, mixed> $arguments */
    private function createTag(array $arguments): mixed
    {
        $repo = $this->repoPath($arguments);
        $tag = $this->required($arguments, 'tag_name');
        $target = $this->optional($arguments, 'target');
        if ($target === '') {
            $repository = $this->api('GET', $repo);
            $target = is_array($repository) ? trim((string) ($repository['default_branch'] ?? '')) : '';
        }
        $commit = $this->api('GET', $repo.'/commits/'.$this->segment($target));
        $sha = is_array($commit) ? trim((string) data_get($commit, 'sha', data_get($commit, 'commit.sha', ''))) : '';
        if ($sha === '') {
            throw new RuntimeException((string) tr('Mcp_Gitea_OperationFailed'));
        }
        $message = $this->optional($arguments, 'message');
        if ($message !== '') {
            $annotated = $this->api('POST', $repo.'/git/tags', [], [
                'tag' => $tag,
                'message' => $message,
                'object' => $sha,
                'type' => 'commit',
            ]);
            $sha = is_array($annotated) ? trim((string) ($annotated['sha'] ?? '')) : '';
            if ($sha === '') {
                throw new RuntimeException((string) tr('Mcp_Gitea_OperationFailed'));
            }
        }

        return $this->api('POST', $repo.'/git/refs', [], ['ref' => 'refs/tags/'.$tag, 'sha' => $sha]);
    }

    /** @param array<string, mixed> $arguments */
    private function deleteFile(array $arguments): mixed
    {
        return $this->api('DELETE', $this->repoPath($arguments).'/contents/'.$this->filePath($this->required($arguments, 'path')), [], [
            'branch' => $this->required($arguments, 'branch_name'),
            'message' => $this->required($arguments, 'message'),
            'sha' => $this->required($arguments, 'sha'),
        ]);
    }

    /** @param array<string, mixed> $arguments */
    private function forkRepo(array $arguments): mixed
    {
        $body = [];
        if (($organization = $this->optional($arguments, 'organization')) !== '') {
            $body['organization'] = $organization;
        }
        if (($name = $this->optional($arguments, 'name')) !== '') {
            $body['name'] = $name;
        }

        return $this->api('POST', '/repos/'.$this->segment($this->required($arguments, 'user')).'/'.$this->segment($this->required($arguments, 'repo')).'/forks', [], $body);
    }

    /** @param array<string, mixed> $arguments */
    private function getContents(array $arguments, bool $file): mixed
    {
        $path = $this->optional($arguments, 'path');
        $endpoint = $this->repoPath($arguments).'/contents'.($path !== '' ? '/'.$this->filePath($path) : '');
        $result = $this->api('GET', $endpoint, ['ref' => $this->required($arguments, 'ref')]);
        if (! $file || ! is_array($result) || ! isset($result['content']) || ! is_string($result['content'])) {
            return $result;
        }

        $content = base64_decode(str_replace(["\r", "\n"], '', $result['content']), true);
        if (! is_string($content)) {
            return $result;
        }
        $result['content'] = $content;
        if (($arguments['withLines'] ?? false) === true) {
            $result['numbered_content'] = implode("\\n", array_map(
                static fn (int $index, string $line): string => ($index + 1).': '.$line,
                array_keys(preg_split('/\\r\\n|\\r|\\n/', $content) ?: []),
                preg_split('/\\r\\n|\\r|\\n/', $content) ?: [],
            ));
        }

        return $result;
    }

    /** @param array<string, mixed> $arguments */
    private function issueRead(array $arguments): mixed
    {
        $base = $this->repoPath($arguments).'/issues/'.$this->integer($arguments, 'issue_number');
        return match ($this->required($arguments, 'method')) {
            'get' => $this->api('GET', $base),
            'get_comments' => $this->api('GET', $base.'/comments'),
            'get_labels' => $this->api('GET', $base.'/labels'),
            default => throw new \InvalidArgumentException('Unsupported issue read method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function deleteIssue(array $arguments): mixed
    {
        if (($arguments['confirm'] ?? null) !== true) {
            throw new \InvalidArgumentException('Deleting a Gitea issue requires confirm=true.');
        }

        return $this->api('DELETE', $this->repoPath($arguments).'/issues/'.$this->integer($arguments, 'issue_number'));
    }

    /** @param array<string, mixed> $arguments */
    private function issueWrite(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $repo = $this->repoPath($arguments);
        $issue = $this->optionalInt($arguments, 'issue_number');
        $base = $issue !== null ? $repo.'/issues/'.$issue : '';
        $body = $this->only($arguments, ['assignees', 'body', 'deadline', 'labels', 'milestone', 'ref', 'remove_deadline', 'state', 'title'], ['deadline' => 'due_date']);

        return match ($method) {
            'create' => $this->api('POST', $repo.'/issues', [], $body),
            'update' => $this->api('PATCH', $base, [], $body),
            'add_comment' => $this->api('POST', $base.'/comments', [], ['body' => $this->required($arguments, 'body')]),
            'delete_comment' => $this->deleteComment($arguments),
            'edit_comment' => $this->api('PATCH', $repo.'/issues/comments/'.$this->integer($arguments, 'commentID'), [], ['body' => $this->required($arguments, 'body')]),
            'add_labels' => $this->api('POST', $base.'/labels', [], ['labels' => array_values(array_map('intval', (array) ($arguments['labels'] ?? [])))]),
            'replace_labels' => $this->api('PUT', $base.'/labels', [], ['labels' => array_values(array_map('intval', (array) ($arguments['labels'] ?? [])))]),
            'remove_label' => $this->api('DELETE', $base.'/labels/'.$this->integer($arguments, 'label_id')),
            'clear_labels' => $this->api('DELETE', $base.'/labels'),
            default => throw new \InvalidArgumentException('Unsupported issue write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function deleteComment(array $arguments): mixed
    {
        if (($arguments['confirm'] ?? null) !== true) {
            throw new \InvalidArgumentException((string) __('validation.accepted', ['attribute' => 'confirm']));
        }

        return $this->api('DELETE', $this->repoPath($arguments).'/issues/comments/'.$this->integer($arguments, 'commentID'));
    }

    /** @param array<string, mixed> $arguments */
    private function labelRead(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $org = $this->optional($arguments, 'org');
        $base = $method === 'list_org_labels'
            ? '/orgs/'.$this->segment($org).'/labels'
            : $this->repoPath($arguments).'/labels';
        return match ($method) {
            'list_repo_labels', 'list_org_labels' => $this->api('GET', $base, $this->pageQuery($arguments)),
            'get_repo_label' => $this->api('GET', $base.'/'.$this->integer($arguments, 'id')),
            default => throw new \InvalidArgumentException('Unsupported label read method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function labelWrite(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $orgMethod = str_contains($method, '_org_');
        $base = $orgMethod
            ? '/orgs/'.$this->segment($this->required($arguments, 'org')).'/labels'
            : $this->repoPath($arguments).'/labels';
        $id = $this->optionalInt($arguments, 'id');
        $body = $this->only($arguments, ['color', 'description', 'exclusive', 'is_archived', 'name']);

        return match (true) {
            str_starts_with($method, 'create_') => $this->api('POST', $base, [], $body),
            str_starts_with($method, 'edit_') => $this->api('PATCH', $base.'/'.$this->requiredId($id, 'id'), [], $body),
            str_starts_with($method, 'delete_') => $this->api('DELETE', $base.'/'.$this->requiredId($id, 'id')),
            default => throw new \InvalidArgumentException('Unsupported label write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function milestoneRead(array $arguments): mixed
    {
        $base = $this->repoPath($arguments).'/milestones';
        return ($this->required($arguments, 'method') === 'get')
            ? $this->api('GET', $base.'/'.$this->integer($arguments, 'id'))
            : $this->api('GET', $base, $this->only($arguments, ['name', 'page', 'per_page', 'state']));
    }

    /** @param array<string, mixed> $arguments */
    private function milestoneWrite(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $base = $this->repoPath($arguments).'/milestones';
        $id = $this->optionalInt($arguments, 'id');
        $body = $this->only($arguments, ['description', 'due_on', 'state', 'title']);
        return match ($method) {
            'create' => $this->api('POST', $base, [], $body),
            'update', 'edit' => $this->api('PATCH', $base.'/'.$this->requiredId($id, 'id'), [], $body),
            'delete' => $this->api('DELETE', $base.'/'.$this->requiredId($id, 'id')),
            default => throw new \InvalidArgumentException('Unsupported milestone write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function notificationRead(array $arguments): mixed
    {
        if ($this->required($arguments, 'method') === 'get') {
            return $this->api('GET', '/notifications/threads/'.$this->integer($arguments, 'id'));
        }
        $owner = $this->optional($arguments, 'owner');
        $repo = $this->optional($arguments, 'repo');
        $path = $owner !== '' && $repo !== ''
            ? '/repos/'.$this->segment($owner).'/'.$this->segment($repo).'/notifications'
            : '/notifications';
        return $this->api('GET', $path, $this->only($arguments, ['before', 'page', 'per_page', 'since', 'status', 'subject_type'], [
            'status' => 'status-types',
            'subject_type' => 'subject-type',
        ]));
    }

    /** @param array<string, mixed> $arguments */
    private function notificationWrite(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        if ($method === 'mark_read') {
            return $this->api('PATCH', '/notifications/threads/'.$this->integer($arguments, 'id'), ['to-status' => 'read']);
        }
        $owner = $this->optional($arguments, 'owner');
        $repo = $this->optional($arguments, 'repo');
        $path = $owner !== '' && $repo !== ''
            ? '/repos/'.$this->segment($owner).'/'.$this->segment($repo).'/notifications'
            : '/notifications';
        return $this->api('PUT', $path, [
            'all' => 'true',
            'last_read_at' => $this->optional($arguments, 'last_read_at') ?: now()->toIso8601String(),
        ]);
    }

    /** @param array<string, mixed> $arguments */
    private function packageRead(array $arguments): mixed
    {
        $owner = $this->segment($this->required($arguments, 'owner'));
        $method = $this->required($arguments, 'method');
        if ($method === 'list') {
            return $this->api('GET', '/packages/'.$owner, $this->only($arguments, ['page', 'per_page', 'q', 'type']));
        }
        $type = $this->segment($this->required($arguments, 'type'));
        $name = $this->segment($this->required($arguments, 'name'));
        $base = '/packages/'.$owner.'/'.$type.'/'.$name;
        return $method === 'list_versions'
            ? $this->api('GET', $base, $this->pageQuery($arguments))
            : $this->api('GET', $base.'/'.$this->segment($this->required($arguments, 'version')));
    }

    /** @param array<string, mixed> $arguments */
    private function packageWrite(array $arguments): mixed
    {
        return $this->api('DELETE', '/packages/'.$this->segment($this->required($arguments, 'owner')).'/'.$this->segment($this->required($arguments, 'type')).'/'.$this->segment($this->required($arguments, 'name')).'/'.$this->segment($this->required($arguments, 'version')));
    }

    /** @param array<string, mixed> $arguments */
    private function pullRequestRead(array $arguments): mixed
    {
        $base = $this->repoPath($arguments).'/pulls/'.$this->integer($arguments, 'pull_number');
        $method = $this->required($arguments, 'method');
        return match ($method) {
            'get' => $this->api('GET', $base),
            'get_diff' => $this->api('GET', $base.'.diff', ['binary' => (bool) ($arguments['binary'] ?? false)]),
            'get_files' => $this->api('GET', $base.'/files', $this->pageQuery($arguments)),
            'get_status' => $this->pullRequestStatus($base),
            'get_reviews' => $this->api('GET', $base.'/reviews', $this->pageQuery($arguments)),
            'get_review' => $this->api('GET', $base.'/reviews/'.$this->integer($arguments, 'review_id')),
            'get_review_comments' => $this->pullRequestReviewComments($base, $arguments),
            default => throw new \InvalidArgumentException('Unsupported pull request read method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function pullRequestReviewWrite(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $repo = $this->repoPath($arguments);
        $pull = $this->optionalInt($arguments, 'pull_number');
        $review = $this->optionalInt($arguments, 'review_id');
        $comment = $this->optionalInt($arguments, 'comment_id');
        $base = $repo.'/pulls/'.$this->requiredId($pull, 'pull_number');
        return match ($method) {
            'create' => $this->api('POST', $base.'/reviews', [], $this->pullReviewPayload($arguments, true)),
            'submit' => $this->api('POST', $base.'/reviews/'.$this->requiredId($review, 'review_id'), [], $this->pullReviewPayload($arguments, false)),
            'delete' => $this->api('DELETE', $base.'/reviews/'.$this->requiredId($review, 'review_id')),
            'dismiss' => $this->api('POST', $base.'/reviews/'.$this->requiredId($review, 'review_id').'/dismissals', [], ['message' => $this->optional($arguments, 'message')]),
            'reply_comment' => $this->api('POST', $base.'/comments/'.$this->requiredId($comment, 'comment_id').'/replies', [], ['body' => $this->required($arguments, 'body')]),
            'resolve_thread', 'unresolve_thread' => $this->api('POST', $repo.'/pulls/comments/'.$this->requiredId($comment, 'comment_id').'/'.$method),
            default => throw new \InvalidArgumentException('Unsupported pull request review write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function pullRequestWrite(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $repo = $this->repoPath($arguments);
        $pullNumber = $this->optionalInt($arguments, 'pull_number');
        $base = $pullNumber !== null ? $repo.'/pulls/'.$pullNumber : $repo.'/pulls';
        return match ($method) {
            'create' => $this->api('POST', $base, [], $this->only($arguments, ['base', 'body', 'draft', 'head', 'title'])),
            'update' => $this->api('PATCH', $base, [], $this->only($arguments, ['allow_maintainer_edit', 'assignee', 'assignees', 'body', 'deadline', 'labels', 'milestone', 'remove_deadline', 'state', 'title'], ['deadline' => 'due_date'])),
            'close' => $this->api('PATCH', $base, [], ['state' => 'closed']),
            'reopen' => $this->api('PATCH', $base, [], ['state' => 'open']),
            'merge' => $this->api('POST', $base.'/merge', [], $this->only($arguments, ['delete_branch', 'force_merge', 'head_commit_id', 'merge_style', 'merge_when_checks_succeed', 'message'], [
                'delete_branch' => 'delete_branch_after_merge',
                'force_merge' => 'force_merge',
                'head_commit_id' => 'head_commit_id',
                'merge_style' => 'Do',
                'merge_when_checks_succeed' => 'merge_when_checks_succeed',
                'message' => 'merge_message_field',
            ])),
            'update_branch' => $this->api('POST', $base.'/update'),
            'add_reviewers', 'remove_reviewers' => $this->api(
                $method === 'add_reviewers' ? 'POST' : 'DELETE',
                $base.'/requested_reviewers',
                [],
                $this->only($arguments, ['reviewers', 'team_reviewers']),
            ),
            default => throw new \InvalidArgumentException('Unsupported pull request write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function searchOrgTeams(array $arguments): mixed
    {
        $teams = $this->api('GET', '/orgs/'.$this->segment($this->required($arguments, 'org')).'/teams', $this->pageQuery($arguments));
        if (! is_array($teams)) {
            return $teams;
        }
        $query = mb_strtolower($this->required($arguments, 'query'));
        $withDescription = (bool) ($arguments['includeDescription'] ?? false);

        return array_values(array_filter($teams, static function (mixed $team) use ($query, $withDescription): bool {
            if (! is_array($team)) {
                return false;
            }
            $search = mb_strtolower((string) ($team['name'] ?? ''));
            if ($withDescription) {
                $search .= ' '.mb_strtolower((string) ($team['description'] ?? ''));
            }

            return str_contains($search, $query);
        }));
    }

    /** @param array<string, mixed> $arguments */
    private function timetrackingRead(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $owner = $this->optional($arguments, 'owner');
        $repo = $this->optional($arguments, 'repo');
        return match ($method) {
            'list_issue_times' => $this->api('GET', $this->repoPath($arguments).'/issues/'.$this->integer($arguments, 'issue_number').'/times', $this->pageQuery($arguments)),
            'list_repo_times' => $this->api('GET', $this->repoPath($arguments).'/times', $this->pageQuery($arguments)),
            'get_my_stopwatches' => $this->api('GET', '/user/stopwatches'),
            'get_my_times' => $this->api('GET', '/user/times', $this->pageQuery($arguments)),
            default => throw new \InvalidArgumentException('Unsupported time tracking read method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function timetrackingWrite(array $arguments): mixed
    {
        $method = $this->required($arguments, 'method');
        $issue = $this->integer($arguments, 'issue_number');
        $id = $this->optionalInt($arguments, 'id');
        $base = $this->repoPath($arguments).'/issues/'.$issue;
        return match ($method) {
            'start_stopwatch' => $this->api('POST', $base.'/stopwatch/start'),
            'stop_stopwatch' => $this->api('POST', $base.'/stopwatch/stop'),
            'delete_stopwatch' => $this->api('DELETE', $base.'/stopwatch/delete'),
            'add_time' => $this->api('POST', $base.'/times', [], [
                'time' => $this->integer($arguments, 'time'),
            ]),
            'delete_time' => $this->api('DELETE', $base.'/times/'.$this->requiredId($id, 'id')),
            default => throw new \InvalidArgumentException('Unsupported time tracking write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function wikiRead(array $arguments): mixed
    {
        $base = $this->repoPath($arguments).'/wiki';
        $method = $this->required($arguments, 'method');
        $page = $this->optional($arguments, 'pageName');
        return match ($method) {
            'list' => $this->api('GET', $base.'/pages'),
            'get' => $this->api('GET', $base.'/page/'.$this->segment($page)),
            'get_revisions' => $this->api('GET', $base.'/revisions/'.$this->segment($page)),
            default => throw new \InvalidArgumentException('Unsupported wiki read method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function wikiWrite(array $arguments): mixed
    {
        $base = $this->repoPath($arguments).'/wiki';
        $method = $this->required($arguments, 'method');
        $page = $this->optional($arguments, 'pageName');
        return match ($method) {
            'create' => $this->api('POST', $base.'/new', [], [
                'title' => $this->required($arguments, 'title'),
                'content_base64' => base64_encode($this->required($arguments, 'content')),
                'message' => $this->optional($arguments, 'message'),
            ]),
            'update' => $this->api('PUT', $base.'/page/'.$this->segment($page), [], [
                'content_base64' => base64_encode($this->required($arguments, 'content')),
                'message' => $this->optional($arguments, 'message'),
            ]),
            'delete' => $this->api('DELETE', $base.'/page/'.$this->segment($page)),
            default => throw new \InvalidArgumentException('Unsupported wiki write method.'),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function pullReviewPayload(array $arguments, bool $includeComments): array
    {
        $payload = $this->only($arguments, ['body', 'commit_id']);
        $state = strtoupper($this->optional($arguments, 'state'));
        if ($state !== '' && $state !== 'PENDING') {
            $payload['event'] = $state;
        }
        if (! $includeComments) {
            if (! isset($payload['event'])) {
                throw new \InvalidArgumentException('A submitted pull request review requires a state.');
            }

            return $payload;
        }

        $comments = $arguments['comments'] ?? [];
        if (is_array($comments)) {
            $payload['comments'] = array_values(array_map(static function (mixed $comment): array {
                if (! is_array($comment)) {
                    return [];
                }
                $mapped = [];
                foreach (['body', 'path'] as $key) {
                    if (array_key_exists($key, $comment)) {
                        $mapped[$key] = $comment[$key];
                    }
                }
                foreach (['new_line_num' => 'new_position', 'old_line_num' => 'old_position'] as $key => $target) {
                    if (array_key_exists($key, $comment)) {
                        $mapped[$target] = $comment[$key];
                    }
                }

                return $mapped;
            }, $comments));
        }

        return $payload;
    }

    /** @param array<string, mixed> $arguments */
    private function pullRequestReviewComments(string $base, array $arguments): mixed
    {
        $reviewId = $this->optionalInt($arguments, 'review_id');
        if ($reviewId !== null) {
            return $this->api('GET', $base.'/reviews/'.$reviewId.'/comments', $this->pageQuery($arguments));
        }

        $reviews = $this->api('GET', $base.'/reviews', $this->pageQuery($arguments));
        if (! is_array($reviews)) {
            return $reviews;
        }

        $comments = [];
        foreach ($reviews as $review) {
            $reviewId = is_array($review) ? $this->optionalInt($review, 'id') : null;
            if ($reviewId === null) {
                continue;
            }
            $reviewComments = $this->api('GET', $base.'/reviews/'.$reviewId.'/comments', $this->pageQuery($arguments));
            if (is_array($reviewComments)) {
                array_push($comments, ...$reviewComments);
            }
        }

        return $comments;
    }

    private function pullRequestStatus(string $base): mixed
    {
        $pull = $this->api('GET', $base);
        $sha = is_array($pull) ? trim((string) data_get($pull, 'head.sha', '')) : '';
        if ($sha === '') {
            return $pull;
        }

        return $this->api('GET', $this->repoPathFromPullPath($base).'/commits/'.$this->segment($sha).'/status');
    }

    /** @param array<string, mixed> $arguments */
    private function jobLog(string $base, ?int $jobId, array $arguments): mixed
    {
        $result = $this->api('GET', $base.'/jobs/'.$this->requiredId($jobId, 'job_id').'/logs');
        if (! is_array($result) || ! is_string($result['content'] ?? null)) {
            return $result;
        }
        $content = $result['content'];
        $maxBytes = min(10_000_000, max(1, (int) ($arguments['max_bytes'] ?? 100_000)));
        if (strlen($content) > $maxBytes) {
            $content = substr($content, -$maxBytes);
        }
        $tailLines = min(10_000, max(1, (int) ($arguments['tail_lines'] ?? 200)));
        $lines = preg_split('/\\r\\n|\\r|\\n/', $content) ?: [];
        $result['content'] = implode("\\n", array_slice($lines, -$tailLines));

        return $result;
    }

    private function repoPathFromPullPath(string $pullPath): string
    {
        return preg_replace('~/pulls/[0-9]+$~', '', $pullPath) ?: $pullPath;
    }

    /** @param array<string, mixed> $arguments */
    private function repoPath(array $arguments): string
    {
        $owner = $this->required($arguments, 'owner');
        $repo = $this->required($arguments, 'repo');
        if (preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\\z/D', $owner) !== 1
            || preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\\z/D', $repo) !== 1) {
            throw new \InvalidArgumentException('Invalid Gitea repository reference.');
        }

        return '/repos/'.$this->segment($owner).'/'.$this->segment($repo);
    }

    private function filePath(string $path): string
    {
        $parts = explode('/', trim($path, '/'));
        if ($parts === [] || in_array('', $parts, true) || in_array('.', $parts, true) || in_array('..', $parts, true)) {
            throw new \InvalidArgumentException('Invalid repository file path.');
        }

        return implode('/', array_map($this->segment(...), $parts));
    }

    private function segment(string $value): string
    {
        $value = trim($value);
        if ($value === '' || str_contains($value, "\\0")) {
            throw new \InvalidArgumentException('Required Gitea path value is missing.');
        }

        return rawurlencode($value);
    }

    private function required(array $arguments, string $key): string
    {
        $value = trim((string) ($arguments[$key] ?? ''));
        if ($value === '') {
            throw new \InvalidArgumentException('Required Gitea argument is missing: '.$key);
        }

        return $value;
    }

    private function optional(array $arguments, string $key): string
    {
        return trim((string) ($arguments[$key] ?? ''));
    }

    private function integer(array $arguments, string $key): int
    {
        $value = $arguments[$key] ?? null;
        if (! is_numeric($value) || (int) $value < 1) {
            throw new \InvalidArgumentException('Required positive Gitea ID is missing: '.$key);
        }

        return (int) $value;
    }

    private function optionalInt(array $arguments, string $key): ?int
    {
        return isset($arguments[$key]) && is_numeric($arguments[$key]) && (int) $arguments[$key] > 0
            ? (int) $arguments[$key]
            : null;
    }

    private function requiredId(?int $value, string $name): int
    {
        if ($value === null || $value < 1) {
            throw new \InvalidArgumentException('Required positive Gitea ID is missing: '.$name);
        }

        return $value;
    }

    /** @param array<string, mixed> $arguments */
    private function pageQuery(array $arguments): array
    {
        $query = $this->only($arguments, ['page', 'per_page']);
        if (isset($query['per_page'])) {
            $query['per_page'] = min(50, max(1, (int) $query['per_page']));
        }
        if (isset($query['page'])) {
            $query['page'] = max(1, (int) $query['page']);
        }

        return $query;
    }

    /** @param array<string, mixed> $arguments @param list<string> $keys @param array<string, string> $renames */
    private function only(array $arguments, array $keys, array $renames = []): array
    {
        $result = [];
        foreach ($keys as $key) {
            if (! array_key_exists($key, $arguments) || $arguments[$key] === null) {
                continue;
            }
            $result[$renames[$key] ?? $key] = $arguments[$key];
        }

        return $result;
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $body */
    private function api(string $method, string $path, array $query = [], array $body = []): mixed
    {
        return $this->gitea->mcpApiRequest($method, $path, $query, $body);
    }
}
