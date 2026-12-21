<?php

declare(strict_types=1);

namespace Drupal\xinshi_api;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\Core\Logger\LoggerChannelFactory;
use Drupal\xinshi_api\Logger\RedactingLoggerChannelFactory;
use Drupal\xinshi_api\Access\OAuthPermissionCachePolicy;
use Drupal\xinshi_api\Access\OAuthAccessPolicyProcessor;
use Drupal\xinshi_api\Access\OAuthUserRolesAccessPolicy;
use Drupal\xinshi_api\Cache\Context\OAuthAccountCacheContext;
use Drupal\xinshi_api\Cache\Context\OAuthPermissionRolesCacheContext;
use Drupal\xinshi_api\Cache\Context\OAuthScopeReferencesCacheContext;
use Drupal\xinshi_api\Access\OAuthScopeAccessPolicy;
use Drupal\simple_oauth\Access\Oauth2AccessPolicy;
use Drupal\simple_oauth\Oauth2ScopeProvider;
use Drupal\simple_oauth\Oauth2ScopeProviderFactory;
use Drupal\simple_oauth\Cache\Oauth2ScopeCacheContext;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers request-log redaction and optional OAuth permission cache isolation.
 */
final class XinshiApiServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('logger.factory')
      && $container->getDefinition('logger.factory')->getClass() === LoggerChannelFactory::class) {
      $container->getDefinition('logger.factory')->setClass(RedactingLoggerChannelFactory::class);
    }
    if (!$container->hasDefinition('access_policy.simple_oauth')) {
      return;
    }
    $scopeFactory = $container->hasDefinition('simple_oauth.oauth2_scope.provider')
      ? $container->getDefinition('simple_oauth.oauth2_scope.provider')->getFactory() : NULL;
    if ($container->getDefinition('access_policy.simple_oauth')->getClass() === Oauth2AccessPolicy::class
      && is_array($scopeFactory) && count($scopeFactory) === 2
      && $container->hasDefinition('cache_context.oauth2_scopes')
      && $container->getDefinition('cache_context.oauth2_scopes')->getClass() === Oauth2ScopeCacheContext::class
      && $container->hasDefinition('simple_oauth.oauth2_scope.provider.factory')
      && $container->getDefinition('simple_oauth.oauth2_scope.provider.factory')->getClass() === Oauth2ScopeProviderFactory::class
      && $container->getDefinition('simple_oauth.oauth2_scope.provider')->getClass() === Oauth2ScopeProvider::class
      && (string) $scopeFactory[0] === 'simple_oauth.oauth2_scope.provider.factory'
      && $scopeFactory[1] === 'get') {
      $container->getDefinition('access_policy.simple_oauth')->setClass(OAuthScopeAccessPolicy::class)
        ->addArgument(new Reference('config.factory'))
        ->addArgument(new Reference('plugin.manager.scope_provider'));
      $container->register('cache_context.' . OAuthScopeReferencesCacheContext::ID, OAuthScopeReferencesCacheContext::class)
        ->addArgument(new Reference('current_user'))->addTag('cache.context');
    }
    $container->register('cache_context.xinshi_oauth_account', OAuthAccountCacheContext::class)
      ->addArgument(new Reference('current_user'))
      ->addTag('cache.context');
    if ($container->hasDefinition('simple_oauth.access_policy.user_roles')) {
      $container->getDefinition('simple_oauth.access_policy.user_roles')
        ->setClass(OAuthUserRolesAccessPolicy::class);
      $container->register('cache_context.user.xinshi_permission_roles', OAuthPermissionRolesCacheContext::class)
        ->addArgument(new Reference('current_user'))
        ->addTag('cache.context');
    }
    $container->register('xinshi_api.oauth_permission_cache_policy', OAuthPermissionCachePolicy::class)
      ->addTag('access_policy');
    $container->register('xinshi_api.oauth_access_policy_processor', OAuthAccessPolicyProcessor::class)
      ->setDecoratedService('access_policy_processor')
      ->addArgument(new Reference('xinshi_api.oauth_access_policy_processor.inner'))
      ->addArgument(new Reference('current_user'))
      ->addArgument(new Reference('account_switcher'));
  }

}
