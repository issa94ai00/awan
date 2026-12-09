<template>
    <el-dialog
        :model-value="modelValue"
        :title="$t('qt_whatsapp_dialog_title') || 'مشاركة عرض السعر عبر واتساب'"
        width="660px"
        class="quote-whatsapp-dialog"
        destroy-on-close
        append-to-body
        @update:model-value="emit('update:modelValue', $event)"
    >
        <div v-loading="loading" class="qw-dialog-content">
            <!-- Format Selector (PDF vs Text) -->
            <div class="qw-mode-selector">
                <el-radio-group v-model="shareMode" size="default" class="qw-radio-group">
                    <el-radio-button value="pdf">
                        <i class="fas fa-file-pdf text-danger"></i>&nbsp;
                        <span>{{ $t('qt_whatsapp_mode_pdf') || 'مشاركة كملف PDF رسمي (موصى به)' }}</span>
                    </el-radio-button>
                    <el-radio-button value="text">
                        <i class="fas fa-comment-dots text-primary"></i>&nbsp;
                        <span>{{ $t('qt_whatsapp_mode_text') || 'مشاركة كنص في الرسالة' }}</span>
                    </el-radio-button>
                </el-radio-group>
            </div>

            <!-- Header Summary Card -->
            <div v-if="quote" class="qw-quote-card">
                <div class="qw-card-icon" :class="{ 'is-pdf': shareMode === 'pdf' }">
                    <i v-if="shareMode === 'pdf'" class="fas fa-file-pdf"></i>
                    <i v-else class="fab fa-whatsapp"></i>
                </div>
                <div class="qw-card-details">
                    <div class="qw-card-top">
                        <strong class="qw-quote-num" dir="ltr">{{ quote.quote_number }}</strong>
                        <span class="qw-customer-name">{{ customerName(quote) }}</span>
                    </div>
                    <div class="qw-card-bottom">
                        <span class="qw-total-amount">{{ formatCurrency(quote.total) }}</span>
                        <span v-if="quote.valid_until" class="qw-validity">
                            <i class="fas fa-hourglass-half"></i> {{ formatDate(quote.valid_until) }}
                        </span>
                        <span class="qw-status-pill" :class="`s-${quote.status}`">
                            {{ statusLabel(quote.status) }}
                        </span>
                    </div>
                </div>
            </div>

            <!-- Recipient Phone Section -->
            <div class="qw-field-group">
                <label class="qw-label">
                    <span>{{ $t('qt_whatsapp_recipient') || 'رقم هاتف المستلم' }}</span>
                    <span class="qw-label-sub">{{ $t('qt_whatsapp_recipient_hint') || '(اتركه فارغاً لاختيار جهة الاتصال أو المجموعة من واتساب)' }}</span>
                </label>
                <div class="qw-phone-input-row">
                    <el-input
                        v-model.trim="recipientPhone"
                        :placeholder="$t('qt_whatsapp_recipient_placeholder') || '09xxxxxxxx أو 9639xxxxxxxx'"
                        dir="ltr"
                        clearable
                    >
                        <template #prefix>
                            <i class="fas fa-phone-flip text-muted"></i>
                        </template>
                    </el-input>
                    <el-button
                        v-if="rawCustomerPhone && recipientPhone !== rawCustomerPhone"
                        size="small"
                        plain
                        type="info"
                        class="qw-btn-reset-phone"
                        @click="useCustomerPhone"
                    >
                        <i class="fas fa-rotate-left"></i>
                        <span>{{ $t('qt_whatsapp_customer_phone', { phone: rawCustomerPhone }) || `هاتف العميل: ${rawCustomerPhone}` }}</span>
                    </el-button>
                </div>
                <p v-if="formattedPhonePreview" class="qw-phone-hint">
                    <i class="fas fa-circle-check text-success"></i>
                    <span>{{ formattedPhonePreview }}</span>
                </p>
            </div>

            <!-- ===================== MODE: PDF SHARING ===================== -->
            <div v-if="shareMode === 'pdf'" class="qw-pdf-section">
                <div class="qw-pdf-preview-box">
                    <div class="qw-pdf-icon-badge">
                        <i class="fas fa-file-pdf"></i>
                        <span>PDF · A4</span>
                    </div>
                    <div class="qw-pdf-info">
                        <strong class="qw-pdf-filename" dir="ltr">
                            {{ `عرض_سعر_${quote?.quote_number || 'quote'}.pdf` }}
                        </strong>
                        <p class="qw-pdf-subtext">
                            {{ $t('qt_whatsapp_pdf_ready_desc') || 'عرض سعر رسمي بصيغة PDF يتم توليده بالكامل داخل المتصفح بجودة عالية وبدون استهلاك موارد المخدم.' }}
                        </p>
                    </div>
                </div>

                <div class="qw-field-group">
                    <label class="qw-label">
                        <span>{{ $t('qt_whatsapp_accompanying_text') || 'الرسالة التمهيدية المرفقة مع الملف' }}</span>
                    </label>
                    <el-input
                        v-model="accompanyingMessage"
                        type="textarea"
                        :rows="3"
                        class="qw-message-box"
                    />
                </div>
            </div>

            <!-- ===================== MODE: TEXT SHARING ===================== -->
            <div v-else class="qw-text-section">
                <!-- Options & Controls -->
                <div class="qw-options-row">
                    <el-checkbox v-model="includeItems" @change="onOptionChange">
                        {{ $t('qt_whatsapp_include_items') || 'تضمين قائمة الأصناف والكميات' }}
                    </el-checkbox>
                    <el-checkbox v-if="hasNotesOrTerms" v-model="includeNotes" @change="onOptionChange">
                        {{ $t('qt_whatsapp_include_notes') || 'تضمين الشروط والملاحظات' }}
                    </el-checkbox>
                    <el-checkbox v-model="includeWords" @change="onOptionChange">
                        {{ $t('qt_whatsapp_include_words') || 'تضمين المبلغ كتابةً' }}
                    </el-checkbox>
                </div>

                <!-- Message Preview & Edit -->
                <div class="qw-field-group">
                    <div class="qw-msg-header">
                        <label class="qw-label">{{ $t('qt_whatsapp_message_preview') || 'نص الرسالة (يمكنك تعديلها بحرية قبل الإرسال)' }}</label>
                        <el-button
                            v-if="isCustomEdited"
                            size="small"
                            text
                            type="primary"
                            @click="resetMessageToDefault"
                        >
                            <i class="fas fa-arrows-rotate"></i>&nbsp;{{ $t('reset_to_default') || 'إعادة ضبط النص' }}
                        </el-button>
                    </div>
                    <el-input
                        v-model="customMessage"
                        type="textarea"
                        :rows="7"
                        class="qw-message-box"
                        @input="onMessageInput"
                    />
                </div>
            </div>

            <!-- Mark as Sent for draft status -->
            <div v-if="quote?.status === 'draft'" class="qw-mark-sent-banner">
                <el-checkbox v-model="markAsSent">
                    <span>{{ $t('qt_whatsapp_mark_sent') || 'تحديث حالة عرض السعر إلى (مُرسل) تلقائياً عند المشاركة' }}</span>
                </el-checkbox>
            </div>
        </div>

        <template #footer>
            <div class="qw-dialog-footer">
                <el-button @click="emit('update:modelValue', false)">
                    {{ $t('cancel') || 'إلغاء' }}
                </el-button>

                <!-- PDF Mode Actions -->
                <template v-if="shareMode === 'pdf'">
                    <el-button
                        :icon="Download"
                        :loading="isGeneratingPdf"
                        @click="downloadPdfOnly"
                    >
                        {{ $t('qt_whatsapp_download_pdf_btn') || 'تحميل PDF فقط' }}
                    </el-button>
                    <el-button
                        type="success"
                        class="qw-btn-send"
                        :loading="isGeneratingPdf || sending"
                        @click="sharePdfOnWhatsApp"
                    >
                        <i class="fab fa-whatsapp"></i>&nbsp;{{ $t('qt_whatsapp_send_pdf_btn') || 'مشاركة ملف PDF عبر واتساب' }}
                    </el-button>
                </template>

                <!-- Text Mode Actions -->
                <template v-else>
                    <el-button :icon="CopyDocument" @click="copyMessageText">
                        {{ $t('qt_whatsapp_copy_text') || 'نسخ النص' }}
                    </el-button>
                    <el-button
                        type="success"
                        class="qw-btn-send"
                        :loading="sending"
                        @click="sendTextOnWhatsApp"
                    >
                        <i class="fab fa-whatsapp"></i>&nbsp;{{ $t('qt_whatsapp_open_chat') || 'إرسال عبر واتساب' }}
                    </el-button>
                </template>
            </div>
        </template>
    </el-dialog>

    <!-- Hidden Offscreen Container for Clean Client-Side PDF Rendering -->
    <div v-if="quote" class="qpdf-offscreen-wrapper">
        <div id="quote-whatsapp-pdf-sheet" class="qpdf-sheet" dir="rtl" lang="ar">
            <!-- Sheet Header -->
            <div class="qpdf-header">
                <div class="qpdf-brand-col">
                    <h1 class="qpdf-brand-title">{{ companyName }}</h1>
                    <p class="qpdf-brand-tagline">{{ companyTagline }}</p>
                    <div class="qpdf-brand-contacts">
                        <span v-if="companyPhone"><i class="fas fa-phone-alt"></i> <span dir="ltr">{{ companyPhone }}</span></span>
                        <span v-if="companyAddress"><i class="fas fa-location-dot"></i> {{ companyAddress }}</span>
                    </div>
                </div>
                <div class="qpdf-doc-badge">
                    <div class="qpdf-badge-title">عرض سعر رسمي</div>
                    <div class="qpdf-badge-sub">PRICE QUOTATION</div>
                    <div class="qpdf-badge-num" dir="ltr">{{ quote.quote_number }}</div>
                </div>
            </div>

            <!-- Ribbon -->
            <div class="qpdf-ribbon">
                <div class="qpdf-ribbon-item">
                    <span class="qpdf-ribbon-label">التاريخ:</span>
                    <strong>{{ formatDate(quote.created_at) }}</strong>
                </div>
                <div class="qpdf-ribbon-item">
                    <span class="qpdf-ribbon-label">صالح لغاية:</span>
                    <strong>{{ quote.valid_until ? formatDate(quote.valid_until) : 'بدون انتهاء' }}</strong>
                </div>
                <div class="qpdf-ribbon-item">
                    <span class="qpdf-ribbon-label">الحالة:</span>
                    <strong>{{ statusLabel(quote.status) }}</strong>
                </div>
            </div>

            <!-- Meta Grid -->
            <div class="qpdf-meta-grid">
                <div class="qpdf-meta-card">
                    <div class="qpdf-meta-card-title"><i class="fas fa-user"></i> بيانات العميل</div>
                    <div class="qpdf-meta-card-content">
                        <div class="qpdf-customer-name">{{ customerName(quote) }}</div>
                        <div v-if="quote.customer?.company" class="qpdf-meta-row">الشركة: <strong>{{ quote.customer.company }}</strong></div>
                        <div v-if="quote.customer?.phone" class="qpdf-meta-row" dir="ltr">هاتف: {{ quote.customer.phone }}</div>
                        <div v-if="quote.customer?.address" class="qpdf-meta-row">العنوان: {{ quote.customer.address }}</div>
                        <div v-if="quote.customer?.tax_number" class="qpdf-meta-row">الرقم الضريبي: {{ quote.customer.tax_number }}</div>
                    </div>
                </div>
                <div class="qpdf-meta-card">
                    <div class="qpdf-meta-card-title"><i class="fas fa-file-invoice"></i> تفاصيل العرض</div>
                    <div class="qpdf-meta-card-content">
                        <div class="qpdf-meta-row">رقم العرض: <strong dir="ltr">{{ quote.quote_number }}</strong></div>
                        <div v-if="quote.creator?.name" class="qpdf-meta-row">مسؤول المبيعات: <strong>{{ quote.creator.name }}</strong></div>
                        <div class="qpdf-meta-row">العملة الأساسية: <strong>{{ quote.currency || 'ل.س' }}</strong></div>
                        <div v-if="quote.sales_order" class="qpdf-meta-row">طلب البيع المرتبط: <strong dir="ltr">{{ quote.sales_order.order_number }}</strong></div>
                    </div>
                </div>
            </div>

            <!-- Line Items Table -->
            <table class="qpdf-table">
                <thead>
                    <tr>
                        <th style="width: 32px;" class="text-center">#</th>
                        <th>اسم الصنف والوصف</th>
                        <th style="width: 70px;" class="text-center">الكمية</th>
                        <th style="width: 105px;" class="text-end">سعر الوحدة</th>
                        <th v-if="hasLineDiscount" style="width: 90px;" class="text-end">الخصم</th>
                        <th v-if="hasLineTax" style="width: 90px;" class="text-end">الضريبة</th>
                        <th style="width: 120px;" class="text-end">الإجمالي</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(item, idx) in quote.items || []" :key="item.id || idx">
                        <td class="text-center">{{ idx + 1 }}</td>
                        <td>
                            <strong class="qpdf-item-title">{{ item.description || item.product?.name_ar || item.product?.name_en || 'صنف' }}</strong>
                            <div v-if="item.product?.sku" class="qpdf-item-sku">SKU: {{ item.product.sku }}</div>
                        </td>
                        <td class="text-center">
                            {{ item.quantity }}
                            <small v-if="item.unit_name || item.product?.unit">{{ item.unit_name || item.product?.unit }}</small>
                        </td>
                        <td class="text-end" dir="ltr">{{ formatCurrency(item.unit_price) }}</td>
                        <td v-if="hasLineDiscount" class="text-end" dir="ltr">
                            {{ Number(item.discount) ? `−${formatCurrency(item.discount)}` : '—' }}
                        </td>
                        <td v-if="hasLineTax" class="text-end" dir="ltr">
                            {{ Number(item.tax) ? `+${formatCurrency(item.tax)}` : '—' }}
                        </td>
                        <td class="text-end strong" dir="ltr"><strong>{{ formatCurrency(item.total) }}</strong></td>
                    </tr>
                </tbody>
            </table>

            <!-- Totals & Notes Section -->
            <div class="qpdf-closing-section">
                <div class="qpdf-closing-notes">
                    <div v-if="quote.terms" class="qpdf-notes-box">
                        <strong>الشروط والأحكام:</strong>
                        <p>{{ quote.terms }}</p>
                    </div>
                    <div v-if="quote.notes" class="qpdf-notes-box">
                        <strong>ملاحظات:</strong>
                        <p>{{ quote.notes }}</p>
                    </div>
                    <div class="qpdf-notice-box">
                        <i class="fas fa-info-circle"></i>
                        <span>هذا العرض خاضع للتوفر والأسعار المعتمدة حتى تاريخ انتهاء الصلاحية الموضح أعلاه.</span>
                    </div>
                </div>

                <div class="qpdf-closing-totals">
                    <table class="qpdf-totals-table">
                        <tr>
                            <td>المجموع الفرعي:</td>
                            <td class="text-end" dir="ltr">{{ formatCurrency(quote.subtotal) }}</td>
                        </tr>
                        <tr v-if="Number(quote.discount)">
                            <td>الخصم:</td>
                            <td class="text-end" dir="ltr">−{{ formatCurrency(quote.discount) }}</td>
                        </tr>
                        <tr v-if="Number(quote.tax)">
                            <td>الضريبة:</td>
                            <td class="text-end" dir="ltr">+{{ formatCurrency(quote.tax) }}</td>
                        </tr>
                        <tr class="qpdf-grand-row">
                            <td>الإجمالي النهائي:</td>
                            <td class="text-end" dir="ltr"><strong>{{ formatCurrency(quote.total) }}</strong></td>
                        </tr>
                    </table>

                    <div v-if="amountInWords" class="qpdf-tafqeet-box">
                        <span class="qpdf-tafqeet-lbl">المبلغ كتابةً:</span>
                        <strong class="qpdf-tafqeet-val">{{ amountInWords }}</strong>
                    </div>
                </div>
            </div>

            <!-- Signatures Section -->
            <div class="qpdf-signatures">
                <div class="qpdf-sig-col">
                    <span class="qpdf-sig-title">مسؤول المبيعات</span>
                    <div class="qpdf-sig-line"></div>
                </div>
                <div class="qpdf-sig-col">
                    <span class="qpdf-sig-title">الاعتماد والإدارة</span>
                    <div class="qpdf-sig-line"></div>
                </div>
                <div class="qpdf-sig-col qpdf-stamp-col">
                    <span class="qpdf-sig-title">ختم الشركة</span>
                    <div class="qpdf-stamp-circle"></div>
                </div>
            </div>

            <!-- Sheet Footer -->
            <div class="qpdf-footer">
                <span>{{ companyName }} — شكراً لتعاملكم معنا وثقتكم بنا</span>
                <span dir="ltr">{{ quote.quote_number }}</span>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ElMessage } from 'element-plus';
import { CopyDocument, Download } from '@element-plus/icons-vue';
import jsPDF from 'jspdf';
import html2canvas from 'html2canvas';
import { addSheetPages } from '@/utils/printPdf';
import { waitForPrintFont } from '@/utils/printFonts';
import { useQuotesStore } from '@/stores/quotes';
import { useSettingsStore } from '@/stores/settings';
import { tafqeet } from '@/utils/tafqeet';
import {
    customerName,
    formatCurrency,
    formatDate,
    statusLabel,
} from '@/utils/sales';

const props = defineProps({
    modelValue: { type: Boolean, default: false },
    source: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'updated']);

const { t, locale } = useI18n();
const store = useQuotesStore();
const settingsStore = useSettingsStore();

const loading = ref(false);
const sending = ref(false);
const isGeneratingPdf = ref(false);
const quote = ref(null);

// Default to PDF mode as requested
const shareMode = ref('pdf');

const recipientPhone = ref('');
const includeItems = ref(true);
const includeNotes = ref(true);
const includeWords = ref(true);
const markAsSent = ref(true);

const customMessage = ref('');
const accompanyingMessage = ref('');
const isCustomEdited = ref(false);

const rawCustomerPhone = computed(() => {
    return quote.value?.customer?.phone || quote.value?.customer_phone || '';
});

const hasNotesOrTerms = computed(() => {
    return Boolean(quote.value?.notes || quote.value?.terms);
});

const hasLineDiscount = computed(() => {
    return (quote.value?.items || []).some((item) => Number(item.discount) > 0);
});

const hasLineTax = computed(() => {
    return (quote.value?.items || []).some((item) => Number(item.tax) > 0);
});

const amountInWords = computed(() => {
    if (!quote.value || quote.value.total === undefined || quote.value.total === null) return '';
    return tafqeet(quote.value.total, {
        currency: quote.value.currency,
        locale: locale?.value === 'en' ? 'en' : 'ar',
    });
});

/** Normalizes Syrian / international phone numbers into clean digits for wa.me */
function normalizeDigits(raw) {
    if (!raw) return '';
    let digits = String(raw).replace(/\D/g, '');
    if (!digits) return '';
    if (digits.startsWith('00')) {
        digits = digits.slice(2);
    }
    // Local Syrian mobile starting with 09 (10 digits)
    if (digits.startsWith('09') && digits.length === 10) {
        digits = '963' + digits.slice(1);
    } else if (digits.startsWith('9') && digits.length === 9) {
        digits = '963' + digits;
    }
    return digits;
}

const cleanedPhoneDigits = computed(() => normalizeDigits(recipientPhone.value));

const formattedPhonePreview = computed(() => {
    const digits = cleanedPhoneDigits.value;
    if (!digits) return '';
    if (digits.startsWith('963') && digits.length === 12) {
        return `+${digits.slice(0, 3)} ${digits.slice(3, 6)} ${digits.slice(6, 9)} ${digits.slice(9)}`;
    }
    return `+${digits}`;
});

const siteData = computed(() => settingsStore.data || {});

const companyName = computed(() => {
    const site = siteData.value;
    return (locale.value === 'en' ? (site.site_name_en || site.site_name) : (site.site_name || site.site_name_en)) || 'أوان التقدم للصحة والسيراميك';
});

const companyTagline = computed(() => {
    return siteData.value.tagline || 'تجارة وتوزيع المواد الصحية والسيراميك ومستلزماتها';
});

const companyPhone = computed(() => {
    const s = siteData.value;
    return s.contact_phone || s.phone || s.contact_whatsapp || '';
});

const companyAddress = computed(() => {
    const s = siteData.value;
    return s.contact_address || s.address || '';
});

const defaultAccompanyingText = () => {
    const q = quote.value;
    if (!q) return '';
    const name = customerName(q);
    return `مرحباً ${name !== '—' ? name : ''}،
مرفق لكم عرض السعر رقم (${q.quote_number}) بقيمة إجمالية ${formatCurrency(q.total)}.
${q.valid_until ? `صالح لغاية: ${formatDate(q.valid_until)}\n` : ''}نتشرف دائماً بخدمتكم وتلبية طلباتكم ✨
${companyName.value}`.trim();
};

const generateDefaultTextMessage = () => {
    const q = quote.value;
    if (!q) return '';

    const lines = [];
    const siteName = companyName.value;

    lines.push(`*عرض سعر: ${q.quote_number}*`);
    if (siteName) lines.push(`🏢 *${siteName}*`);
    lines.push(`📅 التاريخ: ${formatDate(q.created_at)}`);
    lines.push(`👤 العميل: ${customerName(q)}`);

    if (rawCustomerPhone.value) {
        lines.push(`📞 هاتف: ${rawCustomerPhone.value}`);
    }
    if (q.valid_until) {
        lines.push(`⏳ صالح لغاية: ${formatDate(q.valid_until)}`);
    }

    // Line items
    const items = q.items || [];
    if (includeItems.value && items.length > 0) {
        lines.push('');
        lines.push('──────────────────────');
        lines.push('📦 *الأصناف والبنود:*');
        items.forEach((item, index) => {
            const name = item.description || item.product?.name_ar || item.product?.name_en || `صنف #${index + 1}`;
            const unit = item.unit_name || item.product?.unit || '';
            const qty = item.quantity ?? 1;
            const price = formatCurrency(item.unit_price);
            const total = formatCurrency(item.total);
            lines.push(`${index + 1}. *${name}*`);
            lines.push(`   الكمية: ${qty} ${unit} × ${price} = ${total}`);
        });
    }

    lines.push('──────────────────────');
    if (Number(q.subtotal) && Number(q.subtotal) !== Number(q.total)) {
        lines.push(`المجموع الفرعي: ${formatCurrency(q.subtotal)}`);
    }
    if (Number(q.discount)) {
        lines.push(`الخصم: −${formatCurrency(q.discount)}`);
    }
    if (Number(q.tax)) {
        lines.push(`الضريبة: +${formatCurrency(q.tax)}`);
    }
    lines.push(`💰 *الإجمالي النهائي: ${formatCurrency(q.total)}*`);

    if (includeWords.value && amountInWords.value) {
        lines.push(`📝 *المبلغ كتابةً:* ${amountInWords.value}`);
    }

    if (includeNotes.value && (q.notes || q.terms)) {
        lines.push('──────────────────────');
        if (q.notes) {
            lines.push(`📌 *ملاحظات:* ${q.notes}`);
        }
        if (q.terms) {
            lines.push(`📋 *الشروط:* ${q.terms}`);
        }
    }

    lines.push('──────────────────────');
    lines.push('✨ نسعد دائماً بخدمتكم وتلبية طلباتكم');

    return lines.join('\n');
};

const onOptionChange = () => {
    if (!isCustomEdited.value) {
        customMessage.value = generateDefaultTextMessage();
    }
};

const onMessageInput = () => {
    isCustomEdited.value = true;
};

const resetMessageToDefault = () => {
    isCustomEdited.value = false;
    customMessage.value = generateDefaultTextMessage();
};

const useCustomerPhone = () => {
    recipientPhone.value = rawCustomerPhone.value;
};

const loadQuoteData = async (src) => {
    if (!src) {
        quote.value = null;
        customMessage.value = '';
        accompanyingMessage.value = '';
        return;
    }

    isCustomEdited.value = false;
    recipientPhone.value = src.customer?.phone || src.customer_phone || '';

    if (src.items && Array.isArray(src.items)) {
        quote.value = src;
        customMessage.value = generateDefaultTextMessage();
        accompanyingMessage.value = defaultAccompanyingText();
        return;
    }

    loading.value = true;
    try {
        const full = await store.fetchQuote(src.id);
        quote.value = full || src;
        if (!recipientPhone.value) {
            recipientPhone.value = full?.customer?.phone || '';
        }
    } catch {
        quote.value = src;
    } finally {
        loading.value = false;
        customMessage.value = generateDefaultTextMessage();
        accompanyingMessage.value = defaultAccompanyingText();
    }
};

watch(
    () => props.modelValue,
    (val) => {
        if (val) {
            loadQuoteData(props.source);
        }
    },
    { immediate: true }
);

// ── Client-Side PDF Generation without server load ─────────────────────────
const generatePdfBlob = async () => {
    await nextTick();
    const sheetEl = document.getElementById('quote-whatsapp-pdf-sheet');
    if (!sheetEl) throw new Error('Printable sheet element not found in DOM');

    await waitForPrintFont('Cairo');
    const pdf = new jsPDF({ orientation: 'p', unit: 'mm', format: 'a4', compress: true });
    const captureOptions = {
        scale: 2,
        useCORS: true,
        backgroundColor: '#ffffff',
        logging: false,
    };

    await addSheetPages(pdf, html2canvas, sheetEl, {
        breakSelector: '.qpdf-table tr, .qpdf-header, .qpdf-ribbon, .qpdf-meta-grid, .qpdf-closing-section, .qpdf-signatures',
        captureOptions,
        marginPx: 14,
    });

    return pdf.output('blob');
};

const downloadPdfOnly = async () => {
    isGeneratingPdf.value = true;
    try {
        const blob = await generatePdfBlob();
        const fileName = `عرض_سعر_${quote.value?.quote_number || 'quote'}.pdf`;
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = fileName;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        ElMessage.success(t('pdf_downloaded_successfully') || 'تم تحميل ملف PDF بنجاح');
    } catch (err) {
        console.error('Quote PDF generation error:', err);
        ElMessage.error(t('failed_to_export_pdf') || 'تعذر توليد ملف PDF');
    } finally {
        isGeneratingPdf.value = false;
    }
};

const handleMarkAsSentIfDraft = async () => {
    if (markAsSent.value && quote.value?.status === 'draft') {
        try {
            const updated = await store.updateQuoteStatus(quote.value, 'sent');
            emit('updated', updated);
        } catch {
            // Ignore status update failure
        }
    }
};

const sharePdfOnWhatsApp = async () => {
    isGeneratingPdf.value = true;
    try {
        const blob = await generatePdfBlob();
        const fileName = `عرض_سعر_${quote.value?.quote_number || 'quote'}.pdf`;
        const pdfFile = new File([blob], fileName, { type: 'application/pdf' });
        const textMsg = accompanyingMessage.value || defaultAccompanyingText();

        await handleMarkAsSentIfDraft();

        // 1. Check if device supports Web Share API with files (Mobile browsers & supported Desktop)
        if (navigator.canShare && navigator.canShare({ files: [pdfFile] })) {
            try {
                await navigator.share({
                    files: [pdfFile],
                    title: `عرض سعر ${quote.value?.quote_number}`,
                    text: textMsg,
                });
                ElMessage.success(t('qt_pdf_shared_successfully') || 'تمت مشاركة ملف عرض السعر بنجاح');
                emit('update:modelValue', false);
                return;
            } catch (shareErr) {
                if (shareErr.name === 'AbortError') {
                    // User dismissed share dialog
                    return;
                }
                console.warn('Web Share API error, using fallback:', shareErr);
            }
        }

        // 2. Fallback for Desktop & browsers without direct file sharing:
        // Automatically download the PDF client-side
        const downloadUrl = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = downloadUrl;
        a.download = fileName;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(downloadUrl);

        // Open WhatsApp chat directly with the phone & accompanying text
        const digits = cleanedPhoneDigits.value;
        const waUrl = digits
            ? `https://wa.me/${digits}?text=${encodeURIComponent(textMsg)}`
            : `https://api.whatsapp.com/send?text=${encodeURIComponent(textMsg)}`;

        window.open(waUrl, '_blank', 'noopener,noreferrer');

        ElMessage.success({
            message: t('qt_pdf_downloaded_and_wa_opened') || 'تم تحميل ملف PDF لعرض السعر في جهازك وفتح محادثة واتساب لإرفاق الملف مباشرة للعميل.',
            duration: 6500,
        });

        emit('update:modelValue', false);
    } catch (err) {
        console.error('PDF export & share error:', err);
        ElMessage.error(t('failed_to_export_pdf') || 'تعذر إنشاء ملف PDF');
    } finally {
        isGeneratingPdf.value = false;
    }
};

const copyMessageText = async () => {
    const text = customMessage.value || generateDefaultTextMessage();
    if (!text) return;
    try {
        await navigator.clipboard.writeText(text);
        ElMessage.success(t('qt_whatsapp_copied') || 'تم نسخ نص عرض السعر إلى الحافظة');
    } catch {
        ElMessage.info(text);
    }
};

const sendTextOnWhatsApp = async () => {
    const text = customMessage.value || generateDefaultTextMessage();
    const digits = cleanedPhoneDigits.value;

    let url = '';
    if (digits) {
        url = `https://wa.me/${digits}?text=${encodeURIComponent(text)}`;
    } else {
        url = `https://api.whatsapp.com/send?text=${encodeURIComponent(text)}`;
    }

    sending.value = true;
    try {
        await handleMarkAsSentIfDraft();
    } finally {
        sending.value = false;
    }

    window.open(url, '_blank', 'noopener,noreferrer');
    emit('update:modelValue', false);
};
</script>

<style scoped>
.quote-whatsapp-dialog :deep(.el-dialog__body) {
    padding: 1.25rem 1.5rem;
}

.qw-mode-selector {
    display: flex;
    justify-content: center;
    margin-bottom: 1.15rem;
}

.qw-radio-group :deep(.el-radio-button__inner) {
    font-weight: 600;
    font-size: 0.85rem;
    padding: 9px 16px;
    display: inline-flex;
    align-items: center;
}

.qw-quote-card {
    display: flex;
    align-items: center;
    gap: 1rem;
    padding: 0.85rem 1rem;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    margin-bottom: 1.25rem;
}

.qw-card-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    border-radius: 10px;
    background: #dcfce7;
    color: #16a34a;
    font-size: 1.5rem;
    flex-shrink: 0;
}
.qw-card-icon.is-pdf {
    background: #fee2e2;
    color: #dc2626;
}

.qw-card-details {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
}

.qw-card-top,
.qw-card-bottom {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    flex-wrap: wrap;
}

.qw-quote-num {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.95rem;
    color: #1e293b;
}

.qw-customer-name {
    font-weight: 600;
    color: #334155;
}

.qw-total-amount {
    font-weight: 700;
    color: #15803d;
}

.qw-validity {
    font-size: 0.8rem;
    color: #64748b;
    display: flex;
    align-items: center;
    gap: 0.3rem;
}

.qw-status-pill {
    font-size: 0.75rem;
    padding: 1px 8px;
    border-radius: 12px;
    background: #e2e8f0;
    color: #475569;
}
.qw-status-pill.s-draft { background: #e0f2fe; color: #0369a1; }
.qw-status-pill.s-sent { background: #fef3c7; color: #b45309; }
.qw-status-pill.s-accepted { background: #dcfce7; color: #15803d; }
.qw-status-pill.s-rejected { background: #fee2e2; color: #b91c1c; }

.qw-field-group {
    margin-bottom: 1rem;
}

.qw-label {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-weight: 600;
    font-size: 0.875rem;
    color: #1e293b;
    margin-bottom: 0.4rem;
}

.qw-label-sub {
    font-size: 0.75rem;
    font-weight: normal;
    color: #64748b;
}

.qw-phone-input-row {
    display: flex;
    gap: 0.5rem;
    align-items: center;
}

.qw-btn-reset-phone {
    flex-shrink: 0;
    height: 32px;
}

.qw-phone-hint {
    margin: 0.35rem 0 0;
    font-size: 0.8rem;
    color: #15803d;
    display: flex;
    align-items: center;
    gap: 0.4rem;
    direction: ltr;
    justify-content: flex-end;
}

/* PDF Section */
.qw-pdf-preview-box {
    display: flex;
    align-items: center;
    gap: 1rem;
    padding: 0.9rem 1rem;
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    border-radius: 8px;
    margin-bottom: 1rem;
}

.qw-pdf-icon-badge {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    width: 64px;
    height: 60px;
    background: #dc2626;
    color: #fff;
    border-radius: 8px;
    font-size: 1.5rem;
    flex-shrink: 0;
    box-shadow: 0 2px 6px rgba(220, 38, 38, 0.25);
}
.qw-pdf-icon-badge span {
    font-size: 0.65rem;
    font-weight: 700;
    letter-spacing: 0.5px;
    margin-top: 2px;
}

.qw-pdf-info {
    flex: 1;
    min-width: 0;
}

.qw-pdf-filename {
    display: block;
    font-size: 0.95rem;
    color: #0f172a;
    font-weight: 700;
    margin-bottom: 0.25rem;
}

.qw-pdf-subtext {
    margin: 0;
    font-size: 0.8rem;
    color: #166534;
    line-height: 1.45;
}

.qw-options-row {
    display: flex;
    align-items: center;
    gap: 1.25rem;
    flex-wrap: wrap;
    padding: 0.5rem 0;
    margin-bottom: 0.75rem;
    border-top: 1px dashed #e2e8f0;
    border-bottom: 1px dashed #e2e8f0;
}

.qw-mark-sent-banner {
    padding: 0.5rem 0.75rem;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    border-radius: 6px;
    margin-bottom: 1rem;
}

.qw-msg-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 0.4rem;
}
.qw-msg-header .qw-label {
    margin-bottom: 0;
}

.qw-message-box :deep(.el-textarea__inner) {
    font-family: inherit;
    font-size: 0.85rem;
    line-height: 1.5;
    background: #fdfdfd;
}

.qw-dialog-footer {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.75rem;
}

.qw-btn-send {
    background-color: #16a34a;
    border-color: #16a34a;
    color: #fff;
    font-weight: 600;
}
.qw-btn-send:hover {
    background-color: #15803d;
    border-color: #15803d;
    color: #fff;
}

/* ── Hidden Offscreen Container for PDF Generation ── */
.qpdf-offscreen-wrapper {
    position: fixed;
    top: 0;
    left: -12000px;
    width: 794px; /* A4 width at 96 DPI */
    z-index: -9999;
    pointer-events: none;
    opacity: 1;
    background: #ffffff;
}

.qpdf-sheet {
    box-sizing: border-box;
    width: 794px;
    padding: 30px 36px;
    background: #ffffff;
    color: #0f172a;
    font-family: 'Cairo', 'Noto Sans Arabic', Tahoma, sans-serif;
    font-size: 12px;
    line-height: 1.45;
}

.qpdf-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    padding-bottom: 16px;
    border-bottom: 2px solid #0f172a;
    margin-bottom: 14px;
}

.qpdf-brand-col {
    flex: 1;
}

.qpdf-brand-title {
    margin: 0 0 4px;
    font-size: 20px;
    font-weight: 800;
    color: #0f172a;
}

.qpdf-brand-tagline {
    margin: 0 0 6px;
    font-size: 11px;
    color: #475569;
}

.qpdf-brand-contacts {
    display: flex;
    gap: 16px;
    font-size: 11px;
    color: #334155;
}
.qpdf-brand-contacts i {
    color: #2563eb;
    margin-inline-end: 4px;
}

.qpdf-doc-badge {
    text-align: center;
    border: 2px solid #0f172a;
    border-radius: 6px;
    padding: 8px 16px;
    background: #f8fafc;
    min-width: 170px;
}

.qpdf-badge-title {
    font-size: 15px;
    font-weight: 800;
    color: #0f172a;
}

.qpdf-badge-sub {
    font-size: 9px;
    font-weight: 700;
    letter-spacing: 0.5px;
    color: #64748b;
    margin-bottom: 4px;
}

.qpdf-badge-num {
    font-family: ui-monospace, SFMono-Regular, monospace;
    font-size: 13px;
    font-weight: 700;
    color: #2563eb;
}

.qpdf-ribbon {
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: #f1f5f9;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    padding: 6px 14px;
    margin-bottom: 14px;
}

.qpdf-ribbon-item {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 11.5px;
}
.qpdf-ribbon-label {
    color: #64748b;
}

.qpdf-meta-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    margin-bottom: 14px;
}

.qpdf-meta-card {
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    overflow: hidden;
}

.qpdf-meta-card-title {
    background: #f8fafc;
    padding: 5px 10px;
    font-weight: 700;
    font-size: 11.5px;
    color: #1e293b;
    border-bottom: 1px solid #e2e8f0;
}
.qpdf-meta-card-title i {
    color: #2563eb;
    margin-inline-end: 4px;
}

.qpdf-meta-card-content {
    padding: 8px 10px;
    font-size: 11.5px;
    display: flex;
    flex-direction: column;
    gap: 3px;
}

.qpdf-customer-name {
    font-size: 13px;
    font-weight: 700;
    color: #0f172a;
}

.qpdf-meta-row {
    color: #334155;
}

.qpdf-table {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 14px;
    font-size: 11px;
}

.qpdf-table th {
    background: #1e293b;
    color: #ffffff;
    padding: 7px 8px;
    font-weight: 700;
    border: 1px solid #1e293b;
}

.qpdf-table td {
    padding: 6px 8px;
    border: 1px solid #cbd5e1;
    vertical-align: middle;
}

.qpdf-table tbody tr:nth-child(even) {
    background: #f8fafc;
}

.qpdf-item-title {
    display: block;
    color: #0f172a;
    font-size: 11.5px;
}

.qpdf-item-sku {
    font-size: 9.5px;
    color: #64748b;
    font-family: ui-monospace, monospace;
}

.text-center { text-align: center; }
.text-end { text-align: end; }
.strong { font-weight: 700; }

.qpdf-closing-section {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px;
    margin-bottom: 16px;
}

.qpdf-closing-notes {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.qpdf-notes-box {
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    padding: 6px 10px;
    background: #fafafa;
    font-size: 10.5px;
}
.qpdf-notes-box strong {
    display: block;
    color: #1e293b;
    margin-bottom: 2px;
}
.qpdf-notes-box p {
    margin: 0;
    color: #475569;
    white-space: pre-line;
}

.qpdf-notice-box {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 10px;
    color: #475569;
    background: #f1f5f9;
    padding: 6px 8px;
    border-radius: 4px;
}

.qpdf-closing-totals {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.qpdf-totals-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 11.5px;
}

.qpdf-totals-table td {
    padding: 5px 8px;
    border-bottom: 1px solid #e2e8f0;
}

.qpdf-grand-row {
    background: #f0fdf4;
    font-size: 13px;
    color: #15803d;
    font-weight: 800;
}
.qpdf-grand-row td {
    border-top: 2px solid #16a34a;
    border-bottom: 2px solid #16a34a;
    padding: 7px 8px;
}

.qpdf-tafqeet-box {
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    border-radius: 6px;
    padding: 6px 10px;
    font-size: 10.5px;
    display: flex;
    gap: 6px;
    align-items: center;
}
.qpdf-tafqeet-lbl {
    color: #64748b;
    flex-shrink: 0;
}
.qpdf-tafqeet-val {
    color: #0f172a;
    font-weight: 700;
}

.qpdf-signatures {
    display: flex;
    justify-content: space-between;
    margin-top: 14px;
    margin-bottom: 16px;
    padding-top: 10px;
    border-top: 1px dashed #cbd5e1;
}

.qpdf-sig-col {
    text-align: center;
    width: 180px;
}

.qpdf-sig-title {
    display: block;
    font-size: 11px;
    font-weight: 700;
    color: #475569;
    margin-bottom: 28px;
}

.qpdf-sig-line {
    border-bottom: 1px solid #94a3b8;
    width: 130px;
    margin: 0 auto;
}

.qpdf-stamp-col {
    display: flex;
    flex-direction: column;
    align-items: center;
}

.qpdf-stamp-circle {
    width: 48px;
    height: 48px;
    border: 2px dashed #cbd5e1;
    border-radius: 50%;
    margin: 0 auto;
}

.qpdf-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding-top: 10px;
    border-top: 1px solid #e2e8f0;
    font-size: 9.5px;
    color: #94a3b8;
}
</style>
