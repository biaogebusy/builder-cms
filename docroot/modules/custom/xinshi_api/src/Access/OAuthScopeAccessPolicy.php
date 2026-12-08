<?php

declare(strict_types=1);

namespace Drupal\xinshi_api\Access;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccessPolicyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\RefinableCalculatedPermissions;
use Drupal\Core\Session\RefinableCalculatedPermissionsInterface;
use Drupal\simple_oauth\Access\Oauth2AccessPolicy;
use Drupal\simple_oauth\Entity\Oauth2ScopeEntityAdapter;
use Drupal\simple_oauth\Oauth2ScopeProviderInterface;
use Drupal\simple_oauth\Plugin\ScopeProvider\DynamicScopeProvider;
use Drupal\simple_oauth\Plugin\ScopeProviderManagerInterface;
use Drupal\xinshi_api\Cache\Context\OAuthScopeReferencesCacheContext;

/** Retains Simple OAuth grants while varying permission caches by entity references. */
final class OAuthScopeAccessPolicy implements AccessPolicyInterface {

  private readonly Oauth2AccessPolicy $inner;
  private readonly bool $useReferences;

  /** Custom providers retain their original scope-name variation. */
  public function __construct(
    Oauth2ScopeProviderInterface $scopeProvider,
    EntityTypeManagerInterface $entityTypeManager,
    ConfigFactoryInterface $configFactory,
    ScopeProviderManagerInterface $scopeProviderManager,
  ) {
    $this->inner = new Oauth2AccessPolicy($scopeProvider, $entityTypeManager);
    $provider = $configFactory->get('simple_oauth.settings')->get('scope_provider') ?? 'dynamic';
    $definition = $provider === 'dynamic' ? $scopeProviderManager->getDefinition('dynamic', FALSE) : NULL;
    $this->useReferences = ($definition['class'] ?? NULL) === DynamicScopeProvider::class
      && ($definition['adapter_class'] ?? NULL) === Oauth2ScopeEntityAdapter::class;
  }

  /** {@inheritdoc} */
  public function applies(string $scope): bool {
    return $this->inner->applies($scope);
  }

  /** {@inheritdoc} */
  public function getPersistentCacheContexts(): array {
    return $this->contexts($this->inner->getPersistentCacheContexts());
  }

  /** {@inheritdoc} */
  public function calculatePermissions(AccountInterface $account, string $scope): RefinableCalculatedPermissionsInterface {
    $result = $this->inner->calculatePermissions($account, $scope);
    // Do not expose the mapper to metadata subsequently added by other callers.
    return $this->useReferences
      ? (new RefinableCalculatedPermissions())->merge($this->project($result)) : $result;
  }

  /** {@inheritdoc} */
  public function alterPermissions(AccountInterface $account, string $scope, RefinableCalculatedPermissionsInterface $result): void {
    if (!$this->useReferences) {
      $this->inner->alterPermissions($account, $scope, $result);
      return;
    }
    // Core only permits adding metadata. Adapt additions from this policy without
    // removing a scope-name dependency already supplied by another policy.
    $projected = $this->project($result);
    $this->inner->alterPermissions($account, $scope, $projected);
    $result->removeItems()->merge($projected);
  }

  /** Keeps the original item, tag and max-age semantics during metadata additions. */
  private function project(RefinableCalculatedPermissionsInterface $input): RefinableCalculatedPermissionsInterface {
    return (new class($this->contexts(...)) extends RefinableCalculatedPermissions {

      /** Applies only the selected policy's context mapping. */
      public function __construct(private readonly \Closure $map) {}

      /** {@inheritdoc} */
      public function addCacheContexts(array $contexts) {
        return parent::addCacheContexts(($this->map)($contexts));
      }

    })->merge($input);
  }

  /** Leaves public and parameterized scope-name contexts with their original owner. */
  private function contexts(array $contexts): array {
    return $this->useReferences ? array_map(
      static fn(string $context): string => $context === 'oauth2_scopes'
        ? OAuthScopeReferencesCacheContext::ID : $context,
      $contexts,
    ) : $contexts;
  }

}
