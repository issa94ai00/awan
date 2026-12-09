<template>
  <div class="erd-diag-tab" dir="rtl">
    <!-- Top Hero Banner -->
    <div class="diag-banner">
      <div class="diag-banner-text">
        <div class="diag-title-row">
          <span class="diag-badge-erd">مبني على ERD</span>
          <h2>تشخيص النظام وفحص سلامة البيانات</h2>
        </div>
        <p class="diag-desc">
          فحوص مباشرة للقراءة فقط تحاكي توثيق ومخطط العلاقات (erd.html): تدقيق سلامة القيود والمفاتيح الأجنبية، اتساق تدفق الطلبات، والمنطق المحاسبي وكلفة المخزون.
        </p>
        <div class="diag-meta-row">
          <span v-if="snapshot.generated_at" class="meta-item">
            آخر فحص: <b>{{ formatWhen(snapshot.generated_at) }}</b> ({{ ago }})
          </span>
          <span v-else class="meta-item">لم يُجرَ أي فحص بعد.</span>
          <span v-if="snapshot.duration_ms" class="meta-item duration">
            مدة المعالجة: {{ (snapshot.duration_ms / 1000).toFixed(1) }} ثانية
          </span>
        </div>
      </div>

      <div class="diag-actions">
        <el-button
          type="primary"
          :icon="Refresh"
          :loading="running"
          @click="runNow"
        >
          {{ running ? 'جارٍ الفحص…' : 'فحص النظام الآن' }}
        </el-button>

        <a :href="erdUrl" target="_blank" rel="noopener">
          <el-button :icon="Compass">
            مخطط ERD التفاعلي ↗
          </el-button>
        </a>

        <el-button
          :icon="Download"
          :disabled="!issues.length"
          :loading="exporting"
          @click="exportCsv"
        >
          تصدير CSV
        </el-button>

        <router-link to="/admin/system-health">
          <el-button text class="details-btn">
            صفحة التشخيص الموسعة ←
          </el-button>
        </router-link>
      </div>
    </div>

    <!-- Alert / Errors -->
    <el-alert v-if="error" :title="error" type="error" show-icon class="mb-4" :closable="true" @close="error = ''" />

    <!-- Loading State -->
    <div v-if="loading" class="diag-loading-box">
      <el-icon class="is-loading" :size="30"><Refresh /></el-icon>
      <p>جارٍ تحميل بيانات تشخيص النظام ومخطط العلاقات…</p>
    </div>

    <!-- No prior scan state -->
    <div v-else-if="snapshot.score === null" class="diag-empty-box">
      <div class="empty-icon"><el-icon :size="48" color="#6366f1"><Monitor /></el-icon></div>
      <h3>مرحباً بك في أداة تشخيص النظام بالاعتماد على ERD</h3>
      <p>لم يتم تشغيل أي فحص مسجل حتى الآن. ابدأ أول فحص لفحص سلامة البيانات وتدفق العمل وتطابق الكلفة.</p>
      <el-button type="primary" size="large" :loading="running" @click="runNow">
        بدء فحص النظام الفوري
      </el-button>
    </div>

    <template v-else>
      <!-- Main Overview Cards Grid -->
      <div class="diag-kpi-grid">
        <!-- Overall Score Card -->
        <div class="diag-kpi-card score-card">
          <div class="score-circle-wrap">
            <svg viewBox="0 0 120 120" class="score-svg" role="img" :aria-label="`الدرجة الإجمالية ${snapshot.score} من 100`">
              <circle cx="60" cy="60" r="52" fill="none" stroke="#e2e8f0" stroke-width="12" />
              <circle
                cx="60" cy="60" r="52" fill="none"
                :stroke="scoreColor(snapshot.score)"
                stroke-width="12" stroke-linecap="round"
                :stroke-dasharray="`${(snapshot.score / 100) * 326.7} 326.7`"
                transform="rotate(-90 60 60)"
              />
              <text x="60" y="66" text-anchor="middle" font-size="28" font-weight="800" fill="#0f172a">{{ snapshot.score }}</text>
            </svg>
          </div>
          <div class="score-info">
            <span class="score-label">مؤشر صحة النظام</span>
            <h3 :style="{ color: scoreColor(snapshot.score) }">{{ verdict }}</h3>
            <span v-if="delta !== null" class="score-delta" :class="delta >= 0 ? 'up' : 'down'">
              {{ delta > 0 ? '▲' : delta < 0 ? '▼' : '■' }} {{ Math.abs(delta) }} عن الفحص السابق
            </span>
            <span v-else class="text-xs text-slate-400">الفحص الأول المسجل</span>
          </div>
        </div>

        <!-- Severity Totals -->
        <div
          v-for="s in sevCards"
          :key="s.key"
          class="diag-kpi-card stat-card"
          :class="[s.borderClass, sevFilter === s.key ? 'filter-active' : '']"
          @click="toggleSevFilter(s.key)"
        >
          <div class="stat-top">
            <span class="stat-title">{{ s.label }}</span>
            <span class="stat-badge" :class="s.badgeClass">{{ s.badgeText }}</span>
          </div>
          <div class="stat-number" :class="s.textClass">{{ snapshot.totals[s.key] || 0 }}</div>
          <span class="stat-hint">{{ s.hint }}</span>
        </div>

        <!-- Database ERD Scope -->
        <div class="diag-kpi-card db-card">
          <div class="stat-top">
            <span class="stat-title">قاعدة البيانات و ERD</span>
            <span class="stat-badge bg-indigo-50 text-indigo-700">71 جدولاً</span>
          </div>
          <div class="stat-number text-slate-800">10 وحدات</div>
          <span class="stat-hint">علاقات محكمة، فهارس وتدقيق آلي</span>
        </div>
      </div>

      <!-- Trend Sparkline -->
      <div v-if="trend.length > 1" class="trend-box">
        <div class="trend-head">
          <span class="trend-title">تطور مؤشر صحة النظام (آخر {{ trend.length }} فحص)</span>
          <span class="trend-meta">النطاق 60 - 100</span>
        </div>
        <svg viewBox="0 0 600 70" class="trend-svg" preserveAspectRatio="none">
          <line x1="0" x2="600" y1="10" y2="10" stroke="#f1f5f9" stroke-dasharray="3 3" />
          <line x1="0" x2="600" y1="60" y2="60" stroke="#f1f5f9" stroke-dasharray="3 3" />
          <polyline
            :points="trendPoints"
            fill="none"
            :stroke="scoreColor(snapshot.score)"
            stroke-width="2.5"
            stroke-linejoin="round"
            vector-effect="non-scaling-stroke"
          />
        </svg>
      </div>

      <!-- Diagnostic Sections from ERD -->
      <div class="sections-grid">
        <div
          v-for="s in snapshot.sections"
          :key="s.key"
          class="sec-card"
          :class="sectionFilter === s.key ? 'sec-active' : ''"
          @click="toggleSectionFilter(s.key)"
        >
          <div class="sec-top">
            <div class="sec-info">
              <span class="sec-icon"><component :is="sectionIcon(s.key)" /></span>
              <span class="sec-label">{{ s.label }}</span>
            </div>
            <span class="sec-score" :style="{ color: scoreColor(s.score) }">
              {{ s.failed ? '—' : `${s.score ?? 100}%` }}
            </span>
          </div>
          <div class="sec-progress-bg">
            <div class="sec-progress-bar" :style="{ width: `${s.score || 0}%`, background: scoreColor(s.score) }"></div>
          </div>
          <div class="sec-footer">
            <span v-if="s.failed" class="text-red-500 font-bold">تعذّر تشغيل الفحص</span>
            <span v-else class="text-slate-500">
              {{ (s.total || 0) - (s.counts?.ok || 0) }} تنبيه من أصل {{ s.total || 0 }} فحصاً
            </span>
            <span class="sec-click-hint">{{ sectionFilter === s.key ? 'إلغاء التصفية' : 'تصفية المشاكل' }}</span>
          </div>
        </div>
      </div>

      <!-- Issues List Section -->
      <div class="issues-box">
        <div class="issues-toolbar">
          <div class="issues-title-wrap">
            <h3>قائمة نتائج الفحص والملاحظات</h3>
            <span class="issues-count">({{ filtered.length }} نتيجة)</span>
          </div>

          <div class="issues-filters">
            <el-input
              v-model="search"
              :prefix-icon="Search"
              clearable
              placeholder="بحث في الفحوصات أو الجداول…"
              class="search-input"
            />

            <el-radio-group v-model="sevFilter" size="small">
              <el-radio-button value="all">الكل ({{ issues.length }})</el-radio-button>
              <el-radio-button value="critical">حرج ({{ snapshot.totals.critical || 0 }})</el-radio-button>
              <el-radio-button value="warning">تحذير ({{ snapshot.totals.warning || 0 }})</el-radio-button>
              <el-radio-button value="info">ملاحظة ({{ snapshot.totals.info || 0 }})</el-radio-button>
            </el-radio-group>
          </div>
        </div>

        <div v-if="!filtered.length" class="empty-issues">
          <el-icon :size="36" color="#10b981"><CircleCheckFilled /></el-icon>
          <p>{{ issues.length ? 'لا توجد نتائج مطابقة للتصفية الحالية.' : 'جميع الفحوصات سليمة تماماً — لا توجد أية مشاكل أو أخطاء.' }}</p>
        </div>

        <div v-else class="issues-list">
          <div
            v-for="i in filtered"
            :key="i.id"
            class="issue-row"
            :class="{ open: openId === i.id }"
          >
            <div class="issue-header" @click="toggleIssue(i.id)">
              <span class="sev-badge" :class="`sev-${i.severity}`">{{ sevLabel[i.severity] }}</span>
              <div class="issue-main">
                <span class="issue-title">{{ i.title }}</span>
                <span class="issue-sub">{{ sectionLabel(i.section) }} · {{ i.category_label }}</span>
              </div>
              <span v-if="isNew(i)" class="new-chip">جديد</span>
              <span class="issue-count tabular-nums" title="عدد السجلات المتأثرة">{{ i.count }}</span>
              <span class="arrow-indicator">{{ openId === i.id ? '▴' : '▾' }}</span>
            </div>

            <!-- Expandable detail view -->
            <div v-if="openId === i.id" class="issue-body">
              <div v-if="i.error" class="issue-error-callout">
                <b>خطأ أثناء التنفيذ:</b> {{ i.error }}
              </div>

              <div class="issue-explain-grid">
                <div class="explain-item">
                  <span class="explain-label">💡 لماذا يهم هذا الفحص:</span>
                  <p class="explain-text">{{ i.why }}</p>
                </div>
                <div class="explain-item">
                  <span class="explain-label">🛠️ الإصلاح المقترح:</span>
                  <p class="explain-text fix-text">{{ i.fix }}</p>
                </div>
              </div>

              <!-- Affected Records Preview -->
              <div v-if="i.items && i.items.length" class="items-preview-wrap">
                <div class="preview-header">
                  <span>السجلات المعنية (عينة من {{ i.count }} سجل):</span>
                </div>
                <div class="preview-table-box">
                  <table class="preview-table">
                    <thead>
                      <tr>
                        <th>الجدول / الحقل</th>
                        <th>التفاصيل المكتشفة</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="(it, idx) in i.items" :key="idx">
                        <td class="tbl-name" dir="ltr">{{ it.table || it.loc || '—' }}</td>
                        <td class="tbl-detail">{{ it.detail }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>

              <div class="issue-foot">
                <a :href="erdSectionUrl(i)" target="_blank" rel="noopener" class="erd-link-btn">
                  فتح هذا الفحص في وثيقة ERD التفاعلية ↗
                </a>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Quick Modules Launcher for ERD -->
      <div class="erd-modules-panel">
        <div class="panel-head">
          <div class="panel-head-title">
            <el-icon><Compass /></el-icon>
            <h4>وحدات قاعدة البيانات في مخطط ERD</h4>
          </div>
          <span class="panel-head-sub">انقر على أي وحدة للاطلاع على مخطط جداولها في صفحة ERD</span>
        </div>
        <div class="module-chips">
          <a
            v-for="grp in ERD_GROUPS"
            :key="grp.id"
            :href="`${erdUrl}#scope=${grp.id}`"
            target="_blank"
            rel="noopener"
            class="mod-chip"
          >
            <span class="mod-name">{{ grp.label }}</span>
            <span class="mod-cnt">{{ grp.count }} جداول</span>
          </a>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount } from 'vue';
import { ElMessage } from 'element-plus';
import {
  Refresh, Download, Search, Compass, Monitor, CircleCheckFilled,
  Odometer, Checked, Coin
} from '@element-plus/icons-vue';
import diagnostics from '@/services/systemDiagnostics';

const snapshot = reactive({
  score: null,
  generated_at: null,
  duration_ms: 0,
  totals: {},
  sections: [],
  issues: [],
  history: [],
  erd: null,
});

const loading = ref(true);
const running = ref(false);
const exporting = ref(false);
const error = ref('');
const search = ref('');
const sevFilter = ref('all');
const sectionFilter = ref('all');
const openId = ref(null);
const now = ref(Date.now());
let timer = null;

const erdUrl = computed(() => snapshot.erd?.url || '/erd.html');

const sevLabel = { critical: 'حرج', error: 'خطأ', warning: 'تحذير', info: 'ملاحظة' };
const sevCards = [
  { key: 'critical', label: 'المشاكل الحرجة', badgeText: 'أولوية قصوى', badgeClass: 'bg-red-50 text-red-700', textClass: 'text-red-600', borderClass: 'border-red-200', hint: 'تتطلب تدخلاً فورياً' },
  { key: 'warning', label: 'التنبيهات', badgeText: 'انتباه', badgeClass: 'bg-amber-50 text-amber-700', textClass: 'text-amber-600', borderClass: 'border-amber-200', hint: 'مخالفات محتملة لقواعد العمل' },
  { key: 'info', label: 'الملاحظات', badgeText: 'تحسينات', badgeClass: 'bg-sky-50 text-sky-700', textClass: 'text-sky-600', borderClass: 'border-sky-200', hint: 'فوارق طفيفة أو تنسيق' },
];

const ERD_GROUPS = [
  { id: 'accounting', label: 'المحاسبة والمالية', count: 16 },
  { id: 'sales', label: 'المبيعات والطلبات', count: 21 },
  { id: 'purchases', label: 'المشتريات والموردون', count: 8 },
  { id: 'inventory', label: 'المخزون والمستودعات', count: 17 },
  { id: 'products', label: 'المنتجات والتصنيع', count: 11 },
  { id: 'crm', label: 'العملاء وخدمة العملاء', count: 11 },
  { id: 'hr', label: 'الموارد البشرية', count: 6 },
  { id: 'access', label: 'المستخدمون والصلاحيات', count: 11 },
  { id: 'analytics', label: 'التقارير والتحليلات', count: 9 },
  { id: 'system', label: 'النظام والإعدادات', count: 14 },
];

const ERD_TAB = { state: 'diag', workflow: 'flow', logic: 'logic' };

const issues = computed(() => snapshot.issues || []);
const scoreColor = (s) => (s === null || s === undefined ? '#94a3b8' : s >= 85 ? '#16a34a' : s >= 65 ? '#d97706' : '#dc2626');
const verdict = computed(() => (snapshot.score >= 85 ? 'النظام سليم ومستقر' : snapshot.score >= 65 ? 'يحتاج مراجعة ومعالجة' : 'حالة حرجة'));
const sectionLabel = (k) => snapshot.sections.find((s) => s.key === k)?.label || k;

const sectionIcon = (k) => {
  if (k === 'state') return Checked;
  if (k === 'workflow') return Odometer;
  return Coin;
};

const erdSectionUrl = (i) => `${erdUrl.value}#${ERD_TAB[i.section] || 'diag'}`;

const trend = computed(() => (snapshot.history || []).filter((h) => h.score !== null).slice(-30));
const trendPoints = computed(() => {
  const t = trend.value;
  if (t.length < 2) return '';
  const min = Math.min(...t.map((h) => h.score), 60), max = 100;
  return t.map((h, n) => `${(n / (t.length - 1)) * 600},${60 - ((h.score - min) / (max - min)) * 50}`).join(' ');
});

const previous = computed(() => (snapshot.history || []).slice(-2, -1)[0] || null);
const delta = computed(() => (previous.value && previous.value.score !== null ? snapshot.score - previous.value.score : null));
const isNew = (i) => previous.value && !previous.value.issue_ids.includes(i.id);

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase();
  return issues.value.filter((i) =>
    (sevFilter.value === 'all' || i.severity === sevFilter.value) &&
    (sectionFilter.value === 'all' || i.section === sectionFilter.value) &&
    (!q || i.title.toLowerCase().includes(q) || (i.why || '').toLowerCase().includes(q) || (i.items || []).some((it) => (it.detail || '').toLowerCase().includes(q) || (it.table || '').toLowerCase().includes(q))));
});

const formatWhen = (iso) => new Date(iso).toLocaleString('ar-SY-u-nu-latn', { dateStyle: 'medium', timeStyle: 'short' });
const ago = computed(() => {
  if (!snapshot.generated_at) return '';
  const m = Math.max(0, Math.round((now.value - new Date(snapshot.generated_at).getTime()) / 60000));
  return m < 1 ? 'الآن' : m < 60 ? `منذ ${m} دقيقة` : m < 1440 ? `منذ ${Math.round(m / 60)} ساعة` : `منذ ${Math.round(m / 1440)} يوم`;
});

function toggleSevFilter(k) {
  sevFilter.value = sevFilter.value === k ? 'all' : k;
}

function toggleSectionFilter(k) {
  sectionFilter.value = sectionFilter.value === k ? 'all' : k;
}

function toggleIssue(id) {
  openId.value = openId.value === id ? null : id;
}

const apply = (d) => {
  Object.assign(snapshot, { history: [], erd: null, ...d });
};

async function load() {
  try {
    const res = await diagnostics.get();
    apply(res.data?.data || res.data || {});
  } catch (e) {
    error.value = 'تعذّر تحميل نتائج التشخيص.';
  } finally {
    loading.value = false;
  }
}

async function runNow() {
  running.value = true;
  error.value = '';
  try {
    const res = await diagnostics.run();
    apply(res.data?.data || res.data || {});
    ElMessage.success('اكتمل فحص النظام بنجاح وتحديث النتائج.');
  } catch (e) {
    error.value = 'فشل تنفيذ فحص التشخيص. تأكد من إمكانية الاتصال بالخادم.';
  } finally {
    running.value = false;
  }
}

async function exportCsv() {
  exporting.value = true;
  try {
    const res = await diagnostics.exportCsv();
    const blob = res instanceof Blob ? res : new Blob([res]);
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `system-diagnostics-${new Date().toISOString().slice(0, 10)}.csv`;
    a.click();
    URL.revokeObjectURL(url);
    ElMessage.success('تم تنزيل ملف التقرير بنجاح.');
  } catch (e) {
    ElMessage.error('فشل تصدير التقرير');
  } finally {
    exporting.value = false;
  }
}

onMounted(() => {
  load();
  timer = setInterval(() => { now.value = Date.now(); }, 60000);
});

onBeforeUnmount(() => {
  if (timer) clearInterval(timer);
});
</script>

<style scoped>
.erd-diag-tab {
  display: flex;
  flex-direction: column;
  gap: 18px;
  margin-top: 10px;
}

/* Banner */
.diag-banner {
  background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
  color: #fff;
  border-radius: 14px;
  padding: 22px 26px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
  flex-wrap: wrap;
  box-shadow: 0 4px 14px rgba(15, 23, 42, 0.08);
}
.diag-banner-text {
  flex: 1;
  min-width: 280px;
}
.diag-title-row {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 6px;
}
.diag-badge-erd {
  background: rgba(99, 102, 241, 0.25);
  color: #c7d2fe;
  border: 1px solid rgba(129, 140, 248, 0.4);
  font-size: 0.72rem;
  font-weight: 700;
  padding: 2px 10px;
  border-radius: 999px;
}
.diag-title-row h2 {
  margin: 0;
  font-size: 1.35rem;
  font-weight: 800;
  color: #f8fafc;
}
.diag-desc {
  color: #cbd5e1;
  font-size: 0.88rem;
  margin: 6px 0 10px;
  line-height: 1.5;
  max-width: 760px;
}
.diag-meta-row {
  display: flex;
  gap: 16px;
  font-size: 0.78rem;
  color: #94a3b8;
  flex-wrap: wrap;
}
.diag-meta-row b {
  color: #e2e8f0;
}
.meta-item.duration {
  background: rgba(255, 255, 255, 0.08);
  padding: 1px 8px;
  border-radius: 4px;
}
.diag-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.details-btn {
  color: #c7d2fe !important;
}
.details-btn:hover {
  color: #ffffff !important;
}

/* Loading & Empty */
.diag-loading-box, .diag-empty-box {
  background: #fff;
  border-radius: 12px;
  border: 1px dashed #cbd5e1;
  padding: 48px 24px;
  text-align: center;
  color: #64748b;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 14px;
}
.diag-empty-box h3 {
  margin: 0;
  color: #1e293b;
  font-size: 1.2rem;
}
.diag-empty-box p {
  max-width: 520px;
  color: #64748b;
  font-size: 0.9rem;
  margin: 0 0 10px;
}

/* KPI Grid */
.diag-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 14px;
}
.diag-kpi-card {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 16px 18px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
  transition: all 0.2s ease;
}
.score-card {
  display: flex;
  align-items: center;
  gap: 18px;
  grid-column: span 1;
}
@media (min-width: 1024px) {
  .score-card {
    grid-column: span 2;
  }
}
.score-circle-wrap {
  width: 90px;
  height: 90px;
  flex-shrink: 0;
}
.score-svg {
  width: 100%;
  height: 100%;
}
.score-info .score-label {
  font-size: 0.78rem;
  color: #64748b;
}
.score-info h3 {
  margin: 2px 0 4px;
  font-size: 1.25rem;
  font-weight: 800;
}
.score-delta.up { color: #16a34a; font-weight: 700; font-size: 0.8rem; }
.score-delta.down { color: #dc2626; font-weight: 700; font-size: 0.8rem; }

.stat-card {
  cursor: pointer;
}
.stat-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 10px rgba(0, 0, 0, 0.05);
}
.stat-card.filter-active {
  border-color: #6366f1;
  box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.2);
}
.stat-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}
.stat-title {
  font-size: 0.85rem;
  font-weight: 700;
  color: #334155;
}
.stat-badge {
  font-size: 0.68rem;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 999px;
}
.stat-number {
  font-size: 1.85rem;
  font-weight: 800;
  line-height: 1.1;
  font-variant-numeric: tabular-nums;
}
.stat-hint {
  display: block;
  font-size: 0.75rem;
  color: #94a3b8;
  margin-top: 6px;
}

/* Trend */
.trend-box {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 14px 18px;
}
.trend-head {
  display: flex;
  justify-content: space-between;
  font-size: 0.82rem;
  color: #64748b;
  margin-bottom: 8px;
}
.trend-title { font-weight: 700; color: #334155; }
.trend-svg {
  width: 100%;
  height: 55px;
}

/* Sections */
.sections-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 14px;
}
.sec-card {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 16px;
  cursor: pointer;
  transition: all 0.2s ease;
}
.sec-card:hover {
  border-color: #cbd5e1;
}
.sec-card.sec-active {
  border-color: #6366f1;
  box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.15);
}
.sec-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}
.sec-info {
  display: flex;
  align-items: center;
  gap: 8px;
}
.sec-icon {
  color: #6366f1;
  display: flex;
  align-items: center;
}
.sec-label {
  font-weight: 700;
  font-size: 0.95rem;
  color: #1e293b;
}
.sec-score {
  font-size: 1.1rem;
  font-weight: 800;
}
.sec-progress-bg {
  height: 6px;
  background: #f1f5f9;
  border-radius: 999px;
  overflow: hidden;
  margin: 6px 0;
}
.sec-progress-bar {
  height: 100%;
  border-radius: 999px;
  transition: width 0.3s ease;
}
.sec-footer {
  display: flex;
  justify-content: space-between;
  font-size: 0.76rem;
  margin-top: 6px;
}
.sec-click-hint {
  color: #6366f1;
  font-weight: 600;
}

/* Issues Box */
.issues-box {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  overflow: hidden;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
}
.issues-toolbar {
  padding: 14px 18px;
  border-bottom: 1px solid #f1f5f9;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}
.issues-title-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
}
.issues-title-wrap h3 {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 800;
  color: #1e293b;
}
.issues-count {
  font-size: 0.85rem;
  color: #64748b;
}
.issues-filters {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.search-input {
  width: 240px;
}
.empty-issues {
  padding: 40px 20px;
  text-align: center;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  color: #64748b;
}
.empty-issues p {
  margin: 0;
  font-size: 0.95rem;
  font-weight: 600;
}
.issues-list {
  display: flex;
  flex-direction: column;
}
.issue-row {
  border-bottom: 1px solid #f1f5f9;
}
.issue-row:last-child {
  border-bottom: none;
}
.issue-header {
  padding: 12px 18px;
  display: flex;
  align-items: center;
  gap: 12px;
  cursor: pointer;
  transition: background 0.15s ease;
}
.issue-header:hover {
  background: #f8fafc;
}
.sev-badge {
  font-size: 0.72rem;
  font-weight: 800;
  padding: 2px 9px;
  border-radius: 999px;
  white-space: nowrap;
}
.sev-critical { background: #fee2e2; color: #b91c1c; }
.sev-warning { background: #fef3c7; color: #b45309; }
.sev-info { background: #e0f2fe; color: #0369a1; }
.sev-error { background: #f1f5f9; color: #475569; }
.issue-main {
  flex: 1;
  min-width: 0;
}
.issue-title {
  display: block;
  font-size: 0.9rem;
  font-weight: 700;
  color: #1e293b;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.issue-sub {
  display: block;
  font-size: 0.76rem;
  color: #64748b;
  margin-top: 2px;
}
.new-chip {
  font-size: 0.68rem;
  padding: 1px 7px;
  background: #eef2ff;
  color: #4f46e5;
  border-radius: 4px;
  font-weight: 700;
}
.issue-count {
  font-weight: 800;
  color: #475569;
  font-size: 0.92rem;
  min-width: 30px;
  text-align: left;
}
.arrow-indicator {
  color: #94a3b8;
  font-size: 0.9rem;
}

.issue-body {
  padding: 14px 22px 18px;
  background: #fafafa;
  border-top: 1px dashed #e2e8f0;
}
.issue-error-callout {
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
  padding: 8px 12px;
  border-radius: 6px;
  font-size: 0.82rem;
  margin-bottom: 12px;
}
.issue-explain-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
  gap: 12px;
  margin-bottom: 14px;
}
.explain-item {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 10px 14px;
}
.explain-label {
  display: block;
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
  margin-bottom: 4px;
}
.explain-text {
  font-size: 0.84rem;
  color: #475569;
  margin: 0;
  line-height: 1.5;
}
.explain-text.fix-text {
  color: #0f766e;
  font-weight: 600;
}

.items-preview-wrap {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
  margin-bottom: 12px;
}
.preview-header {
  padding: 8px 12px;
  background: #f8fafc;
  font-size: 0.78rem;
  font-weight: 700;
  color: #475569;
  border-bottom: 1px solid #e2e8f0;
}
.preview-table-box {
  max-height: 220px;
  overflow-y: auto;
}
.preview-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.78rem;
}
.preview-table th {
  padding: 6px 12px;
  text-align: right;
  background: #f1f5f9;
  color: #475569;
  font-size: 0.72rem;
}
.preview-table td {
  padding: 6px 12px;
  border-bottom: 1px solid #f1f5f9;
}
.preview-table .tbl-name {
  font-family: monospace;
  color: #6366f1;
  font-weight: 600;
  width: 180px;
}
.preview-table .tbl-detail {
  color: #334155;
}

.issue-foot {
  display: flex;
  justify-content: flex-end;
}
.erd-link-btn {
  color: #4f46e5;
  font-size: 0.8rem;
  font-weight: 700;
  text-decoration: none;
}
.erd-link-btn:hover {
  text-decoration: underline;
}

/* ERD Modules Panel */
.erd-modules-panel {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 16px 20px;
}
.panel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
  flex-wrap: wrap;
  gap: 8px;
}
.panel-head-title {
  display: flex;
  align-items: center;
  gap: 8px;
  color: #1e293b;
}
.panel-head-title h4 {
  margin: 0;
  font-size: 0.95rem;
  font-weight: 800;
}
.panel-head-sub {
  font-size: 0.78rem;
  color: #64748b;
}
.module-chips {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}
.mod-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  text-decoration: none;
  font-size: 0.8rem;
  color: #334155;
  transition: all 0.15s ease;
}
.mod-chip:hover {
  background: #eef2ff;
  border-color: #c7d2fe;
  color: #4f46e5;
}
.mod-name {
  font-weight: 600;
}
.mod-cnt {
  font-size: 0.7rem;
  color: #94a3b8;
  background: #fff;
  padding: 1px 6px;
  border-radius: 999px;
  border: 1px solid #e2e8f0;
}
</style>
