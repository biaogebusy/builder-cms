#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/../.."
output=$(mktemp -d "${TMPDIR:-/tmp}/xinshi-password-refresh.XXXXXX")
container=$(docker create --network none --user 0 --entrypoint sh wodby/drupal-php:8.3 -c 'sleep 1800')
cleanup() {
  for report in result.json http-server.log change.log; do
    docker cp "$container":/tmp/xinshi-password-refresh/"$report" "$output/$report" >/dev/null 2>&1 || true
  done
  docker rm -fv "$container" >/dev/null
  printf 'Isolated refresh test results: %s\n' "$output"
}
trap cleanup EXIT
docker start "$container" >/dev/null
docker exec "$container" mkdir -p /app/docroot/sites/default /app/docroot/modules/fixtures
tar --exclude='.git' --exclude='.env' --exclude='auth.json' -cf - vendor composer.json composer.lock patches.json patches.lock.json patches \
  docroot/autoload.php docroot/autoload_runtime.php docroot/index.php docroot/core docroot/modules/contrib \
  docroot/sites/default/default.settings.php docroot/sites/default/default.services.yml \
  docroot/modules/custom/xinshi_api/tests/password-refresh-isolated.php \
  | docker cp - "$container":/app
docker exec "$container" cp -R /app/docroot/modules/contrib/simple_oauth/tests/modules/simple_oauth_test /app/docroot/modules/fixtures/
docker exec "$container" php -r '
require "/app/vendor/autoload.php";
$path="/app/docroot/modules/fixtures/simple_oauth_test/simple_oauth_test.routing.yml";
$routes=Symfony\Component\Yaml\Yaml::parseFile($path);
$routes["oauth2_resource.test"]["requirements"]["_user_is_logged_in"]="TRUE";
$routes["oauth2_resource.test"]["options"]["_auth"]=["oauth2"];
file_put_contents($path,Symfony\Component\Yaml\Yaml::dump($routes,8));'
docker exec -e COMPOSER_ALLOW_SUPERUSER=1 -w /app "$container" composer dump-autoload --no-interaction > "$output/composer.log" 2>&1
docker exec -e XINSHI_PASSWORD_REFRESH_TEST=1 "$container" \
  php /app/docroot/modules/custom/xinshi_api/tests/password-refresh-isolated.php > "$output/test.log" 2>&1
