<?php

namespace addon\six_distribution\service;

use think\facade\Db;

final class Staff
{
    public static function setStatus(int $id, bool $enabled): void
    {
        if ($id < 2) {
            throw new \DomainException('请选择有效的非主管理员账号。');
        }

        Db::transaction(static function () use ($id, $enabled) {
            $account = Db::name('admin')->where('id', $id)->lock(true)->field('id,status')->find();
            if (!$account || ($enabled && (int) $account['status'] !== 1)) {
                throw new \DomainException('启用销售前，请先启用 V10 管理员账号。');
            }

            $row = Storage::table('staff')->where('id', $id)->lock(true)->find();
            if ($row) {
                Storage::table('staff')->where('id', $id)->update(['enabled' => (int) $enabled]);
            } elseif ($enabled) {
                Storage::table('staff')->insert(['id' => $id, 'enabled' => 1, 'invite_code' => bin2hex(random_bytes(16))]);
            }
        });
    }

    public static function assign(int $clientId, int $staffId): void
    {
        Db::transaction(static function () use ($clientId, $staffId) {
            $client = Db::name('client')->where('id', $clientId)->lock(true)->value('id');
            if (!$client) {
                throw new \DomainException('客户不存在。');
            }
            $previous = Storage::table('owner')->where('client_id', $clientId)->lock(true)->find();
            if ($staffId === 0) {
                Storage::table('owner')->where('client_id', $clientId)->delete();
                return;
            }
            if (!Storage::table('staff')->where('id', $staffId)->where('enabled', 1)->value('id')
                || !Db::name('admin')->where('id', $staffId)->where('status', 1)->value('id')) {
                throw new \DomainException('请选择已启用的销售员工。');
            }

            $changes = ['staff_id' => $staffId, 'assigned_at' => time()];
            if (!$previous) {
                Storage::table('owner')->insert($changes + ['client_id' => $clientId]);
            } elseif ((int) $previous['staff_id'] !== $staffId) {
                Storage::table('owner')->where('client_id', $clientId)->update($changes);
            }
        });
    }

    public static function rate(int $productId, int $basisPoints): void
    {
        if ($basisPoints < 0 || $basisPoints > 10000) {
            throw new \DomainException('提成比例须在 0% 至 100% 之间。');
        }
        Db::transaction(static function () use ($productId, $basisPoints) {
            if (!Db::name('product')->where('id', $productId)->lock(true)->value('id')) {
                throw new \DomainException('商品不存在。');
            }
            $rate = Storage::table('rate')->where('product_id', $productId)->lock(true)->find();
            if ($rate) {
                Storage::table('rate')->where('product_id', $productId)->update(['basis_points' => $basisPoints]);
            } else {
                Storage::table('rate')->insert(['product_id' => $productId, 'basis_points' => $basisPoints]);
            }
        });
    }
}
