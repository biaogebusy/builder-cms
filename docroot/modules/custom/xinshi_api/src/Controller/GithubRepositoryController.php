<?php

namespace Drupal\xinshi_api\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\xinshi_api\GithubRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/** Serves the same public repository metadata to anonymous and signed-in readers. */
final class GithubRepositoryController extends ControllerBase {

  public function __construct(private readonly GithubRepository $repositories) {}

  /** {@inheritdoc} */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('xinshi_api.github_repository'));
  }

  /** Returns a public star count without requiring or returning credentials. */
  public function repository(string $owner, string $repo): JsonResponse {
    $data = $this->repositories->get($owner, $repo);
    return new JsonResponse($data ?? ['error' => 'Public repository metadata is unavailable.'],
      $data === NULL ? 503 : 200,
      ['Cache-Control' => $data === NULL ? 'no-store' : 'public, max-age=60']);
  }

}
