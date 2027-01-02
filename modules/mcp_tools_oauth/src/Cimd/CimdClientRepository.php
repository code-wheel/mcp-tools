<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\Cimd;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

/**
 * Simple OAuth's client lookup, with clients known by their document.
 *
 * Before Simple OAuth looks a client up, a client ID that is an address
 * the site takes documents from gets its record made or refreshed. All
 * else is Simple OAuth's own lookup and its own check of the client.
 */
final class CimdClientRepository implements ClientRepositoryInterface {

  public function __construct(
    private readonly ClientRepositoryInterface $inner,
    private readonly CimdClients $clients,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface {
    if (!$this->clients->prepare($clientIdentifier)) {
      return NULL;
    }
    $client = $this->inner->getClientEntity($clientIdentifier);
    // Simple OAuth finds an ID whatever its letter case; our limits know
    // the exact one only. So a client made here is found by that alone.
    if ($client !== NULL && $client->getIdentifier() !== $clientIdentifier && $this->clients->hasRecord($client->getIdentifier())) {
      return NULL;
    }
    return $client;
  }

  /**
   * {@inheritdoc}
   */
  public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool {
    // The OAuth server asks this only of a client with a secret, which a
    // client known by its document is not. One that sends a secret anyway
    // is refused before, in CimdAuthorizeSubscriber.
    return $this->getClientEntity($clientIdentifier) !== NULL && $this->inner->validateClient($clientIdentifier, $clientSecret, $grantType);
  }

}
