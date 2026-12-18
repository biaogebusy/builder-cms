<?php

namespace Drupal\Tests\xinshi_api\Unit;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\ContentEntityType;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\UserSession;
use Drupal\jsonapi\JsonApiFilter;
use Drupal\user\UserAccessControlHandler;
use Drupal\user\UserInterface;
use Drupal\xinshi_api\Routing\RouteSubscriber;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks profile privacy through the real core access-handler hook pipeline.
 */
final class UserProfileAccessTest extends TestCase {

  public static function setUpBeforeClass(): void {
    require_once dirname(__DIR__, 3) . '/xinshi_api.module';
  }

  public function testUserReadRoutesRequireLoginWithoutChangingPublicContentOrRegistration(): void {
    $routes = new RouteCollection();
    foreach (['collection', 'individual', 'relationship'] as $suffix) {
      $routes->add('jsonapi.user--user.' . $suffix,
        new Route('/users/' . $suffix, ['resource_type' => 'user--user'], ['_access' => 'TRUE'], [], '', [], ['GET']));
    }
    $routes->add('jsonapi.node--page.collection', new Route('/pages', ['resource_type' => 'node--page'], [], [], '', [], ['GET']));
    $routes->add('jsonapi.user--user.collection.post', new Route('/users', ['resource_type' => 'user--user'], ['_entity_create_access' => 'user'], [], '', [], ['POST']));
    $subscriber = new class extends RouteSubscriber {
      public function apply(RouteCollection $routes): void {
        $this->alterRoutes($routes);
      }
    };
    $subscriber->apply($routes);
    foreach (['collection', 'individual', 'relationship'] as $suffix) {
      $this->assertSame('TRUE', $routes->get('jsonapi.user--user.' . $suffix)->getRequirement('_user_is_logged_in'));
      $this->assertSame('TRUE', $routes->get('jsonapi.user--user.' . $suffix)->getRequirement('_access'));
    }
    $this->assertNull($routes->get('jsonapi.node--page.collection')->getRequirement('_user_is_logged_in'));
    $this->assertNull($routes->get('jsonapi.user--user.collection.post')->getRequirement('_user_is_logged_in'));
    $this->assertSame('user', $routes->get('jsonapi.user--user.collection.post')->getRequirement('_entity_create_access'));
  }

  private function account(int $uid, array $permissions): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    $account->method('isAnonymous')->willReturn($uid === 0);
    $account->method('isAuthenticated')->willReturn($uid !== 0);
    $account->method('hasPermission')->willReturnCallback(static fn(string $permission): bool => in_array($permission, $permissions, TRUE));
    return $account;
  }

  public static function accessCases(): array {
    return [
      'anonymous profile despite old permission' => [0, ['access user profiles'], 'view', FALSE],
      'anonymous linked label despite old permission' => [0, ['access user profiles'], 'view linked label', FALSE],
      'public author label' => [0, ['access user profiles'], 'view label', TRUE],
      'own profile without broad permission' => [2, [], 'view', TRUE],
      'existing authenticated profile permission' => [3, ['access user profiles'], 'view', TRUE],
      'administrator profile' => [1, ['administer users'], 'view', TRUE],
      'anonymous update remains denied' => [0, [], 'update', FALSE],
      'own update' => [2, [], 'update', TRUE],
      'administrator update' => [1, ['administer users'], 'update', TRUE],
    ];
  }

  #[DataProvider('accessCases')]
  public function testCoreAccessPipeline(int $uid, array $permissions, string $operation, bool $allowed): void {
    $account = $this->account($uid, $permissions);
    $result = $this->handler()->access($this->entity(), $operation, $account, TRUE);
    $this->assertSame($allowed, $result->isAllowed());
    if ($uid === 0 && in_array($operation, ['view', 'view linked label'], TRUE)) {
      $this->assertTrue($result->isForbidden());
      $this->assertContains('user.roles:authenticated', $result->getCacheContexts());
    }
  }

  private function entity(): UserInterface {
    $entity = $this->createMock(UserInterface::class);
    $entity->method('id')->willReturn(2);
    $entity->method('uuid')->willReturn('00000000-0000-4000-8000-000000000002');
    $entity->method('getEntityTypeId')->willReturn('user');
    $entity->method('isAnonymous')->willReturn(FALSE);
    $entity->method('isActive')->willReturn(TRUE);
    $entity->method('getCacheContexts')->willReturn([]);
    $entity->method('getCacheTags')->willReturn([]);
    $entity->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $entity->method('language')->willReturn($language);
    return $entity;
  }

  private function handler(): UserAccessControlHandler {
    $modules = $this->createMock(ModuleHandlerInterface::class);
    $modules->method('invokeAll')->willReturnCallback(static function (string $hook, array $arguments): array {
      if ($hook !== 'entity_access') {
        return [];
      }
      $result = xinshi_api_entity_access(...$arguments);
      return $result instanceof AccessResultInterface ? [$result] : [];
    });
    $modules->method('invokeAllWith')->willReturnCallback(static function (string $hook, callable $callback): void {
      if ($hook === 'entity_field_access') {
        $callback('xinshi_api_entity_field_access', 'xinshi_api');
      }
    });
    $handler = new UserAccessControlHandler(new ContentEntityType(['id' => 'user']));
    $handler->setModuleHandler($modules);
    return $handler;
  }

  public static function fieldCases(): array {
    return [
      'other phone' => [3, [], 'phone_number', '13000000001', FALSE],
      'own phone' => [2, [], 'phone_number', '13000000001', TRUE],
      'administrator phone' => [1, ['administer users'], 'phone_number', '13000000001', TRUE],
      'other external identity' => [3, [], 'field_linux_do_id', 'synthetic-id', FALSE],
      'other notification preferences' => [3, [], 'notifiers', 'synthetic-preferences', FALSE],
      'other phone username' => [3, [], 'name', '13000000001', FALSE],
      'own phone username' => [2, [], 'name', '13000000001', TRUE],
      'public ordinary username' => [3, [], 'name', 'synthetic-author', TRUE],
      'public nickname' => [3, [], 'full_name', 'Synthetic author', TRUE],
      'phone as nickname' => [3, [], 'full_name', '13000000001', FALSE],
    ];
  }

  #[DataProvider('fieldCases')]
  public function testPrivateFieldsUseCoreAccessPipeline(int $uid, array $permissions, string $field, string $value, bool $allowed): void {
    $definition = $this->field($field);
    $items = $this->createMock(FieldItemList::class);
    $items->method('getEntity')->willReturn($this->entity());
    $items->method('getString')->willReturn($value);
    $items->method('defaultAccess')->willReturn(\Drupal\Core\Access\AccessResult::allowed());
    $result = $this->handler()->fieldAccess('view', $definition, $this->account($uid, $permissions), $items, TRUE);
    $this->assertSame($allowed, $result->isAllowed());
    if (!$allowed) {
      $this->assertContains('user', $result->getCacheContexts());
    }
  }

  public function testPrivateNameFilteringWithoutAnEntityIsDenied(): void {
    $definition = $this->field('name');
    $result = $this->handler()->fieldAccess('view', $definition, $this->account(3, ['access user profiles']), NULL, TRUE);
    $this->assertTrue($result->isForbidden());
  }

  private function field(string $name): FieldDefinitionInterface {
    $field = $this->createMock(FieldDefinitionInterface::class);
    $field->method('getName')->willReturn($name);
    $field->method('getTargetEntityTypeId')->willReturn('user');
    return $field;
  }

  public static function displayNames(): array {
    return [['13000000001', '130****0001'], ['Synthetic author', 'Synthetic author'], ['', '']];
  }

  #[DataProvider('displayNames')]
  public function testPublicDisplayName(string $name, string $expected): void {
    $this->assertTrue(function_exists('xinshi_api_user_format_name_alter'));
    xinshi_api_user_format_name_alter($name, $this->entity());
    $this->assertSame($expected, $name);
  }

  public function testSessionAccountDisplayName(): void {
    $name = '13000000001';
    xinshi_api_user_format_name_alter($name, new UserSession(['uid' => 2, 'name' => $name]));
    $this->assertSame('130****0001', $name);
  }

  public static function filterAccounts(): array {
    return ['anonymous' => [0], 'authenticated' => [2], 'administrator' => [1]];
  }

  #[DataProvider('filterAccounts')]
  public function testUserFilterSubsets(int $uid): void {
    $this->assertTrue(function_exists('xinshi_api_jsonapi_user_filter_access'));
    $results = xinshi_api_jsonapi_user_filter_access(new ContentEntityType(['id' => 'user']), $this->account($uid, ['access user profiles']));
    if ($uid !== 0) {
      $this->assertSame([], $results);
      return;
    }
    foreach ([JsonApiFilter::AMONG_ALL, JsonApiFilter::AMONG_PUBLISHED, JsonApiFilter::AMONG_ENABLED, JsonApiFilter::AMONG_OWN] as $subset) {
      $this->assertTrue($results[$subset]->isForbidden());
      $this->assertContains('user.roles:authenticated', $results[$subset]->getCacheContexts());
    }
  }

}
