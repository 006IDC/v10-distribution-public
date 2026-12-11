<?php

namespace addon\six_distribution\controller;

use addon\six_distribution\service\Ledger;
use addon\six_distribution\service\Money;
use addon\six_distribution\service\Payouts;
use addon\six_distribution\service\Staff;
use addon\six_distribution\service\Storage;
use app\admin\model\AuthRuleModel;
use app\event\controller\PluginAdminBaseController;
use think\facade\Db;

class CenterController extends PluginAdminBaseController
{
    public function overview()
    {
        return $this->respond('overview', function (int $id, array $grants): array {
            $staff = $grants['withdraw']
                ? Storage::table('staff')->where('id', $id)->where('enabled', 1)->find()
                : null;
            $personal = null;
            if ($staff) {
                $statement = Ledger::statement($id);
                $statement['available'] = (string) ($statement['earned'] - Payouts::reserved($id));
                $statement['earned'] = (string) $statement['earned'];
                $personal = [
                    'invite' => '/six-distribution/invite/' . $staff['invite_code'],
                    'customers' => Storage::table('owner')->where('staff_id', $id)->order('client_id', 'desc')
                        ->column('client_id'),
                    'statement' => $statement,
                    'requests' => Storage::table('withdrawal')->where('staff_id', $id)->order('id', 'desc')
                        ->field('id,amount_cents,state,reference')->limit(30)->select()->toArray(),
                ];
            }

            $manage = $grants['manage'] ? [
                'staff' => Storage::table('staff')->field('id,enabled')->order('id', 'desc')->limit(50)->select()->toArray(),
                'owners' => Storage::table('owner')->field('client_id,staff_id')->order('client_id', 'desc')->limit(50)->select()->toArray(),
                'rates' => Storage::table('rate')->order('product_id', 'desc')->limit(50)->select()->toArray(),
            ] : null;

            $review = null;
            if ($grants['review']) {
                $employeeId = $this->id(['employee' => $this->request->get('employee', '0')], 'employee', true);
                $balance = null;
                if ($employeeId > 0 && Storage::table('staff')->where('id', $employeeId)->value('id')) {
                    $ledger = Ledger::statement($employeeId);
                    $balance = [
                        'employee' => $employeeId, 'holds' => $ledger['holds'],
                        'earned' => (string) $ledger['earned'],
                        'available' => (string) ($ledger['earned'] - Payouts::reserved($employeeId)),
                    ];
                }
                $review = [
                    'balance' => $balance,
                    'open' => Storage::table('withdrawal')->whereIn('state', ['pending', 'approved'])
                        ->field('id,staff_id,amount_cents,account,state')->order('id')->limit(50)->select()->toArray(),
                    'closed' => Storage::table('withdrawal')->whereIn('state', ['rejected', 'paid'])
                        ->field('id,staff_id,amount_cents,state,reference')->order('id', 'desc')->limit(50)->select()->toArray(),
                ];
            }

            return ['personal' => $personal, 'manage' => $manage, 'review' => $review];
        });
    }

    public function withdraw()
    {
        return $this->respond('withdraw', function (int $id): array {
            $this->requirePost();
            $data = $this->request->post();
            $amount = Money::cents($this->string($data, 'amount'));
            return ['id' => Payouts::request($id, $amount, $this->string($data, 'account'), $this->string($data, 'request_key'))];
        });
    }

    public function manage()
    {
        return $this->respond('manage', function (): array {
            $this->requirePost();
            $data = $this->request->post();
            switch ($this->string($data, 'form')) {
                case 'staff':
                    $enabled = $this->string($data, 'enabled');
                    if (!in_array($enabled, ['0', '1'], true)) {
                        throw new \DomainException('请选择有效的销售状态。');
                    }
                    Staff::setStatus($this->id($data, 'staff_id'), $enabled === '1');
                    break;
                case 'owner':
                    Staff::assign($this->id($data, 'client_id'), $this->id($data, 'staff_id', true));
                    break;
                case 'rate':
                    Staff::rate($this->id($data, 'product_id'), Money::cents($this->string($data, 'percentage')));
                    break;
                default:
                    throw new \DomainException('请从设置表单提交。');
            }
            return [];
        });
    }

    public function review()
    {
        return $this->respond('review', function (int $actor): array {
            $this->requirePost();
            $data = $this->request->post();
            if (($data['form'] ?? '') === 'recovery') {
                Ledger::restore($actor, $this->id($data, 'order_id'), $this->id($data, 'staff_id'),
                    $this->paymentRates($this->string($data, 'rates')),
                    $this->string($data, 'reference'));
                return [];
            }
            if (($data['form'] ?? '') === 'refund') {
                Ledger::resolveRefund($actor, $this->id($data, 'order_id'),
                    Money::cents($this->string($data, 'commission')),
                    $this->string($data, 'reference'));
                return [];
            }
            Payouts::review($actor, $this->id($data, 'id'), $this->string($data, 'state'), $this->string($data, 'reference'));
            return [];
        });
    }

    private function respond(string $action, callable $callback)
    {
        try {
            $adminId = (int) get_admin_id();
            if (!$adminId || !Db::name('admin')->where('id', $adminId)->where('status', 1)->value('id')
                || !Storage::enabled()) {
                return json(['status' => 403, 'msg' => '请使用有权限的管理员账号访问已启用的销售中心。']);
            }

            $rules = (new AuthRuleModel())->getAdminAuthRule($adminId);
            if ($adminId !== 1 && !in_array(__CLASS__ . '::' . $action, $rules, true)) {
                return json(['status' => 403, 'msg' => '当前角色没有所需权限。']);
            }

            $grants = [];
            foreach (['manage', 'review', 'withdraw'] as $right) {
                $grants[$right] = $adminId === 1 || in_array(__CLASS__ . '::' . $right, $rules, true);
            }
            return json(['status' => 200, 'data' => $callback($adminId, $grants)]);
        } catch (\DomainException | \InvalidArgumentException $e) {
            return json(['status' => 400, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            error_log('[SixDistribution] Administrative request failed at ' . $action);
            return json(['status' => 500, 'msg' => '操作未完成，请稍后重试。']);
        }
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            throw new \DomainException('请通过页面表单提交。');
        }
    }

    private function string(array $data, string $key): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value) && !is_int($value)) {
            throw new \DomainException('请求参数格式无效。');
        }
        return trim((string) $value);
    }

    private function id(array $data, string $key, bool $allowZero = false): int
    {
        $value = $this->string($data, $key);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,14})$/D', $value) || (!$allowZero && $value === '0')) {
            throw new \DomainException('请填写有效的编号。');
        }
        return (int) $value;
    }

    private function paymentRates(string $input): array
    {
        $rates = [];
        foreach (preg_split('/[,，\n]+/', $input) as $entry) {
            $entry = trim($entry);
            if (!preg_match('/^([1-9][0-9]*):([0-9]{1,3}(?:\.[0-9]{1,2})?)$/D', $entry, $match)) {
                throw new \DomainException('原商品比例请按「商品编号:百分比」逐项填写。');
            }
            $product = (int) $match[1];
            if (isset($rates[$product])) {
                throw new \DomainException('原商品比例有重复商品。');
            }
            $rates[$product] = Money::cents($match[2]);
            if ($rates[$product] > 10000) {
                throw new \DomainException('提成比例不可超过 100%。');
            }
        }
        return $rates;
    }
}
