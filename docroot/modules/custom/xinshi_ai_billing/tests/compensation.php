<?php

declare(strict_types=1);

// The owning integration fixture supplies closed source operations and the real ledger.
$compensation = \Drupal::service('xinshi_ai_billing.compensation');
$principal = \Drupal::currentUser();
$principal->setAccount($user);
denied(fn() => $compensation->issue(['operation_id' => 'billing-op']), 'permission_denied');
denied(fn() => $compensation->issue(['operation_id' => 'billing-op', 'reason' => 'research_output_unverified'], $producer),
  'compensation_requires_review');
denied(fn() => $compensation->issue(['operation_id' => 'no-dispatch', 'reason' => 'user_cancelled'], $producer),
  'compensation_requires_review');
denied(fn() => $compensation->issue(['operation_id' => 'no-dispatch', 'reason' => 'research_output_unverified',
  'amount_atoms' => '999999'], $producer), 'invalid_fields');
$none = $compensation->issue(['operation_id' => 'no-dispatch', 'reason' => 'research_output_unverified'], $producer);
check($none['status'] === 'no_charge' && $none['amount_atoms'] === '0', 'Unused holds are not deducted credits');
\Drupal\user\Entity\Role::create(['id' => 'support_operator', 'label' => 'Support operator',
  'permissions' => ['view user credits', 'review ai task compensation']])->save();
$operator = \Drupal\user\Entity\User::create(['name' => 'support_operator', 'status' => 1, 'roles' => ['support_operator']]);
$operator->save(); $principal->setAccount($operator);
denied(fn() => $compensation->issue(['operation_id' => 'billing-op']), 'compensation_not_configured');
$compPool = pool('compensation', '1000');
$bounds = json_decode($db->select('credit_reward_pool', 'p')->fields('p', ['bounds_json'])
  ->condition('id', $compPool)->execute()->fetchField(), TRUE);
unset($bounds['image']);
$db->update('credit_reward_pool')->fields(['bounds_json' => json_encode($bounds),
  'publication_ref' => 'synthetic-compensation', 'grant_policy_json' => json_encode([
    'mode' => 'variable', 'source_kind' => 'compensation', 'grant_limit_atoms' => '1000', 'expires_at' => NULL,
  ])])->condition('id', $compPool)->execute();
$settings->set('compensation_pool_id', $compPool)->save();
$receipt = $compensation->issue(['operation_id' => 'billing-op']);
check($receipt['status'] === 'compensated' && $receipt['amount_atoms'] === '150', 'Manual review returns only the closed actual charge');
$before = snapshot();
$settings->set('compensation_pool_id', 'retired-pool')->save();
check($compensation->issue(['operation_id' => 'billing-op']) === $receipt && snapshot() === $before,
  'Lost receipts and changed pool configuration cannot duplicate compensation');
check(\Drupal::service('xinshi_credits.audit')->inspect($uid)['status'] === 'complete', 'Compensation preserves ledger reconstruction');
$principal->setAccount($user);
check($billing->own('billing-op')['charged_atoms'] === '150', 'Original charges are immutable after compensation');
