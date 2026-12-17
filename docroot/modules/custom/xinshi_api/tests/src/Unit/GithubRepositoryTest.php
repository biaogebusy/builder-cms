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

/** Tests shared public star counts without any provider credentials. */
final class GithubRepositoryTest extends TestCase {

  private TimeInterface $time;
  private MemoryBackend $cache;
  private LockBackendInterface $lock;
  private MockHandler $responses;
  private Client $http;
  private array $history = [];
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
    $this->assertSame(2, $options['read_timeout']);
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
