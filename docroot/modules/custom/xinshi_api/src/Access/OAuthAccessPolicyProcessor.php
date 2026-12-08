<?php

declare(strict_types=1);

namespace Drupal\xinshi_api\Access;

use Drupal\Core\Session\AccessPolicyInterface;
use Drupal\Core\Session\AccessPolicyProcessorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\CalculatedPermissionsInterface;
use Drupal\Core\Utility\FiberResumeType;

/** Preserves OAuth identity when core evaluates current_user cache contexts. */
final class OAuthAccessPolicyProcessor implements AccessPolicyProcessorInterface {

  /** Aligns ambient cache contexts with the requested principal. */
  public function __construct(
    private readonly AccessPolicyProcessorInterface $inner,
    private readonly AccountProxyInterface $currentUser,
    private readonly AccountSwitcherInterface $accountSwitcher,
  ) {}

  /** {@inheritdoc} */
  public function addAccessPolicy(AccessPolicyInterface $access_policy): void {
    $this->inner->addAccessPolicy($access_policy);
  }

  /** {@inheritdoc} */
  public function processAccessPolicies(AccountInterface $account, string $scope = AccessPolicyInterface::SCOPE_DRUPAL): CalculatedPermissionsInterface {
    $account = $account instanceof AccountProxyInterface ? $account->getAccount() : $account;
    // Core switches by UID; Cookie and OAuth principals can share that UID.
    // Keep different-UID handling in the inner processor.
    $switch_account = $account->id() === $this->currentUser->id()
      && $account !== $this->currentUser->getAccount();
    if (!$switch_account) {
      return $this->inner->processAccessPolicies($account, $scope);
    }
    if (!\Fiber::getCurrent()) {
      return $this->processWithAccount($account, $scope);
    }
    // Core's UID check cannot isolate this switch. Drain suspensions before returning
    // to the caller, using the same scheduling rule as the inner processor.
    $fiber = new \Fiber(fn() => $this->processWithAccount($account, $scope));
    $fiber->start();
    while (!$fiber->isTerminated()) {
      if ($fiber->isSuspended()) {
        $resume_type = $fiber->resume();
        if (!$fiber->isTerminated() && $resume_type !== FiberResumeType::Immediate) {
          usleep(500);
        }
      }
    }
    return $fiber->getReturn();
  }

  /** Restores the caller's identity on both successful and failed calculations. */
  private function processWithAccount(AccountInterface $account, string $scope): CalculatedPermissionsInterface {
    $this->accountSwitcher->switchTo($account);
    try {
      return $this->inner->processAccessPolicies($account, $scope);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

}
