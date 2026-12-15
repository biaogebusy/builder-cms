#!/bin/sh
# Copy sources into a disposable container without existing site files or database mounts.
set -eu
: "${CHANNEL_TEST_IMAGE:?Set a local PHP 8.3+ image with PDO SQLite}"
channel_root=$(CDPATH= cd -- "$(dirname -- "$0")/../../.." && pwd)
channel_container=$(docker create --network none --entrypoint sh "$CHANNEL_TEST_IMAGE" -c 'sleep 900')
channel_cleanup() { docker rm -fv "$channel_container" >/dev/null; }
trap channel_cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
docker start "$channel_container" >/dev/null
docker exec "$channel_container" mkdir -p /app/docroot/sites/default
cd "$channel_root"
tar -cf - vendor composer.json composer.lock docroot/autoload.php docroot/index.php docroot/core \
  docroot/modules/contrib/entity_share \
  scripts/tests/entity-share-channel \
  docroot/modules/custom/xinshi_chat/tests/install-fixture.php | docker cp - "$channel_container":/app
docker exec "$channel_container" php -l /app/docroot/modules/contrib/entity_share/modules/entity_share_server/src/Entity/Channel.php
docker exec "$channel_container" php -l /app/scripts/tests/entity-share-channel/integration.php
docker exec -e COMPOSER_ALLOW_SUPERUSER=1 -w /app "$channel_container" composer dump-autoload --no-interaction
docker exec -e XINSHI_CHAT_ISOLATED_TEST=1 "$channel_container" php -d extension=pdo_sqlite \
  /app/scripts/tests/entity-share-channel/integration.php
