<?php

/**
 * @file
 * JSON type regressions included by the disposable auth-http-smoke.php runner.
 */

use Drupal\node\Entity\Node;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\entity_theme_engine\Entity\EntityWidget;

if (getenv('XINSHI_API_ISOLATED_TEST') !== '1' || !is_file('/.dockerenv') ||
    !isset($accounts, $sessions, $server) ||
    \Drupal::database()->getConnectionOptions()['database'] !== '/tmp/xinshi-api-test/site.sqlite') {
  throw new RuntimeException('Use the disposable auth-http-smoke.php runner only.');
}
// The Builder reader identifies components through the site's full-view widget.
if (!EntityViewMode::load('block_content.full')) {
  EntityViewMode::create(['id' => 'block_content.full', 'targetEntityType' => 'block_content', 'label' => 'Full'])->save();
}
if (!EntityViewDisplay::load('block_content.json.full')) {
  EntityViewDisplay::create(['targetEntityType' => 'block_content', 'bundle' => 'json', 'mode' => 'full', 'status' => TRUE])->save();
}
if (!EntityWidget::load('json_http_component')) {
  EntityWidget::create(['id' => 'json_http_component', 'label' => 'JSON HTTP component',
    'entity_type' => 'block_content', 'bundle' => 'json', 'display' => 'full',
    'template' => '{{ body.value|raw }}'])->save();
}

/** Reloads persisted bodies without flattening JSON objects into PHP arrays. */
function storedJsonBodies(string $id): array {
  $nodes = \Drupal::entityTypeManager()->getStorage('node');
  $blocks = \Drupal::entityTypeManager()->getStorage('block_content');
  $nodes->resetCache([$id]);
  $blocks->resetCache();
  $result = [];
  foreach (Node::load($id)->get('layout_builder__layout')->getSections() as $section) {
    foreach ($section->getComponents() as $component) {
      $block = $blocks->loadRevision($component->get('configuration')['block_revision_id']);
      $result[] = json_decode($block->get('body')->value, FALSE, 512, JSON_THROW_ON_ERROR);
    }
  }
  return $result;
}

/** Counts writes, including revisions, to prove invalid input has no side effects. */
function jsonWriteCounts(): array {
  $counts = [];
  foreach (['node', 'node_revision', 'block_content', 'block_content_revision'] as $table) {
    $counts[$table] = (int) \Drupal::database()->select($table)->countQuery()->execute()->fetchField();
  }
  return $counts;
}

$token = issueToken((string) $accounts['ordinary']['uid']);
$readToken = issueToken((string) $accounts['admin']['uid']);
$jsonJar = $fixture . '/json-author-' . bin2hex(random_bytes(5)) . '.cookies';
status(http('POST', '/user/login?_format=json', $jsonJar, body: json_encode([
  'name' => $accounts['ordinary']['name'], 'pass' => $accounts['ordinary']['password'],
])), 200, 'JSON author starts a fresh Cookie session');
$jsonCsrf = status(http('GET', '/session/token', $jsonJar), 200, 'JSON author fetches CSRF')['body'];
$component = (object) [
  'type' => 'img', 'src' => 'https://example.test/synthetic.png', 'width' => 321,
  'style' => new stdClass(), 'items' => [], 'nullable' => NULL, 'enabled' => FALSE,
  'numericKeys' => (object) ['0' => 'zero', '1' => 'one'],
  'nested' => [(object) ['object' => new stdClass(), 'array' => [], 'text' => '保留文字']],
];
$bodies = [$component, [], new stdClass(), (object) ['type' => 'text', 'body' => 'Legacy string']];
$input = ['title' => 'JSON type round trip', 'body' => array_map(
  fn($body) => ['type' => 'json', 'attributes' => ['body' => $body]], $bodies)];
// Legacy callers can submit the encoded component as a string.
$input['body'][3]['attributes']['body'] = json_encode($bodies[3], JSON_THROW_ON_ERROR);
$created = status(http('POST', '/api/v3/landingPage/builder', bearer: $token,
  body: json_encode($input, JSON_THROW_ON_ERROR)), 200, 'Author creates mixed JSON component bodies');
$id = (string) json_decode($created['body'], TRUE, 512, JSON_THROW_ON_ERROR)['data']['nid'];
check(json_encode(storedJsonBodies($id)) === json_encode($bodies),
  'Storage preserves empty objects, arrays, numeric object keys, null and legacy strings');

foreach (['Bearer' => ['bearer' => $readToken], 'Cookie' => ['jar' => $admin['jar']]] as $label => $auth) {
  $read = json_decode(status(http('GET', '/api/v3/landingPage/json/' . $id, ...$auth),
    200, $label . ' reads the stored component JSON')['body'], FALSE, 512, JSON_THROW_ON_ERROR);
  check(count($read->body) === count($bodies), $label . ' fixture reader can view all components');
  check(json_encode(array_map(fn($row) => $row->attributes->body, $read->body)) === json_encode($bodies),
    $label . ' builder read preserves every JSON type');
}
$input['vid'] = $read->vid;
$input['body'][0]['uuid'] = $read->body[0]->uuid;
$component->style = (object) ['borderRadius' => '12px'];
$component->width = 322;
status(http('PATCH', '/api/v3/landingPage/update/' . $id,
  jar: $jsonJar, csrf: $jsonCsrf, body: json_encode($input, JSON_THROW_ON_ERROR)),
  200, 'Cookie with CSRF updates an existing component');
check(json_encode(storedJsonBodies($id)) === json_encode($bodies), 'Update preserves JSON values and types');
$read = json_decode(status(http('GET', '/api/v3/landingPage/json/' . $id, bearer: $readToken),
  200, 'Reader rereads the updated page')['body'], FALSE, 512, JSON_THROW_ON_ERROR);
check($read->body[0]->uuid === $input['body'][0]['uuid'] && $read->vid !== $input['vid'],
  'Update retains the shared component UUID and advances the page revision');
$input['vid'] = $read->vid;
$component->style = new stdClass();
status(http('PATCH', '/api/v3/landingPage/update/' . $id, bearer: $token,
  body: json_encode($input, JSON_THROW_ON_ERROR)), 200, 'Bearer clears the existing image style');
check(json_encode(storedJsonBodies($id)) === json_encode($bodies), 'Cleared style is stored as an object');
$read = json_decode(status(http('GET', '/api/v3/landingPage/json/' . $id, bearer: $readToken),
  200, 'Reader rereads the cleared style')['body'], FALSE, 512, JSON_THROW_ON_ERROR);
check($read->body[0]->attributes->body->style instanceof stdClass &&
  count(get_object_vars($read->body[0]->attributes->body->style)) === 0,
  'Builder read returns the cleared style as an empty object');
$revision = json_decode(status(http('GET', '/api/v3/landingPage/revisions/' . $id . '/' . $read->vid,
  bearer: $readToken), 200, 'Reader reads the current revision')['body'], FALSE, 512, JSON_THROW_ON_ERROR);
check(json_encode(array_map(fn($row) => $row->attributes->body, $revision->body)) === json_encode($bodies),
  'Revision read preserves the same component JSON types');

$before = jsonWriteCounts();
foreach (['[]', '{', '{"title":"Bad","body":{"0":{"attributes":{"body":{}}}}}',
  '{"title":"Bad","body":[{"attributes":{"body":null}}]}',
  '{"title":"Bad","body":[{"uuid":{},"attributes":{"body":{}}}]}'] as $invalid) {
  status(http('POST', '/api/v3/landingPage/builder', bearer: $token, body: $invalid),
    422, 'Malformed write envelope is refused');
}
status(http('PATCH', '/api/v3/landingPage/update/' . $id, bearer: $token,
  body: json_encode($input, JSON_THROW_ON_ERROR)), 409, 'Old revision remains a conflict');
check(jsonWriteCounts() === $before && json_encode(storedJsonBodies($id)) === json_encode($bodies),
  'Invalid envelopes and revision conflict leave stored content and entity counts unchanged');
echo "Isolated JSON component HTTP checks passed.\n";
