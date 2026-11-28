<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\EventSubscriber;

use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\mcp_tools_oauth\Cimd\CimdClients;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * What Simple OAuth's own pages lack for a client known by its document.
 *
 * Such a client may ask only for the scopes the site named for such
 * clients: Simple OAuth lets any client ask for any scope of the site. It
 * has no secret, and one that sends a secret for a token is refused (the
 * OAuth server would not look at it). And the answer that goes back to a
 * client says who gave it (the iss parameter, RFC 9207). The last two the
 * draft asks of a server that takes client documents.
 */
final class CimdAuthorizeSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly CimdClients $clients,
    private readonly RouteMatchInterface $routeMatch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // After the route is known.
      KernelEvents::REQUEST => ['onRequest', 20],
      KernelEvents::RESPONSE => ['onResponse', -20],
    ];
  }

  /**
   * The issuer, as the metadata document names it.
   */
  public static function issuer(): string {
    return rtrim(Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString(), '/');
  }

  /**
   * Refuses a scope not named for such clients, and a secret from one.
   */
  public function onRequest(RequestEvent $event): void {
    $route = $this->routeMatch->getRouteName();
    if ($route === 'oauth2_token.token') {
      $form = $event->getRequest()->request;
      if ((string) $form->get('client_secret', '') !== '' && $this->clients->isManaged((string) $form->get('client_id', ''))) {
        $event->setResponse(new JsonResponse([
          'error' => 'invalid_client',
          'error_description' => 'A client known by its client ID document has no secret, and must not send one.',
        ], 401));
      }
      return;
    }
    if ($route !== 'oauth2_token.authorize') {
      return;
    }
    $query = $event->getRequest()->query;
    $clientId = (string) $query->get('client_id', '');
    if (!$this->clients->governs($clientId)) {
      return;
    }
    $asked = preg_split('/\s+/', trim((string) $query->get('scope', '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $extra = array_diff($asked, $this->clients->scopes());
    if ($extra !== []) {
      // Not sent on to the client's redirect address: nothing about this
      // client is settled yet.
      $event->setResponse(new JsonResponse([
        'error' => 'invalid_scope',
        'error_description' => 'This site gives a client known by its client ID document only these scopes: ' . implode(' ', $this->clients->scopes()) . '. Not: ' . implode(' ', $extra) . '.',
      ], 400));
    }
  }

  /**
   * Adds iss to the answer that goes back to the client.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$this->clients->enabled() || !$response->isRedirection() || $this->routeMatch->getRouteName() !== 'oauth2_token.authorize') {
      return;
    }
    $location = (string) $response->headers->get('Location', '');
    $query = [];
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    // The answer to the client has a code or an error; the way to the login
    // form has neither.
    if ((!isset($query['code']) && !isset($query['error'])) || isset($query['iss']) || str_contains($location, '#')) {
      return;
    }
    $response->headers->set('Location', $location . '&iss=' . rawurlencode(self::issuer()));
  }

}
