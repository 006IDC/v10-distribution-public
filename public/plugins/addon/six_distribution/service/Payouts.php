<?php

namespace addon\six_distribution\service;

use think\facade\Db;

final class Payouts
{
    public static function reserved(int $staffId): int
    {
        return (int) Storage::table('withdrawal')->where('staff_id', $staffId)
            ->whereIn('state', ['pending', 'approved', 'paid'])->sum('amount_cents');
    }

    public static function request(int $staffId, int $amount, string $account, string $requestKey): int
    {
        if ($amount <= 0 || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $account) || !preg_match('/^[0-9a-f]{32}$/D', $requestKey)) {
            throw new \DomainException('请填写有效金额和线下收款档案编号。');
        }

        return Db::transaction(static function () use ($staffId, $amount, $account, $requestKey): int {
            $staff = Storage::table('staff')->where('id', $staffId)->lock(true)->find();
            if (!$staff || (int) $staff['enabled'] !== 1) {
                throw new \DomainException('销售员工账号尚未启用。');
            }
            $existing = Storage::table('withdrawal')->where('staff_id', $staffId)->where('request_key', $requestKey)->find();
            if ($existing) {
                if ((int) $existing['amount_cents'] !== $amount || $existing['account'] !== $account) {
                    throw new \DomainException('申请内容已变化，请刷新并检查已有记录。');
                }
                return (int) $existing['id'];
            }

            self::requireFunds($staffId, $amount);
            $now = time();
            return (int) Storage::table('withdrawal')->insertGetId([
                'staff_id' => $staffId, 'request_key' => $requestKey, 'amount_cents' => $amount,
                'account' => $account, 'state' => 'pending', 'requested_at' => $now, 'updated_at' => $now,
            ]);
        });
    }

    public static function review(int $actor, int $id, string $next, string $reference): void
    {
        if (!in_array($next, ['approved', 'rejected', 'paid'], true)
            || ($next === 'paid' && ($reference === '' || strlen($reference) > 120))) {
            throw new \DomainException('请提交有效状态和打款凭证。');
        }
        $staffId = (int) Storage::table('withdrawal')->where('id', $id)->value('staff_id');
        if ($staffId < 1 || $staffId === $actor) {
            throw new \DomainException('申请不可处理，请由其他有权限的管理员审核。');
        }

        Db::transaction(static function () use ($actor, $id, $next, $reference, $staffId) {
            if (!Storage::table('staff')->where('id', $staffId)->lock(true)->find()) {
                throw new \DomainException('未找到该申请所属员工。');
            }
            $row = Storage::table('withdrawal')->where('id', $id)->lock(true)->find();
            if (!$row || (int) $row['staff_id'] !== $staffId) {
                throw new \DomainException('申请已变化，请刷新。');
            }
            if ($row['state'] === $next && ($next !== 'paid' || $row['reference'] === $reference)) {
                return;
            }
            if (!self::validTransition($row['state'], $next)) {
                throw new \DomainException('申请状态已变化，请刷新。');
            }

            $changes = ['state' => $next, 'updated_at' => time()];
            if ($next === 'approved') {
                self::requireFunds($staffId, 0);
                $changes['reviewer_id'] = $actor;
            } elseif ($next === 'paid') {
                // Record an external event even if a refund has since created a deficit.
                $changes += ['reference' => $reference, 'paid_by' => $actor];
            } else {
                $changes['reviewer_id'] = $actor;
            }

            Storage::table('withdrawal')->where('id', $id)->update($changes);
        });
    }

    public static function validTransition(string $from, string $to): bool
    {
        return in_array($to, ['approved', 'rejected'], true) && $from === 'pending'
            || in_array($to, ['paid', 'rejected'], true) && $from === 'approved';
    }

    private static function requireFunds(int $staffId, int $amount): void
    {
        $ledger = Ledger::statement($staffId);
        if ($ledger['holds'] > 0) {
            throw new \DomainException('此员工有待核对的订单或退款，暂缓新的提现和审批。');
        }
        if ($ledger['earned'] - self::reserved($staffId) < $amount) {
            throw new \DomainException('可提现佣金不足，请重新核对收益与退款。');
        }
    }
}
