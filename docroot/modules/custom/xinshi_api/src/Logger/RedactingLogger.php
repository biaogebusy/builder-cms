<?php

namespace Drupal\xinshi_api\Logger;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Removes secret URL query values after Drupal adds request metadata.
 */
final class RedactingLogger extends AbstractLogger {

  public function __construct(private readonly LoggerInterface $inner) {}

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    foreach ($context as $key => $value) {
      if (is_string($value)) {
        $context[$key] = self::redactUrl($value);
      }
    }
    $this->inner->log($level, self::redactUrl((string) $message), $context);
  }

  /**
   * Preserves query keys and ordinary values without changing the request.
   */
  private static function redactUrl(string $value): string {
    return preg_replace_callback('/([?&;])([^=?&#;]+)=([^&#;]*)/', static function (array $match): string {
      $key = strtolower(explode('[', rawurldecode($match[2]), 2)[0]);
      if (in_array($key, ['code', 'state', 'token', 'access_token', 'refresh_token', 'id_token', 'client_secret'], TRUE)) {
        return $match[1] . $match[2] . '=%5BREDACTED%5D';
      }
      return $match[0];
    }, $value);
  }

}
