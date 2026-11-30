<?php

declare(strict_types=1);

namespace Drupal\xinshi_knowledge\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\xinshi_knowledge\Service\KnowledgeCatalog;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Read-only frontend catalog using the authenticated host's effective account. */
final class KnowledgeCatalogController extends ControllerBase {

  public function __construct(private readonly KnowledgeCatalog $catalog) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('xinshi_knowledge.catalog'));
  }

  public function listing(Request $request): JsonResponse {
    if (!$this->currentUser()->isAuthenticated() ||
        !$this->currentUser()->hasPermission('view xinshi knowledge')) {
      return $this->respond(['error' => 'access_denied'], 403);
    }
    $params = $request->query->all();
    $before = $params['before'] ?? '0';
    $q = $params['q'] ?? '';
    $scope = $params['scope'] ?? 'all';
    if (!is_string($before) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $before) ||
        !is_string($q) || mb_strlen($q) > 200 || !in_array($scope, ['all', 'personal', 'shared'], TRUE)) {
      return $this->respond(['error' => 'invalid_input'], 400);
    }
    return $this->respond($this->catalog->listing($this->currentUser(), (int) $before, trim($q), $scope));
  }

  public function detail(string $uuid): JsonResponse {
    if (!$this->currentUser()->isAuthenticated() ||
        !$this->currentUser()->hasPermission('view xinshi knowledge')) {
      return $this->respond(['error' => 'access_denied'], 403);
    }
    $item = $this->catalog->detail($uuid, $this->currentUser());
    return $item ? $this->respond($item) : $this->respond(['error' => 'not_found'], 404);
  }

  /** Return private source bytes or a plain-text copy of an accessible body. */
  public function download(string $uuid, string $document): Response {
    $source = $this->catalog->download($uuid, $document, $this->currentUser());
    if (!$source) {
      return $this->respond(['error' => 'not_found'], 404);
    }
    $response = isset($source['uri'])
      ? new BinaryFileResponse($source['uri'], 200, $source['headers'], FALSE)
      : new Response($source['text'], 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    $name = preg_replace('@[\\\\/\x00-\x1f\x7f]@', '_', $source['name']);
    $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', $name, 'document'));
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    return $response;
  }

  /** Return only counts authorized for the effective Cookie or OAuth account. */
  public function summary(): JsonResponse {
    if (!$this->currentUser()->isAuthenticated() ||
        !$this->currentUser()->hasPermission('view xinshi knowledge')) {
      return $this->respond(['error' => 'access_denied'], 403);
    }
    return $this->respond($this->catalog->summary($this->currentUser()));
  }

  private function respond(array $data, int $status = 200): JsonResponse {
    return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
  }

}
