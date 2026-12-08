<?php

declare(strict_types=1);

namespace Drupal\xinshi_api\Access;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\RefinableCalculatedPermissionsInterface;
use Drupal\simple_oauth\Access\DecoratedUserRolesAccessPolicy;

/** Uses the parent policy's role source without resolving roles from token scopes. */
final class OAuthUserRolesAccessPolicy extends DecoratedUserRolesAccessPolicy {

  /** {@inheritdoc} */
  public function calculatePermissions(AccountInterface $account, string $scope): RefinableCalculatedPermissionsInterface {
    $permissions = parent::calculatePermissions($account, $scope);
    // Cookie metadata comes from the inner policy; retain it and the declared context.
    $permissions->addCacheContexts($this->getPersistentCacheContexts());
    return $permissions;
  }

  /** {@inheritdoc} */
  public function getPersistentCacheContexts(): array {
    return array_map(
      static fn(string $context): string => $context === 'user.roles'
        ? 'user.xinshi_permission_roles' : $context,
      parent::getPersistentCacheContexts(),
    );
  }

}
