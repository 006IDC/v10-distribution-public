<?php

namespace addon\six_distribution\service;

use addon\six_distribution\SixDistribution;
use think\facade\Db;

final class Storage
{
    private const TABLE_PREFIX = 'addon_six_distribution_basic_';

    public static function table(string $name)
    {
        return Db::name(self::TABLE_PREFIX . $name);
    }

    public static function installedVersion(): string
    {
        return (string) Db::name('plugin')->where('module', 'addon')
            ->where('name', 'SixDistribution')->value('version');
    }

    public static function enabled(): bool
    {
        return (bool) Db::name('plugin')->where('module', 'addon')->where('name', 'SixDistribution')
            ->where('version', SixDistribution::VERSION)->where('status', 1)->value('id')
            && !self::officialSalesEnabled();
    }

    private static function officialSalesEnabled(): bool
    {
        return (bool) Db::name('plugin')->where('module', 'addon')->where('name', 'IdcsmartSale')
            ->where('status', 1)->value('id');
    }

    public static function install(): void
    {
        if (self::officialSalesEnabled()) {
            throw new \RuntimeException('请先停用 V10 官方销售管理，再启用本基础版。');
        }

        if (PHP_INT_SIZE < 8 || !extension_loaded('bcmath')) {
            throw new \RuntimeException('请启用 64 位 PHP 和 BCMath 扩展。');
        }

        $definitions = [
            'staff' => "id int unsigned PRIMARY KEY, enabled tinyint NOT NULL,
                invite_code char(32) NOT NULL, UNIQUE KEY invite (invite_code)",
            'owner' => "client_id int unsigned PRIMARY KEY, staff_id int unsigned NOT NULL,
                assigned_at bigint unsigned NOT NULL, KEY staff_clients (staff_id,client_id)",
            'rate' => "product_id int unsigned PRIMARY KEY, basis_points smallint unsigned NOT NULL",
            'order_snapshot' => "order_id int unsigned PRIMARY KEY, staff_id int unsigned NOT NULL,
                client_id int unsigned NOT NULL, paid_at bigint unsigned NOT NULL, amount_cents bigint unsigned NOT NULL,
                items_json longtext NOT NULL, issue varchar(64) NOT NULL, KEY staff_orders (staff_id,order_id)",
            'refund_resolution' => "order_id int unsigned PRIMARY KEY, refund_hash char(64) NOT NULL,
                commission_cents bigint unsigned NOT NULL, reference varchar(200) NOT NULL,
                actor_id int unsigned NOT NULL, resolved_at bigint unsigned NOT NULL",
            'recovery' => "order_id int unsigned PRIMARY KEY, staff_id int unsigned NOT NULL,
                rates_json longtext NOT NULL, reference varchar(200) NOT NULL,
                actor_id int unsigned NOT NULL, recovered_at bigint unsigned NOT NULL",
            'withdrawal' => "id bigint unsigned AUTO_INCREMENT PRIMARY KEY, staff_id int unsigned NOT NULL,
                request_key char(32) NOT NULL, amount_cents bigint unsigned NOT NULL, account varchar(64) NOT NULL,
                state varchar(12) NOT NULL, reference varchar(120) NOT NULL DEFAULT '',
                reviewer_id int unsigned DEFAULT NULL, paid_by int unsigned DEFAULT NULL,
                requested_at bigint unsigned NOT NULL, updated_at bigint unsigned NOT NULL,
                UNIQUE KEY request_once (staff_id,request_key), KEY staff_state (staff_id,state), KEY state_list (state,id)",
        ];

        foreach ($definitions as $name => $definition) {
            $table = self::table($name)->getTable();
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) {
                throw new \RuntimeException('数据库表前缀格式无效。');
            }
            Db::execute("CREATE TABLE IF NOT EXISTS `{$table}` ({$definition}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    }
}
