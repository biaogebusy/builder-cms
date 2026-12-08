<?php

declare(strict_types=1);

namespace Drupal\xinshi_analytics;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Assembles a fresh-read storage without changing the site's shared caches. */
final class ScanStorageFactory {

  /** Keeps container assembly at the storage boundary, including custom handlers. */
  public function __construct(private readonly ContainerInterface $container) {}

  /** Preserves the configured handler and its hooks with scan-local entity caches. */
  public function create(EntityTypeInterface $type): EntityStorageInterface {
    $container = new class($this->container) extends Container {
      /** Constructs a local service overlay without cloning the compiled container. */
      public function __construct(private readonly ContainerInterface $source) {
        parent::__construct();
      }

      /** {@inheritdoc} */
      public function get(string $id, int $invalid_behavior = self::EXCEPTION_ON_INVALID_REFERENCE): ?object {
        return parent::has($id) ? parent::get($id, $invalid_behavior)
          : $this->source->get($id, $invalid_behavior);
      }

      /** {@inheritdoc} */
      public function has(string $id): bool {
        return parent::has($id) || $this->source->has($id);
      }

      /** {@inheritdoc} */
      public function getParameter(string $name): array|bool|string|int|float|\UnitEnum|null {
        return parent::hasParameter($name) ? parent::getParameter($name)
          : $this->source->getParameter($name);
      }

      /** {@inheritdoc} */
      public function hasParameter(string $name): bool {
        return parent::hasParameter($name) || $this->source->hasParameter($name);
      }
    };
    // Keep completed pages out of memory as well as the site's persistent cache.
    $cache = new class('entity') extends NullBackend implements MemoryCacheInterface {
      /** {@inheritdoc} */
      public function invalidateTags(array $tags) {}
    };
    $container->set('cache.entity', $cache);
    $container->set('entity.memory_cache', $cache);
    $class = $type->getHandlerClass('storage');
    $storage = $class::createInstance($container, $type);
    $storage->setModuleHandler($this->container->get('module_handler'));
    $storage->setStringTranslation($this->container->get('string_translation'));
    return $storage;
  }

}
