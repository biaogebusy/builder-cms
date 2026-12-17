<?php

declare(strict_types=1);

/**
 * @file
 * Checks password and account changes against real loopback OAuth requests.
 */

use Drupal\consumers\Entity\Consumer;
use Drupal\Core\DrupalKernel;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

$root = dirname(__DIR__, 5);
$fixture = '/tmp/xinshi-password-refresh';
if (getenv('XINSHI_PASSWORD_REFRESH_TEST') !== '1' || $root !== '/app' || !is_file('/.dockerenv')) {
  throw new RuntimeException('Use a fresh source-copy, network-none test container.');
}
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('Drupal\\Core\\', $root . '/docroot/core/lib/Drupal/Core');
$loader->addPsr4('Drupal\\Component\\', $root . '/docroot/core/lib/Drupal/Component');
require_once $root . '/docroot/core/includes/bootstrap.inc';
chdir($root . '/docroot');

if (PHP_SAPI === 'cli-server') {
  $_SERVER['SCRIPT_NAME'] = '/index.php';
  $_SERVER['PHP_SELF'] = '/index.php';
  $request = Request::createFromGlobals();
  $kernel = DrupalKernel::createFromRequest($request, $loader, 'prod');
  $response = $kernel->handle($request);
  $response->send();
  $kernel->terminate($request, $response);
  return;
}

if (($argv[1] ?? '') === 'change') {
  $request = Request::create('http://127.0.0.1:8080/');
  $kernel = DrupalKernel::createFromRequest($request, $loader, 'prod', FALSE);
  $kernel->boot();
  $kernel->preHandle($request);
  if (\Drupal::database()->getConnectionOptions()['database'] !== $fixture . '/site.sqlite') {
    throw new RuntimeException('Unexpected database.');
  }
  $data = json_decode(file_get_contents($fixture . '/accounts.json'), TRUE, 512, JSON_THROW_ON_ERROR);
  $account = User::load($data[$argv[2]]['uid']);
  match ($argv[3]) {
    'password' => $account->setPassword($data[$argv[2]]['next_password']),
    'profile' => $account->setEmail('changed@example.test'),
    'block' => $account->block(),
    default => throw new RuntimeException('Unexpected account change.'),
  };
  $account->save();
  return;
}

if (is_file('sites/default/settings.php') || is_dir($fixture)) {
  throw new RuntimeException('The test requires an empty source copy.');
}
umask(0077);
mkdir($fixture . '/keys', 0700, TRUE);
mkdir('sites/default/files', 0777, TRUE);
file_put_contents('sites/default/settings.php', '<?php' . "\n" .
  '$databases["default"]["default"] = ' . var_export([
    'driver' => 'sqlite', 'database' => $fixture . '/site.sqlite',
    'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
    'autoload' => 'core/modules/sqlite/src/Driver/Database/sqlite/', 'prefix' => '',
  ], TRUE) . ";\n" . '$settings = ' . var_export([
    'hash_salt' => 'synthetic-password-refresh-only', 'config_sync_directory' => $fixture . '/config',
    'skip_permissions_hardening' => TRUE, 'extension_discovery_scan_tests' => TRUE,
  ], TRUE) . ";\n");
$_SERVER += ['HTTP_HOST' => '127.0.0.1:8080', 'SERVER_NAME' => '127.0.0.1', 'SERVER_PORT' => 8080,
  'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $root . '/docroot/index.php',
  'REQUEST_METHOD' => 'GET', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'HTTP_USER_AGENT' => 'isolated-refresh'];
$password = bin2hex(random_bytes(24));
require_once $root . '/docroot/core/includes/install.core.inc';
install_drupal($loader, [
  'parameters' => ['profile' => 'minimal', 'langcode' => 'en'], 'site_path' => 'sites/default',
  'forms' => ['install_configure_form' => ['site_name' => 'Refresh fixture', 'site_mail' => 'root@example.test',
    'account' => ['name' => 'fixture-root', 'mail' => 'root@example.test',
      'pass' => ['pass1' => $password, 'pass2' => $password]],
    'enable_update_status_module' => FALSE, 'enable_update_status_emails' => FALSE]],
]);
\Drupal::service('module_installer')->install(['simple_oauth', 'simple_oauth_test']);
Role::load('authenticated')->grantPermission('access content')->grantPermission('grant simple_oauth codes')->save();
$keys = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($keys, $private);
file_put_contents($fixture . '/keys/private.key', $private);
file_put_contents($fixture . '/keys/public.key', openssl_pkey_get_details($keys)['key']);
\Drupal::configFactory()->getEditable('simple_oauth.settings')->set('private_key', $fixture . '/keys/private.key')
  ->set('public_key', $fixture . '/keys/public.key')->save();
$scope = Oauth2Scope::create(['name' => 'refresh:fixture', 'description' => 'Synthetic refresh boundary',
  'granularity_id' => 'permission', 'granularity_configuration' => ['permission' => 'access content'],
  'grant_types' => ['authorization_code' => ['status' => TRUE], 'refresh_token' => ['status' => TRUE]]]);
$scope->save();
$client_secret = bin2hex(random_bytes(24));
Consumer::create(['client_id' => 'refresh-fixture', 'label' => 'Synthetic refresh client',
  'secret' => $client_secret, 'automatic_authorization' => TRUE,
  'grant_types' => ['authorization_code', 'refresh_token'], 'scopes' => [$scope->id()],
  'redirect' => ['http://127.0.0.1:8080/oauth/test']])->save();
$other_password = bin2hex(random_bytes(24));
$other = User::create(['name' => 'fixture-other', 'pass' => $other_password, 'mail' => 'other@example.test', 'status' => 1]);
$other->save();
$accounts = ['root' => ['uid' => 1, 'name' => 'fixture-root', 'password' => $password, 'next_password' => bin2hex(random_bytes(24))],
  'other' => ['uid' => $other->id(), 'name' => 'fixture-other', 'password' => $other_password]];
file_put_contents($fixture . '/accounts.json', json_encode($accounts, JSON_THROW_ON_ERROR));

function http(string $method, string $path, array $data = [], ?string $jar = NULL, ?string $bearer = NULL): array {
  $curl = curl_init('http://127.0.0.1:8080' . $path);
  $headers = ['Accept: application/json'];
  $response_headers = [];
  if ($bearer !== NULL) $headers[] = 'Authorization: Bearer ' . $bearer;
  if ($method === 'POST') {
    $form = $path === '/oauth/token';
    $headers[] = 'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json');
    curl_setopt($curl, CURLOPT_POSTFIELDS, $form ? http_build_query($data) : json_encode($data, JSON_THROW_ON_ERROR));
  }
  if ($jar !== NULL) {
    curl_setopt($curl, CURLOPT_COOKIEFILE, $jar);
    curl_setopt($curl, CURLOPT_COOKIEJAR, $jar);
  }
  curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
    CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_FOLLOWLOCATION => FALSE, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 30,
    CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$response_headers): int {
      if (str_contains($line, ':')) { [$key, $value] = explode(':', $line, 2); $response_headers[strtolower($key)] = trim($value); }
      return strlen($line);
    }]);
  $body = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE); $error = curl_errno($curl); curl_close($curl);
  if ($body === FALSE) throw new RuntimeException('Loopback transport failed: ' . $error);
  return ['status' => $status, 'body' => $body, 'headers' => $response_headers];
}
function requireStatus(array $response, int $expected, string $label): array {
  if ($response['status'] !== $expected) throw new RuntimeException($label . ': HTTP ' . $response['status']);
  echo 'PASS: ' . $label . PHP_EOL;
  return $response;
}
function token(string $grant, array $data): array {
  $response = http('POST', '/oauth/token', ['grant_type' => $grant, 'client_id' => 'refresh-fixture',
    'client_secret' => $GLOBALS['client_secret'], 'scope' => 'refresh:fixture'] + $data);
  return $response + ['json' => json_decode($response['body'], TRUE, 512, JSON_THROW_ON_ERROR)];
}
function login(string $account, string $password): string {
  $jar = $GLOBALS['fixture'] . '/' . $account . '.cookies';
  requireStatus(http('POST', '/user/login?_format=json', ['name' => $GLOBALS['accounts'][$account]['name'], 'pass' => $password], $jar), 200, $account . ' login');
  return $jar;
}
function authorize(string $jar): array {
  $verifier = bin2hex(random_bytes(32));
  $query = http_build_query(['response_type' => 'code', 'client_id' => 'refresh-fixture', 'scope' => 'refresh:fixture',
    'redirect_uri' => 'http://127.0.0.1:8080/oauth/test', 'code_challenge_method' => 'S256',
    'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, TRUE)), '+/', '-_'), '=')]);
  $response = requireStatus(http('GET', '/oauth/authorize?' . $query, [], $jar), 302, 'authorization code redirect');
  parse_str(parse_url($response['headers']['location'], PHP_URL_QUERY), $parameters);
  $response = token('authorization_code', ['code' => $parameters['code'], 'code_verifier' => $verifier,
    'redirect_uri' => 'http://127.0.0.1:8080/oauth/test']);
  requireStatus($response, 200, 'authorization code exchange');
  return $response['json'];
}
function change(string $account, string $mode): void {
  $process = proc_open([PHP_BINARY, __FILE__, 'change', $account, $mode],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', $GLOBALS['fixture'] . '/change.log', 'a']], $pipes);
  if (proc_close($process) !== 0) throw new RuntimeException('Synthetic account change failed.');
}
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8080', __FILE__],
  [1 => ['file', $fixture . '/http-server.log', 'w'], 2 => ['file', $fixture . '/http-server.log', 'a']], $pipes);
$security = [];
try {
  for ($i = 0; $i < 30; $i++) { $connection = @fsockopen('127.0.0.1', 8080); if ($connection) { fclose($connection); break; } usleep(100000); }
  $root_jar = login('root', $password);
  $root_token = authorize($root_jar);
  $before = token('refresh_token', ['refresh_token' => $root_token['refresh_token']]);
  requireStatus($before, 200, 'refresh before password change');
  $old_refresh = $before['json']['refresh_token']; $old_access = $before['json']['access_token'];
  $other_jar = login('other', $other_password);
  $other_token = authorize($other_jar);
  change('root', 'password');
  $cookie = requireStatus(http('GET', '/user/login_status?_format=json', [], $root_jar), 200, 'old cookie status endpoint');
  if (trim($cookie['body']) !== '0') throw new RuntimeException('Old root cookie remains authenticated.');
  requireStatus(http('GET', '/api/oauth-resource-test', [], NULL, $old_access), 401, 'old access token refused');
  $after = token('refresh_token', ['refresh_token' => $old_refresh]);
  $security['password_change'] = ['status' => $after['status'], 'error' => $after['json']['error'] ?? NULL,
    'access_token_issued' => isset($after['json']['access_token'])];
  $new = authorize(login('root', $accounts['root']['next_password']));
  requireStatus(token('refresh_token', ['refresh_token' => $new['refresh_token']]), 200, 'new login refresh works');
  $other_response = token('refresh_token', ['refresh_token' => $other_token['refresh_token']]);
  requireStatus($other_response, 200, 'other account refresh preserved');
  change('other', 'profile');
  $profile = token('refresh_token', ['refresh_token' => $other_response['json']['refresh_token']]);
  requireStatus($profile, 200, 'profile-only change preserves refresh');
  change('other', 'block');
  $blocked = token('refresh_token', ['refresh_token' => $profile['json']['refresh_token']]);
  $security['blocked_account'] = ['status' => $blocked['status'], 'error' => $blocked['json']['error'] ?? NULL,
    'access_token_issued' => isset($blocked['json']['access_token'])];
  file_put_contents($fixture . '/result.json', json_encode($security, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
  echo json_encode($security, JSON_THROW_ON_ERROR) . PHP_EOL;
}
finally {
  proc_terminate($server);
  proc_close($server);
}
foreach ($security as $result) {
  if ($result['status'] !== 400 || $result['error'] !== 'invalid_grant') exit(1);
}
