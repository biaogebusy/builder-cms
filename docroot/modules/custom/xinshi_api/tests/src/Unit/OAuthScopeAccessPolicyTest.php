<?php

declare(strict_types=1);

namespace Drupal\Tests\xinshi_api\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxy;
use Drupal\Core\Session\CalculatedPermissionsItem;
use Drupal\Core\Session\RefinableCalculatedPermissions;
use Drupal\simple_oauth\Access\Oauth2AccessPolicy;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;
use Drupal\simple_oauth\Cache\Oauth2ScopeCacheContext;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Entity\Oauth2ScopeEntityAdapter;
use Drupal\simple_oauth\Entity\Oauth2TokenInterface;
use Drupal\simple_oauth\Oauth2ScopeProvider;
use Drupal\simple_oauth\Oauth2ScopeProviderFactory;
use Drupal\simple_oauth\Oauth2ScopeProviderInterface;
use Drupal\simple_oauth\Plugin\Field\FieldType\Oauth2ScopeReferenceItemListInterface;
use Drupal\simple_oauth\Plugin\ScopeProvider\DynamicScopeProvider;
use Drupal\simple_oauth\Plugin\ScopeProviderManagerInterface;
use Drupal\user\UserInterface;
use Drupal\xinshi_api\Access\OAuthScopeAccessPolicy;
use Drupal\xinshi_api\Cache\Context\OAuthScopeReferencesCacheContext;
use Drupal\xinshi_api\XinshiApiServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** Compares original permission results and the selected cache isolation boundary. */
final class OAuthScopeAccessPolicyTest extends TestCase {

  #[DataProvider('providers')]
  public function testCustomProvidersKeepOriginalContexts(?string $provider, array $definition, bool $selected): void {
    $policy = $this->policy($provider, $definition);
    $this->assertSame([$selected ? OAuthScopeReferencesCacheContext::ID : 'oauth2_scopes'], $policy->getPersistentCacheContexts());
  }

  public static function providers(): array {
    $default = ['class' => DynamicScopeProvider::class, 'adapter_class' => Oauth2ScopeEntityAdapter::class];
    return [
      [NULL, $default, TRUE], ['dynamic', $default, TRUE], ['custom', [], FALSE],
      ['dynamic', ['class' => 'CustomProvider', 'adapter_class' => Oauth2ScopeEntityAdapter::class], FALSE],
      ['dynamic', ['class' => DynamicScopeProvider::class, 'adapter_class' => 'CustomAdapter'], FALSE],
      ['dynamic', [], FALSE],
    ];
  }

  #[DataProvider('principals')]
  public function testOriginalItemsAndMetadataArePreserved(bool $consumer, bool $admin, bool $otherDependency): void {
    $scope = $this->createMock(Oauth2Scope::class);
    $scope->method('getCacheContexts')->willReturn(['oauth2_scopes:read']);
    $scope->method('getCacheTags')->willReturn(['config:synthetic.scope']);
    $scope->method('getCacheMaxAge')->willReturn(60);
    $scopes = $this->createMock(Oauth2ScopeReferenceItemListInterface::class);
    $scopes->method('getScopes')->willReturn([$scope]);
    $authUser = $this->createMock(\Drupal\Core\Field\FieldItemListInterface::class);
    $authUser->method('isEmpty')->willReturn($consumer);
    $token = $this->createMock(Oauth2TokenInterface::class);
    $token->method('get')->willReturnMap([['scopes', $scopes], ['auth_user_id', $authUser]]);
    $account = $this->createMock(TokenAuthUserInterface::class);
    $account->method('getToken')->willReturn($token);
    $source = $this->createMock(Oauth2ScopeProviderInterface::class);
    $source->method('getPermissions')->with($scope)->willReturn(['read', 'other']);
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $original = new Oauth2AccessPolicy($source, $entities);
    $selected = $this->policy(source: $source, entities: $entities);
    $before = $original->calculatePermissions($account, 'drupal');
    $after = $selected->calculatePermissions($account, 'drupal');
    $this->assertSame($before->getItems(), $after->getItems());
    foreach ([$before, $after] as $result) {
      $result->addItem(new CalculatedPermissionsItem(['read', 'private'], $admin));
      $result->addItem(new CalculatedPermissionsItem(['other', 'private'], FALSE, 'secondary', 7));
      $result->addCacheTags(['synthetic:input'])->mergeCacheMaxAge(120);
      if ($otherDependency) $result->addCacheContexts(['oauth2_scopes']);
    }
    $original->alterPermissions($account, 'drupal', $before);
    $selected->alterPermissions($account, 'drupal', $after);
    $this->assertEquals($before->getItems(), $after->getItems());
    $this->assertSame($before->getCacheTags(), $after->getCacheTags());
    $this->assertSame($before->getCacheMaxAge(), $after->getCacheMaxAge());
    $this->assertContains(OAuthScopeReferencesCacheContext::ID, $after->getCacheContexts());
    $this->assertContains('oauth2_scopes:read', $after->getCacheContexts());
    $this->assertSame($otherDependency, in_array('oauth2_scopes', $after->getCacheContexts(), TRUE));
    $this->assertTrue($selected->applies('another_scope'));
  }

  public static function principals(): array {
    return [[FALSE, FALSE, FALSE], [TRUE, FALSE, FALSE], [FALSE, TRUE, FALSE], [FALSE, FALSE, TRUE]];
  }

  public function testReferenceMutationsDoNotLoadScopesOrChangePublicNames(): void {
    $values = [['scope_id' => 'alpha'], ['scope_id' => 'beta']];
    $scope = $this->createMock(Oauth2Scope::class);
    $scope->method('getName')->willReturn('Public Scope');
    $field = $this->createMock(Oauth2ScopeReferenceItemListInterface::class);
    $field->method('getValue')->willReturnCallback(static function () use (&$values) { return $values; });
    $field->expects($this->once())->method('getScopes')->willReturn([$scope]);
    $token = $this->createMock(Oauth2TokenInterface::class);
    $token->method('get')->with('scopes')->willReturn($field);
    $account = $this->createMock(TokenAuthUserInterface::class);
    $account->method('getToken')->willReturn($token);
    $account->method('id')->willReturn('25');
    $current = new AccountProxy(new EventDispatcher());
    $current->setAccount($account);
    $context = new OAuthScopeReferencesCacheContext($current);
    $seen = [];
    foreach ([$values, array_reverse($values), [['scope_id' => 'alpha']], [['scope_id' => 'missing']], []] as $references) {
      $values = $references;
      $seen[] = $context->getContext();
    }
    $this->assertCount(5, array_unique($seen));
    $this->assertSame(['user:25', 'oauth2_scope'], $context->getCacheableMetadata()->getCacheTags());
    $this->assertSame('Public Scope', (new Oauth2ScopeCacheContext($current))->getContext());
    $current->setAccount($this->createMock(UserInterface::class));
    $this->assertSame('none', $context->getContext());
    $this->assertSame([], $context->getCacheableMetadata()->getCacheTags());
  }

  public function testOnlyDefaultFactoryAssemblyIsChanged(): void {
    $container = new ContainerBuilder();
    $container->register('access_policy.simple_oauth', Oauth2AccessPolicy::class)
      ->setArguments([new Reference('provider'), new Reference('entities')]);
    $container->register('cache_context.oauth2_scopes', Oauth2ScopeCacheContext::class);
    $container->register('simple_oauth.oauth2_scope.provider.factory', Oauth2ScopeProviderFactory::class);
    $container->register('simple_oauth.oauth2_scope.provider', Oauth2ScopeProvider::class)
      ->setFactory([new Reference('simple_oauth.oauth2_scope.provider.factory'), 'get']);
    (new XinshiApiServiceProvider())->alter($container);
    $this->assertSame(OAuthScopeAccessPolicy::class, $container->getDefinition('access_policy.simple_oauth')->getClass());
    $this->assertCount(4, $container->getDefinition('access_policy.simple_oauth')->getArguments());
    $this->assertTrue($container->hasDefinition('cache_context.' . OAuthScopeReferencesCacheContext::ID));
    $container = new ContainerBuilder();
    $container->register('access_policy.simple_oauth', Oauth2AccessPolicy::class);
    $container->register('simple_oauth.oauth2_scope.provider.factory', 'CustomFactory');
    (new XinshiApiServiceProvider())->alter($container);
    $this->assertSame(Oauth2AccessPolicy::class, $container->getDefinition('access_policy.simple_oauth')->getClass());
    $this->assertFalse($container->hasDefinition('cache_context.' . OAuthScopeReferencesCacheContext::ID));
  }

  public function testCustomScopeContextIsNotBypassed(): void {
    $container = new ContainerBuilder();
    $container->register('access_policy.simple_oauth', Oauth2AccessPolicy::class);
    $container->register('cache_context.oauth2_scopes', 'CustomContext');
    $container->register('simple_oauth.oauth2_scope.provider.factory', Oauth2ScopeProviderFactory::class);
    $container->register('simple_oauth.oauth2_scope.provider', Oauth2ScopeProvider::class)
      ->setFactory([new Reference('simple_oauth.oauth2_scope.provider.factory'), 'get']);
    (new XinshiApiServiceProvider())->alter($container);
    $this->assertSame(Oauth2AccessPolicy::class, $container->getDefinition('access_policy.simple_oauth')->getClass());
    $this->assertFalse($container->hasDefinition('cache_context.' . OAuthScopeReferencesCacheContext::ID));
  }

  private function policy(?string $provider = 'dynamic', ?array $definition = NULL, ?Oauth2ScopeProviderInterface $source = NULL, ?EntityTypeManagerInterface $entities = NULL): OAuthScopeAccessPolicy {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('scope_provider')->willReturn($provider);
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->with('simple_oauth.settings')->willReturn($config);
    $manager = $this->createMock(ScopeProviderManagerInterface::class);
    $manager->method('getDefinition')->willReturn($definition ?? ['class' => DynamicScopeProvider::class, 'adapter_class' => Oauth2ScopeEntityAdapter::class]);
    return new OAuthScopeAccessPolicy($source ?? $this->createMock(Oauth2ScopeProviderInterface::class), $entities ?? $this->createMock(EntityTypeManagerInterface::class), $factory, $manager);
  }

}
