<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\layout_builder\InlineBlockUsageInterface;

/**
 * What a delete leaves behind: what uses the thing, and what goes with it.
 *
 * Drupal deletes content that other content points at and says nothing.
 * The id stays in the field that pointed at it, and the page shows nothing
 * there, or a link to nowhere. It also deletes things with the content that
 * nobody named: its menu links, its path aliases, its comments. A tool that
 * deletes says both, to the person who is asked first and in its answer.
 *
 * The rules, each from a fault a review found (the media tools of
 * 1.0.0-beta38, and this class before its first release):
 * - what is live is looked at, and any revision newer than what is live: a
 *   draft that waits goes live later with the hole in it. Live through one
 *   field is live, whatever a draft holds through another;
 * - a paragraph is reported as the page it is on, while the page holds it,
 *   and a block of a page's layout as the page;
 * - content the user may not see is counted and not listed (where the
 *   tools follow entity access): its id would say that it is there;
 * - no more than CAP rows are asked of a field and no more than LOAD_CAP
 *   pieces of content are loaded, and the count then says "at least";
 * - a link in text is found by the database with what follows the path and
 *   then read again here for what stands before it, so "/node/50" and
 *   "https://elsewhere/node/5" are no use of node 5;
 * - what goes with it is what Drupal deletes, asked the way Drupal asks:
 *   nothing where the delete only moves the content to the trash;
 * - a caller asks first whether this user may delete the content: nothing
 *   here is for a user the delete would refuse. question() also keeps to a
 *   limit a client and minute, because it runs before the delete's own
 *   limit is counted.
 *
 * A link by the content's path alias is looked for as its path is, for
 * the aliases it has now (at most ALIASES): an old alias goes nowhere
 * already, and a longer one or another site's is no hit.
 *
 * Not looked for: a link with the site's address in front, revisions
 * older than what is live, content in the trash, a field of Dynamic Entity
 * Reference, and config that names content, but for the site's front
 * page.
 */
final class WhereUsed {

  /**
   * How many rows one search of one field asks for.
   */
  public const CAP = 500;

  /**
   * How many of the content's path aliases are looked for in links.
   */
  public const ALIASES = 5;

  /**
   * How many pieces of content are loaded to say what they are.
   */
  public const LOAD_CAP = 200;

  /**
   * How long what question() found is kept for the delete that follows.
   *
   * A person has five minutes to answer the question.
   */
  private const KEEP_SECONDS = 330;

  /**
   * What left() gives for content nothing used and nothing went with.
   */
  public const NOTHING = [
    'used_by' => [],
    'used_by_count' => 0,
    'goes_with_it' => [],
    'sentence' => '',
  ];

  /**
   * Fields that hold what goes with the content, by entity type.
   *
   * A comment on the page, a menu link to it, a redirect to it and a child
   * of a term are told by goesWithIt(). Other fields of these types are
   * asked like any other: a comment on another page that links to this one
   * stays, with the hole in it.
   */
  private const GOES_WITH_IT = [
    'comment' => ['entity_id', 'pid'],
    'menu_link_content' => ['link'],
    'redirect' => ['redirect_redirect'],
    'taxonomy_term' => ['parent'],
  ];

  /**
   * Entity types that are bookkeeping and no content a person edits.
   */
  private const NOT_CONTENT = ['content_moderation_state', 'path_alias'];

  /**
   * What question() found, for the delete that follows it: by "type:id".
   *
   * @var array<string, array{0: int, 1: array<string, mixed>}>
   */
  private array $kept = [];

  /**
   * The end of a question that was not looked up, as there were too many.
   *
   * It says nothing of what is true now, so an approval is neither taken
   * nor given up on it (mcp_tools_approval).
   */
  public const NOT_NOW = 'What uses it was not looked up: there were too many such questions in the last minute.';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly ?ConfigFactoryInterface $configFactory = NULL,
    private readonly ?InlineBlockUsageInterface $inlineBlockUsage = NULL,
    private readonly ?MenuLinkManagerInterface $menuLinkManager = NULL,
    private readonly ?RateLimiter $rateLimiter = NULL,
    private readonly ?object $trashManager = NULL,
    private readonly ?LanguageManagerInterface $languageManager = NULL,
  ) {}

  /**
   * What uses a piece of content: what points at it, links to it, embeds it.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $target
   *   The content that is to be deleted.
   * @param int $limit
   *   How many to name.
   *
   * @return array{count: int, capped: bool, hidden: int, items: list<array{entity_type: string, id: int|string, label: string, field: string, draft: bool}>}
   *   count: how many pieces of content use it, "at least" when capped.
   *   hidden: how many of them this user may not see. items: the first of
   *   those the user may see; draft is TRUE where only a draft uses it.
   */
  public function of(ContentEntityInterface $target, int $limit = 20): array {
    $capped = FALSE;
    $targetKey = $target->getEntityTypeId() . ':' . $target->id();
    // What is live: "type:id" => [type, id, field, verify]. And the newest
    // revision that uses the target, for content it is not live in.
    $live = [];
    $newest = [];
    foreach ($this->searches($target) as [$entityTypeId, $field, $conditions, $verify]) {
      try {
        $storage = $this->entityTypeManager->getStorage($entityTypeId);
        $type = $this->entityTypeManager->getDefinition($entityTypeId);
        $ids = $this->ask($storage->getQuery()->accessCheck(FALSE), $conditions)->range(0, self::CAP + 1)->execute();
        $capped = $capped || count($ids) > self::CAP;
        foreach ($ids as $id) {
          $live["$entityTypeId:$id"] ??= [$entityTypeId, $id, $field, $verify];
        }
        if ($type->isRevisionable()) {
          $revisions = $this->ask($storage->getQuery()->accessCheck(FALSE)->allRevisions(), $conditions)
            ->sort((string) $type->getKey('revision'), 'DESC')->range(0, self::CAP + 1)->execute();
          $capped = $capped || count($revisions) > self::CAP;
          foreach ($revisions as $revisionId => $id) {
            if (!isset($newest[$entityTypeId][$id]) || $revisionId > $newest[$entityTypeId][$id][0]) {
              $newest[$entityTypeId][$id] = [$revisionId, $field, $verify];
            }
          }
        }
      }
      catch (\Throwable) {
        // A field of an entity type that cannot be asked this way.
        continue;
      }
    }

    // A draft: a revision that uses the target and is newer than what is
    // live, of content that does not use it live. Asked of each revision,
    // not of the newest one only: with more than one language the newest
    // revision may be another language's.
    $hits = [];
    foreach ($live as $key => [$entityTypeId, $id, $field, $verify]) {
      $hits[$key] = [$entityTypeId, $id, $field, NULL, $verify];
    }
    foreach ($newest as $entityTypeId => $byId) {
      $waiting = array_filter($byId, static fn($id): bool => !isset($live["$entityTypeId:$id"]), ARRAY_FILTER_USE_KEY);
      if ($waiting === []) {
        continue;
      }
      try {
        $type = $this->entityTypeManager->getDefinition($entityTypeId);
        $defaults = array_flip($this->entityTypeManager->getStorage($entityTypeId)->getQuery()->accessCheck(FALSE)
          ->condition((string) $type->getKey('id'), array_keys($waiting), 'IN')->execute());
      }
      catch (\Throwable) {
        continue;
      }
      foreach ($waiting as $id => [$revisionId, $field, $verify]) {
        if (isset($defaults[$id]) && $revisionId > $defaults[$id]) {
          $hits["$entityTypeId:$id"] = [$entityTypeId, $id, $field, $revisionId, $verify];
        }
      }
    }
    // Its own fields are no use of it by something else.
    unset($hits[$targetKey]);

    $items = [];
    $hidden = [];
    $loaded = 0;
    foreach ($hits as [$entityTypeId, $id, $field, $draftRevision, $verify]) {
      if (++$loaded > self::LOAD_CAP) {
        $capped = TRUE;
        break;
      }
      $storage = $this->entityTypeManager->getStorage($entityTypeId);
      $entity = $draftRevision !== NULL && $storage instanceof RevisionableStorageInterface ? $storage->loadRevision($draftRevision) : $storage->load($id);
      // The database found the text. What stands before the path in it is
      // read here: the database cannot ask that of a field in one pass.
      if ($entity === NULL || ($verify !== NULL && !$verify($entity))) {
        continue;
      }
      $draft = $draftRevision !== NULL;
      $entity = $this->holder($entity, $draft);
      if ($entity === NULL) {
        continue;
      }
      $key = $entity->getEntityTypeId() . ':' . $entity->id();
      if ($key === $targetKey) {
        // A paragraph or a block of the content itself.
        continue;
      }
      if (EntityAccess::denied($entity, 'view') !== NULL) {
        $hidden[$key] = TRUE;
        continue;
      }
      // Live through one field or paragraph is live, whatever a draft
      // holds through another.
      $items[$key] = [
        'entity_type' => $entity->getEntityTypeId(),
        'id' => $entity->id(),
        'label' => (string) $entity->label(),
        'field' => $items[$key]['field'] ?? $field,
        'draft' => ($items[$key]['draft'] ?? TRUE) && $draft,
      ];
    }
    // The site's front page: no content, and the one setting that names a
    // page every visitor comes to.
    $path = $this->path($target);
    if ($path !== NULL && $this->configFactory !== NULL && rtrim((string) $this->configFactory->get('system.site')->get('page.front'), '/') === $path) {
      $front = [
        'entity_type' => 'config',
        'id' => 'system.site',
        'label' => 'The front page of the site',
        'field' => 'page.front',
        'draft' => FALSE,
      ];
      $items = ['config:system.site' => $front] + $items;
    }
    $hidden = array_diff_key($hidden, $items);
    return [
      'count' => count($items) + count($hidden),
      'capped' => $capped,
      'hidden' => count($hidden),
      'items' => array_slice(array_values($items), 0, $limit),
    ];
  }

  /**
   * For many pieces of content of one type: how much points at each.
   *
   * One grouped count a field for all of them, so a delete of fifty costs
   * what a delete of one does, and one page that much points at does not
   * hide the others. Asked of the fields that point at the content, of what
   * is live, as the rows are stored: a page that points at it through two
   * fields, or through two paragraphs, counts twice, and a paragraph that
   * is on no page any more counts too. Not asked: text, links, drafts. A
   * caller says so.
   *
   * @param string $entityTypeId
   *   The entity type of the content.
   * @param array<int|string> $ids
   *   Their IDs.
   *
   * @return array<int|string, int>
   *   By ID, how many fields of other content point at it. An ID nothing
   *   points at is left out. Content that is itself among the IDs is not
   *   counted: what is deleted in the same call is no hole.
   */
  public function countsOf(string $entityTypeId, array $ids): array {
    $counts = [];
    $ids = array_values(array_unique($ids));
    if ($ids === []) {
      return $counts;
    }
    foreach ($this->pointing($entityTypeId) as [$hostTypeId, $field]) {
      try {
        $idKey = (string) $this->entityTypeManager->getDefinition($hostTypeId)->getKey('id');
        $alias = NULL;
        $query = $this->entityTypeManager->getStorage($hostTypeId)->getAggregateQuery()->accessCheck(FALSE)
          ->condition("$field.target_id", $ids, 'IN')
          ->groupBy("$field.target_id")
          ->aggregate($idKey, 'COUNT', NULL, $alias);
        if ($hostTypeId === $entityTypeId) {
          $query->condition($idKey, $ids, 'NOT IN');
        }
        foreach ($query->execute() as $row) {
          $pointsAt = $row["{$field}_target_id"] ?? NULL;
          if ($pointsAt !== NULL && (int) $row[$alias] > 0) {
            $counts[$pointsAt] = ($counts[$pointsAt] ?? 0) + (int) $row[$alias];
          }
        }
      }
      catch (\Throwable) {
        continue;
      }
    }
    return $counts;
  }

  /**
   * What Drupal deletes with a piece of content, without a word.
   *
   * Each count is asked the way the code that deletes asks, read in Drupal
   * 11.4 and Redirect 1.x on 2026-12-02:
   * - menu links: menu_link_content's predelete hook deletes the links to
   *   any routed page of the content, found by route, so a link by an alias
   *   or with a fragment is among them;
   * - path aliases: the path field deletes the aliases of the content's
   *   path in its languages. Only content that has the path field;
   * - comments: comment's predelete hook deletes the comments on it, and a
   *   comment's replies go with the comment;
   * - child terms: a term whose only parents are deleted is deleted too,
   *   and so on down;
   * - redirects: Redirect's predelete hook deletes the redirects that lead
   *   to the content.
   *
   * Where the Trash module keeps deleted content of this type, the delete
   * is a move to the trash and none of this is run: nothing goes with it.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $target
   *   The content that is to be deleted.
   *
   * @return array<string, int>
   *   How many of each: menu_links, path_aliases, comments, replies,
   *   child_terms, redirects. Only what there is.
   */
  public function goesWithIt(ContentEntityInterface $target): array {
    $typeId = $target->getEntityTypeId();
    $id = $target->id();
    try {
      if ($this->trashManager !== NULL && $this->trashManager->isEntityTypeEnabled($typeId, $target->bundle())) {
        return [];
      }
    }
    catch (\Throwable) {
      // A Trash module that is asked another way: its answer is not known,
      // and what follows is what Drupal does without it.
    }
    $path = $this->path($target);
    $goes = [
      'menu_links' => $this->menuLinksTo($target),
      'path_aliases' => 0,
      'comments' => $this->countOf('comment', static fn($q) => $q->condition('entity_type', $typeId)->condition('entity_id', $id)),
      'replies' => $typeId === 'comment' ? $this->countOf('comment', static fn($q) => $q->condition('pid', $id)) : 0,
      'child_terms' => $typeId === 'taxonomy_term' ? $this->orphansOf($target) : 0,
      'redirects' => 0,
    ];
    if ($path !== NULL && $target->hasField('path')) {
      $languages = array_keys($target->getTranslationLanguages());
      $languages[] = 'und';
      $goes['path_aliases'] = $this->countOf('path_alias', static fn($q) => $q->condition('path', $path)->condition('langcode', $languages, 'IN'));
    }
    if ($path !== NULL) {
      $goes['redirects'] = $this->countOf('redirect', static function ($q) use ($typeId, $id, $path) {
        $any = $q->orConditionGroup();
        foreach (["internal:$path", "entity:$typeId/$id"] as $uri) {
          $any->condition('redirect_redirect.uri', $uri)->condition('redirect_redirect.uri', "$uri/", 'STARTS_WITH');
        }
        return $q->condition($any);
      });
    }
    return array_filter($goes);
  }

  /**
   * What a delete of this content leaves, for the answer of the tool.
   *
   * Asked before the delete: afterwards the content has no id to ask by.
   * Saying it must not stop the delete: where it cannot be found out, the
   * answer has nothing of it, and PHP's error log has why.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $target
   *   The content that is to be deleted.
   *
   * @return array{used_by: list<array<string, mixed>>, used_by_count: int, goes_with_it: array<string, int>, sentence: string}
   *   The fields of the answer, and a sentence for its message: empty
   *   where nothing used it and nothing went with it.
   */
  public function left(ContentEntityInterface $target): array {
    try {
      ['usage' => $usage, 'goes' => $goes] = $this->found($target, FALSE);
    }
    catch (\Throwable $e) {
      error_log(sprintf('MCP Tools: what uses %s %s could not be found out: %s', $target->getEntityTypeId(), $target->id(), $e->getMessage()));
      return self::NOTHING;
    }
    $sentences = [];
    if ($usage['count'] > 0) {
      $sentences[] = self::words($usage) . ' used it and now show nothing, or a link to nowhere, in its place: see used_by.';
    }
    if ($goes !== []) {
      $sentences[] = ucfirst(self::goesWords($goes)) . ' went with it.';
    }
    return [
      'used_by' => $usage['items'],
      'used_by_count' => $usage['count'],
      'goes_with_it' => $goes,
      'sentence' => implode(' ', $sentences),
    ];
  }

  /**
   * What a person is told before a delete of this content, or NULL.
   *
   * For the question a tool asks first (AsksFirstInterface). NULL where
   * nothing uses the content and nothing goes with it, and for a user who
   * may not delete it: the question is then the plain one. Where it was not
   * looked up, the text says that, so nobody takes it for "nothing uses
   * it"; past the limit of such questions a client and minute it ends with
   * self::NOT_NOW. A caller with rules of its own for the delete (which
   * types, whether writing is on) asks them first.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $target
   *   The content that is to be deleted.
   */
  public function question(ContentEntityInterface $target): ?string {
    if (EntityAccess::denied($target, 'delete') !== NULL) {
      return NULL;
    }
    // This runs before the delete is counted against its limit, and a
    // question that is declined counts for nothing: without a limit of its
    // own it would be a search of the site for the asking.
    $text = sprintf("This deletes '%s' (%s %s).", self::plain((string) $target->label()), $target->getEntityTypeId(), $target->id());
    if ($this->rateLimiter !== NULL && !$this->rateLimiter->checkReadLimit('where_used')['allowed']) {
      return $text . ' ' . self::NOT_NOW;
    }
    try {
      ['usage' => $usage, 'goes' => $goes] = $this->found($target, TRUE);
    }
    catch (\Throwable $e) {
      error_log(sprintf('MCP Tools: what uses %s %s could not be found out: %s', $target->getEntityTypeId(), $target->id(), $e->getMessage()));
      return $text . ' What uses it could not be found out.';
    }
    if ($usage['count'] === 0 && $goes === []) {
      return NULL;
    }
    if ($usage['count'] > 0) {
      $text .= ' ' . self::words($usage) . ' use it and would show nothing, or a link to nowhere, in its place' . self::named($usage) . '.';
    }
    if ($goes !== []) {
      $text .= ' ' . ucfirst(self::goesWords($goes)) . ' would go with it.';
    }
    return $text;
  }

  /**
   * The count as words: "12 pieces of content (3 of them you may not see)".
   *
   * @param array{count: int, capped: bool, hidden: int} $usage
   *   What of() found.
   */
  public static function words(array $usage): string {
    $words = ($usage['capped'] ? 'At least ' : '') . $usage['count'] . ($usage['count'] === 1 ? ' piece of content' : ' pieces of content');
    return $usage['hidden'] > 0 ? "$words ({$usage['hidden']} of them you may not see)" : $words;
  }

  /**
   * What goes with it as words: "2 menu links and 1 path alias".
   *
   * @param array<string, int> $goes
   *   What goesWithIt() found.
   */
  public static function goesWords(array $goes): string {
    $names = [
      'menu_links' => ['menu link', 'menu links'],
      'path_aliases' => ['path alias', 'path aliases'],
      'comments' => ['comment', 'comments'],
      'replies' => ['reply', 'replies'],
      'child_terms' => ['child term', 'child terms'],
      'redirects' => ['redirect', 'redirects'],
    ];
    $parts = [];
    foreach ($goes as $what => $count) {
      $parts[] = $count . ' ' . ($names[$what][$count === 1 ? 0 : 1] ?? $what);
    }
    $last = array_pop($parts);
    return $parts === [] ? (string) $last : implode(', ', $parts) . ' and ' . $last;
  }

  /**
   * The first of what uses it, named for a sentence.
   *
   * At most five, each title cut to eighty characters and on one line: a
   * title is text a user of the site wrote, and it goes into a question a
   * person reads and into a refusal a model reads.
   *
   * @param array{count: int, hidden: int, items: list<array<string, mixed>>} $usage
   *   What of() found.
   *
   * @return string
   *   ": 'Front page' (node 1), 'About' (node 2, a draft), and 3 more", or
   *   an empty text where nothing may be named.
   */
  public static function named(array $usage): string {
    $named = [];
    foreach (array_slice($usage['items'], 0, 5) as $item) {
      $named[] = sprintf("'%s' (%s %s%s)", self::plain((string) $item['label']), $item['entity_type'], $item['id'], $item['draft'] ? ', a draft' : '');
    }
    $more = $usage['count'] - $usage['hidden'] - count($named);
    return $named === [] ? '' : ': ' . implode(', ', $named) . ($more > 0 ? ", and $more more" : '');
  }

  /**
   * A title as one short line.
   */
  private static function plain(string $label): string {
    $label = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $label));
    return mb_strlen($label) > 80 ? mb_substr($label, 0, 80) . '…' : $label;
  }

  /**
   * What uses the content and what goes with it, found once for a call.
   *
   * The question and the delete that follows it ask the same. What the
   * question found is kept for the delete, so the site is searched once.
   *
   * @return array{usage: array<string, mixed>, goes: array<string, int>}
   *   What of() and goesWithIt() give.
   */
  private function found(ContentEntityInterface $target, bool $keep): array {
    $key = $target->getEntityTypeId() . ':' . $target->id();
    $kept = $this->kept[$key] ?? NULL;
    unset($this->kept[$key]);
    $found = $kept !== NULL && time() - $kept[0] <= self::KEEP_SECONDS
      ? $kept[1]
      : ['usage' => $this->of($target), 'goes' => $this->goesWithIt($target)];
    if ($keep) {
      $this->kept = array_slice($this->kept, -20, NULL, TRUE);
      $this->kept[$key] = [time(), $found];
    }
    return $found;
  }

  /**
   * How many entities of a type match, or 0 where the type is not there.
   */
  private function countOf(string $entityTypeId, callable $conditions): int {
    if (!$this->entityTypeManager->hasDefinition($entityTypeId)) {
      return 0;
    }
    try {
      return (int) $conditions($this->entityTypeManager->getStorage($entityTypeId)->getQuery()->accessCheck(FALSE))->count()->execute();
    }
    catch (\Throwable) {
      return 0;
    }
  }

  /**
   * How many menu links core deletes with the content.
   *
   * As MenuLinkContentHooks::entityPredelete() finds them: the links to
   * each routed page of the content, by route.
   */
  private function menuLinksTo(ContentEntityInterface $target): int {
    if ($this->menuLinkManager === NULL || !$this->entityTypeManager->hasDefinition('menu_link_content')) {
      return 0;
    }
    $typeId = $target->getEntityTypeId();
    $links = [];
    foreach ($target->uriRelationships() as $rel) {
      try {
        $url = $target->toUrl($rel);
        if (!$url->isRouted() || !isset($url->getRouteParameters()[$typeId])) {
          continue;
        }
        foreach ($this->menuLinkManager->loadLinksByRoute($url->getRouteName(), $url->getRouteParameters()) as $id => $link) {
          if ($link->isDeletable() && str_starts_with((string) $id, 'menu_link_content:')) {
            $links[$id] = TRUE;
          }
        }
      }
      catch (\Throwable) {
        continue;
      }
    }
    return count($links);
  }

  /**
   * How many terms are deleted with a term: those it leaves with no parent.
   *
   * As Term::postDelete() does it: a child with another parent stays, a
   * child with none is deleted, and then its children are asked the same.
   */
  private function orphansOf(ContentEntityInterface $term): int {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $gone = [(string) $term->id() => TRUE];
    $frontier = [$term->id()];
    $orphans = 0;
    try {
      while ($frontier !== [] && $orphans < self::CAP) {
        $children = $storage->getQuery()->accessCheck(FALSE)->condition('parent', $frontier, 'IN')->range(0, self::CAP)->execute();
        $frontier = [];
        foreach ($storage->loadMultiple($children) as $child) {
          if (isset($gone[(string) $child->id()])) {
            continue;
          }
          $parents = array_map('strval', array_column($child->get('parent')->getValue(), 'target_id'));
          if (array_diff($parents, array_map('strval', array_keys($gone))) === []) {
            $gone[(string) $child->id()] = TRUE;
            $frontier[] = $child->id();
            $orphans++;
          }
        }
      }
    }
    catch (\Throwable) {
      // What was counted so far.
    }
    return $orphans;
  }

  /**
   * The fields that point at content of a type: [entity type, field].
   *
   * Every field whose storage says so, of whatever field type: core's
   * reference field, Entity Reference Revisions, any that names its target
   * the same way. Not the fields that hold what goes with the content.
   *
   * @return list<array{0: string, 1: string}>
   *   Entity type and field name.
   */
  private function pointing(string $targetTypeId): array {
    $fields = [];
    try {
      $map = $this->entityFieldManager->getFieldMap();
    }
    catch (\Throwable) {
      return $fields;
    }
    foreach ($map as $entityTypeId => $ofType) {
      if (in_array($entityTypeId, self::NOT_CONTENT, TRUE)) {
        continue;
      }
      try {
        $storages = $this->entityFieldManager->getFieldStorageDefinitions($entityTypeId);
      }
      catch (\Throwable) {
        // A field map that names an entity type that is gone: the others
        // are still asked.
        continue;
      }
      foreach (array_keys($ofType) as $field) {
        if (in_array($field, self::GOES_WITH_IT[$entityTypeId] ?? [], TRUE)) {
          continue;
        }
        if (isset($storages[$field]) && $storages[$field]->getSetting('target_type') === $targetTypeId) {
          $fields[] = [$entityTypeId, $field];
        }
      }
    }
    return $fields;
  }

  /**
   * Where a use is looked for: [entity type, field, conditions, verify].
   *
   * Each search is one query. Its conditions are [column, value, operator]
   * and any one of them makes a hit. verify, where there is one, reads the
   * found content again and says whether the hit is one.
   *
   * @return list<array{0: string, 1: string, 2: list<array{0: string, 1: mixed, 2: string}>, 3: callable|null}>
   *   The searches.
   */
  private function searches(ContentEntityInterface $target): array {
    $typeId = $target->getEntityTypeId();
    $id = $target->id();
    $uuid = (string) $target->uuid();
    // A link by the path Drupal gives the content. Not for a path that is
    // the form to edit it (a media item with no page of its own): nobody
    // links there.
    $path = $this->path($target);
    $path = $path !== NULL && !str_ends_with($path, '/edit') ? $path : NULL;
    // And by its path aliases: an editor pastes the address they see, and
    // that is the alias. What an alias is now is what a link has to hit.
    $aliases = $path === NULL ? [] : $this->aliasesOf($path);
    $paths = $path === NULL ? [] : array_merge([$path], $aliases);
    $searches = [];
    foreach ($this->pointing($typeId) as [$entityTypeId, $field]) {
      $searches[] = [$entityTypeId, $field, [["$field.target_id", $id, '=']], NULL];
    }
    // "/node/5" as an address in text: after a quote or an equals sign,
    // with or without one of the site's languages in front ("/en/node/5"),
    // and then the end of the address. So "/node/50", "/group/3/node/5",
    // "/about/team" for "/team" and "https://elsewhere/node/5" are no hit.
    // After the path a "/" is a page of it ("/node/5/edit"); after an alias
    // it is another page: "/blog/post-x" is no link to "/blog".
    $quote = static fn(array $list): string => implode('|', array_map(static fn(string $p): string => preg_quote($p, '~'), $list));
    $languages = $this->languagePrefixes();
    $prefix = $languages === [] ? '' : '(?:/(?:' . $quote($languages) . '))?';
    $any = $path === NULL ? '' : preg_quote($path, '~') . '(?=["\'?#/\s<>&]|$)' . ($aliases === [] ? '' : '|(?:' . $quote($aliases) . ')(?=["\'?#\s<>&]|$)');
    $inText = $paths === [] ? NULL : '~["\'=]\s*' . $prefix . '(?:' . $any . ')~';
    foreach (['text', 'text_long', 'text_with_summary'] as $type) {
      foreach ($this->fieldsOfType($type) as [$entityTypeId, $field]) {
        foreach ($type === 'text_with_summary' ? ['value', 'summary'] : ['value'] as $column) {
          // An embed, or a link an editor module wrote, names the UUID.
          $conditions = [["$field.$column", $uuid, 'CONTAINS']];
          // The database asks for the path and what follows it. What
          // stands before it is read in verify.
          foreach ($paths as $each) {
            foreach (['"', "'", '?', '#', '/', ' ', '<', '>', '&'] as $end) {
              if ($end !== '/' || $each === $path) {
                $conditions[] = ["$field.$column", $each . $end, 'CONTAINS'];
              }
            }
          }
          $verify = static function (EntityInterface $entity) use ($field, $column, $uuid, $inText): bool {
            if (!$entity instanceof FieldableEntityInterface || !$entity->hasField($field)) {
              return FALSE;
            }
            foreach ($entity->get($field)->getValue() as $item) {
              $text = (string) ($item[$column] ?? '');
              if (str_contains($text, $uuid) || ($inText !== NULL && preg_match($inText, $text) === 1)) {
                return TRUE;
              }
            }
            return FALSE;
          };
          $searches[] = [$entityTypeId, $field, $conditions, $verify];
        }
      }
    }
    foreach ($this->fieldsOfType('link') as [$entityTypeId, $field]) {
      $entityUri = "entity:$typeId/$id";
      $conditions = [["$field.uri", $entityUri, '=']];
      foreach ($paths as $each) {
        $conditions[] = ["$field.uri", "internal:$each", 'STARTS_WITH'];
      }
      $internal = $path === NULL ? NULL : '~^internal:(?:' . preg_quote($path, '~') . '(?:[?#/]|$)' . ($aliases === [] ? '' : '|(?:' . $quote($aliases) . ')(?:[?#]|$)') . ')~';
      $verify = static function (EntityInterface $entity) use ($field, $entityUri, $internal): bool {
        if (!$entity instanceof FieldableEntityInterface || !$entity->hasField($field)) {
          return FALSE;
        }
        foreach ($entity->get($field)->getValue() as $item) {
          $uri = (string) ($item['uri'] ?? '');
          if ($uri === $entityUri || ($internal !== NULL && preg_match($internal, $uri) === 1)) {
            return TRUE;
          }
        }
        return FALSE;
      };
      $searches[] = [$entityTypeId, $field, $conditions, $verify];
    }
    return $searches;
  }

  /**
   * The fields of a field type that are asked: [entity type, field].
   *
   * @return list<array{0: string, 1: string}>
   *   Entity type and field name.
   */
  private function fieldsOfType(string $fieldType): array {
    $fields = [];
    try {
      foreach ($this->entityFieldManager->getFieldMapByFieldType($fieldType) as $entityTypeId => $ofType) {
        if (in_array($entityTypeId, self::NOT_CONTENT, TRUE)) {
          continue;
        }
        foreach (array_keys($ofType) as $field) {
          if (!in_array($field, self::GOES_WITH_IT[$entityTypeId] ?? [], TRUE)) {
            $fields[] = [$entityTypeId, $field];
          }
        }
      }
    }
    catch (\Throwable) {
      // What was found so far is asked.
    }
    return $fields;
  }

  /**
   * A query with these conditions, any one of which makes a hit.
   */
  private function ask(object $query, array $conditions): object {
    if (count($conditions) === 1) {
      return $query->condition(...$conditions[0]);
    }
    $any = $query->orConditionGroup();
    foreach ($conditions as $condition) {
      $any->condition(...$condition);
    }
    return $query->condition($any);
  }

  /**
   * The content's path aliases now ("/about-us"), at most ALIASES of them.
   *
   * @return list<string>
   *   Aliases, in every language.
   */
  private function aliasesOf(string $path): array {
    if (!$this->entityTypeManager->hasDefinition('path_alias')) {
      return [];
    }
    try {
      $storage = $this->entityTypeManager->getStorage('path_alias');
      $ids = $storage->getQuery()->accessCheck(FALSE)->condition('path', $path)->sort('id')->range(0, self::ALIASES)->execute();
      $aliases = [];
      foreach ($storage->loadMultiple($ids) as $alias) {
        $value = (string) $alias->get('alias')->value;
        // "/" and the path itself are no alias to look for.
        if ($value !== '' && $value !== '/' && $value !== $path) {
          $aliases[] = $value;
        }
      }
      return array_values(array_unique($aliases));
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * The path prefixes of the site's languages.
   *
   * Their codes, and the prefix each has in the URL where the language
   * module sets one.
   *
   * @return list<string>
   *   Prefixes, without slashes.
   */
  private function languagePrefixes(): array {
    $prefixes = $this->languageManager === NULL ? ['en'] : array_keys($this->languageManager->getLanguages());
    $configured = $this->configFactory?->get('language.negotiation')->get('url.prefixes');
    foreach (is_array($configured) ? $configured : [] as $prefix) {
      $prefixes[] = (string) $prefix;
    }
    return array_values(array_unique(array_filter($prefixes, static fn(string $p): bool => $p !== '' && !str_contains($p, '/'))));
  }

  /**
   * The path Drupal gives the content ("/node/5"), where it has a page.
   */
  private function path(ContentEntityInterface $target): ?string {
    try {
      if (!$target->hasLinkTemplate('canonical') || $target->isNew()) {
        return NULL;
      }
      $url = $target->toUrl('canonical');
      return $url->isRouted() ? '/' . ltrim($url->getInternalPath(), '/') : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * The content a person knows a use by: the page a paragraph is on.
   *
   * A paragraph that its page no longer holds stays in the database when it
   * is taken off the page. It is no use: NULL then.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   What uses the target.
   * @param bool $draft
   *   Set to TRUE where only a draft of the content holds it.
   */
  private function holder(EntityInterface $entity, bool &$draft): ?EntityInterface {
    // A block of a page's layout (Layout Builder keeps it as a block of its
    // own, and knows the page): the page. A block of the library is itself.
    if ($entity->getEntityTypeId() === 'block_content' && $this->inlineBlockUsage !== NULL) {
      $usage = $this->inlineBlockUsage->getUsage($entity->id());
      $page = is_object($usage) && $this->entityTypeManager->hasDefinition((string) $usage->layout_entity_type)
        ? $this->entityTypeManager->getStorage((string) $usage->layout_entity_type)->load($usage->layout_entity_id)
        : NULL;
      if ($page !== NULL) {
        return $page;
      }
    }
    for ($depth = 0; $depth < 10 && method_exists($entity, 'getParentEntity'); $depth++) {
      $parent = $entity->getParentEntity();
      $field = $entity instanceof FieldableEntityInterface && $entity->hasField('parent_field_name') ? (string) $entity->get('parent_field_name')->value : '';
      if (!$parent instanceof FieldableEntityInterface || $field === '' || !$parent->hasField($field)) {
        return NULL;
      }
      $holds = static fn(FieldableEntityInterface $host): bool => in_array((string) $entity->id(), array_map('strval', array_column($host->get($field)->getValue(), 'target_id')), TRUE);
      if (!$holds($parent)) {
        $storage = $this->entityTypeManager->getStorage($parent->getEntityTypeId());
        $latest = $storage instanceof RevisionableStorageInterface ? $storage->loadRevision((int) $storage->getLatestRevisionId($parent->id())) : NULL;
        if (!$latest instanceof FieldableEntityInterface || !$latest->hasField($field) || !$holds($latest)) {
          return NULL;
        }
        $parent = $latest;
        $draft = TRUE;
      }
      $entity = $parent;
    }
    return $entity;
  }

}
