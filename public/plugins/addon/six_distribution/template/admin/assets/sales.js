(function () {
  'use strict';

  const adminPath = window.location.pathname.split('/')[1];
  const endpoint = '/' + adminPath + '/addon';
  const params = (action) => ({_plugin: 'six_distribution', _controller: 'center', _action: action});

  function result(response) {
    const payload = response.data;
    if (!payload || Number(payload.status) !== 200) {
      throw new Error(payload && payload.msg ? payload.msg : '请求失败，请刷新重试。');
    }
    return payload.data;
  }

  function newRequestKey() {
    const bytes = window.crypto.getRandomValues(new Uint8Array(16));
    return Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
  }

  new Vue({
    el: '#six-distribution-basic',
    data: {
      busy: false,
      data: null,
      error: '',
      message: '',
      employee: 0,
      states: {pending: '待审核', approved: '待打款', rejected: '已拒绝', paid: '已打款'},
      orders: {
        order_lines: '订单项与订单金额待核对',
        order_changed: '订单金额或状态待核对',
        refund_scope: '退款范围待核对',
        refund_pending: '原生退款处理中',
        refund_total: '退款合计待核对',
        host_refund: '产品周期退款待核对'
      },
      staff: {form: 'staff', staff_id: '', enabled: '1'},
      owner: {form: 'owner', client_id: '', staff_id: ''},
      rate: {form: 'rate', product_id: '', percentage: ''},
      withdrawal: {amount: '', account: '', request_key: ''},
      decision: {id: '', state: 'approved', reference: ''},
      refundReview: {form: 'refund', order_id: '', commission: '', reference: ''},
      recovery: {form: 'recovery', order_id: '', staff_id: '', rates: '', reference: ''}
    },
    computed: {
      invite() {
        return window.location.origin + this.data.personal.invite;
      }
    },
    mounted() {
      this.load();
    },
    methods: {
      money(value) {
        const cents = BigInt(value || 0);
        const absolute = cents < 0n ? -cents : cents;
        return (cents < 0n ? '-' : '') + absolute / 100n + '.' + String(absolute % 100n).padStart(2, '0');
      },
      async read() {
        this.data = result(await Axios.get(endpoint, {baseURL: '', params: {...params('overview'), employee: this.employee}}));
      },
      checkEmployee(id) {
        this.employee = id;
        this.load();
      },
      async load() {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        this.message = '';
        try {
          await this.read();
        } catch (e) {
          this.data = null;
          this.error = e.message;
        } finally {
          this.busy = false;
        }
      },
      async mutate(action, form, message, afterSave) {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        this.message = '';
        try {
          result(await Axios.post(endpoint, form, {baseURL: '', params: params(action)}));
          this.message = message;
          if (afterSave) afterSave();
          await this.read();
        } catch (e) {
          this.error = e.message;
          if (this.message) this.data = null;
        } finally {
          this.busy = false;
        }
      },
      sendWithdrawal() {
        if (!this.withdrawal.request_key) this.withdrawal.request_key = newRequestKey();
        this.mutate('withdraw', this.withdrawal, '提现申请已提交。', () => {
          this.withdrawal = {amount: '', account: '', request_key: ''};
        });
      }
    }
  });
}());
