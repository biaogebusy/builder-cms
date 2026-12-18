<?php

namespace Drupal\Tests\xinshi_linux_do\Unit;

use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\xinshi_linux_do\LinuxDoSDK;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks provider diagnostics without HTTP requests or a Drupal site.
 */
final class LinuxDoLoggingTest extends TestCase {

  public static function failures(): array {
    return [['token', FALSE], ['token', TRUE], ['profile', FALSE], ['profile', TRUE]];
  }

  #[DataProvider('failures')]
  public function testProviderFailuresDoNotLogRawData(string $operation, bool $throws): void {
    $records = [];
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->method('error')->willReturnCallback(static function ($message, $context) use (&$records): void {
      $records[] = [$message, $context];
    });
    $http = $this->createMock(ClientInterface::class);
    $body = '{"refresh_token":"synthetic-refresh-secret","email":"synthetic-private@example.test"}';
    if ($throws) {
      $http->method('request')->willThrowException(new RequestException('synthetic-exception-secret',
        new Request('POST', 'https://provider.example/token'), new Response(400, [], $body)));
    }
    else {
      $http->method('request')->willReturn(new Response(200, [], $body));
    }
    // Constructor dependencies are unused by these isolated provider operations.
    $sdk = new class($http, $logger) extends LinuxDoSDK {
      public function __construct(ClientInterface $http, LoggerChannelInterface $logger) {
        $this->httpClient = $http;
        $this->logger = $logger;
      }
      public function getConfig(): array {
        return ['token_url' => 'https://provider.example/token', 'userinfo_url' => 'https://provider.example/profile'];
      }
      public function getRedirectUri(): string {
        return 'https://cms.example/user/login/linux_do/callback';
      }
    };
    $result = $operation === 'token' ? $sdk->exchangeCodeForToken('synthetic-code') : $sdk->fetchProfile('synthetic-access');
    $this->assertNull($result);
    $this->assertCount(1, $records);
    $serialized = json_encode($records, JSON_THROW_ON_ERROR);
    foreach (['synthetic-refresh-secret', 'synthetic-private', 'synthetic-exception-secret'] as $secret) {
      $this->assertStringNotContainsString($secret, $serialized);
    }
    $this->assertStringContainsString('linux.do', $records[0][0]);
    $this->assertArrayHasKey($throws ? '@type' : '@status', $records[0][1]);
  }

}
