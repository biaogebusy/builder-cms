<?php

/**
 * @file
 * Component catalogue JSON regressions for the isolated auth-http-smoke.php runner.
 */

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;

if (getenv('XINSHI_API_ISOLATED_TEST') !== '1' || !is_file('/.dockerenv') ||
    !isset($accounts, $sessions, $server) ||
    \Drupal::database()->getConnectionOptions()['database'] !== '/tmp/xinshi-api-test/site.sqlite') {
  throw new RuntimeException('Use the disposable auth-http-smoke.php runner only.');
}

if (!NodeType::load('component')) {
  NodeType::create(['type' => 'component', 'name' => 'Component'])->save();
}
if (!Vocabulary::load('component_type')) {
  Vocabulary::create(['vid' => 'component_type', 'name' => 'Component types'])->save();
}
foreach ([
  ['node', 'component', 'body', 'text_long', []],
  ['node', 'component', 'icon', 'string', []],
  ['node', 'component', 'mark', 'string', []],
  ['node', 'component', 'category', 'entity_reference', ['target_type' => 'taxonomy_term']],
  ['taxonomy_term', 'component_type', 'icon', 'string', []],
] as [$entity, $bundle, $field, $type, $settings]) {
  if (!FieldStorageConfig::loadByName($entity, $field)) {
    FieldStorageConfig::create(['entity_type' => $entity, 'field_name' => $field,
      'type' => $type, 'settings' => $settings])->save();
  }
  if (!FieldConfig::loadByName($entity, $bundle, $field)) {
    FieldConfig::create(['entity_type' => $entity, 'bundle' => $bundle,
      'field_name' => $field, 'label' => $field])->save();
  }
}
$termStorage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
$rootTerms = $termStorage->loadByProperties(['vid' => 'component_type', 'name' => 'Widget']);
$rootTerm = reset($rootTerms) ?: Term::create(['vid' => 'component_type', 'name' => 'Widget']);
$rootTerm->save();
$childTerms = $termStorage->loadByProperties(['vid' => 'component_type', 'name' => 'JSON fixture']);
$childTerm = reset($childTerms) ?: Term::create(['vid' => 'component_type', 'name' => 'JSON fixture',
  'parent' => [['target_id' => $rootTerm->id()]]]);
$childTerm->save();

// Keep repeated runs confined to this runner's own nodes in the disposable database.
$nodeStorage = \Drupal::entityTypeManager()->getStorage('node');
$previous = $nodeStorage->getQuery()->accessCheck(FALSE)->condition('type', 'component')
  ->condition('title', 'Isolated library JSON %', 'LIKE')->execute();
$nodeStorage->delete($nodeStorage->loadMultiple($previous));
$component = (object) [
  'type' => 'chart', 'yAxis' => new stdClass(), 'style' => new stdClass(), 'series' => [],
  'numericKeys' => (object) ['0' => 'zero', '1' => 'one'],
  'nested' => [(object) ['object' => new stdClass(), 'array' => [], 'nullable' => NULL]],
  'enabled' => FALSE, 'title' => '保留文字',
];
$expected = [];
foreach ([$component, [(object) ['type' => 'text', 'body' => 'Legacy array'], new stdClass(), []],
  new stdClass(), [], NULL, FALSE, 0, '0', ''] as $index => $body) {
  $node = Node::create(['type' => 'component', 'title' => 'Isolated library JSON ' . $index,
    'uid' => $accounts['admin']['uid'], 'status' => TRUE,
    'body' => ['value' => json_encode($body, JSON_THROW_ON_ERROR), 'format' => 'json'],
    'category' => [['target_id' => $childTerm->id()]]]);
  $node->save();
  if ($index < 2) {
    $expected[$node->uuid()] = $body;
  }
}
foreach (['invalid', 'unpublished', 'uncategorized'] as $kind) {
  $node = Node::create(['type' => 'component', 'title' => 'Isolated library JSON ' . $kind,
    'uid' => $accounts['admin']['uid'], 'status' => $kind !== 'unpublished',
    'body' => ['value' => $kind === 'invalid' ? '{invalid' : json_encode($component), 'format' => 'json'],
    'category' => $kind === 'uncategorized' ? [] : [['target_id' => $childTerm->id()]]]);
  $node->save();
}
$beforeCounts = jsonWriteCounts();
$libraryToken = issueToken((string) $accounts['admin']['uid']);
foreach (['Bearer' => ['bearer' => $libraryToken], 'Cookie' => ['jar' => $sessions['admin']['jar']]] as $label => $auth) {
  $response = status(http('GET', '/api/v3/node/component', ...$auth), 200,
    $label . ' reads the component catalogue through real HTTP');
  $feed = json_decode($response['body'], FALSE, 512, JSON_THROW_ON_ERROR);
  check(count($feed) === 1 && count($feed[0]->elements) === 1,
    $label . ' keeps the component category hierarchy');
  $rows = $feed[0]->elements[0]->child;
  check(count($rows) === count($expected),
    $label . ' excludes empty, invalid, unpublished and uncategorized components');
  foreach ($rows as $row) {
    check(isset($expected[$row->uuid]), $label . ' keeps the component UUID');
    check(json_encode($row->content) === json_encode($expected[$row->uuid]),
      $label . ' preserves component objects, arrays and numeric object keys');
  }
  check(jsonWriteCounts() === $beforeCounts, $label . ' catalogue reads do not write entities');
}
