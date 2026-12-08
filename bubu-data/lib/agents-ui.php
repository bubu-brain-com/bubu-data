<?php
$agentRepoAccess = (new RepositoryService($customer['id']))->agentAccessOverview();
$repoRightLabels = [
    'read' => 'Read',
    'write' => 'Edit files',
    'commit' => 'Commit',
    'branch' => 'Branches and tags',
    'merge' => 'Merge',
    'manage' => 'Manage project',
];
?>
<section class="account-section" id="agent-access" aria-labelledby="agent-access-title">
  <div class="section-heading"><div><h2 id="agent-access-title">Agent access</h2><p class="section-hint">Each agent has its own token, folder and permissions.</p></div>
    <button class="btn btn-primary" id="newAgentBtn" <?= count($agents) >= MAX_AGENTS
        ? 'disabled title="Agent limit reached"'
        : '' ?>>New agent</button>
  </div>
  <p class="agent-count"><?= count($agents) ?> of <?= MAX_AGENTS ?> agents used</p>
  <?php if (!$agents): ?>
  <div class="empty-state"><h3>No agents yet</h3><p>Create an agent, choose its folder and grant only the permissions it needs.</p></div>
  <?php else: ?>
  <table class="data-table agents-table">
    <thead><tr><th scope="col">Agent</th><th scope="col">Folder</th><th scope="col">File permissions</th><th scope="col">Project access</th><th scope="col">Last used</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($agents as $agent): ?>
      <tr>
        <td><strong><?= Security::e($agent['name']) ?></strong><small>Created <?= date(
    'M j, Y',
    (int) $agent['created'],
) ?></small></td>
        <td><a class="agent-folder-link" href="<?= Security::e(
            ui_explorer_url($agent['folder']),
        ) ?>"><?= Security::e($agent['folder']) ?></a></td>
        <td class="agent-file-permissions">
          <?php foreach (
              [
                  'can_read' => 'Read',
                  'can_write' => 'Create files',
                  'can_manage' => 'Organize',
                  'can_delete' => 'Delete',
              ]
              as $right => $label
          ):
              if (!empty($agent[$right])): ?>
          <span class="permission <?= $right === 'can_delete'
              ? 'permission-danger'
              : '' ?>"><?= Security::e($label) ?></span>
          <?php endif;
          endforeach; ?>
          <?php if (
              !$agent['can_read'] &&
              !$agent['can_write'] &&
              empty($agent['can_manage']) &&
              !$agent['can_delete']
          ): ?><span class="muted">No file permissions</span><?php endif; ?>
        </td>
        <td class="agent-repository-access">
          <p><?= !empty($agent['can_repo_create'])
              ? 'Can create projects in this folder'
              : 'Project creation not allowed' ?></p>
          <?php
          $grants = $agentRepoAccess[$agent['id']] ?? [];
          $activeGrants = array_filter($grants, fn($g) => !empty($g['can_read']) && $g['in_scope']);
          ?>
          <?php if ($grants): ?><details><summary><?= count(
    $activeGrants,
) ?> active project grants</summary>
            <?php foreach ($grants as $grant): ?><article class="agent-grant">
              <a href="dashboard.php?<?= Security::e(
                  http_build_query([
                      'tab' => 'repositories',
                      'repo' => $grant['repo_id'],
                      'repo_view' => 'access',
                      'agent' => $agent['id'],
                  ]),
              ) ?>"><?= Security::e($grant['name']) ?></a>
              <?php if (empty($grant['can_read'])): ?><p>No read access. This grant is inactive.</p>
              <?php elseif (
                  !$grant['in_scope']
              ): ?><p>Outside the assigned folder. Access denied.</p>
              <?php else: ?><p><?= Security::e(
    implode(
        ' · ',
        array_values(
            array_filter(
                $repoRightLabels,
                fn($label, $right) => !empty($grant['can_' . $right]),
                ARRAY_FILTER_USE_BOTH,
            ),
        ),
    ),
) ?></p><?php if ($grant['archived']): ?><p>Archived. Read-only.</p><?php endif;endif; ?>
            </article><?php endforeach; ?>
          </details><?php else: ?><span class="muted">No project grants</span><?php endif; ?>
        </td>
        <td class="agent-date"><?= $agent['last_used']
            ? date('M j, Y H:i', (int) $agent['last_used'])
            : 'Not used yet' ?></td>
        <td class="actions">
          <button type="button" class="btn btn-secondary btn-edit-agent" data-agent-id="<?= Security::e(
              $agent['id'],
          ) ?>" aria-label="Edit <?= Security::e($agent['name']) ?>">Edit</button>
          <button type="button" class="btn-icon btn-delete" data-agent-id="<?= Security::e(
              $agent['id'],
          ) ?>" data-agent-name="<?= Security::e(
    $agent['name'],
) ?>" aria-label="Delete <?= Security::e($agent['name']) ?>" title="Delete agent"><?= ui_icon(
    'trash',
) ?></button>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <p class="section-hint">Folder permissions cover that folder and its subfolders. Projects also require explicit project grants.</p>
</section>
<section class="account-section" id="agent-connection" aria-labelledby="agent-connection-title">
  <h2 id="agent-connection-title">Connect an MCP client</h2>
  <ol class="step-list">
    <li>Create an agent above and save its token. The token is shown only once.</li>
    <li>Add this server URL to a compatible MCP client using Streamable HTTP.</li>
  </ol>
  <code class="mcp-url" tabindex="0"><?= Security::e($mcpUrl) ?></code>
  <button type="button" class="btn btn-secondary" data-copy-endpoint>Copy server URL</button>
  <p>Use the agent token in the client’s protected authentication settings. Keep it out of project files and chat messages.</p>
  <details><summary>Authentication and permissions</summary>
    <p>Use the client’s OAuth sign-in when supported by this deployment, or its Bearer token setting. Each connected agent remains limited to its assigned folder and explicit project permissions.</p>
    <p>File replacement needs both Write and Delete. Organizing files and folders needs Write and Manage. Project permissions are set separately under Projects → Agent access.</p>
    <p>If a token is lost, create a replacement agent, reconnect the client and delete the old agent after confirming the replacement works.</p>
  </details>
</section>
