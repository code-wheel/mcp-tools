<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_recipes\Service;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Recipe\Recipe;
use Drupal\mcp_tools\Service\JsonText;

/**
 * What a recipe would change about who may do what on the site.
 *
 * Read from the recipe as Drupal reads it, with the recipes it includes:
 * the config it brings or imports from a module, its config actions, its
 * content, and the modules it installs. Where a name is only known once the
 * recipe runs (an input, a bundle), it counts if it could be one of these.
 */
final class RecipeAccess {

  /**
   * Config that gives access, by its prefix, and what to call it.
   */
  private const CONFIG = [
    'user.role.' => 'the role',
    'group.role.' => 'the group role',
    'simple_oauth.oauth2_scope.' => 'the OAuth scope',
  ];

  /**
   * Content that can act on the site, by entity type, and what to call it.
   */
  private const ACCOUNTS = [
    'user' => 'user account',
    'consumer' => 'OAuth client',
    'oauth2_token' => 'OAuth token',
    'group' => 'group, and its owner as a member',
    'group_relationship' => 'group membership or content of a group',
  ];

  /**
   * The actions that only create config.
   */
  private const CREATES = [
    'create',
    'createIfNotExists',
    'entity_create:create',
    'entity_create:createIfNotExists',
  ];

  /**
   * What the question tells of such content: no address and no password.
   */
  private const TOLD = [
    'name' => TRUE,
    'label' => TRUE,
    'roles' => TRUE,
    'uid' => TRUE,
    'user_id' => TRUE,
    'auth_user_id' => TRUE,
    'scopes' => TRUE,
    'gid' => TRUE,
    'entity_id' => TRUE,
    'group_roles' => TRUE,
  ];

  /**
   * The changes, one by one. Empty for a recipe that shows none.
   *
   * For the question, and not for whether it is asked: every recipe is
   * asked about, so a change that is missed here is missing from the text
   * of the question, and does not run unasked.
   *
   * @param \Drupal\Core\Recipe\Recipe $recipe
   *   The recipe.
   * @param string[] $powerful
   *   The permissions that Drupal marks as powerful: named first.
   *
   * @return string[]
   *   For example: the role "editor" {"grantPermission":"administer nodes"}.
   */
  public static function changes(Recipe $recipe, array $powerful = []): array {
    return self::read($recipe, $powerful)[0];
  }

  /**
   * What else a recipe writes: names of config, and kinds of content.
   *
   * @return string[]
   *   For example: system.site, or: content of the type node.
   */
  public static function others(Recipe $recipe): array {
    return self::read($recipe, [])[1];
  }

  /**
   * Everything a recipe writes, by whether it changes access.
   *
   * @return array{0: string[], 1: string[]}
   *   The changes of access, and the names of the rest.
   */
  private static function read(Recipe $recipe, array $powerful): array {
    $changes = $others = [];
    $sort = static function (array $found, string $name) use (&$changes, &$others): void {
      $changes = array_merge($changes, $found);
      if ($found === []) {
        $others[] = $name;
      }
    };
    foreach (self::all($recipe) as $one) {
      $storage = $one->config->getConfigStorage();
      foreach ($storage->listAll() as $name) {
        $data = (array) $storage->read($name);
        unset($data['uuid'], $data['langcode'], $data['status'], $data['dependencies'], $data['_core']);
        $sort(self::ofConfig($name, $data, $powerful), $name);
      }
      foreach ((array) ($one->config->config['actions'] ?? []) as $name => $actions) {
        $sort(array_merge(self::ofConfig((string) $name, $actions, $powerful, self::alters($actions)), self::ofNamesWithin($actions, $powerful)), (string) $name);
      }
      foreach ($one->content->data as $entity) {
        $type = $entity['_meta']['entity_type'] ?? '';
        $sort(self::ofContent($entity), 'content of the type ' . (is_string($type) ? $type : '?'));
      }
    }
    return [array_values(array_unique($changes)), array_values(array_unique($others))];
  }

  /**
   * The modules a recipe would install, the ones those need among them.
   *
   * A module's install code can change roles, and cannot be read here.
   *
   * @return string[]
   *   Only modules that are not installed yet.
   */
  public static function installs(Recipe $recipe): array {
    $modules = [];
    foreach (self::all($recipe) as $one) {
      $modules = array_merge($modules, array_values($one->install->modules));
    }
    return array_values(array_unique($modules));
  }

  /**
   * A recipe and every recipe it includes, at any depth.
   *
   * @return \Drupal\Core\Recipe\Recipe[]
   *   Each once, by its path.
   */
  private static function all(Recipe $recipe, array $seen = []): array {
    if (isset($seen[$recipe->path])) {
      return $seen;
    }
    $seen[$recipe->path] = $recipe;
    foreach ($recipe->recipes->recipes as $included) {
      $seen = self::all($included, $seen);
    }
    return $seen;
  }

  /**
   * What among a recipe's content gives access.
   *
   * At any depth: a field that refers to other content can hold that content
   * whole, and Drupal creates it along with the rest.
   *
   * @return string[]
   *   The changes.
   */
  private static function ofContent(mixed $data): array {
    $changes = [];
    if (!is_array($data)) {
      return $changes;
    }
    $type = $data['_meta']['entity_type'] ?? NULL;
    // Drupal writes the fields of a translation over the others, also where
    // the site does not have the language the content says it is in.
    $translations = (array) ($data['translations'] ?? []);
    if (is_string($type) && isset(self::ACCOUNTS[$type])) {
      $told = self::shown(self::withoutContent(array_intersect_key((array) ($data['default'] ?? []), self::TOLD)));
      foreach ($translations as $langcode => $fields) {
        $more = array_intersect_key((array) $fields, self::TOLD);
        $told .= $more === [] ? '' : sprintf(' and as "%s" %s', $langcode, self::shown(self::withoutContent($more)));
      }
      $changes[] = sprintf('it brings the %s %s', self::ACCOUNTS[$type], $told);
    }
    if ($type === 'file') {
      $changes = array_merge($changes, self::ofFile((array) ($data['default'] ?? []), $translations));
    }
    foreach ($data as $value) {
      $changes = array_merge($changes, self::ofContent($value));
    }
    return $changes;
  }

  /**
   * Where a file among the content goes, unless that is plainly harmless.
   *
   * Drupal copies the file to the place the content names before it looks
   * at the content, so among the site's code it can be code. Harmless is a
   * place in a file folder that this site has, under a plain name. Content
   * that names no place gets the default of the field, which config can set.
   *
   * @return string[]
   *   The changes.
   */
  private static function ofFile(array $default, array $translations): array {
    $changes = [];
    // A translation that says nothing of the place leaves it as it is.
    $placed = array_filter($translations, static fn(mixed $fields): bool => is_array($fields) && array_key_exists('uri', $fields));
    foreach ([$default, ...array_values($placed)] as $fields) {
      $uri = $fields['uri'] ?? NULL;
      if (!is_string($uri[0]['value'] ?? NULL)) {
        $changes[] = sprintf('it brings a file and does not say where that goes: %s', self::shown($uri));
        continue;
      }
      array_walk_recursive($uri, static function (mixed $place) use (&$changes): void {
        if (!is_string($place) || !self::isPlainPlace($place)) {
          $changes[] = sprintf('it writes the file %s', self::shown($place));
        }
      });
    }
    return $changes;
  }

  /**
   * Whether a file there is in a file folder, and no server would run it.
   *
   * It says what a harmless place looks like, from its first character to
   * its last, and not what a bad one does: a slash at the end hid ".php"
   * from such a list, and Drupal takes that slash off.
   */
  private static function isPlainPlace(string $place): bool {
    // Folders and a name with an extension. None is empty or starts with a
    // dot ("../", .htaccess), and none has a backslash or a hidden character.
    return preg_match('#^(public|private)://(?:[^./\\\\\pC][^/\\\\\pC]*/)*[^./\\\\\pC][^/\\\\\pC]*\.[A-Za-z0-9]+$#Du', $place, $scheme) === 1
      // On a site without a private folder PHP takes "private://" for a
      // folder of that name next to the code.
      && in_array($scheme[1], stream_get_wrappers(), TRUE)
      // .php5 and .phps are not on Drupal's list.
      && preg_match('/\.ph/i', $place) === 0
      && preg_match(FileSystemInterface::INSECURE_EXTENSION_REGEX, $place) === 0;
  }

  /**
   * Field values with the content they hold named, not shown.
   *
   * It is told on its own, without its address and its password.
   */
  private static function withoutContent(array $values): array {
    return array_map(static fn(mixed $value): mixed => match (TRUE) {
      !is_array($value) => $value,
      isset($value['_meta']) => 'new content brought with it',
      default => self::withoutContent($value),
    }, $values);
  }

  /**
   * What writing this config would change about access.
   *
   * @param string $given
   *   The name of the config, as the recipe has it.
   * @param mixed $data
   *   What is written, or the actions on it.
   * @param string[] $powerful
   *   The permissions that Drupal marks as powerful.
   * @param bool $alters
   *   Whether it can change config that is there, not only create it.
   *
   * @return string[]
   *   One change, or none.
   */
  private static function ofConfig(string $given, mixed $data, array $powerful, bool $alters = FALSE): array {
    $name = self::nameAsWritten($given);
    foreach (self::CONFIG as $prefix => $what) {
      if (self::couldStartWith($name, $prefix)) {
        $id = str_starts_with($name, $prefix) ? substr(trim($given, '? '), strlen($prefix)) : $given;
        return [sprintf('%s "%s" %s%s', $what, $id, str_ends_with($prefix, '.role.') ? self::firstOfRole($data, $powerful) : '', self::shown($data))];
      }
    }
    // What a new account, client or file has where nobody gave it a value:
    // its roles, its owner, its place.
    foreach (self::ACCOUNTS + ['file' => 'file'] as $type => $what) {
      if (self::couldStartWith($name, "core.base_field_override.$type.")) {
        return [sprintf('the defaults of every new %s, "%s" %s', $what, $given, self::shown($data))];
      }
    }
    // Scopes, modes, the audit log, which calls ask first: each of them says
    // what a client may do.
    if (preg_match('/^mcp_tools\w*\./', $name) || self::couldStartWith($name, 'mcp_tools.')) {
      return [sprintf('the settings of MCP Tools, %s %s', $given, self::shown($data))];
    }
    // The list of installed modules and themes, written past the installer.
    if (self::couldStartWith($name, 'core.extension')) {
      return [sprintf('the list of installed modules %s', self::shown($data))];
    }
    // Who may make an account. "admin_only" gives nobody anything.
    if (self::couldStartWith($name, 'user.settings') && array_diff(self::valuesOf($data, 'register'), ['admin_only']) !== []) {
      return [sprintf('who can register an account, %s', self::shown($data))];
    }
    // A new text format gives its permission to the roles it names. One that
    // is there is in use: without its filters, its users can post scripts.
    if (self::couldStartWith($name, 'filter.format.') && ($alters || array_filter(self::valuesOf($data, 'roles')) !== [])) {
      return [sprintf('the text format "%s" %s', $given, self::shown($data))];
    }
    // Who may see and change what was sent in. A new webform brings its own.
    // An input can name the property.
    if ($alters && self::couldStartWith($name, 'webform.webform.') && preg_match('/"access|\$\{/', self::shown($data))) {
      return [sprintf('who may use the webform "%s" %s', $given, self::shown($data))];
    }
    return [];
  }

  /**
   * A config name as the database will compare it.
   *
   * Drupal takes a "?" off both ends of the name of an action: only if the
   * config is there. MySQL and MariaDB take "user.Role.editor" and
   * "user.role.editor " for the row of user.role.editor, and write there.
   */
  private static function nameAsWritten(string $name): string {
    return strtolower(trim($name, "? \t\n\r\0\x0B"));
  }

  /**
   * Whether these actions can change config that is there already.
   */
  private static function alters(mixed $actions): bool {
    return !is_array($actions) || array_diff(array_keys($actions), self::CREATES) !== [];
  }

  /**
   * The same for config that an action names inside its data.
   *
   * "createForEach" makes config for each bundle, named there.
   *
   * @return string[]
   *   The changes.
   */
  private static function ofNamesWithin(mixed $data, array $powerful): array {
    $changes = [];
    foreach (is_array($data) ? $data : [] as $key => $value) {
      if (is_string($key)) {
        $changes = array_merge($changes, self::ofConfig($key, $value, $powerful));
      }
      $changes = array_merge($changes, self::ofNamesWithin($value, $powerful));
    }
    return $changes;
  }

  /**
   * Whether a name starts with this, or could once it is filled in.
   *
   * ${input}, %bundle and * stand for something only the run knows.
   */
  private static function couldStartWith(string $name, string $prefix): bool {
    $known = substr($name, 0, strcspn($name, '$%*'));
    return str_starts_with($name, $prefix) || ($known !== $name && str_starts_with($prefix, $known));
  }

  /**
   * What the data has under this key, at any depth, each as text.
   *
   * @return string[]
   *   The values. A list or map is its JSON, and an empty one is "".
   */
  private static function valuesOf(mixed $data, string $wanted): array {
    $values = [];
    foreach (is_array($data) ? $data : [] as $key => $value) {
      if ($key === $wanted) {
        $values[] = match (TRUE) {
          is_array($value) => $value === [] ? '' : self::shown($value),
          default => (string) $value,
        };
      }
      $values = array_merge($values, self::valuesOf($value, $wanted));
    }
    return $values;
  }

  /**
   * What a reader of the question should see first about a role.
   *
   * The data behind it may be long, and is shown whole after this.
   *
   * @param mixed $data
   *   What is written to the role.
   * @param string[] $powerful
   *   The permissions that Drupal marks as powerful.
   */
  private static function firstOfRole(mixed $data, array $powerful): string {
    $admin = FALSE;
    $held = [];
    $walk = static function (mixed $data) use (&$walk, &$admin, &$held, $powerful): void {
      foreach (is_array($data) ? $data : [$data] as $key => $value) {
        $admin = $admin || (in_array($key, ['is_admin', 'admin'], TRUE) && !empty($value)) || (is_string($value) && preg_match('/^admin$|is_?admin/i', $value));
        if (is_array($value)) {
          $walk($value);
        }
        elseif (in_array($value, $powerful, TRUE)) {
          $held[$value] = $value;
        }
      }
    };
    $walk($data);
    return ($admin ? '(an administrator role) ' : '')
      . ($held === [] ? '' : '(powerful permissions: ' . implode(', ', $held) . ') ');
  }

  /**
   * The data as the question shows it: word for word, and all of it.
   *
   * It was cut once, and what came after the cut went unseen.
   */
  private static function shown(mixed $data): string {
    return is_array($data) ? JsonText::of($data, JSON_UNESCAPED_UNICODE) : (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  }

}
