<?php

namespace Drupal\Tests\xinshi_api\Unit;

use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactory;
use Drupal\Core\Logger\LogMessageParser;
use Drupal\Core\Session\UserSession;
use Drupal\dblog\Logger\DbLog;
use Drupal\xinshi_api\Logger\RedactingLoggerChannelFactory;
use Drupal\xinshi_api\XinshiApiServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Checks real logger-channel defaults and dblog persistence without a site.
 */
final class LogRedactionTest extends TestCase {

  public static function secretQueries(): array {
    return [
      ['code=synthetic-code&state=synthetic-state', ['synthetic-code', 'synthetic-state']],
      ['CODE=synthetic-code&STATE=synthetic-state', ['synthetic-code', 'synthetic-state']],
      ['%63ode=synthetic-code&%73tate=synthetic-state', ['synthetic-code', 'synthetic-state']],
      ['access_token=synthetic-access&refresh_token=synthetic-refresh', ['synthetic-access', 'synthetic-refresh']],
      ['token=synthetic-token&id_token=synthetic-id', ['synthetic-token', 'synthetic-id']],
      ['client_secret=synthetic-client&code=synthetic-code', ['synthetic-client', 'synthetic-code']],
      ['code[]=synthetic-one&code[]=synthetic-two', ['synthetic-one', 'synthetic-two']],
      ['code=synthetic-one&code=synthetic-two&state=synthetic-state', ['synthetic-one', 'synthetic-two', 'synthetic-state']],
    ];
  }

  #[DataProvider('secretQueries')]
  public function testSecretsDoNotReachDblog(string $query, array $secrets): void {
    $root = dirname(__DIR__, 7);
    $loader = require $root . '/vendor/autoload.php';
    $loader->addPsr4('Drupal\\dblog\\', $root . '/docroot/core/modules/dblog/src');
    $key = 'sec023_' . bin2hex(random_bytes(6));
    Database::addConnectionInfo($key, 'default', [
      'driver' => 'sqlite', 'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
      'database' => ':memory:',
    ]);
    $connection = Database::getConnection('default', $key);
    $fields = ['wid' => ['type' => 'serial', 'not null' => TRUE]];
    foreach (['uid', 'severity', 'timestamp'] as $field) {
      $fields[$field] = ['type' => 'int', 'not null' => TRUE];
    }
    foreach (['type', 'message', 'variables', 'link', 'location', 'referer', 'hostname'] as $field) {
      $fields[$field] = ['type' => 'text', 'not null' => TRUE];
    }
    $connection->schema()->createTable('watchdog', ['fields' => $fields, 'primary key' => ['wid']]);
    try {
      $uri = 'https://cms.example/user/login/linux_do/callback?' . $query;
      $request = Request::create($uri);
      $request->headers->set('Referer', $uri);
      $original_query = $request->query->all();
      $original_uri = $request->getUri();
      $stack = new RequestStack();
      $stack->push($request);
      // The explicit baseline mode exercises the unchanged Drupal factory.
      $class = getenv('SEC023_ORIGINAL_LOGGER') ? LoggerChannelFactory::class : RedactingLoggerChannelFactory::class;
      $factory = new $class($stack, new UserSession(['uid' => 7]));
      $early_channel = $factory->get('client error');
      $factory->addLogger(new DbLog($connection, new LogMessageParser()));
      foreach ([$early_channel, $factory->get('xinshi_linux_do')] as $channel) {
        $channel->error('OAuth callback failed: @callback', ['@callback' => $uri]);
        $channel->warning('OAuth callback failed at ' . $uri);
      }
      $records = $connection->select('watchdog', 'w')->fields('w')->execute()->fetchAll();
      $this->assertCount(4, $records);
      $persisted = json_encode($records, JSON_THROW_ON_ERROR);
      foreach ($secrets as $secret) {
        $this->assertStringNotContainsString($secret, $persisted);
      }
      foreach ($records as $record) {
        $this->assertSame(7, (int) $record->uid);
        $this->assertStringContainsString('/user/login/linux_do/callback?', $record->location);
        $this->assertStringContainsString('REDACTED', $record->location);
      }
      $this->assertSame($original_query, $request->query->all());
      $this->assertSame($original_uri, $request->getUri());
      $this->assertSame($uri, $request->headers->get('Referer'));
    }
    finally {
      Database::removeConnection($key);
    }
  }

  public function testOrdinaryLoggingKeepsDiagnostics(): void {
    $stack = new RequestStack();
    $request = Request::create('https://cms.example/page?category=alpha&page=2');
    $stack->push($request);
    $factory = new RedactingLoggerChannelFactory($stack, new UserSession());
    $logger = new class extends \Psr\Log\AbstractLogger {
      public array $records = [];
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->records[] = [$level, $message, $context];
      }
    };
    $factory->addLogger($logger);
    $factory->get('xinshi_api')->warning('Request failed at @path.', ['@path' => '/page', '@type' => 'synthetic-error']);
    $this->assertSame('Request failed at @path.', $logger->records[0][1]);
    $this->assertSame($request->getUri(), $logger->records[0][2]['request_uri']);
    $this->assertSame('synthetic-error', $logger->records[0][2]['@type']);
    $stack->pop();
    $factory->get('xinshi_api')->notice('CLI diagnostic.');
    $this->assertSame('', $logger->records[1][2]['request_uri']);
  }

  public function testFactoryRegistrationDoesNotRequireOptionalOauth(): void {
    $container = new ContainerBuilder();
    $container->register('logger.factory', LoggerChannelFactory::class);
    (new XinshiApiServiceProvider())->alter($container);
    $this->assertSame(RedactingLoggerChannelFactory::class, $container->getDefinition('logger.factory')->getClass());
  }

}
