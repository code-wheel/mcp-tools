<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_recipes\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mcp_tools\Service\SaveRefusedException;
use Drupal\mcp_tools_recipes\Service\AccessGuard;
use Drupal\mcp_tools_recipes\Service\AccessQuestion;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;

/**
 * The hooks of MCP Tools Recipes.
 */
class RecipesHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly AccessQuestion $accessQuestion,
  ) {}

  /**
   * Implements hook_form_FORM_ID_alter() for the settings of MCP Tools.
   *
   * The one place where the question is switched on and off.
   */
  #[Hook('form_mcp_tools_settings_alter')]
  public function settingsForm(array &$form, FormStateInterface $form_state): void {
    $form['access']['ask_before_recipe_access'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ask a person before a recipe is applied'),
      '#description' => $this->t('A recipe can change anything on the site: roles and permissions, user accounts, these settings, modules. With this ticked, a recipe is applied through MCP only after a person said yes, whoever wrote it, and is refused where nobody can be asked. This choice is made here and nowhere else: it is not configuration, so no tool and no recipe can change it, and a configuration export does not carry it to another site.'),
      '#default_value' => $this->accessQuestion->isOn(),
    ];
    $form['#submit'][] = [self::class, 'saveSettings'];
  }

  /**
   * Form submission handler: keeps the choice.
   */
  public static function saveSettings(array &$form, FormStateInterface $form_state): void {
    \Drupal::service('mcp_tools_recipes.access_question')->set((bool) $form_state->getValue('ask_before_recipe_access'));
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for user_role.
   */
  #[Hook('user_role_presave')]
  public function rolePresave(RoleInterface $role): void {
    if (!AccessGuard::holds()) {
      return;
    }
    $before = $role->getOriginal();
    if ($before instanceof RoleInterface && $before->isAdmin() === $role->isAdmin() && self::same($before->getPermissions(), $role->getPermissions())) {
      return;
    }
    $this->refuse(sprintf('the role "%s"', $role->id()));
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for user.
   */
  #[Hook('user_presave')]
  public function userPresave(UserInterface $user): void {
    if (!AccessGuard::holds()) {
      return;
    }
    $before = $user->getOriginal();
    if ($before instanceof UserInterface && self::same($before->getRoles(), $user->getRoles())) {
      return;
    }
    $this->refuse(sprintf('the account "%s"', $user->getAccountName()));
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for consumer, an OAuth client.
   */
  #[Hook('consumer_presave')]
  public function consumerPresave(EntityInterface $client): void {
    if (AccessGuard::holds()) {
      $this->refuse(sprintf('the OAuth client "%s"', $client->label()));
    }
  }

  /**
   * Whether two lists hold the same, in any order.
   */
  private static function same(array $one, array $other): bool {
    return array_diff($one, $other) === [] && array_diff($other, $one) === [];
  }

  /**
   * Stops the recipe.
   *
   * @throws \Drupal\mcp_tools\Service\SaveRefusedException
   */
  private function refuse(string $what): never {
    throw new SaveRefusedException(sprintf('The recipe was stopped when it came to change %s. Its files do not say that it changes access, so nobody was told of that. What it did before that stays. A person can apply it with "drush recipe".', $what));
  }

}
