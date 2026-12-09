<template>
    <!-- Invoice Print Preview Dialog (A4 Simulation & Isolated Iframe Print), matching QuotePrintDialog layout -->
    <el-dialog
        :model-value="modelValue"
        :width="fullscreen ? '100%' : '1040px'"
        :fullscreen="fullscreen"
        :top="fullscreen ? '0' : '2vh'"
        class="ip-print-dialog"
        destroy-on-close
        append-to-body
        @update:model-value="emit('update:modelValue', $event)"
    >
        <template #header>
            <div class="ip-dialog-header ip-screen-only">
                <div class="ip-dh-left">
                    <div class="ip-dh-icon"><i class="fas fa-print"></i></div>
                    <div class="ip-dh-info">
                        <div class="ip-dh-main-line">
                            <span class="ip-dh-title-text">{{ $t('inv_print_preview') || 'معاينة وطباعة الفاتورة' }}</span>
                            <strong v-if="invoice" class="ip-dh-num" dir="ltr">{{ invoice.invoice_number }}</strong>
                        </div>
                        <div v-if="invoice" class="ip-dh-subline">
                            <span><i class="fas fa-calendar-day"></i> {{ formatDate(invoice.created_at) }}</span>
                            <span class="ip-dh-customer-crumb"><i class="fas fa-user"></i> {{ customerName(invoice) }}</span>
                        </div>
                    </div>
                </div>

                <div v-if="invoice" class="ip-dh-badges">
                    <span class="ip-status-pill" :class="`pill-${normalizeStatus(invoice.status)}`">
                        <i class="fas" :class="statusIcon(invoice.status)"></i> {{ statusLabel(invoice.status) }}
                    </span>
                    <span class="ip-pay-pill" :class="`pill-pay-${invoice.payment_state || 'unpaid'}`">
                        <i class="fas fa-coins"></i> {{ paymentStateLabel(invoice.payment_state) }}
                    </span>
                    <span class="ip-dh-count">
                        <i class="fas fa-box-open"></i> {{ lineCount }} {{ $t('items') || 'أصناف' }} · {{ quantitySummary }}
                    </span>
                    <span class="ip-dh-pages-est">
                        <i class="fas fa-file-lines"></i> {{ estimatedPages === 1 ? 'صفحة A4 واحدة' : `${estimatedPages} صفحات A4 تقريباً` }}
                    </span>
                </div>

                <div class="ip-dh-actions">
                    <el-button size="small" class="ip-fs-toggle-btn" :type="fullscreen ? 'primary' : 'default'" plain @click="fullscreen = !fullscreen">
                        <i class="fas" :class="fullscreen ? 'fa-compress' : 'fa-expand'"></i>
                        <span>{{ fullscreen ? ($t('exit_fullscreen') || 'تصغير') : ($t('fullscreen') || 'ملء الشاشة') }}</span>
                    </el-button>
                </div>
            </div>
        </template>

        <!-- Print Settings Toolbar (Screen Only) -->
        <PrintSettingsToolbar
            v-model="printSettings"
            :zoom-level="zoomLevel"
            :is-exporting-pdf="isExportingPdf"
            :is-printing="isPrinting"
            show-font-picker
            @apply-preset="applyPreset"
            @save-default="saveAsDefault"
            @reset-default="resetToDefaults"
            @zoom-in="zoomIn"
            @zoom-out="zoomOut"
            @reset-zoom="resetZoom"
            @export-pdf="exportPdf"
            @print-now="print"
        />

        <!-- Paper simulation stage with Zoom Container -->
        <div class="ip-paper-stage" :class="{ 'is-fullscreen': fullscreen }" v-loading="loading" :element-loading-text="$t('loading') || 'جاري تجهيز الفاتورة للطباعة...'">
            <div class="ip-paper-viewport" :style="zoomContainerStyle">
                <div
                    v-if="invoice"
                    :id="SHEET_ID"
                    class="ip-printable-sheet"
                    :lang="lang"
                    :dir="dir"
                    :style="sheetStyle"
                    :class="[
                        `theme-${printSettings.theme}`,
                        { 'density-compact': printSettings.density === 'compact' },
                        { 'has-cover': printSettings.showCover },
                    ]"
                >
                    <!-- Optional Full-page Cover -->
                    <div v-if="printSettings.showCover" class="ip-print-cover">
                        <img :src="assetUrl(printSettings.coverImage, '/cover.jpeg')" alt="" />
                    </div>

                    <div class="ip-document-body">
                        <div v-if="watermarkLabel" class="ip-sheet-watermark" :class="`wm-${watermarkKey}`">
                            <span>{{ watermarkLabel }}</span>
                        </div>

                        <PrintDocumentHeader
                            :header-style="printSettings.headerStyle"
                            :show-logo="printSettings.showLogo"
                            :show-contacts="printSettings.showContacts"
                            :show-meta="false"
                            :title="$t('official_tax_invoice') || 'فاتورة ضريبية رسمية'"
                            subtitle="OFFICIAL TAX INVOICE"
                            :document-number="invoice.invoice_number"
                            :banner-src="assetUrl(printSettings.headerBanner, '/Header.jpeg')"
                        />

                        <!-- Document Ribbon: type, status, payment state, dates & QR -->
                        <div class="ip-doc-ribbon">
                            <div class="ip-ribbon-left">
                                <span class="ip-ribbon-doc-type">
                                    <i class="fas fa-file-invoice-dollar"></i> {{ $t('official_tax_invoice') || 'فاتورة ضريبية معتمدة' }}
                                </span>
                                <span class="ip-ribbon-status" :class="`status-${normalizeStatus(invoice.status)}`">
                                    <i class="fas" :class="statusIcon(invoice.status)"></i> {{ statusLabel(invoice.status) }}
                                </span>
                                <span class="ip-ribbon-pay" :class="`pay-${invoice.payment_state || 'unpaid'}`">
                                    <i class="fas fa-coins"></i> {{ paymentStateLabel(invoice.payment_state) }}
                                </span>
                                <span v-if="invoice.sales_order" class="ip-ribbon-order">
                                    <i class="fas fa-cart-shopping"></i>
                                    {{ $t('sales_order') || 'أمر البيع' }}: <strong dir="ltr">{{ invoice.sales_order.order_number }}</strong>
                                </span>
                            </div>
                            <div class="ip-ribbon-right">
                                <div class="ip-ribbon-item">
                                    <span class="lbl"><i class="fas fa-calendar-day"></i> {{ $t('invoice_date') || 'تاريخ الفاتورة' }}:</span>
                                    <strong class="val">{{ formatDate(invoice.created_at) }}</strong>
                                </div>
                                <div v-if="invoice.due_date" class="ip-ribbon-item">
                                    <span class="lbl"><i class="fas fa-clock"></i> {{ $t('due_date') || 'تاريخ الاستحقاق' }}:</span>
                                    <strong class="val">{{ formatDate(invoice.due_date) }}</strong>
                                </div>
                                <div v-if="printSettings.showQrCode && qrDataUrl" class="ip-ribbon-qr">
                                    <img :src="qrDataUrl" alt="QR" class="ip-ribbon-qr-img" />
                                    <span class="ip-ribbon-qr-label">{{ $t('qr_verification_label') || 'تحقق إلكتروني' }}</span>
                                </div>
                            </div>
                        </div>

                        <!-- Customer & Invoice Metadata Grid -->
                        <div v-if="printSettings.showCustomerInfo" class="ip-print-meta-grid">
                            <div class="ip-meta-card">
                                <div class="ip-meta-card-header">
                                    <div class="ip-card-header-icon"><i class="fas fa-user-tie"></i></div>
                                    <span class="ip-meta-card-title">{{ $t('customer_info') || 'بيانات العميل' }}</span>
                                </div>
                                <div class="ip-meta-card-body">
                                    <div class="ip-customer-primary">
                                        <strong class="ip-customer-name">{{ customerName(invoice) }}</strong>
                                        <span v-if="invoice.customer?.company || invoice.customer_company" class="ip-customer-company">({{ invoice.customer?.company || invoice.customer_company }})</span>
                                    </div>
                                    <div class="ip-customer-meta-list">
                                        <div v-if="invoice.customer?.phone || invoice.customer_phone" class="ip-cm-item">
                                            <i class="fas fa-phone-alt"></i><span dir="ltr">{{ invoice.customer?.phone || invoice.customer_phone }}</span>
                                        </div>
                                        <div v-if="invoice.customer?.email || invoice.customer_email" class="ip-cm-item">
                                            <i class="fas fa-envelope"></i><span dir="ltr">{{ invoice.customer?.email || invoice.customer_email }}</span>
                                        </div>
                                        <div v-if="customerAddressText" class="ip-cm-item">
                                            <i class="fas fa-location-dot"></i><span>{{ customerAddressText }}</span>
                                        </div>
                                        <div v-if="invoice.customer?.tax_number || invoice.customer_tax_number" class="ip-cm-item ip-cm-tax">
                                            <i class="fas fa-certificate"></i>
                                            <span>{{ $t('tax_number') || 'الرقم الضريبي' }}: <strong>{{ invoice.customer?.tax_number || invoice.customer_tax_number }}</strong></span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="ip-meta-card">
                                <div class="ip-meta-card-header">
                                    <div class="ip-card-header-icon"><i class="fas fa-file-invoice"></i></div>
                                    <span class="ip-meta-card-title">{{ $t('invoice_details') || 'بيانات الفاتورة' }}</span>
                                </div>
                                <div class="ip-meta-card-body">
                                    <div class="ip-details-meta-grid">
                                        <div class="ip-dm-item">
                                            <span class="ip-dm-label">{{ $t('invoice_number') || 'رقم الفاتورة' }}:</span>
                                            <strong class="ip-dm-val ip-mono" dir="ltr">{{ invoice.invoice_number }}</strong>
                                        </div>
                                        <div class="ip-dm-item">
                                            <span class="ip-dm-label">{{ $t('payment_method') || 'طريقة الدفع' }}:</span>
                                            <span class="ip-dm-val ip-pay-method-pill">
                                                <i class="fas fa-wallet"></i> {{ paymentMethodDisplay }}
                                            </span>
                                        </div>
                                        <div class="ip-dm-item">
                                            <span class="ip-dm-label">{{ $t('payment_state') || 'حالة السداد' }}:</span>
                                            <span class="ip-dm-val ip-state-pill" :class="`p-${invoice.payment_state || 'unpaid'}`">
                                                {{ paymentStateLabel(invoice.payment_state) }}
                                            </span>
                                        </div>
                                        <div v-if="invoice.warehouse" class="ip-dm-item">
                                            <span class="ip-dm-label">{{ $t('warehouse') || 'مستودع الصرف' }}:</span>
                                            <span class="ip-dm-val"><i class="fas fa-warehouse text-muted"></i> {{ invoice.warehouse.name }}</span>
                                        </div>
                                        <div v-if="salesOfficerName" class="ip-dm-item">
                                            <span class="ip-dm-label">{{ $t('sales_officer') || 'مسؤول المبيعات' }}:</span>
                                            <span class="ip-dm-val">{{ salesOfficerName }}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Line Items Table -->
                        <table class="ip-print-table">
                            <thead>
                                <tr>
                                    <th class="c-center" style="width: 30px;">#</th>
                                    <th v-if="printSettings.showImages" class="c-center" style="width: 48px;">{{ $t('image') || 'الصورة' }}</th>
                                    <th>{{ $t('product') || 'المنتج / البيان والتفاصيل' }}</th>
                                    <th v-if="printSettings.showSku" style="width: 105px;">SKU</th>
                                    <th class="c-center" style="width: 72px;">{{ $t('quantity') || 'الكمية' }}</th>
                                    <th class="c-end" style="width: 110px;">{{ $t('unit_price') || 'السعر الإفرادي' }}</th>
                                    <th v-if="hasLineDiscount" class="c-end" style="width: 85px;">{{ $t('discount') || 'الخصم' }}</th>
                                    <th v-if="hasLineTax" class="c-end" style="width: 85px;">{{ $t('tax') || 'الضريبة' }}</th>
                                    <th class="c-end" style="width: 125px;">{{ $t('total') || 'الإجمالي' }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(item, idx) in items" :key="item.id || idx" class="ip-item-row">
                                    <td class="c-center ip-row-idx">{{ idx + 1 }}</td>
                                    <td v-if="printSettings.showImages" class="c-center ip-print-img-cell">
                                        <EntityImage
                                            :src="resolveImageUrl(item.product?.image_main || item.product?.image || item.product?.image_url) || ''"
                                            type="product"
                                            :size="printSettings.density === 'compact' ? 30 : 38"
                                            shape="square"
                                            :lazy="false"
                                        />
                                    </td>
                                    <td class="ip-item-cell">
                                        <div class="ip-item-name">{{ itemName(item) }}</div>
                                        <div v-if="item.product?.name_en && lang === 'ar'" class="ip-item-name-en">{{ item.product.name_en }}</div>
                                        <div v-if="variantDetails(item).length" class="ip-item-variant">
                                            <span v-for="(d, di) in variantDetails(item)" :key="di" class="ip-variant-chip">
                                                <b v-if="d.label">{{ d.label }}:</b> <span dir="auto">{{ d.value }}</span>
                                            </span>
                                        </div>
                                        <div v-if="itemDetail(item)" class="ip-item-desc">{{ itemDetail(item) }}</div>
                                    </td>
                                    <td v-if="printSettings.showSku" class="ip-sku-cell">
                                        <code>{{ item.variant?.sku || item.product?.sku || '—' }}</code>
                                    </td>
                                    <td class="c-center ip-qty-cell">
                                        <span class="ip-qty-num">{{ item.quantity }}</span>
                                        <span v-if="unitOf(item)" class="ip-unit-label">{{ unitOf(item) }}</span>
                                    </td>
                                    <td class="c-end ip-price-cell" dir="ltr">
                                        {{ formatCurrency(item.unit_price) }}
                                        <span v-if="unitOf(item)" class="ip-per-unit">/ {{ unitOf(item) }}</span>
                                    </td>
                                    <td v-if="hasLineDiscount" class="c-end ip-discount-cell" dir="ltr">
                                        {{ toNum(item.discount) ? `− ${formatCurrency(item.discount)}` : '—' }}
                                    </td>
                                    <td v-if="hasLineTax" class="c-end ip-tax-cell" dir="ltr">
                                        {{ toNum(item.tax || item.tax_amount) ? formatCurrency(item.tax || item.tax_amount) : '—' }}
                                    </td>
                                    <td class="c-end ip-total-cell" dir="ltr"><strong>{{ formatCurrency(lineTotal(item)) }}</strong></td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="ip-table-summary-row">
                                    <td :colspan="(printSettings.showImages ? 1 : 0) + (printSettings.showSku ? 1 : 0) + 3" class="ip-sum-label">
                                        <i class="fas fa-layer-group"></i>
                                        <span>{{ $t('summary') || 'إجمالي البنود' }}:</span>
                                        <strong class="ip-sum-count">{{ lineCount }}</strong>
                                        ·
                                        <span>{{ $t('total_quantity') || 'مجموع الكميات' }}:</span>
                                        <strong class="ip-sum-count">{{ quantitySummary }}</strong>
                                    </td>
                                    <td :colspan="(hasLineDiscount ? 1 : 0) + (hasLineTax ? 1 : 0) + 2" class="ip-sum-total" dir="ltr">
                                        <span class="ip-sum-subtext">{{ $t('subtotal') }}:</span>
                                        <strong>{{ formatCurrency(invoice.subtotal ?? calcSubtotal(invoice)) }}</strong>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>

                        <!-- Closing Section: Terms, Totals, Signatures & Footer -->
                        <div class="ip-print-closing-section">
                            <div class="ip-print-summary-row">
                                <div class="ip-print-notes-col">
                                    <div v-if="printSettings.showNotes && invoice.notes" class="ip-print-notes-box">
                                        <div class="ip-notes-header">
                                            <i class="fas fa-clipboard-list"></i>
                                            <strong>{{ $t('notes') || 'ملاحظات وشروط الفاتورة' }}:</strong>
                                        </div>
                                        <p class="ip-notes-text">{{ invoice.notes }}</p>
                                    </div>
                                    <div v-if="invoice.expenses && invoice.expenses.length" class="ip-print-expenses-box">
                                        <div class="ip-expenses-header">
                                            <i class="fas fa-hand-holding-dollar"></i>
                                            <strong>{{ $t('additional_charges') || 'المصاريف والرسوم الإضافية' }}:</strong>
                                        </div>
                                        <div class="ip-expenses-list">
                                            <div v-for="exp in invoice.expenses" :key="exp.id" class="ip-exp-row">
                                                <span>{{ exp.category_label || exp.description }}:</span>
                                                <strong dir="ltr">{{ formatCurrency(exp.amount) }}</strong>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="ip-print-legal-notice">
                                        <i class="fas fa-circle-info"></i>
                                        <span>{{ legalNotice }}</span>
                                    </div>
                                </div>

                                <div class="ip-print-totals-col">
                                    <div class="ip-totals-card">
                                        <div class="ip-totals-header">
                                            <i class="fas fa-coins"></i>
                                            <strong>{{ $t('financial_summary') || 'الملخص المالي' }}</strong>
                                        </div>
                                        <table class="ip-totals-table">
                                            <tr>
                                                <td>{{ $t('subtotal') || 'المجموع الفرعي' }}:</td>
                                                <td class="val" dir="ltr">{{ formatCurrency(invoice.subtotal ?? calcSubtotal(invoice)) }}</td>
                                            </tr>
                                            <tr v-if="toNum(invoice.discount) > 0">
                                                <td>
                                                    {{ $t('discount') || 'الخصم التجاري' }}
                                                    <span v-if="discountPercent">({{ discountPercent }}%)</span>:
                                                </td>
                                                <td class="val discount-val" dir="ltr">− {{ formatCurrency(invoice.discount) }}</td>
                                            </tr>
                                            <tr v-if="toNum(invoice.tax) > 0">
                                                <td>{{ $t('tax') || 'ضريبة القيمة المضافة' }}:</td>
                                                <td class="val" dir="ltr">{{ formatCurrency(invoice.tax) }}</td>
                                            </tr>
                                            <tr v-if="toNum(invoice.additional_charges) > 0">
                                                <td>{{ $t('additional_charges') || 'رسوم وخدمات إضافية' }}:</td>
                                                <td class="val" dir="ltr">{{ formatCurrency(invoice.additional_charges) }}</td>
                                            </tr>
                                            <tr class="grand-total-row">
                                                <td>{{ $t('grand_total_amount') || 'المجموع الإجمالي النهائي' }}:</td>
                                                <td class="val grand-val" dir="ltr">{{ formatCurrency(invoice.total) }}</td>
                                            </tr>
                                            <tr class="paid-row" v-if="toNum(invoice.paid_amount) > 0">
                                                <td>{{ $t('paid_amount') || 'المبلغ المسدد / المحصل' }}:</td>
                                                <td class="val paid-val" dir="ltr">{{ formatCurrency(invoice.paid_amount) }}</td>
                                            </tr>
                                            <tr class="due-row" :class="{ 'has-due': toNum(invoice.due_amount) > 0.009 }">
                                                <td>{{ $t('due_amount') || 'الرصيد المتبقي المستحق' }}:</td>
                                                <td class="val due-val" dir="ltr">{{ formatCurrency(invoice.due_amount) }}</td>
                                            </tr>
                                        </table>
                                        <div v-if="printSettings.showAmountInWords !== false && invoiceAmountInWords" class="ip-tafqeet-box">
                                            <div class="ip-tafqeet-label">
                                                <i class="fas fa-pen-fancy"></i>
                                                <span>{{ $t('amount_in_words') || 'المبلغ كتابةً' }}:</span>
                                            </div>
                                            <div class="ip-tafqeet-text">{{ invoiceAmountInWords }}</div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Signatures (3 cards, clean layout matching QuotePrintDialog) -->
                            <div v-if="printSettings.showSignatures" class="ip-print-signatures">
                                <div class="sig-card">
                                    <span class="sig-title"><i class="fas fa-pen-nib"></i> {{ $t('prepared_by') || 'منظم الفاتورة' }}</span>
                                    <div v-if="salesOfficerName" class="sig-name">{{ salesOfficerName }}</div>
                                    <div class="sig-line"></div>
                                    <span class="sig-sub">{{ $t('signature_and_date') || 'التوقيع والتاريخ' }}</span>
                                </div>
                                <div class="sig-card">
                                    <span class="sig-title"><i class="fas fa-user-check"></i> {{ $t('customer_acceptance') || 'استلام وقبول العميل' }}</span>
                                    <div class="sig-name">{{ customerName(invoice) }}</div>
                                    <div class="sig-line"></div>
                                    <span class="sig-sub">{{ $t('signature_and_date') || 'التوقيع والتاريخ' }}</span>
                                </div>
                                <div class="sig-card">
                                    <span class="sig-title"><i class="fas fa-stamp"></i> {{ $t('management_approval') || 'اعتماد الإدارة والختم' }}</span>
                                    <div v-if="printSettings.authorizedPerson" class="sig-name">
                                        {{ printSettings.authorizedPerson }}
                                        <small v-if="printSettings.authorizedTitle" class="sig-name-title">{{ printSettings.authorizedTitle }}</small>
                                    </div>
                                    <div class="sig-seal-box" :class="{ 'has-stamp': !!stampUrl }">
                                        <img v-if="stampUrl" :src="stampUrl" alt="" class="sig-stamp-img" />
                                        <span v-else>{{ $t('official_seal') || 'الختم الرسمي' }}</span>
                                    </div>
                                    <img v-if="signatureUrl" :src="signatureUrl" alt="" class="sig-digital-img" />
                                </div>
                            </div>

                            <!-- Running Footer -->
                            <div v-if="printSettings.showFooter" class="ip-print-footer">
                                <div class="ip-footer-brand">
                                    <strong>{{ companyName }}</strong>
                                    <template v-if="companyAddress"> — {{ companyAddress }}</template>
                                </div>
                                <div class="ip-footer-meta">
                                    <span>{{ printedAt }}</span>
                                    <span>·</span>
                                    <span>A4 Sales Invoice · {{ invoice.invoice_number }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </el-dialog>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ElMessage } from 'element-plus';
import QRCode from 'qrcode';
import jsPDF from 'jspdf';
import html2canvas from 'html2canvas';
import PrintDocumentHeader from '@/components/admin/PrintDocumentHeader.vue';
import PrintSettingsToolbar from '@/components/admin/PrintSettingsToolbar.vue';
import EntityImage from '@/components/admin/EntityImage.vue';
import { usePrintSettings } from '@/composables/usePrintSettings';
import { useInvoicesStore } from '@/stores/invoices';
import { useSettingsStore } from '@/stores/settings';
import { invoicesApi } from '@/api/invoices';
import { resolveImageUrl } from '@/utils/productImages';
import { customerName, formatCurrency, formatDate, normalizeStatus, paymentMethodLabel, statusIcon, statusLabel } from '@/utils/sales';
import { tafqeet } from '@/utils/tafqeet';
import { ensurePrintFont, printFontCssUrl, printFontStack, waitForPrintFont } from '@/utils/printFonts';
import { A4_HEIGHT_MM, A4_WIDTH_MM, addSheetPages, sheetCaptureOptions } from '@/utils/printPdf';

const props = defineProps({
    modelValue: { type: Boolean, default: false },
    /** An invoice row, loaded invoice object, or invoice ID */
    source: { type: [Object, Number, String], default: null },
});
const emit = defineEmits(['update:modelValue']);

const SHEET_ID = 'invoice-printable-doc';
const IFRAME_ID = 'ip-print-hidden-iframe';
const BREAK_SELECTOR = '.ip-print-table thead, .ip-print-table tr, .ip-doc-ribbon, .ip-print-meta-grid, '
    + '.ip-print-summary-row, .ip-print-signatures, .ip-print-footer, .print-document-header';

const { t, locale } = useI18n();
const store = useInvoicesStore();
const settings = useSettingsStore();

const invoice = ref(null);
const loading = ref(false);
const fullscreen = ref(false);
const isPrinting = ref(false);
const isExportingPdf = ref(false);
const qrDataUrl = ref('');

const {
    printSettings,
    zoomLevel,
    zoomIn,
    zoomOut,
    resetZoom,
    zoomContainerStyle,
    applyPreset,
    saveAsDefault,
    resetToDefaults,
    watermarkText,
} = usePrintSettings('invoice');

const toNum = (value) => Number(value) || 0;

const lang = computed(() => (locale.value === 'en' ? 'en' : 'ar'));
const dir = computed(() => (lang.value === 'en' ? 'ltr' : 'rtl'));

const invoiceAmountInWords = computed(() => {
    if (!invoice.value || invoice.value.total === undefined || invoice.value.total === null) return '';
    return tafqeet(invoice.value.total, {
        currency: invoice.value.currency,
        locale: lang.value,
    });
});

const sheetStyle = computed(() => ({ '--ip-font': printFontStack(printSettings.fontFamily) }));

const assetUrl = (path, fallback = '') => {
    const value = path || fallback;
    if (!value) return '';
    return value.startsWith('/') || value.startsWith('http') ? value : `/storage/${value}`;
};
const stampUrl = computed(() => assetUrl(printSettings.stampImage));
const signatureUrl = computed(() => assetUrl(printSettings.signatureImage));

const site = computed(() => settings.data || {});
const companyName = computed(() => (lang.value === 'ar' ? site.value.site_name : site.value.site_name_en || site.value.site_name) || '');
const companyAddress = computed(() => site.value.contact_address || site.value.address || '');

const items = computed(() => invoice.value?.items || []);
const lineCount = computed(() => items.value.length);
const unitOf = (item) => item?.unit || item?.unit_name || item?.product?.unit || '';

const quantitySummary = computed(() => {
    const totals = new Map();
    items.value.forEach((item) => {
        const unit = unitOf(item) || t('qt_print_pcs') || 'قطعة';
        totals.set(unit, (totals.get(unit) || 0) + toNum(item.quantity));
    });
    if (!totals.size) return '0';
    return [...totals].map(([unit, qty]) => `${qty} ${unit}`).join(' · ');
});

const hasLineDiscount = computed(() => items.value.some((item) => toNum(item.discount) > 0));
const hasLineTax = computed(() => items.value.some((item) => toNum(item.tax || item.tax_amount) > 0));

const discountPercent = computed(() => {
    if (!invoice.value) return null;
    if (invoice.value.discount_percent != null && Number(invoice.value.discount_percent) > 0) {
        return Number(invoice.value.discount_percent);
    }
    const sub = toNum(invoice.value.subtotal ?? calcSubtotal(invoice.value));
    const disc = toNum(invoice.value.discount);
    if (sub > 0 && disc > 0) {
        return Math.round((disc / sub) * 1000) / 10;
    }
    return null;
});

const itemName = (item) => (lang.value === 'en' && item.product?.name_en) || item.product?.name_ar || item.product_name || item.description || '—';

// The variant sold on a line, as labelled rows: size, colour, material and
// the price list's extra specs, without repeating the same value twice.
const VARIANT_LABELS = {
    ar: { size: 'المقاس', color: 'اللون', material: 'المادة', variant: 'النوع' },
    en: { size: 'Size', color: 'Colour', material: 'Material', variant: 'Variant' },
};
const variantDetails = (item) => {
    const v = item.variant;
    if (!v) return [];
    const L = VARIANT_LABELS[lang.value] || VARIANT_LABELS.ar;
    const rows = [];
    const seen = new Set();
    const add = (label, value) => {
        const val = String(value ?? '').trim();
        if (!val || seen.has(val)) return;
        seen.add(val);
        rows.push({ label, value: val });
    };
    add(L.size, v.size);
    add(L.color, v.color);
    add(L.material, v.material);
    if (Array.isArray(v.specs)) v.specs.forEach((sp) => add(sp?.label || '', sp?.value));
    // A variant known only by its label still says which one was sold.
    if (!rows.length) add(L.variant, v.label);
    return rows;
};

const itemDetail = (item) => {
    const parts = [];
    const variantValues = new Set(variantDetails(item).map((d) => d.value));
    if (item.variant?.label) variantValues.add(String(item.variant.label).trim());
    const names = [itemName(item), item.product?.name_ar, item.product?.name_en, item.product_name].filter(Boolean).map((n) => n.trim());
    // Invoice lines carry no description; a line saved without its variant
    // still names the size after the product ("elbow - 32 mm").
    let rest = String(item.description || (!item.variant && item.product_name) || '').trim();
    const name = names.find((n) => rest === n || rest.startsWith(`${n} - `));
    if (name) rest = rest.slice(name.length).replace(/^ - /, '');
    if (rest) {
        rest.split(' - ').map((p) => p.trim()).filter(Boolean).forEach((p) => {
            if (!parts.includes(p)) parts.push(p);
        });
    }
    if (item.notes && String(item.notes).trim()) {
        parts.push(String(item.notes).trim());
    }
    const seen = new Set([...names, ...variantValues]);
    return parts.filter((p) => !seen.has(p) && seen.add(p)).join(' - ');
};

const calcSubtotal = (inv) => {
    if (!inv?.items) return 0;
    return inv.items.reduce((acc, it) => acc + (toNum(it.unit_price) * toNum(it.quantity)), 0);
};

const lineTotal = (item) => {
    if (!item) return 0;
    if (toNum(item.total_price) > 0) return toNum(item.total_price);
    if (toNum(item.total) > 0) return toNum(item.total);
    const gross = toNum(item.unit_price) * toNum(item.quantity);
    const disc = toNum(item.discount);
    const tax = toNum(item.tax || item.tax_amount);
    return Math.max(0, gross - disc + tax);
};

const customerAddressText = computed(() => {
    const inv = invoice.value;
    if (!inv) return '';
    return inv.customer_address
        || inv.customer?.address
        || [inv.customer_city || inv.customer?.city, inv.customer_state || inv.customer?.state, inv.customer_country || inv.customer?.country].filter(Boolean).join(', ')
        || '';
});

const customerCompany = computed(() => invoice.value?.customer?.company || invoice.value?.customer_company || '');
const customerPhone = computed(() => invoice.value?.customer?.phone || invoice.value?.customer_phone || '');
const customerEmail = computed(() => invoice.value?.customer?.email || invoice.value?.customer_email || '');
const customerTaxNumber = computed(() => invoice.value?.customer?.tax_number || invoice.value?.customer_tax_number || '');

const paymentMethodDisplay = computed(() => {
    const inv = invoice.value;
    if (!inv) return '—';
    return inv.payment_method_label || paymentMethodLabel(inv.payment_method) || inv.payment_method || '—';
});

const paymentStateLabel = (state) => {
    switch (state) {
        case 'paid':
            return t('inv_pay_paid') || 'مدفوع بالكامل';
        case 'partial':
            return t('inv_pay_partial') || 'مسدد جزئياً';
        case 'credit':
            return t('inv_pay_credit') || 'رصيد دائن';
        case 'unpaid':
        default:
            return t('inv_pay_unpaid') || 'غير مدفوع';
    }
};

const salesOfficerName = computed(() => {
    const inv = invoice.value;
    return inv?.assigned_employee?.name || inv?.user?.name || inv?.creator?.name || '';
});

const estimatedPages = computed(() => {
    const limit = printSettings.density === 'compact' ? 14 : 9;
    const pages = lineCount.value <= limit ? 1 : Math.ceil(lineCount.value / limit);
    return printSettings.showCover ? pages + 1 : pages;
});

const legalNotice = computed(() => printSettings.customNotes || t('inv_print_legal_notice') || 'فاتورة ضريبية رسمية صادرة بموجب الأنظمة المعتمدة لدى شركة أوان التقدم للتجهيزات الصحية ومواد البناء. تخضع جميع المواد لشروط الضمان وسياسة الاسترجاع.');

const watermarkKey = computed(() => printSettings.watermark || (invoice.value?.status === 'draft' ? 'draft' : ''));
const watermarkLabel = computed(() => {
    if (printSettings.watermark) return watermarkText.value;
    return watermarkKey.value === 'draft' ? 'مسودة — DRAFT' : '';
});

const printedAt = computed(() => {
    const d = new Date();
    const loc = lang.value === 'en' ? 'en-GB' : 'ar-SY';
    return `${d.toLocaleDateString(loc)} ${d.toLocaleTimeString(loc, { hour: '2-digit', minute: '2-digit' })}`;
});

const buildQr = async (inv) => {
    try {
        const payload = `https://sanitary.awaanaltakadom.sy/admin/sales/invoices?search=${encodeURIComponent(inv.invoice_number)}&ref=${inv.invoice_number}&total=${inv.total || 0}&paid=${inv.paid_amount || 0}&date=${inv.created_at || ''}`;
        qrDataUrl.value = await QRCode.toDataURL(payload, { width: 140, margin: 1, color: { dark: '#0f172a', light: '#ffffff' } });
    } catch {
        qrDataUrl.value = '';
    }
};

const load = async (source) => {
    if (!source) return;
    zoomLevel.value = 100;
    loading.value = true;
    const invoiceId = typeof source === 'object' ? source.id : Number(source);
    invoice.value = typeof source === 'object' ? { ...source } : null;

    try {
        const needsSettings = !Object.keys(settings.data || {}).length;
        const needsFetch = !invoice.value || !invoice.value.items || !invoice.value.items.length || !invoice.value.warehouse;

        const [full] = await Promise.all([
            needsFetch && invoiceId ? invoicesApi.getById(invoiceId).then(res => res.data?.data || res.data).catch(() => store.fetchInvoice(invoiceId)) : Promise.resolve(null),
            needsSettings ? settings.fetch() : null,
        ]);
        if (full && typeof full === 'object') {
            invoice.value = full;
        }
    } catch (e) {
        if (!invoice.value?.items) ElMessage.warning(t('failed_to_load_invoice_details') || 'فشل تحميل تفاصيل الفاتورة');
    } finally {
        loading.value = false;
    }
    if (invoice.value) {
        buildQr(invoice.value);
    }
};

watch(() => [props.modelValue, props.source], ([open, source]) => {
    if (open && source) load(source);
}, { immediate: true });

watch(() => [props.modelValue, printSettings.fontFamily], ([open, font]) => {
    if (open) ensurePrintFont(font);
});

const documentTitle = () => `${t('official_tax_invoice') || 'فاتورة'} ${invoice.value?.invoice_number || ''}`.trim();

// ── Print through an isolated iframe so only the sheet reaches the printer ──
const printCss = () => `
    @page { size: A4 portrait; margin: 0 !important; }
    @page :left { margin: 0 !important; }
    @page :right { margin: 0 !important; }
    @page :first { margin: 0 !important; }
    * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; box-sizing: border-box !important; }
    html, body {
        margin: 0 !important; padding: 0 !important; background: #fff !important; color: #0f172a !important;
        font-family: ${printFontStack(printSettings.fontFamily)} !important; direction: ${dir.value} !important;
        width: 100% !important; height: auto !important; overflow: visible !important;
        text-rendering: optimizeLegibility; -webkit-font-smoothing: antialiased;
    }
    a { text-decoration: none !important; color: inherit !important; }
    a[href]:after, abbr[title]:after { content: none !important; }
    .brand-domain-badge, .domain-badge { display: none !important; }
    #${SHEET_ID}, #${SHEET_ID} * { visibility: visible !important; }
    #${SHEET_ID} { width: 100% !important; max-width: 100% !important; margin: 0 !important; padding: 0 !important; border: none !important; box-shadow: none !important; background: #fff !important; display: block !important; }
    .ip-print-cover { display: block !important; width: 100% !important; height: 297mm !important; margin: 0 !important; border-radius: 0 !important; box-shadow: none !important; overflow: hidden !important; break-after: page !important; page-break-after: always !important; }
    .ip-print-cover img { width: 100% !important; height: 297mm !important; object-fit: cover !important; }
    .ip-document-body { width: 100% !important; max-width: 100% !important; margin: 0 !important; padding: 10mm 12mm !important; border: none !important; border-radius: 0 !important; box-shadow: none !important; background: #fff !important; }
    .ip-print-table thead { display: table-header-group !important; }
    .ip-print-table tfoot { display: table-row-group !important; }
    .ip-print-table tr, .ip-doc-ribbon, .ip-print-meta-grid, .ip-print-summary-row, .ip-print-signatures, .ip-print-footer {
        break-inside: avoid !important; page-break-inside: avoid !important;
    }
    .ip-table-summary-row { break-before: avoid !important; page-break-before: avoid !important; }
    .ip-tafqeet-box {
        margin-top: 8px !important;
        padding: 6px 8px !important;
        background: #f8fafc !important;
        border: 1px dashed #94a3b8 !important;
        border-radius: 4px !important;
        display: block !important;
    }
    .ip-tafqeet-label {
        display: flex !important;
        align-items: center !important;
        gap: 4px !important;
        font-size: 9px !important;
        font-weight: bold !important;
        color: #1e3a8a !important;
        margin-bottom: 2px !important;
    }
    .ip-tafqeet-text {
        font-size: 10.5px !important;
        font-weight: bold !important;
        color: #0f172a !important;
        line-height: 1.4 !important;
    }
    .ip-screen-only { display: none !important; }
`;

const waitForImages = (doc) => new Promise((resolve) => {
    const pending = Array.from(doc.images || []).filter((img) => !img.complete);
    if (!pending.length) return setTimeout(resolve, 200);
    let left = pending.length;
    const done = () => { if (--left <= 0) resolve(); };
    pending.forEach((img) => { img.onload = done; img.onerror = done; });
    setTimeout(resolve, 1500);
});

const print = async () => {
    const sheet = document.getElementById(SHEET_ID);
    if (!sheet || isPrinting.value || loading.value) return;
    isPrinting.value = true;
    try {
        const fontKey = printSettings.fontFamily;
        const styles = Array.from(document.querySelectorAll('link[rel="stylesheet"], style')).map((node) => node.outerHTML).join('\n');
        document.getElementById(IFRAME_ID)?.remove();
        const iframe = document.createElement('iframe');
        iframe.id = IFRAME_ID;
        Object.assign(iframe.style, { position: 'fixed', left: '0', top: '0', width: '100vw', height: '100vh', border: '0', opacity: '0', pointerEvents: 'none', zIndex: '-9999' });
        document.body.appendChild(iframe);

        const doc = iframe.contentWindow.document;
        const title = documentTitle().replace(/[<>&"]/g, '');
        doc.open();
        doc.write(`<!DOCTYPE html><html dir="${dir.value}" lang="${lang.value}"><head><meta charset="utf-8">
            <base href="${window.location.origin}/"><title>${title}</title>${styles}
            <link rel="stylesheet" href="${printFontCssUrl(fontKey)}" data-print-font="${fontKey}"><style>${printCss()}</style>
            </head><body>${sheet.outerHTML}</body></html>`);
        doc.close();

        await waitForImages(doc);
        await waitForPrintFont(fontKey, doc);
        iframe.contentWindow.focus();
        iframe.contentWindow.print();
        setTimeout(() => iframe.remove(), 60000);
    } catch (e) {
        console.error('Invoice print failed:', e);
        ElMessage.error(t('qt_print_failed') || 'فشل إرسال الفاتورة إلى الطابعة');
    } finally {
        isPrinting.value = false;
    }
};

const exportPdf = async () => {
    const sheet = document.getElementById(SHEET_ID);
    if (!sheet || isExportingPdf.value || loading.value) return;
    isExportingPdf.value = true;
    const prevZoom = zoomLevel.value;
    try {
        zoomLevel.value = 100;
        await nextTick();
        await waitForPrintFont(printSettings.fontFamily);

        const pdf = new jsPDF({ orientation: 'p', unit: 'mm', format: 'a4', compress: true });
        const captureOptions = sheetCaptureOptions(`#${SHEET_ID} .ip-document-body`);
        const cover = sheet.querySelector('.ip-print-cover');
        if (printSettings.showCover && cover) {
            const canvas = await html2canvas(cover, captureOptions);
            pdf.addImage(canvas.toDataURL('image/jpeg', 0.92), 'JPEG', 0, 0, A4_WIDTH_MM, A4_HEIGHT_MM);
            pdf.addPage();
        }
        await addSheetPages(pdf, html2canvas, sheet.querySelector('.ip-document-body'), { captureOptions, breakSelector: BREAK_SELECTOR });
        pdf.save(`${documentTitle().replace(/\s+/g, '_')}.pdf`);
        ElMessage.success(t('pdf_downloaded_successfully') || 'تم تنزيل ملف PDF بنجاح');
    } catch (e) {
        console.error('Invoice PDF export failed:', e);
        ElMessage.error(t('failed_to_export_pdf') || 'فشل تصدير ملف PDF');
    } finally {
        zoomLevel.value = prevZoom;
        isExportingPdf.value = false;
    }
};

const onKeydown = (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'p') {
        event.preventDefault();
        print();
    }
};
watch(() => props.modelValue, (open) => {
    if (open) window.addEventListener('keydown', onKeydown);
    else window.removeEventListener('keydown', onKeydown);
}, { immediate: true });
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<style scoped>
/* Exact layout & styling matching QuotePrintDialog.vue */

/* ── Dialog chrome ── */
.ip-print-dialog :global(.el-dialog__header) { margin-right: 0; padding: 14px 20px; border-bottom: 1px solid #e2e8f0; background: #ffffff; }
.ip-print-dialog :global(.el-dialog__body) { padding: 0; background: #f1f5f9; }

.ip-dialog-header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; }
.ip-dh-left { display: flex; align-items: center; gap: 12px; }
.ip-dh-icon {
    width: 36px; height: 36px; border-radius: 8px; flex-shrink: 0;
    background: linear-gradient(135deg, #1e40af, #3b82f6); color: #ffffff;
    display: flex; align-items: center; justify-content: center; font-size: 15px;
    box-shadow: 0 2px 6px rgba(30, 64, 175, 0.25);
}
.ip-dh-info { display: flex; flex-direction: column; gap: 2px; }
.ip-dh-main-line { display: flex; align-items: center; gap: 8px; }
.ip-dh-title-text { font-size: 14.5px; font-weight: 800; color: #0f172a; }
.ip-dh-num {
    background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; padding: 1px 8px; border-radius: 6px;
    font-family: 'JetBrains Mono', monospace; font-size: 12.5px; font-weight: 800;
}
.ip-dh-subline { display: flex; align-items: center; gap: 10px; font-size: 11px; color: #64748b; }
.ip-dh-customer-crumb { color: #334155; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; }
.ip-dh-badges { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.ip-status-pill, .ip-pay-pill {
    display: inline-flex; align-items: center; gap: 5px; padding: 2px 10px; border-radius: 20px; font-size: 11.5px; font-weight: 700;
}
.ip-status-pill.pill-draft { background: #f1f5f9; color: #475569; }
.ip-status-pill.pill-confirmed, .ip-status-pill.pill-completed { background: #dcfce7; color: #15803d; }
.ip-status-pill.pill-pending { background: #fef3c7; color: #b45309; }
.ip-status-pill.pill-cancelled { background: #fee2e2; color: #b91c1c; }
.ip-pay-pill.pill-pay-paid { background: #dcfce7; color: #15803d; }
.ip-pay-pill.pill-pay-partial { background: #fef3c7; color: #b45309; }
.ip-pay-pill.pill-pay-unpaid { background: #fee2e2; color: #b91c1c; }
.ip-dh-count {
    font-size: 11.5px; color: #475569; background: #f8fafc; border: 1px solid #e2e8f0; padding: 2px 8px; border-radius: 6px;
    display: inline-flex; align-items: center; gap: 5px;
}
.ip-dh-pages-est {
    font-size: 11px; color: #0284c7; background: #f0f9ff; border: 1px solid #bae6fd; padding: 2px 8px; border-radius: 6px;
    display: inline-flex; align-items: center; gap: 5px; font-weight: 600;
}
.ip-dh-actions { display: flex; align-items: center; gap: 8px; }
.ip-fs-toggle-btn { font-size: 11.5px; font-weight: 600; display: inline-flex; align-items: center; gap: 5px; }

/* ── Paper Simulation Stage (Screen Only) ── */
.ip-paper-stage { padding: 24px; background: #e2e8f0; display: flex; justify-content: center; overflow: auto; min-height: 480px; box-sizing: border-box; }
.ip-paper-stage.is-fullscreen { min-height: calc(100vh - 165px); background: #cbd5e1; }
.ip-paper-viewport { display: flex; flex-direction: column; align-items: center; width: 100%; transform-origin: top center; }

/* ── Printable Sheet ── */
.ip-printable-sheet {
    --ip-primary: #1e3a8a;
    --ip-header-bg: #1e293b;
    --ip-accent-subtle: #eff6ff;
    --ip-border-color: #cbd5e1;
    --ip-highlight-bg: #f8fafc;

    position: relative;
    width: 100%;
    max-width: 860px;
    margin: 0 auto;
    font-family: var(--ip-font, 'Cairo', 'Noto Sans Arabic', Tahoma, sans-serif);
    line-height: 1.5;
    text-rendering: optimizeLegibility;
    -webkit-font-smoothing: antialiased;
    font-kerning: normal;
}
.ip-printable-sheet :deep(.print-document-header) { font-family: inherit; }
.ip-printable-sheet .ip-item-name,
.ip-printable-sheet .ip-item-desc,
.ip-printable-sheet .ip-notes-text,
.ip-printable-sheet .ip-cm-item span { unicode-bidi: plaintext; }
.ip-printable-sheet .ip-print-table td,
.ip-printable-sheet .ip-totals-table td { font-variant-numeric: tabular-nums; }

.ip-printable-sheet.theme-emerald { --ip-primary: #047857; --ip-header-bg: #064e3b; --ip-accent-subtle: #ecfdf5; --ip-border-color: #a7f3d0; --ip-highlight-bg: #f0fdf4; }
.ip-printable-sheet.theme-charcoal { --ip-primary: #18181b; --ip-header-bg: #09090b; --ip-accent-subtle: #f4f4f5; --ip-border-color: #d4d4d8; --ip-highlight-bg: #fafafa; }
.ip-printable-sheet.theme-indigo { --ip-primary: #4338ca; --ip-header-bg: #312e81; --ip-accent-subtle: #eef2ff; --ip-border-color: #c7d2fe; --ip-highlight-bg: #f5f3ff; }

.ip-print-cover {
    width: 100%; max-width: 860px; aspect-ratio: 1 / 1.4142; border-radius: 8px; overflow: hidden; margin-bottom: 24px;
    box-shadow: 0 10px 30px -5px rgba(15, 23, 42, 0.16), 0 0 0 1px rgba(15, 23, 42, 0.05); background: #0f172a;
}
.ip-print-cover img { width: 100%; height: 100%; object-fit: cover; display: block; }

.ip-document-body {
    position: relative; width: 100%; background: #ffffff; color: #0f172a; padding: 18px 24px; box-sizing: border-box;
    border: 1px solid var(--ip-border-color); border-radius: 8px;
    box-shadow: 0 10px 30px -5px rgba(15, 23, 42, 0.12), 0 0 0 1px rgba(15, 23, 42, 0.04);
}

/* Watermark */
.ip-sheet-watermark { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; user-select: none; z-index: 1; overflow: hidden; }
.ip-sheet-watermark span { transform: rotate(-28deg); font-size: 54px; font-weight: 900; line-height: 1.4; padding: 12px 30px; border-radius: 12px; text-align: center; white-space: nowrap; }
.ip-sheet-watermark.wm-draft span { color: rgba(220, 38, 38, 0.08); border: 4px dashed rgba(220, 38, 38, 0.14); }
.ip-sheet-watermark.wm-approved span { color: rgba(22, 163, 74, 0.08); border: 4px solid rgba(22, 163, 74, 0.14); }
.ip-sheet-watermark.wm-paid span { color: rgba(13, 148, 136, 0.08); border: 4px solid rgba(13, 148, 136, 0.14); }
.ip-sheet-watermark.wm-official span { color: rgba(30, 58, 138, 0.08); border: 4px solid rgba(30, 58, 138, 0.14); }

/* Ribbon */
.ip-doc-ribbon {
    display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px 16px; padding: 7px 12px;
    background: var(--ip-highlight-bg); border: 1px solid var(--ip-border-color); border-radius: 6px; margin-bottom: 12px;
}
.ip-ribbon-left, .ip-ribbon-right { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.ip-ribbon-right { gap: 12px; }
.ip-ribbon-doc-type { font-size: 11px; font-weight: 800; color: var(--ip-primary); display: inline-flex; align-items: center; gap: 5px; }
.ip-ribbon-status, .ip-ribbon-pay { display: inline-flex; align-items: center; gap: 4px; padding: 1px 8px; border-radius: 4px; font-size: 10px; font-weight: 700; }
.ip-ribbon-status.status-draft { background: #f1f5f9; color: #475569; }
.ip-ribbon-status.status-confirmed, .ip-ribbon-status.status-completed { background: #dcfce7; color: #15803d; }
.ip-ribbon-status.status-pending { background: #fef3c7; color: #b45309; }
.ip-ribbon-status.status-cancelled { background: #fee2e2; color: #b91c1c; }
.ip-ribbon-pay.pay-paid { background: #dcfce7; color: #15803d; }
.ip-ribbon-pay.pay-partial { background: #fef3c7; color: #b45309; }
.ip-ribbon-pay.pay-unpaid { background: #fee2e2; color: #b91c1c; }
.ip-ribbon-order { font-size: 10.5px; color: #475569; background: #eff6ff; padding: 1px 6px; border-radius: 4px; border: 1px solid #bfdbfe; }
.ip-ribbon-item { display: inline-flex; align-items: center; gap: 5px; font-size: 11px; }
.ip-ribbon-item .lbl { color: #64748b; font-weight: 600; }
.ip-ribbon-item .val { color: #0f172a; font-weight: 700; }
.ip-ribbon-qr { display: inline-flex; align-items: center; gap: 5px; background: #ffffff; border: 1px solid #cbd5e1; border-radius: 4px; padding: 2px 6px; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04); }
.ip-ribbon-qr-img { width: 28px; height: 28px; display: block; image-rendering: pixelated; }
.ip-ribbon-qr-label { font-size: 8px; font-weight: 700; color: #475569; }

/* Meta cards */
.ip-print-meta-grid { display: grid; grid-template-columns: 1.15fr 1fr; gap: 12px; margin-bottom: 12px; }
.ip-meta-card { border: 1px solid #e2e8f0; border-radius: 8px; background: #ffffff; overflow: hidden; }
.ip-meta-card-header { display: flex; align-items: center; gap: 8px; padding: 6px 12px; background: var(--ip-highlight-bg); border-bottom: 1px solid #e2e8f0; }
.ip-card-header-icon {
    width: 20px; height: 20px; border-radius: 4px; background: var(--ip-accent-subtle); color: var(--ip-primary);
    display: flex; align-items: center; justify-content: center; font-size: 10px; flex-shrink: 0;
}
.ip-meta-card-title { font-size: 11.5px; font-weight: 800; color: var(--ip-primary); }
.ip-meta-card-body { padding: 8px 12px; font-size: 11px; }
.ip-customer-primary { margin-bottom: 6px; display: flex; align-items: baseline; gap: 6px; flex-wrap: wrap; }
.ip-customer-name { font-size: 13.5px; color: #0f172a; font-weight: 800; }
.ip-customer-company { font-size: 11.5px; color: #475569; font-weight: 600; background: #f1f5f9; padding: 1px 6px; border-radius: 4px; }
.ip-customer-meta-list { display: flex; flex-direction: column; gap: 4px; color: #334155; }
.ip-cm-item { display: flex; align-items: center; gap: 6px; line-height: 1.35; }
.ip-cm-item i { color: #64748b; width: 13px; text-align: center; font-size: 9.5px; flex-shrink: 0; }
.ip-cm-tax, .ip-cm-tax i { color: var(--ip-primary); font-weight: 600; }
.ip-details-meta-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 12px; }
.ip-dm-item { display: flex; flex-direction: column; gap: 2px; }
.ip-dm-label { font-size: 9.5px; color: #64748b; font-weight: 600; }
.ip-dm-val { font-size: 11px; font-weight: 700; color: #0f172a; }
.ip-mono { font-family: 'JetBrains Mono', monospace; color: var(--ip-primary); font-weight: 800; }
.ip-state-pill, .ip-pay-method-pill { display: inline-block; padding: 1px 6px; border-radius: 4px; font-size: 9.5px; font-weight: 700; width: fit-content; }
.ip-state-pill.p-draft { background: #f1f5f9; color: #475569; }
.ip-state-pill.p-confirmed, .ip-state-pill.p-completed { background: #dcfce7; color: #15803d; }
.ip-state-pill.p-paid { background: #dcfce7; color: #15803d; }
.ip-state-pill.p-partial { background: #fef3c7; color: #b45309; }
.ip-state-pill.p-unpaid { background: #fee2e2; color: #b91c1c; }
.ip-pay-method-pill { background: #f1f5f9; color: #334155; }

/* Items table */
.ip-print-table { width: 100%; border-collapse: collapse; font-size: 11px; margin-bottom: 12px; }
.ip-print-table thead th {
    background: var(--ip-header-bg); color: #ffffff; border: 1px solid var(--ip-header-bg);
    padding: 6px 8px; text-align: start; font-weight: 800; font-size: 10.5px; line-height: 1.4;
}
.ip-print-table tbody td { border: 1px solid #e2e8f0; border-inline-color: #f1f5f9; padding: 6px 8px; text-align: start; vertical-align: middle; }
.ip-print-table tbody tr:nth-child(even) { background: #f8fafc; }
.ip-print-table tbody tr.ip-item-row td { border-bottom-color: #cbd5e1; }
.ip-print-table tbody tr.ip-item-row { break-inside: avoid; page-break-inside: avoid; }
.ip-item-cell { overflow-wrap: anywhere; word-break: break-word; }
.ip-price-cell, .ip-discount-cell, .ip-tax-cell, .ip-total-cell { white-space: nowrap; }
.ip-print-table .c-center { text-align: center; }
.ip-print-table .c-end { text-align: end; }
.ip-row-idx { color: #64748b; font-weight: 700; font-size: 10px; }
.ip-print-img-cell { padding: 2px !important; }
.ip-item-name { font-weight: 700; font-size: 11.5px; color: #0f172a; line-height: 1.45; }
.ip-item-name-en { font-size: 9px; color: #64748b; direction: ltr; text-align: start; }
.ip-item-desc { font-size: 9px; color: #64748b; margin-top: 2px; }
.ip-item-variant { display: flex; flex-wrap: wrap; gap: 3px 4px; margin-top: 2px; }
.ip-variant-chip { font-size: 9px; color: #1e293b; background: #f1f5f9; border: 1px solid #e2e8f0; border-radius: 4px; padding: 0 5px; line-height: 1.6; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.ip-variant-chip b { font-weight: 600; color: #475569; }
.ip-sku-cell code { background: #f1f5f9; padding: 1px 4px; border-radius: 4px; font-size: 9.5px; color: #475569; font-family: 'JetBrains Mono', monospace; }
.ip-qty-cell { font-weight: 800; background: var(--ip-highlight-bg, #f8fafc); }
.ip-qty-num { display: block; font-size: 13px; line-height: 1.2; color: #0f172a; }
.ip-unit-label { display: block; font-size: 9px; font-weight: 600; color: #64748b; line-height: 1.2; }
.ip-per-unit { display: block; font-size: 8.5px; font-weight: 500; color: #94a3b8; }
.ip-price-cell { color: #334155; font-weight: 600; }
.ip-discount-cell { color: #dc2626; font-weight: 600; }
.ip-tax-cell { color: #64748b; }
.ip-total-cell { color: var(--ip-primary); font-weight: 800; }
.ip-table-summary-row td { background: #f8fafc; border-top: 2px solid #cbd5e1; padding: 6px 10px; font-size: 11px; }
.ip-sum-label { color: #334155; }
.ip-sum-label i { color: var(--ip-primary); }
.ip-sum-count { color: var(--ip-primary); font-weight: 800; margin-inline: 2px; }
.ip-sum-total { text-align: end !important; font-size: 12px; color: var(--ip-primary); }
.ip-sum-subtext { font-size: 10px; color: #64748b; margin-inline-end: 4px; }

/* Summary & notes */
.ip-print-summary-row { display: flex; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
.ip-print-notes-col { flex: 1; display: flex; flex-direction: column; gap: 6px; }
.ip-print-notes-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 7px 10px; font-size: 10.5px; }
.ip-notes-header { display: flex; align-items: center; gap: 5px; margin-bottom: 3px; color: #475569; font-size: 10.5px; }
.ip-notes-header i { color: var(--ip-primary); font-size: 10px; }
.ip-notes-text { margin: 0; color: #0f172a; white-space: pre-wrap; line-height: 1.7; }
.ip-print-expenses-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 7px 10px; font-size: 10.5px; }
.ip-expenses-header { display: flex; align-items: center; gap: 5px; margin-bottom: 5px; color: #475569; font-size: 10.5px; font-weight: 700; }
.ip-expenses-header i { color: var(--ip-primary); font-size: 10px; }
.ip-expenses-list { display: flex; flex-direction: column; gap: 4px; }
.ip-exp-row { display: flex; justify-content: space-between; align-items: center; font-size: 10px; color: #334155; }
.ip-print-legal-notice {
    font-size: 9.5px; color: #64748b; line-height: 1.6; padding: 4px 6px; background: #fafafa; border-radius: 4px;
    display: flex; align-items: baseline; gap: 5px;
}
.ip-print-legal-notice i { color: #94a3b8; font-size: 9px; }
.ip-print-totals-col { width: 320px; flex-shrink: 0; }
.ip-totals-card { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 14px; }
.ip-totals-header {
    font-size: 11.5px; font-weight: 800; color: var(--ip-primary); display: flex; align-items: center; gap: 6px;
    margin-bottom: 8px; border-bottom: 1px dashed #cbd5e1; padding-bottom: 6px;
}
.ip-totals-table { width: 100%; border-collapse: collapse; font-size: 11.5px; }
.ip-totals-table td { padding: 4px; color: #334155; }
.ip-totals-table td.val { text-align: end; font-weight: 700; }
.ip-totals-table td.discount-val { color: #dc2626; }
.ip-totals-table .grand-total-row td { font-weight: 900; font-size: 14px; color: var(--ip-primary); border-top: 2px solid var(--ip-primary); padding-top: 6px; }
.ip-totals-table .grand-val { font-size: 14.5px; }
.ip-totals-table .paid-row td { color: #15803d; font-weight: 700; font-size: 11px; }
.ip-totals-table .due-row td { color: #64748b; font-weight: 700; font-size: 11px; }
.ip-totals-table .due-row.has-due td { color: #dc2626; }

/* Tafqeet / Amount in words */
.ip-tafqeet-box {
    margin-top: 10px;
    padding: 8px 10px;
    background: #ffffff;
    border: 1px dashed var(--ip-border-color, #cbd5e1);
    border-radius: 6px;
    box-sizing: border-box;
}
.ip-tafqeet-label {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 10px;
    font-weight: 700;
    color: var(--ip-primary, #1e3a8a);
    margin-bottom: 3px;
}
.ip-tafqeet-label i {
    font-size: 9.5px;
    color: var(--ip-primary, #1e3a8a);
}
.ip-tafqeet-text {
    font-size: 11px;
    font-weight: 700;
    color: #1e293b;
    line-height: 1.5;
    word-break: break-word;
}
.ip-printable-sheet.density-compact .ip-tafqeet-box {
    margin-top: 6px;
    padding: 5px 8px;
}
.ip-printable-sheet.density-compact .ip-tafqeet-label {
    font-size: 9px;
}
.ip-printable-sheet.density-compact .ip-tafqeet-text {
    font-size: 10px;
}

/* Signatures */
.ip-print-signatures { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-top: 16px; padding-top: 10px; border-top: 1px dashed #cbd5e1; }
.sig-card { display: flex; flex-direction: column; align-items: center; text-align: center; }
.sig-title { font-size: 10.5px; font-weight: 700; color: #334155; margin-bottom: 20px; display: inline-flex; align-items: center; gap: 4px; }
.sig-title i { color: var(--ip-primary); font-size: 9.5px; }
.sig-name { font-size: 9.5px; color: var(--ip-primary); font-weight: 700; margin-bottom: 3px; }
.sig-name-title { display: block; font-size: 9px; color: #64748b; }
.sig-line { width: 80%; border-bottom: 1px solid #94a3b8; margin-bottom: 4px; }
.sig-sub { font-size: 8.5px; color: #94a3b8; }
.sig-seal-box {
    width: 60px; height: 60px; border: 2px dashed #94a3b8; border-radius: 50%; display: flex; align-items: center; justify-content: center;
    font-size: 8.5px; color: #94a3b8; text-align: center; overflow: hidden;
}
.sig-seal-box.has-stamp { border: none; background: transparent; }
.sig-stamp-img { max-width: 100%; max-height: 100%; object-fit: contain; }
.sig-digital-img { max-width: 85px; max-height: 35px; object-fit: contain; margin-top: 4px; }

/* Footer */
.ip-print-footer {
    margin-top: 14px; padding-top: 6px; border-top: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between;
    gap: 12px; font-size: 9px; color: #94a3b8; line-height: 1.3;
}
.ip-footer-meta { display: flex; align-items: center; gap: 12px; direction: ltr; }

/* Compact density */
.ip-printable-sheet.density-compact .ip-document-body { padding: 10px 14px; }
.ip-printable-sheet.density-compact .ip-doc-ribbon { padding: 4px 8px; margin-bottom: 8px; }
.ip-printable-sheet.density-compact .ip-print-meta-grid { gap: 8px; margin-bottom: 8px; }
.ip-printable-sheet.density-compact .ip-meta-card-body { padding: 5px 8px; }
.ip-printable-sheet.density-compact .ip-print-table tbody td { padding: 3px 6px; }
.ip-printable-sheet.density-compact .ip-print-table thead th { padding: 4px 6px; }
.ip-printable-sheet.density-compact .ip-item-name { font-size: 10px; }
.ip-printable-sheet.density-compact .ip-qty-num { font-size: 11.5px; }
.ip-printable-sheet.density-compact .ip-print-summary-row { margin-bottom: 10px; }
.ip-printable-sheet.density-compact .ip-print-signatures { margin-top: 10px; padding-top: 6px; }
.ip-printable-sheet.density-compact .sig-title { margin-bottom: 12px; }

@media (max-width: 767px) {
    .ip-paper-stage { padding: 12px 6px; }
}
</style>
