<template>
  <section class="kpi-card" dir="rtl" aria-label="مؤشرات الأداء">
    <header class="kpi-head">
      <b>مؤشرات الأداء الرئيسية</b>
      <span class="muted">آخر {{ days }} يوماً</span>
      <el-select v-model="days" size="small" class="kpi-days" @change="load">
        <el-option v-for="d in [30, 90, 180, 365]" :key="d" :label="`${d} يوماً`" :value="d" />
      </el-select>
    </header>

    <div v-if="error" class="kpi-error">تعذّر تحميل المؤشرات</div>
    <div v-else class="kpi-grid" v-loading="loading">
      <div v-for="m in metrics" :key="m.key" class="kpi-tile" :class="m.tone" :title="m.hint">
        <span class="kpi-label">{{ m.label }}</span>
        <b class="kpi-value">{{ m.text }}</b>
        <span v-if="m.sub" class="kpi-sub">{{ m.sub }}</span>
      </div>
    </div>

    <div v-if="kpis && hasBreakdown" class="kpi-margin">
      <el-button link type="primary" size="small" @click="showMargin = !showMargin">
        {{ showMargin ? 'إخفاء تفصيل الهامش' : 'تفصيل الهامش حسب الصنف والفرع' }}
      </el-button>
      <div v-if="showMargin" class="kpi-margin-grid">
        <div v-for="t in marginTables" :key="t.key">
          <h4>{{ t.title }}</h4>
          <table class="kpi-margin-table">
            <thead><tr><th>{{ t.col }}</th><th>الإيراد</th><th>الهامش</th></tr></thead>
            <tbody>
              <tr v-for="r in t.rows" :key="r.id ?? r.name">
                <td>{{ r.name || '—' }}</td>
                <td dir="ltr">{{ fmt(r.revenue, 'currency') }}</td>
                <td dir="ltr" :class="marginClass(r.margin)">{{ fmt(r.margin, '%') }}</td>
              </tr>
              <tr v-if="!t.rows.length"><td colspan="3" class="muted">لا بيانات بتكلفة مسجلة</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '@/api';

const days = ref(90);
const loading = ref(false);
const error = ref(false);
const kpis = ref(null);
const showMargin = ref(false);

const hasBreakdown = computed(() => !!kpis.value?.gross_margin?.by_product);
const marginClass = (m) => (m === null || m === undefined ? '' : m < 0 ? 'neg' : m < 10 ? 'low' : '');
const marginTables = computed(() => {
  const g = kpis.value?.gross_margin ?? {};
  return [
    { key: 'p', title: 'حسب الصنف (الأعلى إيراداً)', col: 'الصنف', rows: g.by_product ?? [] },
    { key: 'b', title: 'حسب الفرع / المستودع', col: 'الفرع', rows: g.by_branch ?? [] },
  ];
});

const fmt = (v, unit) => {
  if (v === null || v === undefined) return '—';
  const n = Number(v).toLocaleString('en-US', { maximumFractionDigits: 1 });
  return { '%': `${n}%`, days: `${n} يوم`, hours: `${n} ساعة`, orders: n, currency: n }[unit] ?? n;
};

// goal: high = higher is better, low = lower is better, zero = must be zero.
const tone = (k, good, warn) => {
  if (k.value === null || k.value === undefined) return 'neutral';
  const v = Number(k.value);
  if (k.goal === 'zero') return v === 0 ? 'good' : 'bad';
  if (k.goal === 'high') return v >= good ? 'good' : v >= warn ? 'warn' : 'bad';
  return v <= good ? 'good' : v <= warn ? 'warn' : 'bad';
};

const metrics = computed(() => {
  const k = kpis.value;
  if (!k) return [];
  const row = (key, label, t, sub, hint) => ({ key, label, text: fmt(k[key].value, k[key].unit), tone: t, sub, hint });
  return [
    row('inventory_accuracy', 'دقة المخزون', tone(k.inventory_accuracy, 98, 95), `${k.inventory_accuracy.sample} سطر جرد`, 'نسبة أسطر الجرد المطابقة للنظام'),
    row('dso', 'متوسط أيام التحصيل', tone(k.dso, 30, 60), `مستحق ${fmt(k.dso.open_receivables, 'currency')}`, 'DSO'),
    row('order_to_invoice_hours', 'من أمر البيع إلى الفاتورة', tone(k.order_to_invoice_hours, 24, 72), `${k.order_to_invoice_hours.sample} فاتورة`, 'متوسط الزمن'),
    row('stockout_rate', 'نسبة نفاد المخزون', tone(k.stockout_rate, 5, 15), `${k.stockout_rate.out_of_stock} من ${k.stockout_rate.active_products} صنف`, 'الأصناف الفعالة بلا رصيد متاح'),
    row('dead_stock_value', 'قيمة المخزون الراكد', 'neutral', `${k.dead_stock_value.products} صنف بلا حركة ${k.dead_stock_value.window_days} يوماً`, 'مخزون لم يخرج منه شيء'),
    row('gross_margin', 'هامش الربح الإجمالي', tone(k.gross_margin, 20, 10), null, 'على أسطر الفواتير ذات التكلفة المسجلة'),
    row('clean_posting_rate', 'ترحيل بلا تصحيح يدوي', tone(k.clean_posting_rate, 99, 95), `${k.clean_posting_rate.reversed} قيد معكوس`, 'قيود المستندات غير المعكوسة'),
    row('duplicate_field_orders', 'طلبات ميدانية مكررة', tone(k.duplicate_field_orders), null, 'الهدف صفر'),
    row('field_order_to_invoice_hours', 'من طلب الهاتف إلى الفاتورة', tone(k.field_order_to_invoice_hours, 24, 72), `${k.field_order_to_invoice_hours.sample} طلب`, 'متوسط الزمن'),
  ];
});

async function load() {
  loading.value = true;
  error.value = false;
  try {
    const res = await api.get('/analytics/kpis', { params: { days: days.value } });
    kpis.value = (res.data ?? res).kpis;
  } catch (e) {
    error.value = true;
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<style scoped>
.kpi-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 14px 16px; margin-bottom: 16px; }
.kpi-head { display: flex; align-items: center; gap: 10px; margin-bottom: 12px; }
.kpi-head .muted { color: #6b7280; font-size: 12px; }
.kpi-days { width: 110px; margin-inline-start: auto; }
.kpi-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 10px; min-height: 60px; }
.kpi-tile { display: flex; flex-direction: column; gap: 2px; padding: 10px 12px; border-radius: 10px; border: 1px solid #e5e7eb; border-inline-start-width: 4px; }
.kpi-tile.good { border-inline-start-color: #16a34a; }
.kpi-tile.warn { border-inline-start-color: #d97706; }
.kpi-tile.bad { border-inline-start-color: #dc2626; }
.kpi-tile.neutral { border-inline-start-color: #9ca3af; }
.kpi-label { font-size: 12px; color: #4b5563; }
.kpi-value { font-size: 20px; color: #111827; }
.kpi-sub { font-size: 11px; color: #6b7280; }
.kpi-margin { margin-top: 10px; }
.kpi-margin-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; margin-top: 8px; }
.kpi-margin-grid h4 { margin: 0 0 6px; font-size: 13px; color: #374151; }
.kpi-margin-table { width: 100%; border-collapse: collapse; font-size: 12px; }
.kpi-margin-table th, .kpi-margin-table td { padding: 5px 6px; border-bottom: 1px solid #f1f5f9; text-align: start; }
.kpi-margin-table .muted { color: #6b7280; }
.kpi-margin-table .neg { color: #dc2626; font-weight: 600; }
.kpi-margin-table .low { color: #d97706; }
.kpi-error { color: #dc2626; font-size: 13px; }
</style>
