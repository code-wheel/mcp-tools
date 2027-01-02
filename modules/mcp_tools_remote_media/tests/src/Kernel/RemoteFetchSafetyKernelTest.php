<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote_media\Kernel;

use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\StreamInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use Drupal\mcp_tools_remote_media\Service\RemoteImageService;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * What a fetch of a remote image may reach, and what it may save.
 *
 * The internal-network check looked at the first address only, and the
 * fetch then followed redirects. And an SVG was cleaned only when the
 * server called it one: sent as image/png, it was saved with its script.
 * A fake server stands in for the remote one: nothing leaves the test.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_remote_media')]
final class RemoteFetchSafetyKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'image', 'media', 'text', 'filter', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_media', 'mcp_tools_remote_media'];

  /**
   * A public address, given as an IP so no name is looked up.
   */
  private const PUBLIC = 'http://93.184.215.14';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * The service, with a fake remote server that answers these responses.
   */
  private function fetch(string $url, Response ...$responses): array {
    return $this->fetchAs($url, FALSE, ...$responses);
  }

  /**
   * Fetches with these answers, as a file alone or into a media item.
   */
  private function fetchAs(string $url, bool $createMedia, Response ...$responses): array {
    $mock = new MockHandler($responses);
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create($mock)]));
    // The service keeps the client it was made with: a second fetch in a
    // test asked the first one's answers.
    $this->container->set('mcp_tools_remote_media.remote_image', NULL);
    $result = $this->container->get('mcp_tools_remote_media.remote_image')->fetchRemoteImage($url, 'Probe', 'public://mcp-uploads', 'image', $createMedia);
    $result['requests'] = count($responses) - $mock->count();
    return $result;
  }

  /**
   * A one-pixel PNG.
   */
  private function png(): string {
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
  }

  /**
   * A redirect to an internal address is not followed.
   */
  public function testARedirectInsideIsNotFollowed(): void {
    $result = $this->fetch(self::PUBLIC . '/a.png',
      new Response(302, ['Location' => 'http://127.0.0.1/secret.png']),
      new Response(200, ['Content-Type' => 'image/png'], $this->png()),
    );
    $this->assertFalse($result['success'], 'A redirect to 127.0.0.1 was followed and its answer saved.');
    $this->assertSame(1, $result['requests'], 'The internal address was asked.');

    // A redirect to another public address is fine.
    $result = $this->fetch(self::PUBLIC . '/b.png',
      new Response(301, ['Location' => 'http://93.184.215.15/b.png']),
      new Response(200, ['Content-Type' => 'image/png'], $this->png()),
    );
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
  }

  /**
   * A fetched file belongs to the user of the call, and is kept.
   *
   * Also fetched as a file alone: a page may show it by its URL.
   */
  public function testWhoseTheFileIsAndThatItStays(): void {
    $this->installEntitySchema('media');
    $this->installConfig(['field', 'image', 'media']);
    $this->createMediaType('image', ['id' => 'image']);
    $me = (int) $this->container->get('current_user')->id();
    $this->assertGreaterThan(0, $me);

    $alone = $this->fetch(self::PUBLIC . '/alone.png', new Response(200, ['Content-Type' => 'image/png'], $this->png()));
    $this->assertTrue($alone['success'], (string) ($alone['error'] ?? ''));
    $file = File::load($alone['data']['fid']);
    $this->assertSame($me, (int) $file->getOwnerId(), 'A fetched file belongs to nobody.');
    $this->assertTrue($file->isPermanent(), 'A fetched file is a temporary one: cron removes it from under a page that shows it by its URL.');

    $withMedia = $this->fetchAs(self::PUBLIC . '/kept.png', TRUE, new Response(200, ['Content-Type' => 'image/png'], $this->png()));
    $this->assertTrue($withMedia['success'], (string) ($withMedia['error'] ?? ''));
    $this->container->get('entity_type.manager')->getStorage('file')->resetCache();
    $kept = File::load($withMedia['data']['fid']);
    $this->assertSame($me, (int) $kept->getOwnerId());
    $this->assertTrue($kept->isPermanent(), 'The file of a media item that was just made is a temporary one.');
  }

  /**
   * An SVG is cleaned whatever the server calls it.
   */
  public function testAnSvgSentAsPngIsCleaned(): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><rect width="1" height="1"/></svg>';
    $result = $this->fetch(self::PUBLIC . '/x.svg', new Response(200, ['Content-Type' => 'image/png'], $svg));
    if ($result['success']) {
      $saved = (string) file_get_contents($result['data']['uri']);
      $this->assertStringNotContainsString('onload', $saved, 'An SVG sent as image/png was saved with its script.');
      $this->assertStringNotContainsString('<script', $saved);
    }
    else {
      $this->assertStringContainsString('content', strtolower($result['error']));
    }
  }

  /**
   * The service with a fake server and a fake name lookup.
   *
   * @param callable $handler
   *   The fake server: given the request and its options.
   */
  private function serviceWith(callable $handler): RemoteImageService {
    $c = $this->container;
    return new class($c->get('entity_type.manager'), $c->get('file_system'), new Client(['handler' => HandlerStack::create($handler)]), $c->get('mcp_tools.access_manager'), $c->get('mcp_tools.audit_logger'), $c->get('datetime.time'), $c->get('mcp_tools_media.media')) extends RemoteImageService {

      /**
       * Two names: one public, one inside.
       */
      protected function resolve(string $host): string {
        return ['cdn.example' => '93.184.215.20', 'inside.example' => '10.0.0.5'][$host] ?? $host;
      }

    };
  }

  /**
   * Each hop of a redirect is asked to the address that was checked.
   *
   * Guzzle followed redirects itself: the next host was looked up to be
   * checked, and again to be asked, with time between the two (DNS
   * rebinding); and a server's error answer was passed on in the message
   * (audit of 1.0.0-beta43).
   */
  public function testEachHopIsPinnedAndErrorsSayTheStatus(): void {
    $seen = [];
    $answers = [
      new Response(302, ['Location' => 'http://cdn.example/b.png']),
      new Response(200, ['Content-Type' => 'image/png'], $this->png()),
    ];
    $result = $this->serviceWith(function ($request, array $options) use (&$seen, &$answers) {
      $seen[] = [$request->getUri()->getHost(), $options['curl'][CURLOPT_RESOLVE] ?? NULL];
      return Create::promiseFor(array_shift($answers));
    })->fetchRemoteImage(self::PUBLIC . '/a.png', 'Probe', 'public://mcp-uploads', 'image', FALSE);
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertSame(['cdn.example', ['cdn.example:80:93.184.215.20']], $seen[1] ?? NULL, 'The redirect was asked of a second lookup of its name: ' . json_encode($seen));

    // A name that is inside is not asked.
    $seen = [];
    $answers = [new Response(302, ['Location' => 'http://inside.example/x.png']), new Response(200, ['Content-Type' => 'image/png'], $this->png())];
    $result = $this->serviceWith(function ($request, array $options) use (&$seen, &$answers) {
      $seen[] = $request->getUri()->getHost();
      return Create::promiseFor(array_shift($answers));
    })->fetchRemoteImage(self::PUBLIC . '/a.png', 'Probe', 'public://mcp-uploads', 'image', FALSE);
    $this->assertFalse($result['success']);
    $this->assertNotContains('inside.example', $seen);

    // An error answer: its status, not its text.
    $result = $this->fetch(self::PUBLIC . '/missing.png', new Response(404, ['Content-Type' => 'text/plain'], 'db password is hunter2'));
    $this->assertFalse($result['success']);
    $this->assertStringNotContainsString('hunter2', (string) $result['error'], 'The server\'s answer was passed on.');
    $this->assertStringContainsString('404', (string) $result['error']);
  }

  /**
   * A file too large stops at the cap, not after all of it came.
   */
  public function testAFileTooLargeStopsAtTheCap(): void {
    $taken = 0;
    $hadSink = FALSE;
    $result = $this->serviceWith(function ($request, array $options) use (&$taken, &$hadSink) {
      // As curl does: written in parts to the sink, stopped when a write
      // takes less than it was given.
      $hadSink = isset($options['sink']) && $options['sink'] instanceof StreamInterface;
      if (!$hadSink) {
        return Create::promiseFor(new Response(200, ['Content-Type' => 'image/png'], str_repeat('x', 12 << 20)));
      }
      $part = str_repeat('x', 1 << 20);
      for ($i = 0; $i < 12; $i++) {
        $wrote = $options['sink']->write($part);
        $taken += $wrote;
        if ($wrote < strlen($part)) {
          return Create::rejectionFor(new RequestException('cURL error 23: Failure writing output to destination', $request));
        }
      }
      return Create::promiseFor(new Response(200, ['Content-Type' => 'image/png'], $options['sink']));
    })->fetchRemoteImage(self::PUBLIC . '/big.png', 'Probe', 'public://mcp-uploads', 'image', FALSE);
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('too large', (string) $result['error']);
    $this->assertTrue($hadSink, 'The whole file was taken before its size was known.');
    $this->assertLessThanOrEqual(10_485_760, $taken);
  }

  /**
   * A fetch asks what an upload asks, before anything is fetched.
   *
   * It saved a file for good in public:// for a user who may make no
   * media, and with create_media the file before the media refused
   * (review of the audit fixes).
   */
  public function testAFetchAsksWhatAnUploadAsks(): void {
    $this->setUpCurrentUser([], ['access content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    foreach ([FALSE, TRUE] as $createMedia) {
      $result = $this->fetchAs(self::PUBLIC . '/a.png', $createMedia, new Response(200, ['Content-Type' => 'image/png'], $this->png()));
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, 'A fetch went through for a user who may not upload: ' . json_encode($result));
      $this->assertSame(0, $result['requests']);
    }
    $this->assertSame([], File::loadMultiple());
  }

  /**
   * The folders Drupal writes itself take no fetched file.
   */
  public function testAFetchDoesNotWriteWhereDrupalWrites(): void {
    foreach (['public://styles', 'public://css', 'public://js', 'public://php', 'private://translations'] as $directory) {
      $this->container->set('http_client', new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'image/png'], $this->png())]))]));
      $this->container->set('mcp_tools_remote_media.remote_image', NULL);
      $result = $this->container->get('mcp_tools_remote_media.remote_image')->fetchRemoteImage(self::PUBLIC . '/a.png', 'Probe', $directory, 'image', FALSE);
      $this->assertFalse($result['success'], "Saved into $directory.");
    }
    $this->assertSame([], File::loadMultiple());
  }

  /**
   * A file the media type does not take is refused, and nothing stays.
   *
   * With create_media the file was saved for good first, and an SVG became
   * an image media item: saving one checks no extension.
   */
  public function testTheMediaTypeDecidesBeforeTheFileIsSaved(): void {
    $this->installEntitySchema('media');
    $this->installConfig(['field', 'image', 'media']);
    $this->createMediaType('image', ['id' => 'image']);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>';
    $result = $this->fetchAs(self::PUBLIC . '/x.svg', TRUE, new Response(200, ['Content-Type' => 'image/svg+xml'], $svg));
    $this->assertFalse($result['success'], 'An image type took an SVG.');
    $this->assertStringContainsString('svg', (string) $result['error']);

    $result = $this->container->get('mcp_tools_remote_media.remote_image')->fetchRemoteImage(self::PUBLIC . '/x.png', 'Probe', 'public://mcp-uploads', 'no_such_type');
    $this->assertFalse($result['success']);

    // Refused by the media save itself: the file goes too.
    $this->container->get('database')->schema()->dropTable('media');
    $result = $this->fetchAs(self::PUBLIC . '/y.png', TRUE, new Response(200, ['Content-Type' => 'image/png'], $this->png()));
    $this->assertFalse($result['success']);

    $this->assertSame([], File::loadMultiple(), 'A refused fetch left a file.');
    $this->assertSame([], glob($this->container->get('file_system')->realpath('public://') . '/mcp-uploads/*') ?: []);
  }

  /**
   * A fetch that was made and failed leaves a line: host and reason.
   *
   * Never the address's query or a user name and password in it.
   */
  public function testAFailedFetchIsLoggedWithoutTheQuery(): void {
    $url = 'http://user:s3cret@93.184.215.14/a.png?token=hunter2';
    $answers = [
      new Response(404),
      new Response(200, ['Content-Type' => 'text/html'], 'x'),
      new RequestException('cURL error 7: Failed to connect for ' . $url, new Request('GET', $url)),
    ];
    foreach ($answers as $answer) {
      $this->container->get('database')->truncate('watchdog')->execute();
      $this->container->set('http_client', new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]));
      $this->container->set('mcp_tools_remote_media.remote_image', NULL);
      $result = $this->container->get('mcp_tools_remote_media.remote_image')->fetchRemoteImage($url, 'Probe', 'public://mcp-uploads', 'image', FALSE);
      $this->assertFalse($result['success']);
      $lines = implode("\n", $this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('type', 'mcp_tools')->execute()->fetchCol());
      $this->assertStringContainsString('fetch_remote_image', $lines, 'No audit line: ' . $result['error']);
      $this->assertStringContainsString('93.184.215.14', $lines);
      $this->assertStringNotContainsString('hunter2', $lines);
      $this->assertStringNotContainsString('s3cret', $lines);
    }
  }

  /**
   * The top of the stream is a folder too, and the log keeps no query.
   */
  public function testAFileAtTheTopOfTheStream(): void {
    $url = 'http://user:s3cret@93.184.215.14/a.png?token=hunter2';
    foreach (['public://', 'public://mcp-uploads'] as $directory) {
      $this->container->set('http_client', new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'image/png'], $this->png())]))]));
      $this->container->set('mcp_tools_remote_media.remote_image', NULL);
      $result = $this->container->get('mcp_tools_remote_media.remote_image')->fetchRemoteImage($url, 'Probe', $directory, 'image', FALSE);
      $this->assertTrue($result['success'], json_encode($result));
    }
    foreach (File::loadMultiple() as $file) {
      $this->assertMatchesRegularExpression('#^public://[^/]#', $file->getFileUri());
      $this->assertFileExists($file->getFileUri());
    }
    $this->assertCount(2, File::loadMultiple());
    $lines = implode("\n", $this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('type', 'mcp_tools')->execute()->fetchCol());
    $this->assertStringContainsString('93.184.215.14/a.png', $lines);
    $this->assertStringNotContainsString('hunter2', $lines);
    $this->assertStringNotContainsString('s3cret', $lines);
  }

}
