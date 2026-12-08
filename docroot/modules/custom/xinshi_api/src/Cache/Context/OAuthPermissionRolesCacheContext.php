<?php

declare(strict_types=1);

namespace Drupal\xinshi_api\Cache\Context;

use Drupal\Core\Cache\Context\UserRolesCacheContext;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;

/** Varies permission caches by the roles used by Simple OAuth's permission policy. */
final class OAuthPermissionRolesCacheContext extends UserRolesCacheContext {

  /** {@inheritdoc} */
  public function getContext($role = NULL) {
    $account = $this->user instanceof AccountProxyInterface
      ? $this->user->getAccount() : $this->user;
    if (!$account instanceof TokenAuthUserInterface) {
      return parent::getContext($role);
    }
    // This identifies the policy input; it does not replace the scoped principal.
    $roles = $account->getSubject()->getRoles();
    return $role === NULL ? implode(',', $roles) : (in_array($role, $roles, TRUE) ? 'true' : 'false');
  }

}
