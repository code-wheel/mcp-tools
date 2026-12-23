<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mcp_tools_remote\Install\Requirements\McpToolsRemoteRequirements;

/**
 * The status report lines of MCP Tools Remote Server.
 */
final class McpToolsRemoteRequirementsHooks {

  use StringTranslationTrait;

  private const SETTINGS_PATH = '/admin/config/services/mcp-tools/remote';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * The SDK, and when the endpoint is on, the account it runs as.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $requirements = McpToolsRemoteRequirements::getRequirements();
    $config = $this->configFactory->get('mcp_tools_remote.settings');
    if (!(bool) $config->get('enabled')) {
      return $requirements;
    }
    $uid = (int) $config->get('uid');
    $title = $this->t('MCP Tools Remote: Execution User');
    if ($uid === 0) {
      $requirements['mcp_tools_remote_uid'] = [
        'title' => $title,
        'value' => $this->t('Not configured'),
        'description' => $this->t('The remote HTTP endpoint requires an execution user. Visit <a href=":url">Remote Settings</a> to configure.', [
          ':url' => self::SETTINGS_PATH,
        ]),
        'severity' => RequirementSeverity::Error,
      ];
      return $requirements;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if ($user === NULL) {
      $requirements['mcp_tools_remote_uid'] = [
        'title' => $title,
        'value' => $this->t('User not found'),
        'description' => $this->t('Configured user (uid @uid) does not exist. Visit <a href=":url">Remote Settings</a> to fix.', [
          '@uid' => $uid,
          ':url' => self::SETTINGS_PATH,
        ]),
        'severity' => RequirementSeverity::Error,
      ];
      return $requirements;
    }
    $requirements['mcp_tools_remote_uid'] = [
      'title' => $title,
      'value' => $this->t('@name (uid @uid)', ['@name' => $user->getAccountName(), '@uid' => $uid]),
      'severity' => RequirementSeverity::OK,
    ];
    return $requirements;
  }

}
