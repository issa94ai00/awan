<template>
  <div class="shc-wrapper" dir="rtl" aria-label="صحة وتشخيص النظام">
    <!-- Loading skeleton -->
    <div v-if="loading && !data" class="shc shc-skeleton">
      <div class="shc-score skeleton-circle"></div>
      <div class="shc-body">
        <div class="skeleton-line w-40"></div>
        <div class="skeleton-line w-72 mt-2"></div>
      </div>
    </div>

    <!-- Empty State: No scan yet -->
    <section v-else-if="!data || data.score === null" class="shc shc-empty">
      <div class="shc-empty-icon">
        <el-icon :size="28" color="#6366f1"><Monitor /></el-icon>
      </div>
      <div class="shc-body">
        <div class="shc-head">
          <b>تشخيص النظام وقاعدة البيانات (ERD)</b>
          <span class="muted">لم يُجرَ أي فحص بعد</span>
        </div>
        <p class="shc-empty-desc">
          افحص اتساق البيانات، تدفق العمل، والمنطق المالي والكلفة استناداً إلى مخطط ERD.
        </p>
      </div>
      <div class="shc-actions">
        <el-button type="primary" size="small" :icon="Refresh" :loading="running" @click="runScan">
          بدء فحص النظام
        </el-button>
        <a :href="erdUrl" target="_blank" rel="noopener">
          <el-button size="small" :icon="Compass">مخطط ERD</el-button>
        </a>
      </div>
    </section>

    <!-- Normal State: Scan results present -->
    <section v-else class="shc" :class="`border-${verdictTone}`">
      <!-- Score Circle -->
      <a href="javascript:void(0)" class="shc-score" :title="'الدرجة ' + data.score + ' من 100'" @click="openDetails">
        <svg viewBox="0 0 120 120" role="img" :aria-label="`الدرجة ${data.score} من 100`">
          <circle cx="60" cy="60" r="52" fill="none" stroke="#e2e8f0" stroke-width="12" />
          <circle
            cx="60" cy="60" r="52" fill="none"
            :stroke="color(data.score)"
            stroke-width="12" stroke-linecap="round"
            :stroke-dasharray="`${(data.score / 100) * 326.7} 326.7`"
            transform="rotate(-90 60 60)"
          />
          <text x="60" y="68" text-anchor="middle" font-size="30" font-weight="800" fill="#0f172a">{{ data.score }}</text>
        </svg>
      </a>

      <!-- Content -->
      <div class="shc-body">
        <div class="shc-head">
          <span class="shc-title">صحة وتشخيص النظام (ERD)</span>
          <span class="verdict-tag" :style="{ color: color(data.score), backgroundColor: `${color(data.score)}15` }">
            {{ verdict }}
          </span>
          <span v-if="delta !== null && delta !== 0" :class="delta > 0 ? 'up' : 'down'">
            {{ delta > 0 ? '▲' : '▼' }} {{ Math.abs(delta) }}
          </span>
          <span class="muted">{{ when }}</span>
        </div>

        <div class="shc-chips">
          <span class="chip c-critical">{{ data.totals?.critical || 0 }} حرج</span>
          <span class="chip c-warning">{{ data.totals?.warning || 0 }} تحذير</span>
          <span class="chip c-info">{{ data.totals?.info || 0 }} ملاحظة</span>
          <span v-for="s in (data.sections || [])" :key="s.key" class="chip c-sec">
            {{ s.label }} <b :style="{ color: color(s.score) }">{{ s.score ?? '—' }}</b>
          </span>
        </div>

        <ul v-if="top.length" class="shc-top">
          <li v-for="i in top" :key="i.id">
            <span class="dot" :class="`c-${i.severity}`"></span>
            <span class="t">{{ i.title }}</span>
            <span class="n tabular-nums">{{ i.count }}</span>
          </li>
        </ul>
        <p v-else class="ok">✓ جميع فحوصات سلامة البيانات والعمليات سليمة.</p>
      </div>

      <!-- Actions & Sparkline -->
      <div class="shc-end">
        <svg v-if="points" viewBox="0 0 140 45" class="shc-spark" preserveAspectRatio="none" aria-hidden="true">
          <polyline
            :points="points"
            fill="none"
            :stroke="color(data.score)"
            stroke-width="2.5"
            stroke-linejoin="round"
            vector-effect="non-scaling-stroke"
          />
        </svg>

        <div class="shc-btn-group">
          <el-button
            size="small"
            type="primary"
            plain
            :icon="Refresh"
            :loading="running"
            @click="runScan"
          >
            {{ running ? 'جارٍ الفحص' : 'فحص فوري' }}
          </el-button>

          <el-button size="small" type="primary" @click="openDetails">
            تقرير التشخيص ←
          </el-button>

          <a :href="erdUrl" target="_blank" rel="noopener">
            <el-button size="small" :icon="Compass" title="فتح المخطط التفاعلي لقاعدة البيانات">
              ERD
            </el-button>
          </a>
        </div>
      </div>
    </section>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { Refresh, Monitor, Compass } from '@element-plus/icons-vue';
import diagnostics from '@/services/systemDiagnostics';

const emit = defineEmits(['open-diagnostics']);
const router = useRouter();

const data = ref(null);
const loading = ref(true);
const running = ref(false);

const color = (s) => (s === null || s === undefined ? '#94a3b8' : s >= 85 ? '#16a34a' : s >= 65 ? '#d97706' : '#dc2626');

const verdict = computed(() => {
  if (!data.value || data.value.score === null) return '';
  const s = data.value.score;
  return s >= 85 ? 'سليم ومستقر' : s >= 65 ? 'يحتاج مراجعة' : 'حالة حرجة';
});

const verdictTone = computed(() => {
  if (!data.value || data.value.score === null) return 'slate';
  const s = data.value.score;
  return s >= 85 ? 'emerald' : s >= 65 ? 'amber' : 'red';
});

const erdUrl = computed(() => data.value?.erd?.url || '/erd.html');

const history = computed(() => (data.value?.history || []).filter((h) => h.score !== null).slice(-20));

const delta = computed(() => {
  const h = data.value?.history || [];
  return h.length > 1 && h[h.length - 2].score !== null ? data.value.score - h[h.length - 2].score : null;
});

const points = computed(() => {
  const h = history.value;
  if (h.length < 2) return '';
  const min = Math.min(...h.map((x) => x.score), 60);
  return h.map((x, n) => `${(n / (h.length - 1)) * 140},${40 - ((x.score - min) / (100 - min)) * 34}`).join(' ');
});

const top = computed(() => (data.value?.issues || []).filter((i) => i.severity !== 'info').slice(0, 3));

const when = computed(() => {
  if (!data.value?.generated_at) return '';
  const m = Math.max(0, Math.round((Date.now() - new Date(data.value.generated_at).getTime()) / 60000));
  return m < 1 ? 'الآن' : m < 60 ? `منذ ${m} د` : m < 1440 ? `منذ ${Math.round(m / 60)} س` : `منذ ${Math.round(m / 1440)} يوم`;
});

function openDetails() {
  emit('open-diagnostics');
}

async function load() {
  try {
    const res = await diagnostics.get();
    data.value = res.data?.data || res.data || null;
  } catch (e) {
    data.value = null;
  } finally {
    loading.value = false;
  }
}

async function runScan() {
  running.value = true;
  try {
    const res = await diagnostics.run();
    data.value = res.data?.data || res.data || null;
    ElMessage.success('اكتمل فحص النظام بنجاح.');
  } catch (e) {
    ElMessage.error('فشل إجراء فحص النظام.');
  } finally {
    running.value = false;
  }
}

onMounted(() => {
  load();
});
</script>

<style scoped>
.shc-wrapper {
  margin-bottom: 16px;
}
.shc {
  display: flex;
  align-items: center;
  gap: 18px;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 14px 18px;
  flex-wrap: wrap;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.02);
  transition: all 0.2s ease;
}
.shc:hover {
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
}
.shc.border-emerald { border-inline-start: 4px solid #16a34a; }
.shc.border-amber { border-inline-start: 4px solid #d97706; }
.shc.border-red { border-inline-start: 4px solid #dc2626; }

.shc-score {
  width: 76px;
  height: 76px;
  flex-shrink: 0;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
}

.shc-body {
  flex: 1;
  min-width: 250px;
}

.shc-head {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 0.95rem;
  flex-wrap: wrap;
}
.shc-title {
  font-weight: 800;
  color: #1e293b;
}
.verdict-tag {
  font-size: 0.72rem;
  font-weight: 700;
  padding: 1px 8px;
  border-radius: 999px;
}
.shc-head .muted {
  color: #94a3b8;
  font-size: 0.78rem;
}
.shc-head .up { color: #16a34a; font-size: 0.8rem; font-weight: 700; }
.shc-head .down { color: #dc2626; font-size: 0.8rem; font-weight: 700; }

.shc-chips {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
  margin: 7px 0;
}
.chip {
  font-size: 0.74rem;
  padding: 2px 9px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
}
.chip.c-critical { background: #fee2e2; color: #b91c1c; font-weight: 700; }
.chip.c-warning { background: #fef3c7; color: #b45309; font-weight: 700; }
.chip.c-info { background: #e0f2fe; color: #0369a1; }
.chip.c-sec { background: #f8fafc; border: 1px solid #e2e8f0; }

.shc-top {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 3px;
  font-size: 0.84rem;
  color: #334155;
}
.shc-top li {
  display: flex;
  align-items: center;
  gap: 8px;
}
.shc-top .t {
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.shc-top .n {
  font-variant-numeric: tabular-nums;
  color: #64748b;
  font-weight: 700;
}
.dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #94a3b8;
  flex-shrink: 0;
}
.dot.c-critical { background: #dc2626; }
.dot.c-warning { background: #d97706; }
.dot.c-info { background: #0ea5e9; }
.ok {
  color: #16a34a;
  font-size: 0.85rem;
  margin: 0;
  font-weight: 600;
}

.shc-end {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 10px;
  flex-shrink: 0;
}
.shc-spark {
  width: 140px;
  height: 38px;
}
.shc-btn-group {
  display: flex;
  align-items: center;
  gap: 6px;
}

/* Empty State */
.shc-empty {
  border-style: dashed;
  background: #f8fafc;
}
.shc-empty-icon {
  width: 44px;
  height: 44px;
  border-radius: 10px;
  background: #eef2ff;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.shc-empty-desc {
  margin: 4px 0 0;
  font-size: 0.82rem;
  color: #64748b;
}
.shc-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}

/* Skeleton */
.shc-skeleton {
  opacity: 0.6;
}
.skeleton-circle {
  width: 76px;
  height: 76px;
  border-radius: 50%;
  background: #e2e8f0;
}
.skeleton-line {
  height: 14px;
  border-radius: 4px;
  background: #e2e8f0;
}
.w-40 { width: 160px; }
.w-72 { width: 288px; }

@media (max-width: 640px) {
  .shc-spark { display: none; }
  .shc-end { align-items: stretch; width: 100%; }
  .shc-btn-group { justify-content: flex-end; }
}
</style>
