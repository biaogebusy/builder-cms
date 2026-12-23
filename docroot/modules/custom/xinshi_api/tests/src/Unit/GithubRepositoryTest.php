<?php

namespace Drupal\Tests\xinshi_api\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Language\Language;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\node\NodeInterface;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\xinshi_api\GithubRepository;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\YamlFileLoader;

/** Tests shared public star counts without any provider credentials. */
final class GithubRepositoryTest extends TestCase {

  private TimeInterface $time;
  private MemoryBackend $cache;
  private LockBackendInterface $lock;
  private MockHandler $responses;
  private Client $http;
  private array $history = [];
  private array $transfers = [];
  private int $now = 1000;
  private bool $available = TRUE;
  private AliasManagerInterface $aliases;
  private EntityTypeManagerInterface $entities;
  private bool $enabled = TRUE;
  private bool $published = TRUE;
  private bool $public = TRUE;
  private bool $publicBody = TRUE;
  private string $configuredRepo = 'repo';
  private string $corePath = '/node/1';

  protected function setUp(): void {
    $this->time = $this->createMock(TimeInterface::class);
    $this->time->method('getCurrentTime')->willReturnCallback(fn() => $this->now);
    $this->time->method('getRequestTime')->willReturnCallback(fn() => $this->now);
    $this->cache = new MemoryBackend($this->time);
    $this->lock = $this->createMock(LockBackendInterface::class);
    $this->lock->method('acquire')->willReturnCallback(fn() => $this->available);
    $this->responses = new MockHandler();
    $handler = HandlerStack::create($this->responses);
    $handler->push(Middleware::history($this->history));
    $this->http = new Client(['handler' => $handler]);
    $this->aliases = $this->createMock(AliasManagerInterface::class);
    $this->aliases->method('getPathByAlias')->willReturnCallback(fn() => $this->corePath);
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('access')->willReturnCallback(fn() => $this->publicBody);
    $field->method('getValue')->willReturnCallback(fn() => [['value' => json_encode([
      'github' => ['enable' => $this->enabled, 'owner' => 'acme', 'repo' => $this->configuredRepo],
    ])]]);
    $core = $this->createMock(NodeInterface::class);
    $core->method('getTranslationLanguages')->willReturn(['en' => new Language(['id' => 'en'])]);
    $core->method('getTranslation')->willReturn($core);
    $core->method('isPublished')->willReturnCallback(fn() => $this->published);
    $core->method('access')->willReturnCallback(fn() => $this->public);
    $core->method('hasField')->willReturn(TRUE);
    $core->method('get')->with('body')->willReturn($field);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($core);
    $this->entities = $this->createMock(EntityTypeManagerInterface::class);
    $this->entities->method('getStorage')->with('node')->willReturn($storage);
  }

  private function reader(?CacheBackendInterface $cache = NULL): GithubRepository {
    return new GithubRepository($this->http, $cache ?? $this->cache, $this->time,
      $this->lock, new NullLogger(), $this->aliases, $this->entities);
  }

  private function response(int $stars): Response {
    return new Response(200, [], json_encode([
      'full_name' => 'acme/repo', 'private' => FALSE, 'stargazers_count' => $stars,
      'html_url' => 'https://untrusted.example/ignored', 'permissions' => ['admin' => TRUE],
    ], JSON_THROW_ON_ERROR));
  }

  public function testPublicMetadataHasNoCredentialsAndProjectsOnlyDisplayFields(): void {
    $this->responses->append($this->response(42));
    $this->assertSame(['html_url' => 'https://github.com/acme/repo', 'stargazers_count' => 42],
      $this->reader()->get('acme', 'repo'));
    $request = $this->history[0]['request'];
    $options = $this->history[0]['options'];
    $this->assertSame('https://api.github.com/repos/acme/repo', (string) $request->getUri());
    $this->assertFalse($request->hasHeader('Authorization'));
    $this->assertFalse($request->hasHeader('Cookie'));
    $this->assertFalse($options['allow_redirects']);
    $this->assertFalse($options['cookies']);
    $this->assertSame(5, $options['timeout']);
    $this->assertFalse($options['stream']);
  }

  public function testDifferentReadersShareCaseInsensitiveCacheAndRefreshAfterOneDay(): void {
    $this->responses->append($this->response(42), $this->response(0));
    $this->reader()->get('Acme', 'Repo');
    $this->now += 86399;
    $this->assertSame(42, $this->reader()->get('acme', 'repo')['stargazers_count']);
    $this->assertCount(1, $this->history);
    $this->now++;
    $this->assertSame(0, $this->reader()->get('acme', 'repo')['stargazers_count']);
    $this->assertCount(2, $this->history);
  }

  public function testFailureRetainsTheLastCountAcrossReadersAndBacksOffBeforeRetrying(): void {
    $this->responses->append($this->response(42), new Response(403), $this->response(43));
    $this->reader()->get('acme', 'repo');
    $this->now += 86400;
    $this->assertSame(42, $this->reader()->get('acme', 'repo')['stargazers_count']);
    $this->now += 86399;
    $this->assertSame(42, $this->reader()->get('acme', 'repo')['stargazers_count']);
    $this->assertCount(2, $this->history);
    $this->now++;
    $this->assertSame(43, $this->reader()->get('acme', 'repo')['stargazers_count']);
    $this->assertCount(3, $this->history);
  }

  public function testFirstFailureDoesNotInventAZeroCountOrRepeatRequestsImmediately(): void {
    $this->responses->append(new Response(404), $this->response(0));
    $this->assertNull($this->reader()->get('acme', 'repo'));
    $this->assertNull($this->reader()->get('acme', 'repo'));
    $this->assertCount(1, $this->history);
    $this->now += 86400;
    $this->assertSame(0, $this->reader()->get('acme', 'repo')['stargazers_count']);
  }

  public function testConcurrentRefreshReturnsTheSavedCountWithoutAnotherProviderRequest(): void {
    $this->responses->append($this->response(42));
    $this->reader()->get('acme', 'repo');
    $this->now += 86400;
    $this->available = FALSE;
    $this->assertSame(42, $this->reader()->get('acme', 'repo')['stargazers_count']);
    $this->assertNull($this->reader(new MemoryBackend($this->time))->get('acme', 'repo'));
    $this->assertCount(1, $this->history);
  }

  public function testReaderRechecksTheCacheAfterAnotherRequestFinishesBeforeLockAcquisition(): void {
    $cache = $this->createMock(CacheBackendInterface::class);
    $saved = (object) ['data' => [
      'repository' => ['html_url' => 'https://github.com/acme/repo', 'stargazers_count' => 42],
      'refresh_after' => 87400,
    ]];
    $cache->method('get')->willReturnOnConsecutiveCalls(FALSE, $saved);
    $this->lock->expects($this->once())->method('release');
    $this->assertSame(42, $this->reader($cache)->get('acme', 'repo')['stargazers_count']);
    $this->assertCount(0, $this->history);
  }

  #[DataProvider('slowResponses')]
  public function testTotalDeadlineBoundsHeadersAndSlowBodyAndReleasesResources(string $mode, bool $saved): void {
    $this->lock->expects($this->exactly($saved ? 2 : 1))->method('release');
    if ($saved) {
      $this->responses->append($this->response(42));
      $this->reader()->get('acme', 'repo');
      $this->now += 86400;
    }
    $this->withHttpServer($mode, function (GithubRepository $reader): void {
      $started = hrtime(TRUE);
      $result = $reader->get('acme', 'repo');
      $elapsed = (hrtime(TRUE) - $started) / 1e9;
      $this->assertGreaterThanOrEqual(4.5, $elapsed);
      $this->assertLessThan(6.5, $elapsed, 'The complete HTTP exchange must stop at the five-second deadline.');
      $last = $this->history[array_key_last($this->history)];
      $this->assertSame(28, $last['error']->getHandlerContext()['errno']);
      $this->assertFalse($last['options']['sink']->isWritable());
      $this->assertSame($this->cache->get('xinshi_api:github:acme/repo')->data['repository'], $result);
      $this->assertSame($result, $reader->get('acme', 'repo'));
    });
    $this->assertSame($saved ? 42 : NULL,
      $this->cache->get('xinshi_api:github:acme/repo')->data['repository']['stargazers_count'] ?? NULL);
    $this->assertCount($saved ? 2 : 1, $this->history);
  }

  public static function slowResponses(): array {
    return [['body', FALSE], ['body', TRUE], ['headers', FALSE], ['headers', TRUE]];
  }

  #[DataProvider('largeResponses')]
  public function testOversizedDownloadsPreserveTheLastCountAndCloseTheSink(string $mode): void {
    $this->lock->expects($this->exactly(2))->method('release');
    $this->responses->append($this->response(42));
    $this->reader()->get('acme', 'repo');
    $this->now += 86400;
    $this->withHttpServer($mode, function (GithubRepository $reader): void {
      $this->assertSame(42, $reader->get('acme', 'repo')['stargazers_count']);
      $this->assertFalse($this->transfers[0]['sink']->isWritable());
      $this->assertSame(42, $reader->get('acme', 'repo')['stargazers_count']);
    });
    $this->assertCount(1, $this->transfers);
  }

  public static function largeResponses(): array {
    return [['large'], ['gzip']];
  }

  public function testSuccessfulDownloadUsesTheBoundedSinkAndSharesTheCache(): void {
    $this->lock->expects($this->once())->method('release');
    $this->withHttpServer('success', function (GithubRepository $reader): void {
      $expected = ['html_url' => 'https://github.com/acme/repo', 'stargazers_count' => 99];
      $this->assertSame($expected, $reader->get('Acme', 'Repo'));
      $this->assertSame($expected, $reader->get('acme', 'repo'));
      $this->assertFalse($this->history[0]['options']['sink']->isWritable());
    });
    $this->assertCount(1, $this->history);
  }

  public function testDedicatedTransportDoesNotChangeTheSharedDrupalClient(): void {
    $http = \Drupal\xinshi_api\GithubHttpClientFactory::create($this->http);
    $this->assertNotSame($this->http->getConfig('handler'), $http->getConfig('handler'));
    $options = $http->getConfig();
    $options['handler'] = $this->http->getConfig('handler');
    $this->assertSame($this->http->getConfig(), $options);
    $this->responses->append($this->response(42));
    $this->assertSame(200, $this->http->request('GET', 'https://api.github.com/repos/acme/repo')->getStatusCode());
    $this->assertCount(1, $this->history);
  }

  /** Exercises the shipped service wiring over real loopback HTTP. */
  private function withHttpServer(string $mode, callable $check): void {
    $prefix = \Drupal\Component\FileCache\FileCacheFactory::getPrefix();
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, FALSE);
    fclose($socket);
    $log = tempnam(sys_get_temp_dir(), 'xinshi-github-http-');
    $server = proc_open([PHP_BINARY, '-S', $address, dirname(__DIR__, 2) . '/github-deadline-server.php'],
      [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
    $this->assertIsResource($server);
    try {
      $ready = FALSE;
      for ($attempt = 0; $attempt < 100; $attempt++) {
        $connection = @stream_socket_client('tcp://' . $address, $errno, $message, 0.05);
        if ($connection) {
          fclose($connection);
          $ready = TRUE;
          break;
        }
        usleep(10000);
      }
      $this->assertTrue($ready, 'The isolated loopback fixture must be ready.');
      $handler = HandlerStack::create();
      $handler->push(Middleware::mapRequest(static fn($request) => $request->withUri(
        new \GuzzleHttp\Psr7\Uri('http://' . $address . '/?mode=' . $mode))));
      $handler->push(function (callable $next): callable {
        return function ($request, array $options) use ($next) {
          $this->transfers[] = $options;
          return $next($request, $options);
        };
      });
      $handler->push(Middleware::history($this->history));
      $container = new ContainerBuilder();
      \Drupal\Component\FileCache\FileCacheFactory::setPrefix('xinshi-github-deadline-test');
      (new YamlFileLoader($container))->load(dirname(__DIR__, 3) . '/xinshi_api.services.yml');
      foreach (['http_client' => new Client(['handler' => $handler]), 'cache.data' => $this->cache,
        'datetime.time' => $this->time, 'lock' => $this->lock, 'logger.channel.xinshi_api' => new NullLogger(),
        'path_alias.manager' => $this->aliases, 'entity_type.manager' => $this->entities] as $id => $service) {
        $container->set($id, $service);
      }
      $check($container->get('xinshi_api.github_repository'));
    }
    finally {
      proc_terminate($server, 9);
      proc_close($server);
      unlink($log);
      \Drupal\Component\FileCache\FileCacheFactory::setPrefix($prefix);
    }
  }

  #[DataProvider('invalidResponses')]
  public function testInvalidProviderResponsesNeverReplaceTheLastPublicCount(string $body, int $status): void {
    $this->responses->append($this->response(42), new Response($status, [], $body));
    $this->reader()->get('acme', 'repo');
    $this->now += 86400;
    $this->assertSame(42, $this->reader()->get('acme', 'repo')['stargazers_count']);
  }

  public static function invalidResponses(): array {
    return [
      'private repository' => ['{"full_name":"acme/repo","private":true,"stargazers_count":99}', 200],
      'other repository' => ['{"full_name":"acme/other","private":false,"stargazers_count":99}', 200],
      'negative count' => ['{"full_name":"acme/repo","private":false,"stargazers_count":-1}', 200],
      'string count' => ['{"full_name":"acme/repo","private":false,"stargazers_count":"99"}', 200],
      'invalid JSON' => ['not JSON', 200],
      'large body' => [str_repeat(' ', 65537), 200],
      'redirect' => ['', 301],
      'server failure' => ['', 500],
      'unauthorized' => ['', 401],
      'rate limit' => ['', 429],
    ];
  }

  #[DataProvider('invalidRepositories')]
  public function testInvalidRepositoryNamesAreRejectedBeforeProviderAccess(string $owner, string $repo): void {
    $this->expectException(BadRequestHttpException::class);
    $this->reader()->get($owner, $repo);
  }

  public static function invalidRepositories(): array {
    return [['a/b', 'repo'], ['acme', '..'], ['acme', '.'], ['acme', 'repo?token=secret'],
      [str_repeat('a', 40), 'repo'], ['acme', str_repeat('a', 101)]];
  }

  #[DataProvider('unavailableConfigurations')]
  public function testOnlyEnabledPublicSiteConfigurationCanAuthorizeProviderReads(string $property): void {
    $this->$property = FALSE;
    $this->responses->append($this->response(42));
    try {
      $this->reader()->get('acme', 'repo');
      $this->fail('Unavailable site configuration must deny the repository.');
    }
    catch (NotFoundHttpException) {
      $this->assertCount(0, $this->history);
    }
  }

  public static function unavailableConfigurations(): array {
    return [['enabled'], ['published'], ['public'], ['publicBody']];
  }

  public function testConfigurationChangeRevokesAccessEvenWhenAStarCountIsCached(): void {
    $this->responses->append($this->response(42));
    $this->reader()->get('acme', 'repo');
    $this->configuredRepo = 'other';
    try {
      $this->reader()->get('acme', 'repo');
      $this->fail('The previous repository must be denied after configuration changes.');
    }
    catch (NotFoundHttpException) {
      $this->assertCount(1, $this->history);
    }
  }

}
