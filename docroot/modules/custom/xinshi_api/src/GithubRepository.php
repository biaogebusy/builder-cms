<?php

namespace Drupal\xinshi_api;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;
use Drupal\path_alias\AliasManagerInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Shares anonymous public GitHub metadata and retains the last successful count. */
final class GithubRepository {

  private const REFRESH_SECONDS = 86400;
  private const MAX_BYTES = 65536;

  public function __construct(
    private readonly ClientInterface $http,
    private readonly CacheBackendInterface $cache,
    private readonly TimeInterface $time,
    private readonly LockBackendInterface $lock,
    private readonly LoggerInterface $logger,
    private readonly AliasManagerInterface $aliases,
    private readonly EntityTypeManagerInterface $entities,
  ) {}

  /** Returns public display fields, or NULL when no successful observation exists. */
  public function get(string $owner, string $repo): ?array {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,38}$/D', $owner)
      || !preg_match('/^[A-Za-z0-9_.-]{1,100}$/D', $repo) || in_array($repo, ['.', '..'], TRUE)) {
      throw new BadRequestHttpException('Invalid GitHub repository name.');
    }
    $name = strtolower($owner . '/' . $repo);
    $this->assertConfigured($name);
    $key = 'xinshi_api:github:' . $name;
    $now = $this->time->getCurrentTime();
    $saved = $this->cache->get($key);
    if (($saved->data['refresh_after'] ?? 0) > $now) {
      return $saved->data['repository'];
    }
    if (!$this->lock->acquire($key, 30.0)) {
      return $saved->data['repository'] ?? NULL;
    }
    try {
      // Another request may have refreshed between the first read and this lock.
      $saved = $this->cache->get($key);
      if (($saved->data['refresh_after'] ?? 0) > $now) {
        return $saved->data['repository'];
      }
      $repository = $saved->data['repository'] ?? NULL;
      try {
        $buffer = Utils::streamFor('');
        $sink = FnStream::decorate($buffer, ['write' => static function (string $bytes) use ($buffer): int {
          if ($buffer->tell() + strlen($bytes) > self::MAX_BYTES) {
            throw new \UnexpectedValueException('GitHub metadata response is too large.');
          }
          return $buffer->write($bytes);
        }]);
        $response = NULL;
        try {
          $response = $this->http->request('GET', 'https://api.github.com/repos/' . $name, [
            'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'Xinshi'],
            'auth' => NULL, 'cookies' => FALSE, 'allow_redirects' => FALSE, 'http_errors' => FALSE,
            'connect_timeout' => 2, 'timeout' => 5, 'stream' => FALSE, 'sink' => $sink,
          ]);
          if ($response->getStatusCode() !== 200) {
            throw new \UnexpectedValueException('GitHub metadata request failed.');
          }
          $sink->rewind();
          $json = Utils::copyToString($sink);
        }
        finally {
          $response?->getBody()->close();
          $sink->close();
        }
        $data = json_decode($json, TRUE, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['private'] ?? TRUE) !== FALSE
          || !is_string($data['full_name'] ?? NULL) || strtolower($data['full_name']) !== $name
          || !is_int($data['stargazers_count'] ?? NULL) || $data['stargazers_count'] < 0) {
          throw new \UnexpectedValueException('Invalid public GitHub metadata.');
        }
        $repository = ['html_url' => 'https://github.com/' . $name,
          'stargazers_count' => $data['stargazers_count']];
      }
      catch (\RuntimeException | \JsonException) {
        $this->logger->warning('GitHub metadata refresh failed for @repository; the previous count is retained.',
          ['@repository' => $name]);
      }
      // Keep successful observations beyond freshness, and back off after failures.
      $this->cache->set($key, ['repository' => $repository,
        'refresh_after' => $now + self::REFRESH_SECONDS],
        $repository === NULL ? $now + self::REFRESH_SECONDS : Cache::PERMANENT);
      return $repository;
    }
    finally {
      $this->lock->release($key);
    }
  }

  /** Only published, anonymously readable core configuration can authorize a repository. */
  private function assertConfigured(string $name): void {
    $path = $this->aliases->getPathByAlias('/core/base');
    $core = preg_match('#^/node/(\d+)$#D', $path, $match)
      ? $this->entities->getStorage('node')->load($match[1]) : NULL;
    if ($core instanceof NodeInterface) {
      $anonymous = new AnonymousUserSession();
      foreach ($core->getTranslationLanguages() as $langcode => $language) {
        $translation = $core->getTranslation($langcode);
        if (!$translation->isPublished() || !$translation->access('view', $anonymous)
          || !$translation->hasField('body')) {
          continue;
        }
        $body = $translation->get('body');
        if (!$body->access('view', $anonymous)) {
          continue;
        }
        $config = json_decode($body->getValue()[0]['value'] ?? '', TRUE);
        $github = $config['github'] ?? NULL;
        if (is_array($github) && ($github['enable'] ?? FALSE) === TRUE
          && is_string($github['owner'] ?? NULL) && is_string($github['repo'] ?? NULL)
          && strtolower($github['owner'] . '/' . $github['repo']) === $name) {
          return;
        }
      }
    }
    throw new NotFoundHttpException('Repository is not enabled in public site configuration.');
  }

}
