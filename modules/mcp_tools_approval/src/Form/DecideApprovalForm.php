<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_approval\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\mcp_tools_approval\Service\ApprovalQueue;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A person approves or denies one call that waits.
 */
class DecideApprovalForm extends ConfirmFormBase {

  /**
   * The request, as its row.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $row = NULL;

  /**
   * Approve or deny.
   */
  protected string $op = 'deny';

  public function __construct(protected ApprovalQueue $queue) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('mcp_tools_approval.gate'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'mcp_tools_approval_decide';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $request = NULL, ?string $op = NULL): array {
    $this->row = $this->queue->load((int) $request);
    $this->op = $op === 'approve' ? 'approve' : 'deny';
    $form = parent::buildForm($form, $form_state);
    if ($this->row === NULL || $this->row['status'] !== 'pending') {
      $form['actions']['submit']['#access'] = FALSE;
      $form['gone'] = ['#markup' => '<p>' . $this->t('This request does not wait any more.') . '</p>', '#weight' => -20];
      return $form;
    }
    $form['call'] = [
      '#type' => 'details',
      '#title' => $this->t('The call'),
      '#open' => TRUE,
      '#weight' => -10,
      'reason' => [
        '#markup' => '<p>' . htmlspecialchars((string) $this->row['reason']) . '</p>',
      ],
      'by' => [
        '#markup' => '<p>' . $this->t('Asked by @who, from @client.', [
          '@who' => $this->queue->name((int) $this->row['requester_uid']),
          '@client' => $this->row['client'],
        ]) . '</p>',
      ],
      'arguments' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#value' => htmlspecialchars((string) $this->row['arguments']),
      ],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    $tool = $this->row['plugin_id'] ?? '?';
    $id = $this->row['id'] ?? '?';
    return $this->op === 'approve'
      ? $this->t('Approve the call of @tool (request #@id)?', ['@tool' => $tool, '@id' => $id])
      : $this->t('Deny the call of @tool (request #@id)?', ['@tool' => $tool, '@id' => $id]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->op === 'approve'
      ? $this->t('It runs once, when its client makes the same call again, with every other check as usual.')
      : $this->t('The client is told that a person denied it.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->op === 'approve' ? $this->t('Approve') : $this->t('Deny');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('mcp_tools_approval.list');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $why = $this->row === NULL ? 'There is no such request.' : $this->queue->decide((int) $this->row['id'], $this->op === 'approve', $this->currentUser());
    if ($why !== NULL) {
      $this->messenger()->addError($why);
    }
    else {
      $this->messenger()->addStatus($this->op === 'approve' ? $this->t('Approved: it runs when its client makes the call again.') : $this->t('Denied.'));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
