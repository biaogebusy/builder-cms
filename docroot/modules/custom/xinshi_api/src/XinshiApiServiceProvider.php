<?php

declare(strict_types=1);

namespace Drupal\xinshi_api;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\xinshi_api\Access\OAuthPermissionCachePolicy;
use Drupal\xinshi_api\Access\OAuthAccessPolicyProcessor;
use Drupal\xinshi_api\Access\OAuthUserRolesAccessPolicy;
use Drupal\xinshi_api\Cache\Context\OAuthAccountCacheContext;
use Drupal\xinshi_api\Cache\Context\OAuthPermissionRolesCacheContext;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers permission cache isolation when Simple OAuth is enabled.
 */
final class XinshiApiServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if (!$container->hasDefinition('access_policy.simple_oauth')) {
      return;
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
