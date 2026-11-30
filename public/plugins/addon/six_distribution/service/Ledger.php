<?php

namespace addon\six_distribution\service;

use think\facade\Db;

final class Ledger
{
    private const ORDERS_PER_EMPLOYEE = 2500;
    private const REFUND_FIELDS = 'id,order_id,client_id,host_id,refund_type,status,amount,refund_credit,refund_gateway,create_time';

    public static function capture(int $orderId): void
    {
        if ($orderId < 1) {
            return;
        }

        Db::transaction(static function () use ($orderId) {
            $order = Db::name('order')->where('id', $orderId)->where('status', 'Paid')->where('pay_time', '>', 0)
                ->field('id,client_id,amount,type,pay_time')->find();
            if (!$order || in_array($order['type'], ['recharge', 'on_demand'], true)) {
                return;
            }

            $clientId = (int) $order['client_id'];
            // Ownership writes lock the same row, so a retry cannot retarget a frozen order.
            $owner = Storage::table('owner')->where('client_id', $clientId)->lock(true)->find();
            if (!$owner || (int) $owner['assigned_at'] > (int) $order['pay_time']
                || Storage::table('order_snapshot')->where('order_id', $orderId)->find()) {
                return;
            }
            $staffId = (int) $owner['staff_id'];
            if (!Storage::table('staff')->where('id', $staffId)->where('enabled', 1)->value('id')
                || !Db::name('admin')->where('id', $staffId)->where('status', 1)->value('id')) {
                return;
            }

            $lines = Db::name('order_item')->where('order_id', $orderId)->order('id')
                ->field('id,client_id,host_id,product_id,type,amount')->select()->toArray();
            $products = array_filter(array_unique(array_map('intval', array_column($lines, 'product_id'))));
            $rates = $products ? Storage::table('rate')->whereIn('product_id', $products)->where('basis_points', '>', 0)
                ->column('basis_points', 'product_id') : [];
            if (!$rates || Money::cents($order['amount']) <= 0) {
                return;
            }

            $amount = Money::cents($order['amount']);
            $items = OrderFacts::snapshot($lines, $rates, $amount, $clientId);
            Storage::table('order_snapshot')->insert([
                'order_id' => $orderId, 'staff_id' => $staffId, 'client_id' => $clientId,
                'paid_at' => (int) $order['pay_time'], 'amount_cents' => $amount,
                'items_json' => json_encode($items ?? [], JSON_THROW_ON_ERROR),
                'issue' => $items === null ? 'order_lines' : '',
            ]);
        });
    }

    public static function statement(int $staffId): array
    {
        $earned = 0;
        $holdCount = 0;
        $recent = [];
        $snapshots = Storage::table('order_snapshot')->where('staff_id', $staffId)->order('order_id', 'desc')
            ->limit(self::ORDERS_PER_EMPLOYEE + 1)->select()->toArray();
        if (count($snapshots) > self::ORDERS_PER_EMPLOYEE) {
            throw new \DomainException('该员工的订单笔数已超出基础版的核对上限，提现已暂停。');
        }

        foreach (array_chunk($snapshots, 100) as $batch) {
            $orders = Db::name('order')->whereIn('id', array_column($batch, 'order_id'))
                ->field('id,status,client_id,amount,refund_amount')->select()->toArray();
            $orders = array_column($orders, null, 'id');
            $orderRefunds = [];
            foreach (Db::name('refund_record')->whereIn('order_id', array_keys($orders) ?: [0])
                ->order('id')->field(self::REFUND_FIELDS)->select() as $refund) {
                $orderRefunds[$refund['order_id']][] = $refund;
            }

            $hosts = [];
            foreach ($batch as &$row) {
                $row['items'] = json_decode($row['items_json'], true, 512, JSON_THROW_ON_ERROR);
                foreach ($row['items'] as $item) {
                    $hosts[] = $item['host'];
                }
            }
            unset($row);

            $hostRefunds = [];
            if ($hosts) {
                $earliest = min(array_column($batch, 'paid_at'));
                foreach (Db::name('refund_record')->whereIn('host_id', array_unique($hosts))->where('refund_type', 'addon')
                    ->where('create_time', '>=', $earliest)->whereNotIn('status', ['Reject', 'Cancelled'])
                    ->field(self::REFUND_FIELDS)->select() as $refund) {
                    $hostRefunds[$refund['host_id']][] = $refund;
                }
            }

            foreach ($batch as $row) {
                $id = (int) $row['order_id'];
                $issue = $row['issue'];
                if ($issue === '') {
                    foreach ($row['items'] as $item) {
                        foreach ($hostRefunds[$item['host']] ?? [] as $refund) {
                            if ((int) $refund['create_time'] >= (int) $row['paid_at']) {
                                $issue = 'host_refund';
                                break 2;
                            }
                        }
                    }
                }
                $value = $issue === ''
                    ? OrderFacts::current($row['items'], $orderRefunds[$id] ?? [], $orders[$id] ?? [], (int) $row['client_id'], (int) $row['amount_cents'])
                    : ['cents' => 0, 'issue' => $issue];
                $earned += $value['cents'];
                $holdCount += $value['issue'] === '' ? 0 : 1;
                if (count($recent) < 30) {
                    $recent[] = [
                        'order_id' => $id, 'client_id' => (int) $row['client_id'],
                        'cents' => $value['cents'], 'issue' => $value['issue'],
                    ];
                }
            }
        }

        return ['earned' => $earned, 'holds' => $holdCount, 'orders' => $recent];
    }
}
