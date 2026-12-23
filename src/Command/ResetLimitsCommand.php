<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\mcp_tools\Service\RateLimiter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resets rate limits for the current client.
 */
#[AsCommand(name: 'mcp:reset-limits', description: 'Reset rate limits for the current client.', aliases: ['mcp-reset'])]
class ResetLimitsCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'mcp_tools.rate_limiter')]
    protected readonly RateLimiter $rateLimiter,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setHelp(self::examples(['mcp:reset-limits' => 'Reset rate limits for current client']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $this->rateLimiter->resetLimits();
    $io->success('Rate limits reset for current client.');
    return self::SUCCESS;
  }

}
