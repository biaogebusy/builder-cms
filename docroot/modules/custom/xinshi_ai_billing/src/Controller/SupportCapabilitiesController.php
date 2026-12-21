<?php

declare(strict_types=1);

namespace Drupal\xinshi_ai_billing\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/** Support metadata remains available when new charging and settlement services are disabled. */
final class SupportCapabilitiesController implements ContainerInjectionInterface {

  public function __construct(private readonly AccountProxyInterface $user) {}

  /** {@inheritdoc} */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('current_user'));
  }

  /** The current source identity grants queue access; no financial service is instantiated. */
  public function get(): JsonResponse {
    return new JsonResponse(['uid' => (string) $this->user->id(),
      'review' => $this->user->hasPermission('review ai task compensation')]);
  }

}
