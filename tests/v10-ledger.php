<?php

declare(strict_types=1);

// Load a separately installed V10 distribution, but use only an in-memory database.
$host = $argv[1] ?? '';
$socket = $argv[2] ?? '';
if ($host === '' || !is_file($host . '/vendor/autoload.php') || !extension_loaded($socket === '' ? 'pdo_sqlite' : 'pdo_mysql')) {
    fwrite(STDERR, "Usage: php tests/v10-ledger.php /path/to/v10 [/path/to/disposable-mysql.sock].\n");
    exit(2);
}
if ($socket !== '' && !preg_match('~^(?:/private)?/tmp/[^\x00]+\.sock$~D', $socket)) {
    throw new RuntimeException('MySQL tests require a disposable local socket under /tmp.');
}

require $host . '/vendor/autoload.php';
require $host . '/app/common.php';
require_once $host . '/vendor/topthink/framework/src/helper.php';

$plugin = dirname(__DIR__) . '/public/plugins/addon/six_distribution';
spl_autoload_register(static function (string $class) use ($plugin): void {
    $prefix = 'addon\\six_distribution\\';
    if (strpos($class, $prefix) === 0) {
        require $plugin . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

use addon\six_distribution\controller\CenterController;
use addon\six_distribution\service\Invitations;
use addon\six_distribution\service\Ledger;
use addon\six_distribution\SixDistribution;
use addon\six_distribution\service\Payouts;
use addon\six_distribution\service\Staff;
use addon\six_distribution\service\Storage;
use think\facade\Db;

$app = new \think\App($host);
$db = new \think\DbManager();
$db->setConfig([
    'default' => 'fixture',
    'connections' => ['fixture' => $socket === ''
        ? ['type' => 'sqlite', 'database' => ':memory:']
        : ['type' => 'mysql', 'socket' => $socket, 'database' => 'v10_public_sales_test',
            'username' => getenv('V10_TEST_MYSQL_USER') ?: 'root',
            'password' => getenv('V10_TEST_MYSQL_PASSWORD') ?: '', 'charset' => 'utf8mb4']],
]);
$app->instance(\think\Db::class, $db);
$app->config->set([], 'cookie');
$app->config->set([], 'view');
$app->config->set([], 'app');
// Response formatting needs the prefix to be set even when no MySQL connection is used.
$app->config->set(['connections' => ['mysql' => ['prefix' => 'synthetic_ledger_']]], 'database');
define('AUTHCODE', 'synthetic-test-signing-value');

$ddl = [
    'plugin (id integer primary key, name text, module text, status integer, version text)',
    'admin (id integer primary key, status integer)',
    'client (id integer primary key, create_time integer)',
    'auth_rule (id integer primary key, name text)',
    'auth_rule_link (auth_rule_id integer, auth_id integer)',
    'auth (id integer primary key)',
    'auth_link (auth_id integer, admin_role_id integer)',
    'admin_role (id integer primary key)',
    'admin_role_link (admin_role_id integer, admin_id integer)',
    'product (id integer primary key)',
    '`order` (id integer primary key, client_id integer, status text, amount text, refund_amount text, type text, pay_time integer)',
    'order_item (id integer primary key, order_id integer, client_id integer, product_id integer, host_id integer, type text, amount text)',
    'refund_record (id integer primary key, client_id integer, order_id integer, host_id integer, refund_type text,
        status text, amount text, refund_credit text, refund_gateway text, create_time integer)',
    'addon_six_distribution_basic_staff (id integer primary key, enabled integer, invite_code text unique)',
    'addon_six_distribution_basic_owner (client_id integer primary key, staff_id integer, assigned_at integer)',
    'addon_six_distribution_basic_rate (product_id integer primary key, basis_points integer)',
    'addon_six_distribution_basic_order_snapshot (order_id integer primary key, staff_id integer, client_id integer,
        paid_at integer, amount_cents integer, items_json text, issue text)',
    'addon_six_distribution_basic_refund_resolution (order_id integer primary key, refund_hash text,
        commission_cents integer, reference text, actor_id integer, resolved_at integer)',
    'addon_six_distribution_basic_recovery (order_id integer primary key, staff_id integer, rates_json text,
        reference text, actor_id integer, recovered_at integer)',
    "addon_six_distribution_basic_withdrawal (id integer primary key, staff_id integer, request_key text, amount_cents integer,
        account text, state text, requested_at integer, updated_at integer, reference text default '',
        reviewer_id integer, paid_by integer, unique (staff_id,request_key))",
];
if ($socket !== '') {
    if (Db::query('SHOW TABLES')) {
        throw new RuntimeException('MySQL tests require the empty v10_public_sales_test database.');
    }
    foreach (array_slice($ddl, 0, -7) as $table) {
        $table = str_replace('integer primary key', 'bigint primary key', $table);
        Db::execute('CREATE TEMPORARY TABLE ' . $table . ' ENGINE=InnoDB');
    }
    $edition = (new ReflectionClass(SixDistribution::class))->newInstanceWithoutConstructor();
    if (!$edition->checkInfo() || !$edition->install() || !$edition->install()) {
        throw new RuntimeException('Native plugin entry rejected installation or retry.');
    }
} else {
    foreach ($ddl as $table) {
        Db::execute('CREATE TABLE ' . $table);
    }
}

function expect($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': ' . var_export($actual, true));
    }
}

function denied(callable $action, string $message): void
{
    try {
        $action();
    } catch (DomainException $e) {
        return;
    }
    throw new RuntimeException('Accepted unexpectedly: ' . $message);
}

Db::name('plugin')->insert(['id' => 1, 'name' => 'SixDistribution', 'module' => 'addon', 'status' => 1, 'version' => SixDistribution::VERSION]);
expect(true, Storage::enabled(), 'basic edition enabled');
Db::name('plugin')->insert(['id' => 2, 'name' => 'IdcsmartSale', 'module' => 'addon', 'status' => 1, 'version' => '9.9.9']);
expect(false, Storage::enabled(), 'official sales provider suppresses basic edition');
Db::name('plugin')->where('id', 2)->update(['status' => 0]);
expect(true, Storage::enabled(), 'basic edition resumes after official provider disabled');

Db::name('admin')->insertAll([['id' => 101, 'status' => 1], ['id' => 102, 'status' => 1], ['id' => 900, 'status' => 1]]);
Db::name('client')->insert(['id' => 200, 'create_time' => time()]);
Db::name('product')->insert(['id' => 300]);
Staff::setStatus(101, true);
Staff::setStatus(102, true);
Staff::assign(200, 101);
Staff::rate(300, 2500);
Db::name('order')->insert(['id' => 400, 'client_id' => 200, 'status' => 'Paid', 'amount' => '100.00',
    'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 1]);
Db::name('order_item')->insert(['id' => 500, 'order_id' => 400, 'client_id' => 200, 'product_id' => 300,
    'host_id' => 600, 'type' => 'host', 'amount' => '100.00']);
Ledger::capture(400);

Staff::assign(200, 102);
Staff::rate(300, 5000);
Ledger::capture(400);
expect(1, Storage::table('order_snapshot')->count(), 'repeat event is idempotent');
expect(2500, Ledger::statement(101)['earned'], 'first sale owner and rate are frozen');
expect(0, Ledger::statement(102)['earned'], 'ownership change preserves first owner’s commission');

$edition = (new ReflectionClass(SixDistribution::class))->newInstanceWithoutConstructor();
$code = (string) Storage::table('staff')->where('id', 101)->value('invite_code');
request()->withMiddleware(['client_id' => 0, 'admin_id' => 0]);
Invitations::remember($code);
$cookies = app('cookie')->getCookie();
$token = $cookies['six_distribution_basic_invite'][0];
Db::name('client')->insertAll([['id' => 201, 'create_time' => time()], ['id' => 202, 'create_time' => time()]]);
request()->withCookie(['six_distribution_basic_invite' => $token]);
$edition->afterClientRegister(['id' => 201]);
expect(101, (int) Storage::table('owner')->where('client_id', 201)->value('staff_id'), 'valid link binds the new native client');
request()->withCookie(['six_distribution_basic_invite' => $token . '0']);
$edition->afterClientRegister(['id' => 202]);
expect(0, (int) Storage::table('owner')->where('client_id', 202)->value('staff_id'), 'cookie signature rejects forged invitation');
request()->withCookie(['six_distribution_basic_invite' => $token])->withMiddleware(['admin_id' => 900]);
$edition->afterClientRegister(['id' => 202]);
expect(0, (int) Storage::table('owner')->where('client_id', 202)->value('staff_id'), 'staff-created client cannot consume a public invitation');
request()->withCookie([]);

$key = str_repeat('a', 32);
$id = Payouts::request(101, 2000, 'synthetic-account', $key);
expect($id, Payouts::request(101, 2000, 'synthetic-account', $key), 'request retry returns same row');
denied(static function () { Payouts::request(101, 600, 'synthetic-account', str_repeat('b', 32)); }, 'available balance is reserved');
denied(static function () use ($id) { Payouts::review(101, $id, 'approved', ''); }, 'employees cannot approve their own request');

Db::name('refund_record')->insert(['id' => 700, 'client_id' => 200, 'order_id' => 400, 'host_id' => 600,
    'refund_type' => 'order', 'status' => 'Refunding', 'amount' => '40.00',
    'refund_credit' => '40.00', 'refund_gateway' => '0.00', 'create_time' => time() + 2]);
expect(1, Ledger::statement(101)['holds'], 'pending refund marks commission for review');
denied(static function () use ($id) { Payouts::review(900, $id, 'approved', ''); }, 'pending refund blocks approval');
Db::name('refund_record')->where('id', 700)->update(['status' => 'Refunded']);
Db::name('order')->where('id', 400)->update(['refund_amount' => '40.00', 'status' => 'Refunded']);
expect(1500, Ledger::statement(101)['earned'], 'native refund reduced accumulated commission');
denied(static function () use ($id) { Payouts::review(900, $id, 'approved', ''); }, 'refund-reduced earnings cannot fund an old request');

Payouts::review(900, $id, 'rejected', '');
expect(0, Payouts::reserved(101), 'rejection releases reservation');
$id = Payouts::request(101, 1500, 'synthetic-account', str_repeat('c', 32));
Payouts::review(900, $id, 'approved', '');
Payouts::review(900, $id, 'paid', 'synthetic-reference');
expect('paid', (string) Storage::table('withdrawal')->where('id', $id)->value('state'), 'payment reference records final state');
expect(1500, Payouts::reserved(101), 'paid amount remains reserved');

Db::name('refund_record')->insert(['id' => 701, 'client_id' => 200, 'order_id' => 0, 'host_id' => 600,
    'refund_type' => 'addon', 'status' => 'Refunded', 'amount' => '10.00',
    'refund_credit' => '10.00', 'refund_gateway' => '0.00', 'create_time' => time() + 3]);
expect(1, Ledger::statement(101)['holds'], 'cross-period product refund stays held before finance review');
Ledger::resolveRefund(900, 400, 1200, 'synthetic native refund reconciliation #701');
expect(1200, Ledger::statement(101)['earned'], 'reviewed refund freezes conservative commission');
expect(0, Ledger::statement(101)['holds'], 'resolved refund no longer blocks unrelated orders');
Db::name('refund_record')->where('id', 701)->update(['refund_credit' => '20.00', 'amount' => '20.00']);
expect(1, Ledger::statement(101)['holds'], 'changed native refund invalidates old resolution');
Db::name('refund_record')->where('id', 701)->update(['refund_credit' => '0.00', 'refund_gateway' => '0.00']);
denied(static function () { Ledger::resolveRefund(900, 400, 1000, 'synthetic unresolved refund channels #701'); },
    'completed refund with unknown credit and gateway amounts cannot be resolved');
expect(1, Ledger::statement(101)['holds'], 'unknown refund destination keeps commission held');

$controllerName = CenterController::class;
$rules = [
    ['id' => 1, 'name' => $controllerName . '::overview'],
    ['id' => 2, 'name' => $controllerName . '::withdraw'],
    ['id' => 3, 'name' => $controllerName . '::review'],
];
Db::name('auth_rule')->insertAll($rules);
Db::name('auth')->insertAll([['id' => 1], ['id' => 2]]);
Db::name('auth_rule_link')->insertAll([
    ['auth_rule_id' => 1, 'auth_id' => 1], ['auth_rule_id' => 2, 'auth_id' => 1],
    ['auth_rule_id' => 1, 'auth_id' => 2], ['auth_rule_id' => 3, 'auth_id' => 2],
]);
Db::name('auth_link')->insertAll([['auth_id' => 1, 'admin_role_id' => 1], ['auth_id' => 2, 'admin_role_id' => 2]]);
Db::name('admin_role')->insertAll([['id' => 1], ['id' => 2]]);
Db::name('admin_role_link')->insertAll([
    ['admin_role_id' => 1, 'admin_id' => 101], ['admin_role_id' => 1, 'admin_id' => 102], ['admin_role_id' => 2, 'admin_id' => 900],
]);
$reflection = new ReflectionClass(CenterController::class);
$controller = $reflection->newInstanceWithoutConstructor();
$requestField = $reflection->getProperty('request');
if (PHP_VERSION_ID < 80100) {
    $requestField->setAccessible(true);
}
$requestField->setValue($controller, request());

request()->withMiddleware(['admin_id' => 101])->withGet(['employee' => '102']);
$view = $controller->overview()->getData();
expect(200, $view['status'], 'employee sees personal page');
expect(null, $view['data']['review'], 'employee cannot inspect finance data through a request parameter');
expect([201], array_map('intval', $view['data']['personal']['customers']), 'employee only sees assigned customer');
expect(403, $controller->review()->getData()['status'], 'employee cannot call review directly');
request()->withMiddleware(['admin_id' => 900])->withGet(['employee' => '101']);
$view = $controller->overview()->getData();
expect(200, $view['status'], 'finance role sees finance page');
expect(null, $view['data']['personal'], 'finance alone gives no employee identity');
expect(101, $view['data']['review']['balance']['employee'], 'finance sees selected employee earnings');
request()->withMiddleware(['admin_id' => 0]);
expect(403, $controller->overview()->getData()['status'], 'anonymous caller denied');

Db::name('order')->insert(['id' => 401, 'client_id' => 200, 'status' => 'Paid', 'amount' => '100.00',
    'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 1]);
Db::name('order_item')->insert(['id' => 501, 'order_id' => 401, 'client_id' => 200, 'product_id' => 300,
    'host_id' => 601, 'type' => 'host', 'amount' => '100.00']);
denied(static function () { Ledger::restore(900, 401, 101, [300 => 2500], ''); },
    'missing payment-time evidence cannot be restored');
Ledger::restore(900, 401, 101, [300 => 2500], 'synthetic payment-time assignment and rate audit');
Ledger::restore(900, 401, 101, [300 => 2500], 'synthetic payment-time assignment and rate audit');
expect(10000, (int) Storage::table('order_snapshot')->where('order_id', 401)->value('amount_cents'),
    'restored order keeps its native paid amount in cents');
expect(101, (int) Storage::table('order_snapshot')->where('order_id', 401)->value('staff_id'),
    'recovery uses attested payment-time owner rather than current owner');
expect(2, (int) Storage::table('order_snapshot')->count(), 'repeat restoration is idempotent');

// A long-lived employee must still see and reconcile every frozen order.
$extraOrders = [];
$extraSnapshots = [];
for ($offset = 1; $offset <= 2500; $offset++) {
    $orderId = 1000 + $offset;
    $extraOrders[] = ['id' => $orderId, 'client_id' => 200, 'status' => 'Paid', 'amount' => '0.00',
        'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 100];
    $extraSnapshots[] = ['order_id' => $orderId, 'staff_id' => 101, 'client_id' => 200,
        'paid_at' => time() + 100, 'amount_cents' => 0, 'items_json' => '[]', 'issue' => 'order_lines'];
    if (count($extraOrders) === 100) {
        Db::name('order')->insertAll($extraOrders);
        Storage::table('order_snapshot')->insertAll($extraSnapshots);
        $extraOrders = $extraSnapshots = [];
    }
}
$longLedger = Ledger::statement(101);
expect(2501, $longLedger['holds'], 'every historical held order is reconciled after 2500 snapshots');
expect(30, count($longLedger['orders']), 'recent list remains bounded after 2500 snapshots');

// One disputed order must not consume the separate, verified commission of the same employee.
Staff::assign(202, 102);
foreach ([402 => 602, 403 => 603] as $orderId => $hostId) {
    Db::name('order')->insert(['id' => $orderId, 'client_id' => 202, 'status' => 'Paid', 'amount' => '100.00',
        'refund_amount' => '0.00', 'type' => 'new', 'pay_time' => time() + 1]);
    Db::name('order_item')->insert(['id' => $orderId + 100, 'order_id' => $orderId, 'client_id' => 202,
        'product_id' => 300, 'host_id' => $hostId, 'type' => 'host', 'amount' => '100.00']);
    Ledger::capture($orderId);
}
Db::name('refund_record')->insert(['id' => 702, 'client_id' => 202, 'order_id' => 402, 'host_id' => 602,
    'refund_type' => 'order', 'status' => 'Refunding', 'amount' => '40.00',
    'refund_credit' => '40.00', 'refund_gateway' => '0.00', 'create_time' => time() + 2]);
$separate = Ledger::statement(102);
expect(1, $separate['holds'], 'unresolved order is still visible as a hold');
expect(5000, $separate['earned'], 'only the unrelated confirmed order contributes to earnings');
denied(static function () { Payouts::request(102, 5001, 'synthetic-account', str_repeat('d', 32)); },
    'request cannot exceed confirmed net earnings');
$separateId = Payouts::request(102, 4000, 'synthetic-account', str_repeat('e', 32));
expect($separateId, Payouts::request(102, 4000, 'synthetic-account', str_repeat('e', 32)),
    'confirmed earnings request remains idempotent alongside a hold');
Payouts::review(900, $separateId, 'approved', '');
expect(4000, Payouts::reserved(102), 'approved request reserves only confirmed funds');
Payouts::review(900, $separateId, 'paid', 'synthetic-payment-402');
expect(4000, Payouts::reserved(102), 'paid request remains deducted from confirmed funds');
denied(static function () { Payouts::request(102, 1001, 'synthetic-account', str_repeat('f', 32)); },
    'paid reservation prevents spending one cent beyond the remaining confirmed amount');
$remainingId = Payouts::request(102, 1000, 'synthetic-account', str_repeat('f', 32));
Payouts::review(900, $remainingId, 'approved', '');
expect(5000, Payouts::reserved(102), 'pending and paid reservations conserve the full confirmed amount');

if ($socket !== '') {
    $edition->uninstall();
    expect(2504, (int) Storage::table('order_snapshot')->count(), 'uninstall retains plugin records');
    foreach (['withdrawal', 'recovery', 'refund_resolution', 'order_snapshot', 'rate', 'owner', 'staff'] as $name) {
        Db::execute('DROP TABLE `' . Storage::table($name)->getTable() . '`');
    }
}

echo 'V10 ORM synthetic invitation, accounting and permission flows passed (' . ($socket === '' ? 'SQLite' : 'MySQL') . ").\n";
