<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_redirect\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools\Service\RoutesAtPath;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\LinkTarget;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;

/**
 * Service for redirect operations.
 */
class RedirectService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected ?LinkTarget $linkTarget = NULL,
  ) {}

  /**
   * List all redirects with pagination.
   *
   * @param int $limit
   *   Maximum number of redirects to return.
   * @param int $offset
   *   Offset for pagination.
   *
   * @return array
   *   Redirects data.
   */
  public function listRedirects(int $limit = 100, int $offset = 0): array {
    try {
      $storage = $this->entityTypeManager->getStorage('redirect');

      // Get total count.
      $totalCount = $storage->getQuery()
        ->accessCheck(TRUE)
        ->count()
        ->execute();

      // Get redirects.
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->sort('rid', 'DESC')
        ->range($offset, $limit)
        ->execute();

      $redirects = $storage->loadMultiple($ids);

      $result = [];
      foreach ($redirects as $redirect) {
        $result[] = $this->formatRedirect($redirect);
      }

      return [
        'success' => TRUE,
        'data' => [
          'total' => (int) $totalCount,
          'limit' => $limit,
          'offset' => $offset,
          'redirects' => $result,
        ],
      ];
    }
    catch (\Exception $e) {
      return ['success' => FALSE, 'error' => 'Failed to list redirects: ' . $e->getMessage()];
    }
  }

  /**
   * Get redirect details by ID.
   *
   * @param int $id
   *   The redirect ID.
   *
   * @return array
   *   Redirect details.
   */
  public function getRedirect(int $id): array {
    try {
      $redirect = $this->entityTypeManager->getStorage('redirect')->load($id);

      if (!$redirect) {
        return ['success' => FALSE, 'error' => "Redirect with ID $id not found."];
      }

      return [
        'success' => TRUE,
        'data' => $this->formatRedirect($redirect),
      ];
    }
    catch (\Exception $e) {
      return ['success' => FALSE, 'error' => 'Failed to get redirect: ' . $e->getMessage()];
    }
  }

  /**
   * Create a new redirect.
   *
   * @param string $source
   *   The source path (without leading slash).
   * @param string $destination
   *   The destination path or URL.
   * @param int $statusCode
   *   The HTTP status code (301, 302, 303, 307).
   * @param string|null $language
   *   Optional language code.
   *
   * @return array
   *   Result of the operation.
   */
  public function createRedirect(string $source, string $destination, int $statusCode = 301, ?string $language = NULL): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Validate status code.
    $validStatusCodes = [301, 302, 303, 307];
    if (!in_array($statusCode, $validStatusCodes)) {
      return [
        'success' => FALSE,
        'error' => "Invalid status code '$statusCode'. Must be one of: " . implode(', ', $validStatusCodes),
      ];
    }

    // Normalize source path (remove leading slash if present).
    $source = ltrim($source, '/');

    if (empty($source)) {
      return ['success' => FALSE, 'error' => 'Source path cannot be empty.'];
    }

    if (empty($destination)) {
      return ['success' => FALSE, 'error' => 'Destination cannot be empty.'];
    }
    if (($refusal = RoutesAtPath::refusal($source, 'redirect from')) !== NULL) {
      return $refusal;
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::createDenied('redirect', 'redirect')) !== NULL) {
      return $denied;
    }

    try {
      // Check if redirect already exists for this source.
      $existing = $this->findBySourceInternal($source, $language);
      if ($existing) {
        return [
          'success' => FALSE,
          'error' => "A redirect already exists for source path '$source'.",
          'existing_redirect' => $this->formatRedirect($existing),
        ];
      }

      $storage = $this->entityTypeManager->getStorage('redirect');

      $redirectData = [
        'redirect_source' => [
          'path' => self::sourceParts($source)[0],
          'query' => self::sourceParts($source)[1],
        ],
        'redirect_redirect' => [
          'uri' => $this->normalizeDestination($destination),
        ],
        'status_code' => $statusCode,
        'language' => $language ?? 'und',
      ];

      $redirect = $storage->create($redirectData);
      $redirect->save();

      $this->auditLogger->logSuccess('create_redirect', 'redirect', (string) $redirect->id(), [
        'source' => $source,
        'destination' => $destination,
        'status_code' => $statusCode,
      ]);

      $data = [
        'redirect' => $this->formatRedirect($redirect),
        'message' => "Redirect from '/$source' to '$destination' created successfully.",
      ];
      return ['success' => TRUE, 'data' => $this->withDestinationNote($data, $destination)];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_redirect', 'redirect', $source, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to create redirect: ' . $e->getMessage()];
    }
  }

  /**
   * Update an existing redirect.
   *
   * @param int $id
   *   The redirect ID.
   * @param array $values
   *   Values to update (source, destination, status_code, language).
   *
   * @return array
   *   Result of the operation.
   */
  public function updateRedirect(int $id, array $values): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    try {
      $redirect = $this->entityTypeManager->getStorage('redirect')->load($id);

      if (!$redirect) {
        return ['success' => FALSE, 'error' => "Redirect with ID $id not found."];
      }
      // Drupal's access, as on the site itself (EntityAccess).
      if (($denied = EntityAccess::denied($redirect, 'update')) !== NULL) {
        return $denied;
      }

      $updatedFields = [];

      if (isset($values['source'])) {
        $source = ltrim($values['source'], '/');
        if (empty($source)) {
          return ['success' => FALSE, 'error' => 'Source path cannot be empty.'];
        }
        if (($refusal = RoutesAtPath::refusal($source, 'redirect from')) !== NULL) {
          return $refusal;
        }
        $redirect->setSource(...self::sourceParts($source));
        $updatedFields[] = 'source';
      }

      if (isset($values['destination'])) {
        if (empty($values['destination'])) {
          return ['success' => FALSE, 'error' => 'Destination cannot be empty.'];
        }
        // Set as create sets it: setRedirect() puts "internal:/" before
        // anything that is not an external URL, so a destination already
        // made a URI was stored as internal:/internal:/node/2, a redirect
        // that led nowhere.
        $redirect->set('redirect_redirect', ['uri' => $this->normalizeDestination($values['destination'])]);
        $updatedFields[] = 'destination';
      }

      if (isset($values['status_code'])) {
        $validStatusCodes = [301, 302, 303, 307];
        if (!in_array($values['status_code'], $validStatusCodes)) {
          return [
            'success' => FALSE,
            'error' => "Invalid status code '{$values['status_code']}'. Must be one of: " . implode(', ', $validStatusCodes),
          ];
        }
        $redirect->setStatusCode($values['status_code']);
        $updatedFields[] = 'status_code';
      }

      if (isset($values['language'])) {
        $redirect->setLanguage($values['language']);
        $updatedFields[] = 'language';
      }

      if (empty($updatedFields)) {
        return ['success' => FALSE, 'error' => 'No valid fields provided for update.'];
      }

      $redirect->save();

      $this->auditLogger->logSuccess('update_redirect', 'redirect', (string) $id, [
        'updated_fields' => $updatedFields,
      ]);

      $data = [
        'redirect' => $this->formatRedirect($redirect),
        'updated_fields' => $updatedFields,
        'message' => "Redirect $id updated successfully.",
      ];
      // Only a destination that was given now is looked at.
      $given = in_array('destination', $updatedFields, TRUE) ? (string) $values['destination'] : NULL;
      return ['success' => TRUE, 'data' => $given === NULL ? $data : $this->withDestinationNote($data, $given)];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('update_redirect', 'redirect', (string) $id, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to update redirect: ' . $e->getMessage()];
    }
  }

  /**
   * Delete a redirect.
   *
   * @param int $id
   *   The redirect ID.
   *
   * @return array
   *   Result of the operation.
   */
  public function deleteRedirect(int $id): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    try {
      $redirect = $this->entityTypeManager->getStorage('redirect')->load($id);

      if (!$redirect) {
        return ['success' => FALSE, 'error' => "Redirect with ID $id not found."];
      }
      // Drupal's access, as on the site itself (EntityAccess).
      if (($denied = EntityAccess::denied($redirect, 'delete')) !== NULL) {
        return $denied;
      }

      $redirectData = $this->formatRedirect($redirect);
      $redirect->delete();

      $this->auditLogger->logSuccess('delete_redirect', 'redirect', (string) $id, [
        'source' => $redirectData['source'],
        'destination' => $redirectData['destination'],
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'deleted_redirect' => $redirectData,
          'message' => "Redirect $id deleted successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_redirect', 'redirect', (string) $id, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to delete redirect: ' . $e->getMessage()];
    }
  }

  /**
   * Find redirect by source path.
   *
   * @param string $source
   *   The source path to search for.
   *
   * @return array
   *   Search results.
   */
  public function findBySource(string $source): array {
    try {
      // Normalize source path.
      $source = ltrim($source, '/');

      $redirect = $this->findBySourceInternal($source);

      if (!$redirect) {
        return [
          'success' => TRUE,
          'data' => [
            'found' => FALSE,
            'source' => $source,
            'message' => "No redirect found for source path '/$source'.",
          ],
        ];
      }

      return [
        'success' => TRUE,
        'data' => [
          'found' => TRUE,
          'redirect' => $this->formatRedirect($redirect),
        ],
      ];
    }
    catch (\Exception $e) {
      return ['success' => FALSE, 'error' => 'Failed to find redirect: ' . $e->getMessage()];
    }
  }

  /**
   * Bulk import redirects.
   *
   * @param array $redirects
   *   Array of redirects to import. Each redirect should have:
   *   - source: The source path
   *   - destination: The destination path or URL
   *   - status_code: (optional) HTTP status code, defaults to 301
   *   - language: (optional) Language code.
   *
   * @return array
   *   Import results.
   */
  public function importRedirects(array $redirects): array {
    if (!$this->accessManager->canWrite('write', count($redirects))) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if (empty($redirects)) {
      return ['success' => FALSE, 'error' => 'No redirects provided for import.'];
    }
    // Drupal's access, as on the site itself (EntityAccess): once for all.
    if (($denied = EntityAccess::createDenied('redirect', 'redirect')) !== NULL) {
      return $denied;
    }

    $created = [];
    $skipped = [];
    $errors = [];
    $nowhere = 0;

    foreach ($redirects as $index => $redirectData) {
      // A row of the wrong shape threw after the rows before it were saved.
      if (!is_array($redirectData) || !is_string($redirectData['source'] ?? '')
        || !is_string($redirectData['destination'] ?? '') || !is_string($redirectData['language'] ?? '')) {
        $errors[] = [
          'index' => $index,
          'error' => "A redirect is an object with 'source' and 'destination' as text and, if wanted, 'language' as text.",
          'data' => $redirectData,
        ];
        continue;
      }
      $source = $redirectData['source'] ?? '';
      $destination = $redirectData['destination'] ?? '';
      $statusCode = $redirectData['status_code'] ?? 301;
      $language = $redirectData['language'] ?? NULL;

      // Validate required fields.
      if (empty($source)) {
        $errors[] = [
          'index' => $index,
          'error' => 'Missing source path.',
          'data' => $redirectData,
        ];
        continue;
      }

      if (empty($destination)) {
        $errors[] = [
          'index' => $index,
          'error' => 'Missing destination.',
          'data' => $redirectData,
        ];
        continue;
      }

      // As one redirect is checked: any number was stored.
      if (!in_array((int) $statusCode, [301, 302, 303, 307], TRUE)) {
        $errors[] = [
          'index' => $index,
          'error' => "Invalid status code '" . (is_scalar($statusCode) ? $statusCode : gettype($statusCode)) . "'. Must be one of: 301, 302, 303, 307",
          'data' => $redirectData,
        ];
        continue;
      }

      // Normalize source.
      $source = ltrim($source, '/');
      if (($refusal = RoutesAtPath::refusal($source, 'redirect from')) !== NULL) {
        $errors[] = ['index' => $index, 'error' => $refusal['error'], 'data' => $redirectData];
        continue;
      }

      // Check for existing redirect.
      $existing = $this->findBySourceInternal($source, $language);
      if ($existing) {
        $skipped[] = [
          'index' => $index,
          'source' => $source,
          'reason' => 'Redirect already exists.',
          'existing_id' => $existing->id(),
        ];
        continue;
      }

      // Create the redirect.
      try {
        $storage = $this->entityTypeManager->getStorage('redirect');

        $newRedirect = $storage->create([
          'redirect_source' => [
            'path' => self::sourceParts($source)[0],
            'query' => self::sourceParts($source)[1],
          ],
          'redirect_redirect' => [
            'uri' => $this->normalizeDestination($destination),
          ],
          'status_code' => $statusCode,
          'language' => $language ?? 'und',
        ]);
        $newRedirect->save();

        $item = [
          'index' => $index,
          'id' => $newRedirect->id(),
          'source' => $source,
          'destination' => $destination,
        ];
        // Made either way, as one redirect is: a page can come later.
        $warning = $this->linkTarget?->warning($this->normalizeDestination($destination), 'mcp_redirect_update');
        if ($warning !== NULL) {
          $item['warning'] = $warning;
          $nowhere++;
        }
        $created[] = $item;
      }
      catch (\Throwable $e) {
        $errors[] = [
          'index' => $index,
          'error' => $e->getMessage(),
          'data' => $redirectData,
        ];
      }
    }

    $this->auditLogger->logSuccess('import_redirects', 'redirect', 'bulk', [
      'total_requested' => count($redirects),
      'created' => count($created),
      'skipped' => count($skipped),
      'errors' => count($errors),
    ]);

    return [
      'success' => TRUE,
      'data' => [
        'total_requested' => count($redirects),
        'created_count' => count($created),
        'skipped_count' => count($skipped),
        'error_count' => count($errors),
        'created' => $created,
        'skipped' => $skipped,
        'errors' => $errors,
        'message' => sprintf(
          'Import complete: %d created, %d skipped, %d errors.',
          count($created),
          count($skipped),
          count($errors)
        ) . ($nowhere > 0 ? " $nowhere of them lead to a path where nothing answers now: see 'warning' in created." : ''),
      ],
    ];
  }

  /**
   * Internal method to find a redirect by source path.
   *
   * @param string $source
   *   The source path (without leading slash).
   * @param string|null $language
   *   Optional language code.
   *
   * @return \Drupal\redirect\Entity\Redirect|null
   *   The redirect entity or NULL if not found.
   */
  protected function findBySourceInternal(string $source, ?string $language = NULL): ?object {
    $storage = $this->entityTypeManager->getStorage('redirect');
    [$path, $sourceQuery] = self::sourceParts($source);

    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('redirect_source__path', $path);

    if ($language) {
      $query->condition('language', $language);
    }

    $ids = $query->execute();
    if (empty($ids)) {
      return NULL;
    }
    // The same path with another query is another redirect.
    foreach ($storage->loadMultiple($ids) as $redirect) {
      if (($redirect->getSource()['query'] ?? []) == $sourceQuery) {
        return $redirect;
      }
    }
    return NULL;
  }

  /**
   * The path of a source, and its query apart, as Redirect keeps them.
   *
   * Kept together ("shop?id=7" as the path) the redirect was made, said
   * success, and never matched a request (audit before 1.0.0).
   *
   * @return array{0: string, 1: array}
   *   The path and the query.
   */
  private static function sourceParts(string $source): array {
    [$path, $given] = explode('?', $source, 2) + [1 => ''];
    parse_str($given, $query);
    return [$path, $query];
  }

  /**
   * Format a redirect entity for output.
   *
   * @param object $redirect
   *   The redirect entity.
   *
   * @return array
   *   Formatted redirect data.
   */
  protected function formatRedirect(object $redirect): array {
    $source = $redirect->getSourceUrl();
    $destination = $redirect->getRedirectUrl();

    return [
      'id' => (int) $redirect->id(),
      'source' => $redirect->getSourcePathWithQuery(),
      'source_url' => $source,
      'destination' => $destination ? $destination->toString() : '',
      'status_code' => $redirect->getStatusCode(),
      'language' => $redirect->language()->getId(),
      'created' => $redirect->getCreated() ? date('Y-m-d H:i:s', (int) $redirect->getCreated()) : NULL,
    ];
  }

  /**
   * Adds a warning when a destination on this site leads nowhere.
   *
   * A model was asked to send a path to a content item it knew by its
   * title. It made the path up, and the redirect was made and said success.
   * A redirect to a page that comes later is a fair thing to make, so it is
   * still made. The answer says that nothing is there now and how to find
   * what was meant, in the message (which a model reads) and on its own.
   *
   * @param array $data
   *   The data of the answer, with a message.
   * @param string $destination
   *   The destination as it was given.
   *
   * @return array
   *   The data, with "warning" when nothing answers at the destination.
   */
  protected function withDestinationNote(array $data, string $destination): array {
    $warning = $this->linkTarget?->warning($this->normalizeDestination($destination), 'mcp_redirect_update');
    if ($warning === NULL) {
      return $data;
    }
    $data['warning'] = $warning;
    $data['message'] .= ' ' . $warning;
    return $data;
  }

  /**
   * Normalize destination to proper URI format.
   *
   * @param string $destination
   *   The destination path or URL.
   *
   * @return string
   *   Normalized URI.
   */
  protected function normalizeDestination(string $destination): string {
    // If it's already a full URL with scheme, return as-is.
    if (preg_match('#^https?://#', $destination)) {
      return $destination;
    }

    // If it starts with entity: or internal:, return as-is.
    if (preg_match('#^(entity|internal|route|base):#', $destination)) {
      return $destination;
    }

    // For internal paths, use internal: scheme.
    $destination = '/' . ltrim($destination, '/');
    return 'internal:' . $destination;
  }

}
