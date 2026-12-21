<?php

declare(strict_types=1);

namespace Drupal\xinshi_ai_billing;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\xinshi_credits\{CreditContext, CreditException, CreditLedger, CreditValue};

/** Issue one funded compensation for the original task without altering supplier costs. */
final class AiCompensation {

  public function __construct(
    private readonly AiBilling $billing,
    private readonly CreditLedger $ledger,
    private readonly Connection $database,
    private readonly CreditContext $context,
    private readonly ConfigFactoryInterface $config,
    private readonly TimeInterface $time,
    private readonly AccountProxyInterface $user,
  ) {}

  /** Automatic requests require signed platform evidence; manual requests require finance authority. */
  public function issue(array $input, ?array $producer = NULL): array {
    CreditValue::fields($input, ['operation_id'], $producer !== NULL ? ['reason'] : []);
    $operation = CreditValue::id($input['operation_id']);
    if ($producer !== NULL && ($input['reason'] ?? NULL) !== 'research_output_unverified') {
      throw new CreditException('compensation_requires_review', 409);
    }
    $basis = $this->billing->compensationBasis($operation, $producer);
    $source = 'ai-failure:' . $operation;
    $previous = $this->database->select('credit_grant', 'g')->fields('g', ['journal_id', 'granted_atoms'])
      ->condition('site_id', $this->context->site())->condition('source_kind', 'compensation')
      ->condition('source_ref', $source)->condition('grant_kind', 'ai_failure')->execute()->fetchAssoc();
    if ($previous) return ['status' => 'compensated', 'operation_id' => $operation,
      'amount_atoms' => (string) $previous['granted_atoms'], 'journal_id' => $previous['journal_id']];
    if ($basis['amount_atoms'] === '0') return ['status' => 'no_charge', 'operation_id' => $operation, 'amount_atoms' => '0'];
    $id = $this->config->get('xinshi_ai_billing.settings')->get('compensation_pool_id');
    if (!is_string($id) || $id === '') throw new CreditException('compensation_not_configured', 503);
    $now = $this->time->getCurrentTime();
    $pool = $this->database->select('credit_reward_pool', 'p')->fields('p')
      ->condition('site_id', $this->context->site())->condition('id', $id)->isNotNull('publication_ref')
      ->condition('period_start', $now, '<=')->condition('period_end', $now, '>')->execute()->fetchAssoc();
    if (!$pool) throw new CreditException('compensation_not_configured', 503);
    $policy = json_decode($pool['grant_policy_json'], TRUE, 16, JSON_THROW_ON_ERROR);
    if (($policy['source_kind'] ?? NULL) !== 'compensation') throw new CreditException('compensation_not_configured', 503);
    $receipt = $this->ledger->grant(['beneficiary_user_id' => $basis['user_id'],
      'actor_user_id' => $producer !== NULL ? $basis['user_id'] : (string) $this->user->id(),
      'amount_atoms' => $basis['amount_atoms'], 'source_kind' => 'compensation', 'source_ref' => $source,
      'grant_kind' => 'ai_failure', 'rule_id' => $pool['rule_id'], 'rule_version' => $pool['rule_version'],
      'budget_pool_id' => $pool['id'], 'scope' => $basis['scope'], 'expires_at' => $policy['expires_at'],
      'public_reason' => 'AI task failure compensation'], 'ai-compensation:' . $operation);
    return ['status' => 'compensated', 'operation_id' => $operation,
      'amount_atoms' => $basis['amount_atoms'], 'journal_id' => $receipt['journal_id']];
  }

}
