<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_workspaces;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools\Policy\CallStageInterface;
use Drupal\workspaces\WorkspaceManagerInterface;

/**
 * Runs every tool call in the workspace the site names, not live.
 *
 * Core does the staging: content that has revisions and a published flag
 * (nodes, media, terms, menu links) is changed in the workspace only, and a
 * person publishes or discards it in Drupal's Workspaces screens. What core
 * cannot stage it refuses to save there; MCP Tools' own config tools are
 * refused before they run (ToolPolicy).
 */
final class WorkspaceStage implements CallStageInterface {

  public function __construct(
    private readonly WorkspaceManagerInterface $workspaceManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function target(): ?string {
    $id = (string) $this->configFactory->get('mcp_tools_workspaces.settings')->get('workspace');
    return $id === '' ? NULL : $id;
  }

  /**
   * {@inheritdoc}
   */
  public function run(callable $call): mixed {
    $id = $this->target();
    if ($id === NULL) {
      return $call();
    }
    // A workspace that is named and not there stops the call: the writes
    // must not fall back to the live site.
    if ($this->entityTypeManager->getStorage('workspace')->load($id) === NULL) {
      throw new \RuntimeException("The workspace '$id' that AI tool calls write into is not there, so nothing was run. A person sets it in mcp_tools_workspaces.settings.");
    }
    return $this->workspaceManager->executeInWorkspace($id, $call);
  }

}
