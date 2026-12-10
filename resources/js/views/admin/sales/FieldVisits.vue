<template>
    <div class="field-visits-page">
        <AdminPageHeader icon="fas fa-route" :title="$t('fv_title')" :subtitle="$t('fv_hint')">
            <template #actions>
                <el-date-picker
                    v-model="range"
                    type="daterange"
                    value-format="YYYY-MM-DD"
                    :clearable="false"
                    style="width: 260px"
                    @change="reload"
                />
                <el-select v-model="filters.employee_id" :placeholder="$t('fv_all_reps')" clearable filterable style="width: 180px" @change="reload">
                    <el-option v-for="e in employees" :key="e.id" :value="e.id" :label="e.name" />
                </el-select>
                <el-select v-model="filters.status" :placeholder="$t('fv_all_statuses')" clearable style="width: 160px" @change="reload">
                    <el-option v-for="s in statuses" :key="s" :value="s" :label="$t('fv_status_' + s)" />
                </el-select>
                <el-checkbox v-model="filters.low_battery" border @change="reload">{{ $t('fv_low_battery') }}</el-checkbox>
            </template>
        </AdminPageHeader>

        <el-alert v-if="rows.length" type="info" :closable="false" show-icon class="mb-3"
            :title="$t('fv_summary', { done: completed, total: rows.length })" />

        <el-table v-loading="loading" :data="rows" stripe :empty-text="$t('fv_empty')">
            <el-table-column :label="$t('fv_col_date')" prop="planned_date" width="120" />
            <el-table-column :label="$t('fv_col_rep')" min-width="130">
                <template #default="{ row }">{{ row.employee?.name || '—' }}</template>
            </el-table-column>
            <el-table-column :label="$t('fv_col_customer')" min-width="170">
                <template #default="{ row }">
                    <div>{{ row.customer?.name || '—' }}</div>
                    <small class="muted" dir="ltr">{{ row.customer?.phone }}</small>
                </template>
            </el-table-column>
            <el-table-column :label="$t('fv_col_status')" width="120">
                <template #default="{ row }">
                    <el-tag :type="statusType(row.status)" size="small">{{ $t('fv_status_' + row.status) }}</el-tag>
                </template>
            </el-table-column>
            <el-table-column :label="$t('fv_col_arrival')" width="110">
                <template #default="{ row }"><span dir="ltr">{{ time(row.check_in_at) }}</span></template>
            </el-table-column>
            <el-table-column :label="$t('fv_col_duration')" width="110">
                <template #default="{ row }">{{ row.duration_minutes == null ? '—' : $t('fv_minutes', { n: row.duration_minutes }) }}</template>
            </el-table-column>
            <el-table-column :label="$t('fv_col_distance')" width="140">
                <template #default="{ row }">
                    <span v-if="row.distance_at_check_in_m == null">—</span>
                    <el-tag v-else :type="row.distance_at_check_in_m > 200 ? 'warning' : 'success'" size="small" effect="plain">
                        {{ $t('fv_metres', { n: row.distance_at_check_in_m }) }}
                    </el-tag>
                </template>
            </el-table-column>
            <el-table-column :label="$t('fv_col_battery')" width="110">
                <template #default="{ row }">
                    <span v-if="row.battery_at_check_in == null">—</span>
                    <el-tag v-else :type="row.battery_at_check_in <= 20 ? 'danger' : 'info'" size="small" effect="plain">
                        {{ row.battery_at_check_in }}%
                    </el-tag>
                </template>
            </el-table-column>
            <el-table-column :label="$t('fv_col_outcome')" min-width="130">
                <template #default="{ row }">{{ row.outcome ? $t('fv_outcome_' + row.outcome) : '—' }}</template>
            </el-table-column>
        </el-table>

        <el-pagination
            v-if="total > perPage"
            class="mt-3"
            layout="prev, pager, next"
            :page-size="perPage"
            :total="total"
            :current-page="page"
            @current-change="(p) => { page = p; load(); }"
        />
    </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { fieldVisitsApi } from '@/api/fieldVisits';
import { employeesApi } from '@/api/employees';

const today = new Date().toISOString().slice(0, 10);
const range = ref([today, today]);
const filters = reactive({ employee_id: null, status: null, low_battery: false });
const statuses = ['planned', 'in_progress', 'completed', 'skipped'];

const rows = ref([]);
const employees = ref([]);
const loading = ref(false);
const page = ref(1);
const total = ref(0);
const perPage = 50;

const completed = computed(() => rows.value.filter((r) => r.status === 'completed').length);

const statusType = (s) => ({ completed: 'success', in_progress: 'warning', skipped: 'info', planned: '' }[s] ?? '');
const time = (iso) => (iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '—');

const load = async () => {
    loading.value = true;
    try {
        const { data } = await fieldVisitsApi.list({
            from: range.value?.[0],
            to: range.value?.[1],
            employee_id: filters.employee_id || undefined,
            status: filters.status || undefined,
            low_battery: filters.low_battery ? 1 : undefined,
            page: page.value,
            per_page: perPage,
        });
        rows.value = data.data.data;
        total.value = data.data.total;
    } finally {
        loading.value = false;
    }
};

const reload = () => {
    page.value = 1;
    return load();
};

onMounted(async () => {
    load();
    try {
        const { data } = await employeesApi.getAll({ per_page: 200 });
        const d = data.data;
        employees.value = Array.isArray(d) ? d : d?.data ?? [];
    } catch {
        employees.value = [];
    }
});
</script>

<style scoped>
.muted { color: var(--el-text-color-secondary); }
.mb-3 { margin-bottom: 12px; }
.mt-3 { margin-top: 12px; }
</style>
