<?php

declare(strict_types=1);

namespace Drupal\xinshi_api\Cache\Context;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;

/** Identifies permission inputs without repeatedly loading scope entities. */
final class OAuthScopeReferencesCacheContext implements CacheContextInterface {

  /** Internal permission variation; public scope-name contexts stay unchanged. */
  public const ID = 'xinshi_oauth_scope_references';

  /** Reads the effective principal selected by the permission processor. */
  public function __construct(private readonly AccountProxyInterface $currentUser) {}

  /** {@inheritdoc} */
  public static function getLabel() {
    return new TranslatableMarkup('OAuth scope references for permissions');
  }

  /** {@inheritdoc} */
  public function getContext() {
    $account = $this->currentUser->getAccount();
    if (!$account instanceof TokenAuthUserInterface) {
      return 'none';
    }
    // Read every time so mutations, ordering and missing references remain distinct.
    return hash('sha256', json_encode($account->getToken()->get('scopes')->getValue(), JSON_THROW_ON_ERROR));
  }

  /** {@inheritdoc} */
  public function getCacheableMetadata() {
    $metadata = new CacheableMetadata();
    if ($this->currentUser->getAccount() instanceof TokenAuthUserInterface) {
      $metadata->addCacheTags(['user:' . $this->currentUser->id(), 'oauth2_scope']);
    }
    return $metadata;
  }

}
