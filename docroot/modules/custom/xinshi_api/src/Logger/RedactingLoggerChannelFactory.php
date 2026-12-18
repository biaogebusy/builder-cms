<?php

namespace Drupal\xinshi_api\Logger;

use Drupal\Core\Logger\LoggerChannelFactory;
use Psr\Log\LoggerInterface;

/**
 * Applies secret URL redaction to every registered Drupal logging backend.
 */
final class RedactingLoggerChannelFactory extends LoggerChannelFactory {

  /**
   * {@inheritdoc}
   */
  public function addLogger(LoggerInterface $logger, $priority = 0) {
    parent::addLogger(new RedactingLogger($logger), $priority);
  }

}
