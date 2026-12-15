<?php

declare(strict_types=1);

use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\{Role, User};

// Reuse the guarded installer; only a fresh network-isolated source copy is allowed.
$root = dirname(__DIR__, 3);
require $root . '/docroot/modules/custom/xinshi_chat/tests/install-fixture.php';
\Drupal::service('module_installer')->install(['node', 'entity_share_server']);
NodeType::create(['type' => 'channel_test', 'name' => 'Synthetic channel content'])->save();
Role::create(['id' => 'channel_admin', 'label' => 'Synthetic channel administrator',
  'permissions' => ['administer_channel_entity']])->save();
$admin = User::create(['name' => 'channel_admin', 'status' => 1, 'roles' => ['channel_admin']]);
$admin->save();
\Drupal::currentUser()->setAccount($admin);
$channel = \Drupal::entityTypeManager()->getStorage('channel')->create([
  'id' => 'synthetic_channel', 'label' => 'Synthetic channel',
  'channel_entity_type' => 'node', 'channel_bundle' => 'channel_test',
  'channel_langcode' => 'en', 'channel_maxsize' => 50,
  'access_by_permission' => TRUE, 'authorized_roles' => [], 'authorized_users' => [],
]);
$channel->save();
\Drupal::service('router.builder')->rebuild();

// Rendering operations exercises core's URL generation and reproduces the missing route.
$build = \Drupal::entityTypeManager()->getListBuilder('channel')->render();
$html = (string) \Drupal::service('renderer')->renderInIsolation($build);
$checks = 0;
function check(bool $ok, string $message): void {
  if (!$ok) throw new RuntimeException($message);
  $GLOBALS['checks']++;
  echo 'PASS: ' . $message . PHP_EOL;
}
check(str_contains($html, 'Synthetic channel'), 'Non-empty channel list renders');
check(str_contains($html, '/channel/synthetic_channel/edit'), 'Edit operation remains available');
check(str_contains($html, '/channel/synthetic_channel/delete'), 'Delete operation remains available');
check(str_contains($html, 'Show JSON:API') && str_contains($html, '/jsonapi/node/channel_test'),
  'JSON:API preview remains available');
check(!str_contains($html, 'View Synthetic channel'), 'List does not offer an unavailable entity view');
foreach (['collection' => ['_permission', 'administer_channel_entity'],
  'add_form' => ['_entity_create_access', 'channel'],
  'edit_form' => ['_entity_access', 'channel.update'],
  'delete_form' => ['_entity_access', 'channel.delete']] as $operation => [$requirement, $value]) {
  $route = \Drupal::service('router.route_provider')->getRouteByName('entity.channel.' . $operation);
  check($route->getRequirement($requirement) === $value, 'Existing route access is retained: ' . $operation);
}
$restricted = User::create(['name' => 'channel_restricted', 'status' => 1]);
$restricted->save();
check($channel->access('update', $admin), 'Channel administrator retains update access');
check(!$channel->access('update', $restricted) && !$channel->access('delete', $restricted),
  'User without channel administration permission cannot modify channels');
check((new ReflectionClass(\Darabonba\OpenApi\OpenApiClient::class))->getFileName()
  === $root . '/vendor/alibabacloud/darabonba-openapi/src/OpenApiClient.php',
  'Composer retains the existing OpenAPI client implementation');
check(class_exists(\Drupal\DrupalInstalled::class)
  && str_contains(\Drupal\Core\Site\Settings::getApcuPrefix('channel-test', $root), \Drupal\DrupalInstalled::VERSIONS_HASH),
  'Drupal cache namespaces retain the installed package fingerprint');
echo 'Channel list checks: ' . $checks . PHP_EOL;
