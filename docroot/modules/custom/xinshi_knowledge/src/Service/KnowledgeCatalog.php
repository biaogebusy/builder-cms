<?php

declare(strict_types=1);

namespace Drupal\xinshi_knowledge\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\xinshi_knowledge\Knowledge;

/** Catalog and source downloads, independent of extraction completion and search indexing. */
final class KnowledgeCatalog {

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly AttachmentExtraction $extraction,
    private readonly ModuleHandlerInterface $modules,
    private readonly Connection $database,
  ) {}

  /** Read candidates in batches and return a cursor for the same filters. */
  public function listing(AccountInterface $account, int $before = 0, string $q = '', string $scope = 'all'): array {
    $storage = $this->entities->getStorage('node');
    $query = $storage->getQuery()->accessCheck(TRUE)->condition('type', Knowledge::NODE)
      ->addMetaData('account', $account)
      ->sort('nid', 'DESC')->range(0, 21);
    if ($q !== '') {
      $query->condition($query->orConditionGroup()->condition('title', $q, 'CONTAINS')
        ->condition(Knowledge::ATTACHMENTS . '.entity:media.name', $q, 'CONTAINS'));
    }
    if ($scope !== 'all') {
      if ($this->modules->moduleExists('xinshi_knowledge_sync')) {
        $shared = $this->database->select('xinshi_knowledge_sync_document', 'shared')->fields('shared', ['nid']);
        $query->condition('nid', $shared, $scope === 'shared' ? 'IN' : 'NOT IN');
      }
      elseif ($scope === 'shared') {
        return ['items' => [], 'next' => NULL];
      }
    }
    $items = [];
    $lastMatch = NULL;
    do {
      $batch = clone $query;
      if ($before > 0) {
        $batch->condition('nid', $before, '<');
      }
      $ids = array_values($batch->execute());
      $page = array_slice($ids, 0, 20);
      foreach ($storage->loadMultiple($page) as $node) {
        $row = $this->describe($node, $account);
        if (!$row || ($q !== '' && !array_any([$row['title'], ...array_column($row['attachments'], 'name')],
            static fn(string $name): bool => mb_stripos($name, $q) !== FALSE))) {
          continue;
        }
        // Only visible matches can establish that a filtered page has a successor.
        if (count($items) === 20) {
          return ['items' => $items, 'next' => $lastMatch];
        }
        $items[] = $row;
        $lastMatch = (int) $node->id();
      }
      $before = count($ids) > 20 ? (int) end($page) : NULL;
    } while ($before !== NULL && ($q !== '' || $scope !== 'all'));
    return ['items' => $items, 'next' => $before];
  }

  /** Count the complete accessible catalog with the same entity and field checks as its rows. */
  public function summary(AccountInterface $account): array {
    $summary = ['entries' => 0, 'personal' => 0, 'shared' => 0, 'files' => 0,
      'pending' => 0, 'failed' => 0, 'ready' => 0,
      'scope' => $account->hasPermission('bypass node access') ? 'all' : 'accessible'];
    $seen = [];
    $before = 0;
    do {
      // Reuse bounded catalog pages so counts cannot bypass a row or attachment denial.
      $page = $this->listing($account, $before);
      foreach ($page['items'] as $entry) {
        $summary['entries']++;
        $summary[$entry['shared'] ? 'shared' : 'personal']++;
        foreach ($entry['attachments'] as $file) {
          if (isset($seen[$file['id']])) {
            continue;
          }
          $seen[$file['id']] = TRUE;
          $summary['files']++;
          $summary[in_array($file['status'], ['pending', 'processing'], TRUE) ? 'pending' : $file['status']]++;
        }
      }
      $before = $page['next'];
    } while ($before !== NULL);
    return $summary;
  }

  /** Resolve only default revisions; a UUID is never an access grant. */
  public function detail(string $uuid, AccountInterface $account): ?array {
    $node = $this->findNode($uuid);
    return $node ? $this->describe($node, $account) : NULL;
  }

  /** Resolve the requested source only after rechecking its parent and fields. */
  public function download(string $uuid, string $document, AccountInterface $account): ?array {
    $node = $this->findNode($uuid);
    if (!$node || !$this->visibleNode($node, $account)) {
      return NULL;
    }
    if ($document === 'body') {
      if (!$this->hasBody($node, $account)) {
        return NULL;
      }
      return ['name' => $node->label() . '.txt',
        'text' => DocumentRepository::bodyText((string) $node->get('body')->processed)];
    }
    $references = $node->get(Knowledge::ATTACHMENTS);
    if (!$references->access('view', $account)) {
      return NULL;
    }
    foreach ($references->referencedEntities() as $media) {
      if (!$media instanceof MediaInterface || $media->uuid() !== $document || !$this->visibleMedia($media, $account)) {
        continue;
      }
      $file = $this->extraction->file($media);
      if ($file && ($headers = $this->downloadHeaders($file, $account)) &&
          is_file($file->getFileUri()) && is_readable($file->getFileUri())) {
        return ['name' => $this->filename($media, $file), 'uri' => $file->getFileUri(), 'headers' => $headers];
      }
    }
    return NULL;
  }

  private function findNode(string $uuid): ?NodeInterface {
    $nodes = $this->entities->getStorage('node')->loadByProperties([
      'type' => Knowledge::NODE, 'uuid' => $uuid,
    ]);
    $node = reset($nodes);
    return $node instanceof NodeInterface ? $node : NULL;
  }

  private function visibleNode(NodeInterface $node, AccountInterface $account): bool {
    return $account->isAuthenticated() && $account->hasPermission('view xinshi knowledge') &&
      $node->isDefaultRevision() && $node->access('view', $account) && $node->get('title')->access('view', $account);
  }

  private function hasBody(NodeInterface $node, AccountInterface $account): bool {
    return $node->get('body')->access('view', $account) && (string) $node->get('body')->value !== '';
  }

  private function visibleMedia(MediaInterface $media, AccountInterface $account): bool {
    return $media->bundle() === Knowledge::MEDIA && $media->access('view', $account) &&
      $media->get('name')->access('view', $account) && $media->get(Knowledge::FILE)->access('view', $account);
  }

  private function downloadHeaders(FileInterface $file, AccountInterface $account): array {
    if (!str_starts_with($file->getFileUri(), 'private://') || !$file->access('download', $account) ||
        !$file->get('filename')->access('view', $account)) {
      return [];
    }
    $headers = $this->modules->invokeAll('file_download', [$file->getFileUri()]);
    return in_array(-1, $headers, TRUE) ? [] : $headers;
  }

  private function filename(MediaInterface $media, FileInterface $file): string {
    // Frontend uploads preserve the original name on Media; editors may also use arbitrary labels.
    $extension = pathinfo($file->getFilename(), PATHINFO_EXTENSION);
    return $extension !== '' && str_ends_with(mb_strtolower($media->label()), '.' . strtolower($extension))
      ? $media->label() : $file->getFilename();
  }

  /** Do not read extracted text, private paths or parser internals for a status response. */
  private function describe(NodeInterface $node, AccountInterface $account): ?array {
    if (!$this->visibleNode($node, $account)) {
      return NULL;
    }
    $owner = NULL;
    if ($node->get('uid')->access('view', $account)) {
      $user = $node->getOwner();
      if ($user && $user->access('view', $account) && $user->get('name')->access('view', $account)) {
        $owner = $user->getAccountName();
      }
    }
    $attachments = [];
    $restricted = !$node->get(Knowledge::ATTACHMENTS)->access('view', $account);
    if (!$restricted) {
      foreach ($node->get(Knowledge::ATTACHMENTS) as $reference) {
        $media = $reference->entity;
        if (!$media instanceof MediaInterface || !$this->visibleMedia($media, $account)) {
          $restricted = TRUE;
          continue;
        }
        $file = $this->extraction->file($media);
        if ($file && !$this->downloadHeaders($file, $account)) {
          $restricted = TRUE;
          continue;
        }
        $state = $this->database->select(Knowledge::TABLE, 'e')
          ->fields('e', ['source_key', 'status', 'error'])
          ->condition('mid', $media->id())->execute()->fetchAssoc();
        $current = $file && $state &&
          $state['source_key'] === $this->extraction->sourceKey($media, $file);
        $missing = !$file || !is_file($file->getFileUri());
        $attachments[] = [
          'id' => $media->uuid(), 'name' => $media->label(),
          'downloadName' => $missing || !is_readable($file->getFileUri()) ? NULL : $this->filename($media, $file),
          'status' => $missing ? 'failed' : ($current ? $state['status'] : 'pending'),
          'error' => $missing ? 'file_missing' : ($current ? $state['error'] : ''),
        ];
      }
    }
    return [
      'id' => $node->uuid(), 'title' => $node->label(), 'owner' => $owner,
      'hasBody' => $this->hasBody($node, $account),
      'shared' => $this->modules->moduleExists('xinshi_knowledge_sync') && (bool) $this->database
        ->select('xinshi_knowledge_sync_document', 'shared')->fields('shared', ['nid'])
        ->condition('nid', $node->id())->execute()->fetchField(),
      'created' => $node->get('created')->access('view', $account)
        ? gmdate('c', (int) $node->getCreatedTime()) : NULL,
      'attachments' => $attachments, 'restricted' => $restricted,
    ];
  }

}
