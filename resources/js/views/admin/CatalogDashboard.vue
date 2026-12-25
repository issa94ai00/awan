<template>
    <div class="catalog-dashboard" v-loading="loading">
        <div class="page-header">
            <div class="page-title">
                <h1>لوحة تحكم الكتالوج</h1>
                <p>نظرة سريعة على أقسام ومنتجات وعروض الكتالوج</p>
            </div>
            <div class="actions">
                <el-button type="primary" :icon="Plus" @click="$router.push({ name: 'admin.products.create' })">إضافة منتج</el-button>
                <el-button :icon="FolderAdd" @click="$router.push({ name: 'admin.categories.create' })">إضافة قسم</el-button>
            </div>
        </div>

        <div class="stats">
            <router-link v-for="s in cards" :key="s.key" :to="{ name: s.route }" class="stat">
                <span class="stat__icon" :style="{ color: s.color, background: s.color + '1a' }"><el-icon :size="22"><component :is="s.icon" /></el-icon></span>
                <span>
                    <span class="stat__num">{{ stats[s.key] ?? '—' }}</span>
                    <span class="stat__lbl">{{ s.label }}</span>
                </span>
            </router-link>
        </div>

        <el-row :gutter="16">
            <el-col :xs="24" :lg="16">
                <el-card shadow="hover">
                    <template #header>
                        <div class="card-header">
                            <h2>أحدث المنتجات</h2>
                            <el-button text type="primary" @click="$router.push({ name: 'admin.products.index' })">عرض الكل</el-button>
                        </div>
                    </template>
                    <el-table :data="stats.latest || []" size="small">
                        <el-table-column width="64">
                            <template #default="{ row }"><EntityImage :src="row.image_main" type="product" :size="40" /></template>
                        </el-table-column>
                        <el-table-column prop="name_ar" label="المنتج" min-width="180" show-overflow-tooltip />
                        <el-table-column label="القسم" min-width="130"><template #default="{ row }">{{ row.category?.name_ar || '—' }}</template></el-table-column>
                        <el-table-column label="الحالة" width="90" align="center">
                            <template #default="{ row }"><el-tag :type="row.is_active ? 'success' : 'info'" size="small">{{ row.is_active ? 'فعّال' : 'معطّل' }}</el-tag></template>
                        </el-table-column>
                        <template #empty><el-empty description="لا توجد منتجات بعد" :image-size="70" /></template>
                    </el-table>
                </el-card>
            </el-col>
            <el-col :xs="24" :lg="8">
                <el-card shadow="hover" class="shortcuts">
                    <template #header><h2>إدارة المحتوى</h2></template>
                    <router-link v-for="l in links" :key="l.route" :to="{ name: l.route }" class="shortcut">
                        <el-icon><component :is="l.icon" /></el-icon><span>{{ l.label }}</span><el-icon class="chev"><ArrowLeft /></el-icon>
                    </router-link>
                </el-card>
                <el-alert v-if="stats.without_image" type="warning" :closable="false" show-icon class="hint"
                    :title="`${stats.without_image} منتج بدون صورة رئيسية`" />
            </el-col>
        </el-row>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { Plus, FolderAdd, Box, Folder, Star, PriceTag, CircleCheck, Menu, ArrowLeft } from '@element-plus/icons-vue';
import EntityImage from '@/components/admin/EntityImage.vue';
import api from '@/api';

const stats = ref({});
const loading = ref(true);

const cards = [
    { key: 'products', label: 'كل المنتجات', icon: Box, color: '#F97316', route: 'admin.products.index' },
    { key: 'active_products', label: 'منتجات فعّالة', icon: CircleCheck, color: '#10B981', route: 'admin.products.index' },
    { key: 'categories', label: 'الأقسام', icon: Folder, color: '#3B82F6', route: 'admin.categories.index' },
    { key: 'featured_products', label: 'منتجات مميزة', icon: Star, color: '#F59E0B', route: 'admin.products.index' },
    { key: 'offers', label: 'عروض سارية', icon: PriceTag, color: '#EC4899', route: 'admin.special-offers' },
];
const links = [
    { label: 'المنتجات', icon: Box, route: 'admin.products.index' },
    { label: 'الأقسام', icon: Folder, route: 'admin.categories.index' },
    { label: 'العروض الخاصة', icon: PriceTag, route: 'admin.special-offers' },
    { label: 'الشريط الثانوي', icon: Menu, route: 'admin.secondary-navbar' },
];

onMounted(async () => {
    try { stats.value = (await api.get('/admin/catalog-stats')).data.data; } finally { loading.value = false; }
});
</script>

<style scoped>
.page-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
.page-title h1 { margin: 0 0 4px; font-size: 1.5rem; font-weight: 800; }
.page-title p { margin: 0; color: #64748b; }
.actions { display: flex; gap: 8px; flex-wrap: wrap; }
.actions .el-button { margin: 0; }
.stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 14px; margin-bottom: 16px; }
.stat { display: flex; align-items: center; gap: 12px; padding: 16px; background: var(--el-bg-color, #fff); border: 1px solid var(--el-border-color-light, #e2e8f0); border-radius: 12px; text-decoration: none; color: inherit; transition: border-color .2s, transform .2s; }
.stat:hover { border-color: #F97316; transform: translateY(-2px); }
.stat__icon { width: 44px; height: 44px; border-radius: 12px; display: grid; place-items: center; flex-shrink: 0; }
.stat__num { display: block; font-size: 1.5rem; font-weight: 800; line-height: 1.2; }
.stat__lbl { display: block; font-size: .85rem; color: #64748b; }
.card-header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 1.05rem; font-weight: 700; }
.el-col { margin-bottom: 16px; }
.shortcut { display: flex; align-items: center; gap: 10px; padding: 10px 8px; border-radius: 8px; color: inherit; text-decoration: none; }
.shortcut:hover { background: rgba(249, 115, 22, .08); color: #F97316; }
.shortcut .chev { margin-inline-start: auto; font-size: .8rem; }
.hint { margin-top: 16px; }
</style>
