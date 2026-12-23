<?php

namespace Drupal\xinshi_api;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;

/** Keeps Drupal middleware while bounding the complete transfer with cURL. */
final class GithubHttpClientFactory {

  public static function create(ClientInterface $http): ClientInterface {
    $options = $http->getConfig();
    $stack = $options['handler'] instanceof HandlerStack
      ? clone $options['handler'] : HandlerStack::create();
    $stack->setHandler(function_exists('curl_exec') ? new CurlHandler() : static function () {
      throw new \RuntimeException('GitHub metadata transport requires cURL.');
    });
    return new Client(['handler' => $stack] + $options);
  }

}
