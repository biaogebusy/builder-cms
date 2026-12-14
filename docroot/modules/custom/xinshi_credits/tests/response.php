<?php

declare(strict_types=1);

use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\{ExceptionEvent, ResponseEvent};
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\{HttpKernelInterface, KernelEvents};
use Drupal\xinshi_credits\CreditException;

require __DIR__ . '/bootstrap.php';

// Exercise the real core logger and credit subscriber in their declared order.
$capture = new class extends AbstractLogger {
  public array $records = [];
  public function log($level, string|Stringable $message, array $context = []): void {
    $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
  }
};
\Drupal::service('logger.factory')->addLogger($capture);
$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(\Drupal::service('exception.logger'));
$dispatcher->addSubscriber(\Drupal::service('xinshi_credits.response'));
$request = Request::create('/api/v3/credits/ai/executor/finalize', 'POST');

foreach ([404 => 'operation_unavailable', 402 => 'insufficient_credits', 409 => 'manifest_conflict'] as $status => $code) {
  $capture->records = [];
  $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new CreditException($code, $status));
  $dispatcher->dispatch($event, KernelEvents::EXCEPTION);
  check($event->getResponse()?->getStatusCode() === $status
    && json_decode($event->getResponse()->getContent(), TRUE) === ['code' => $code], 'Credit denial preserves status and public code: ' . $status);
  check($capture->records === [], 'Expected credit denial does not reach the PHP error logger: ' . $status);
  $dispatcher->dispatch(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $event->getResponse()), KernelEvents::RESPONSE);
  check($event->getResponse()->headers->get('Cache-Control') === 'max-age=0, no-store, private', 'Credit denial stays private: ' . $status);
}

foreach ([new CreditException('credits_not_configured', 503),
  new RuntimeException('SYNTHETIC PRIVATE DATABASE DETAIL'),
  new HttpException(503, 'SYNTHETIC PRIVATE HTTP DETAIL', headers: ['Retry-After' => '30'])] as $error) {
  $capture->records = [];
  $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $error);
  $dispatcher->dispatch($event, KernelEvents::EXCEPTION);
  check($event->getResponse()?->getStatusCode() === 503, 'Credit server failure stays unavailable');
  check(count($capture->records) === 1 && $capture->records[0]['context']['channel'] === 'xinshi_credits'
    && $capture->records[0]['level'] === 3, 'Credit server failure emits one error in the credit channel');
  check(!str_contains(json_encode($capture->records), 'SYNTHETIC PRIVATE')
    && !str_contains($event->getResponse()->getContent(), 'SYNTHETIC PRIVATE'), 'Credit server failure hides private detail in logs and response');
  if ($error instanceof HttpException) {
    check($event->getResponse()->headers->get('Retry-After') === '30', 'HTTP failure retains authentication or retry headers');
  }
}

$capture->records = [];
$event = new ExceptionEvent($kernel, Request::create('/unrelated'), HttpKernelInterface::MAIN_REQUEST, new HttpException(404));
$dispatcher->dispatch($event, KernelEvents::EXCEPTION);
check(!$event->hasResponse() && count($capture->records) === 1
  && $capture->records[0]['context']['channel'] === 'page not found', 'Unrelated requests retain core exception logging');
echo 'Credit response checks: ' . $checks . PHP_EOL;
