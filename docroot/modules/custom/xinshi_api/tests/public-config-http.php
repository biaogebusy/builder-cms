<?php

declare(strict_types=1);

/** Verifies public JSON storage and reads on the disposable HTTP test site. */

use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;

if (getenv('XINSHI_API_ISOLATED_TEST') !== '1' || !is_file('/.dockerenv') ||
    !isset($accounts, $sessions, $server) ||
    \Drupal::database()->getConnectionOptions()['database'] !== '/tmp/xinshi-api-test/site.sqlite') {
  throw new RuntimeException('Use the disposable auth-http-smoke.php runner only.');
}
\Drupal::service('module_installer')->install(['jsonapi']);
\Drupal::configFactory()->getEditable('jsonapi.settings')->set('read_only', FALSE)->save();
if (!NodeType::load('json')) NodeType::create(['type' => 'json', 'name' => 'JSON'])->save();
if (!FieldStorageConfig::loadByName('node', 'body')) {
  FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => 'body', 'type' => 'text_long'])->save();
}
if (!FieldConfig::loadByName('node', 'json', 'body')) {
  FieldConfig::create(['entity_type' => 'node', 'bundle' => 'json', 'field_name' => 'body', 'label' => 'Body'])->save();
}
Role::load('anonymous')->grantPermission('access content')->save();
$public = ['github' => ['enable' => TRUE, 'owner' => 'acme', 'repo' => 'repo'],
  'amap' => ['key' => 'synthetic-browser-map-key'], 'extension' => ['keep' => [1, '中文']]];
$legacy = $public;
$legacy['github']['token'] = 'synthetic-private-github-token';
$legacyJson = json_encode($legacy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$node = Node::create(['type' => 'json', 'title' => 'Public configuration', 'status' => 1,
  'body' => ['value' => $legacyJson, 'format' => 'plain_text']]);
$node->save();
drupal_flush_all_caches();
\Drupal::service('router.builder')->rebuild();
$path = Url::fromRoute('jsonapi.node--json.individual', ['entity' => $node->uuid()])->toString();
$response = status(http('GET', $path), 200, 'Anonymous reads the real public JSON:API resource');
$data = json_decode($response['body'], TRUE, 512, JSON_THROW_ON_ERROR);
check(json_decode($data['data']['attributes']['body']['value'], TRUE) === $public,
  'Public JSON:API does not expose a GitHub token and preserves public configuration');
check(json_decode($node->get('body')->value, TRUE) === $public,
  'Entity presave removes the token before any serializer can expose it');
foreach (['ordinary', 'admin'] as $name) {
  $response = status(http('GET', $path, jar: $sessions[$name]['jar']), 200, $name . ' reads public configuration');
  $data = json_decode($response['body'], TRUE, 512, JSON_THROW_ON_ERROR);
  check(json_decode($data['data']['attributes']['body']['value'], TRUE) === $public,
    $name . ' cannot recover the deprecated token');
}
$response = status(http('PATCH', $path, jar: $sessions['admin']['jar'], csrf: $sessions['admin']['csrf'],
  body: json_encode(['data' => ['type' => 'node--json', 'id' => $node->uuid(),
    'attributes' => ['body' => ['value' => $legacyJson, 'format' => 'plain_text']]]]),
  content_type: 'application/vnd.api+json'), 200, 'Authorized JSON:API write reaches entity presave');
$data = json_decode($response['body'], TRUE, 512, JSON_THROW_ON_ERROR);
check(json_decode($data['data']['attributes']['body']['value'], TRUE) === $public,
  'Direct JSON:API writes cannot reintroduce the token');
$node->setNewRevision(TRUE);
$node->setTitle('Public configuration revised')->save();
$migrated = $public;
$migrated['extension']['migrated'] = 'fresh';
$legacy = $migrated;
$legacy['github']['token'] = 'synthetic-private-github-token';
$legacyJson = json_encode($legacy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$database = \Drupal::database();
foreach (['node__body', 'node_revision__body'] as $table) {
  $database->update($table)->fields(['body_value' => $legacyJson])->condition('entity_id', $node->id())->execute();
  for ($i = 0; $i < 105; $i++) {
    $database->insert($table)->fields(['bundle' => 'json', 'deleted' => 0,
      'entity_id' => 10000 + $i, 'revision_id' => 10000 + $i, 'langcode' => $i % 2 ? 'en' : 'fr',
      'delta' => 0, 'body_value' => $legacyJson, 'body_format' => 'plain_text'])->execute();
  }
  $database->insert($table)->fields(['bundle' => 'article', 'deleted' => 0,
    'entity_id' => 20000, 'revision_id' => 20000, 'langcode' => 'en',
    'delta' => 0, 'body_value' => $legacyJson, 'body_format' => 'plain_text'])->execute();
}
$process = proc_open([PHP_BINARY, __DIR__ . '/auth-http-smoke.php', 'public-config-upgrade'],
  [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$result = stream_get_contents($pipes[1]);
$errors = stream_get_contents($pipes[2]);
fclose($pipes[1]); fclose($pipes[2]);
check(proc_close($process) === 0, 'Upgrade runs in a fresh process: ' . $errors);
check(json_decode(trim($result), TRUE, 512, JSON_THROW_ON_ERROR)['batches'] > 2,
  'Upgrade processes current and revision storage in bounded batches');
foreach (['node__body', 'node_revision__body'] as $table) {
  foreach ($database->select($table)->fields($table, ['body_value'])->condition('bundle', 'json')->execute()->fetchCol() as $value) {
    check(!isset(json_decode($value, TRUE)['github']['token']), 'Upgrade removes tokens from ' . $table);
  }
  check($database->select($table)->fields($table, ['body_value'])->condition('bundle', 'article')
    ->condition('entity_id', 20000)->execute()->fetchField() === $legacyJson,
    'Upgrade preserves unrelated content bundles in ' . $table);
}
$response = status(http('GET', $path), 200, 'Anonymous reads the resource after legacy data migration');
$data = json_decode($response['body'], TRUE, 512, JSON_THROW_ON_ERROR);
check(json_decode($data['data']['attributes']['body']['value'], TRUE) === $migrated,
  'Upgrade invalidates resource caches and preserves public fields');
$sandbox = [];
do { xinshi_api_update_10006($sandbox); } while (($sandbox['#finished'] ?? 0) < 1);
check(json_decode($database->select('node__body')->fields('node__body', ['body_value'])
  ->condition('entity_id', $node->id())->execute()->fetchField(), TRUE) === $migrated,
  'Repeated upgrade keeps the same public configuration');
