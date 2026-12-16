<?php

/**
 * @file
 * Checks public repository routes against the disposable real Drupal site.
 */

check(!\Drupal::moduleHandler()->moduleExists('xinshi_ai'), 'Public GitHub metadata does not require the AI module');
$repository = ['html_url' => 'https://github.com/acme/repo', 'stargazers_count' => 42];
$cache = \Drupal::cache('data');
$cache->set('xinshi_api:github:acme/repo', [
  'repository' => $repository, 'refresh_after' => time() + 86400,
]);
$cache->set('xinshi_api:github:acme/unavailable', [
  'repository' => NULL, 'refresh_after' => time() + 86400,
], time() + 86400);
$path = '/api/v3/github/repository/acme/repo';
foreach ([
  ['anonymous', NULL, NULL], ['Cookie', $ordinary['jar'], NULL], ['OAuth', NULL, $tokens['ordinary']],
] as [$identity, $cookie, $token]) {
  $response = status(http('GET', $path, $cookie, $token), 200, 'Public metadata reaches the controller: ' . $identity);
  check(json_decode($response['body'], TRUE, 512, JSON_THROW_ON_ERROR) === $repository,
    'Readers receive only the same cached public display fields: ' . $identity);
}
$response = status(http('GET', '/api/v3/github/repository/Acme/Repo'), 200,
  'Case-insensitive repository names share the persisted cache across HTTP requests');
check(json_decode($response['body'], TRUE, 512, JSON_THROW_ON_ERROR) === $repository,
  'Repeated anonymous reads retain the saved star count');
status(http('POST', $path), 405, 'Public repository route is read-only');
status(http('GET', '/api/v3/github/repository/invalid%21/repo'), 404, 'Invalid owner is rejected by routing');
status(http('GET', '/api/v3/github/repository/acme/%2e%2e'), 400, 'Dot path is rejected before any provider request');
$response = status(http('GET', '/api/v3/github/repository/acme/unavailable'), 503,
  'No successful observation returns unavailable instead of a false zero');
check(json_decode($response['body'], TRUE, 512, JSON_THROW_ON_ERROR) === [
  'error' => 'Public repository metadata is unavailable.',
], 'Unavailable responses contain no provider body or credentials');
