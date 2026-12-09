<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai_test\Plugin\AiProvider;

use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\OpenAiBasedProviderClientBase;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * An OpenAI-style model that answers with what a test gave it.
 *
 * Everything but the HTTP call is Drupal AI's own: its OpenAI-based
 * provider turns the answer into tool calls (Ollama's provider among the
 * ones that use it), and its provider proxy sends the events around it.
 * A test sets $client to an OpenAI\Testing\ClientFake with its answers.
 */
#[AiProvider(
  id: 'mcp_tools_ai_test',
  label: new TranslatableMarkup('Fake OpenAI-style model'),
)]
final class FakeOpenAiProvider extends OpenAiBasedProviderClientBase {

  /**
   * The client that gives the answers: an OpenAI\Testing\ClientFake.
   */
  public static ?object $fake = NULL;

  /**
   * {@inheritdoc}
   */
  protected function loadClient(): void {
    $this->client = self::$fake;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    return $this->configFactory->get('mcp_tools_ai_test.settings');
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    return ['chat' => ['configuration' => []]];
  }

  /**
   * {@inheritdoc}
   */
  public function hasAuthentication(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return ['fake' => 'Fake'];
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['chat'];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return $generalConfig;
  }

}
