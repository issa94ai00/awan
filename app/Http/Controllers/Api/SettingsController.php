<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\DocumentNumbers;
use App\Support\ImageStore;
use App\Support\NumberFormat;
use App\Services\CurrencyService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class SettingsController extends Controller
{
    public function __construct(
        private CurrencyService $currencies
    ) {}

    public function index()
    {
        $settings = Setting::all()->pluck('value', 'key')->toArray();
        // Mirror the books' base so the settings UI never shows a stale code.
        $settings['default_currency'] = $this->currencies->baseCode();

        return response()->json([
            'success' => true,
            'data' => [
                'settings' => $settings,
                'currencies' => $this->currencies->active()->values(),
                'base_currency' => $this->currencies->baseCode(),
            ],
        ]);
    }

    public function update(Request $request)
    {
        $request->validate($this->updateRules(), [
            'regex' => 'البادئة تقبل حروفاً وأرقاماً فقط (بلا مسافات أو فواصل).',
        ]);

        // 1.234 cannot mean both one-point-two and twelve hundred.
        $decimalMark = $request->input('settings.number_decimal_separator');
        $groupingMark = $request->input('settings.number_thousands_separator');
        if ($decimalMark && $decimalMark !== 'auto' && $decimalMark === $groupingMark) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن أن يكون فاصل الآلاف هو نفسه الفاصل العشري.',
                'errors' => ['settings.number_thousands_separator' => ['لا يمكن أن يكون فاصل الآلاف هو نفسه الفاصل العشري.']],
            ], 422);
        }

        $data = $request->input('settings', []);

        $booleanFields = [
            'show_product_price', 'show_site_name', 'email_notifications', 'sms_notifications', 'push_notifications', 'system_notifications',
            'print_show_cover', 'print_show_qr', 'print_show_logo', 'print_show_contacts', 'print_show_images', 'print_show_sku',
            'print_show_customer_info', 'print_show_payment_details', 'print_show_notes', 'print_show_amount_in_words', 'print_show_signatures', 'print_show_footer'
        ];
        foreach ($booleanFields as $field) {
            if (! isset($data[$field])) {
                $data[$field] = '0';
            }
        }

        // Apply base-currency change through CurrencyService so the setting and
        // the currencies.is_base row stay one fact, not two.
        if (array_key_exists('default_currency', $data) && filled($data['default_currency'])) {
            try {
                $this->currencies->applyDefaultCurrency((string) $data['default_currency']);
            } catch (RuntimeException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
            unset($data['default_currency']);
        }

        // An emptied prefix field means "back to the default", not "no prefix".
        foreach (DocumentNumbers::settingKeys() as $key) {
            if (array_key_exists($key, $data) && trim((string) $data[$key]) === '') {
                Setting::where('key', $key)->delete();
                unset($data[$key]);
            }
        }

        foreach ($data as $key => $value) {
            $this->updateSettingWithAliases($key, $value);
        }
        NumberFormat::forget();
        DocumentNumbers::forget();

        // Replacing a logo used to leave the old file on disk for good — the
        // setting row was simply pointed somewhere else. Each replaced path is
        // swept once the new one is saved, and only if nothing else still
        // names it (site_logo and logo are aliases for the same picture).
        foreach (['logo', 'og_image', 'favicon', 'hero_bg', 'stamp_image', 'signature_image', 'header_banner', 'cover_image'] as $imageKey) {
            if (! $request->hasFile($imageKey)) {
                continue;
            }

            $replaced = get_setting($imageKey);

            $path = $request->file($imageKey)->store('settings', 'public');
            $this->updateSettingWithAliases($imageKey, $path);

            ImageStore::forgetReplaced($replaced, $path);
        }

        $settings = Setting::all()->pluck('value', 'key')->toArray();
        $settings['default_currency'] = $this->currencies->baseCode();

        return response()->json([
            'success' => true,
            'message' => 'Settings updated',
            'data' => [
                'settings' => $settings,
                'currencies' => $this->currencies->active()->values(),
                'base_currency' => $this->currencies->baseCode(),
            ],
        ]);
    }

    /** Validation rules for the settings screen. @return array<string, mixed> */
    private function updateRules(): array
    {
        $availableCurrencies = $this->currencies->selectableCodes();
        $availableLanguages = ['ar', 'en', 'fr'];
        $availableTimezones = ['Asia/Damascus', 'Asia/Beirut', 'Asia/Baghdad', 'Asia/Riyadh', 'Asia/Dubai', 'Asia/Amman', 'Africa/Cairo', 'Europe/Istanbul', 'Europe/Paris', 'UTC'];

        return [
            'settings.site_name' => 'nullable|string|max:255',
            'settings.site_name_en' => 'nullable|string|max:255',
            'settings.site_tagline' => 'nullable|string|max:255',
            'settings.site_tagline_en' => 'nullable|string|max:255',
            'settings.site_description' => 'nullable|string|max:1000',
            'settings.site_description_en' => 'nullable|string|max:1000',
            'settings.show_site_name' => 'sometimes|boolean',
            'settings.show_product_price' => 'sometimes|boolean',
            // Field app: refuse lines for products with variants that name none.
            // Deliberately not in $booleanFields — an absent value must leave it alone.
            'settings.field_require_variant' => 'sometimes|boolean',
            // Metres a rep may be from the customer to check in; 0 turns the check off.
            'settings.field_arrival_radius_m' => 'sometimes|integer|min:0|max:100000',
            'settings.field_arrival_strict' => 'sometimes|boolean',
            'settings.default_currency' => ['nullable', 'string', Rule::in($availableCurrencies)],
            'settings.default_language' => ['nullable', 'in:'.implode(',', $availableLanguages)],
            'settings.timezone' => ['nullable', 'in:'.implode(',', $availableTimezones)],
            'settings.contact_phone' => 'nullable|string|max:50',
            'settings.contact_whatsapp' => 'nullable|string|max:50',
            'settings.contact_email' => 'nullable|email|max:255',
            'settings.address' => 'nullable|string|max:1000',
            'settings.address_en' => 'nullable|string|max:1000',
            // [{name_ar, name_en, address_ar, address_en, phone, map_url, is_main}]
            'settings.contact_branches' => 'nullable|json|max:20000',
            'settings.working_hours' => 'nullable|string|max:255',
            'settings.facebook' => 'nullable|url|max:255',
            'settings.instagram' => 'nullable|url|max:255',
            'settings.twitter' => 'nullable|url|max:255',
            'settings.youtube' => 'nullable|url|max:255',
            'settings.linkedin' => 'nullable|url|max:255',
            'settings.meta_title' => 'nullable|string|max:255',
            'settings.meta_title_en' => 'nullable|string|max:255',
            'settings.meta_description' => 'nullable|string|max:1000',
            'settings.meta_description_en' => 'nullable|string|max:1000',
            'settings.meta_keywords' => 'nullable|string|max:500',
            'settings.meta_keywords_en' => 'nullable|string|max:500',
            'settings.google_analytics' => 'nullable|string|max:50',
            'settings.email_notifications' => 'sometimes|boolean',
            'settings.sms_notifications' => 'sometimes|boolean',
            'settings.push_notifications' => 'sometimes|boolean',
            'settings.system_notifications' => 'sometimes|boolean',
            'settings.about_title' => 'nullable|string|max:255',
            'settings.about_title_en' => 'nullable|string|max:255',
            'settings.about_description' => 'nullable|string|max:1000',
            'settings.about_description_en' => 'nullable|string|max:1000',
            'settings.about_story' => 'nullable|string',
            'settings.about_story_en' => 'nullable|string',
            'settings.about_values' => 'nullable|string',
            'settings.about_values_en' => 'nullable|string',
            'settings.about_value_1_title' => 'nullable|string|max:255',
            'settings.about_value_1_title_en' => 'nullable|string|max:255',
            'settings.about_value_1_desc' => 'nullable|string',
            'settings.about_value_1_desc_en' => 'nullable|string',
            'settings.about_value_2_title' => 'nullable|string|max:255',
            'settings.about_value_2_title_en' => 'nullable|string|max:255',
            'settings.about_value_2_desc' => 'nullable|string',
            'settings.about_value_2_desc_en' => 'nullable|string',
            'settings.about_value_3_title' => 'nullable|string|max:255',
            'settings.about_value_3_title_en' => 'nullable|string|max:255',
            'settings.about_value_3_desc' => 'nullable|string',
            'settings.about_value_3_desc_en' => 'nullable|string',
            'settings.about_value_4_title' => 'nullable|string|max:255',
            'settings.about_value_4_title_en' => 'nullable|string|max:255',
            'settings.about_value_4_desc' => 'nullable|string',
            'settings.about_value_4_desc_en' => 'nullable|string',
            'settings.about_value_5_title' => 'nullable|string|max:255',
            'settings.about_value_5_title_en' => 'nullable|string|max:255',
            'settings.about_value_5_desc' => 'nullable|string',
            'settings.about_value_5_desc_en' => 'nullable|string',
            'settings.about_services' => 'nullable|string',
            'settings.about_services_en' => 'nullable|string',
            'settings.about_years' => 'nullable|integer|min:0',
            'settings.about_projects' => 'nullable|integer|min:0',
            'settings.about_customers' => 'nullable|integer|min:0',
            'settings.about_partners' => 'nullable|integer|min:0',
            'settings.vision_title' => 'nullable|string|max:255',
            'settings.vision_title_en' => 'nullable|string|max:255',
            'settings.vision_description' => 'nullable|string|max:1000',
            'settings.vision_description_en' => 'nullable|string|max:1000',
            'settings.vision_feature_1_title' => 'nullable|string|max:255',
            'settings.vision_feature_1_title_en' => 'nullable|string|max:255',
            'settings.vision_feature_1_description' => 'nullable|string',
            'settings.vision_feature_1_description_en' => 'nullable|string',
            'settings.vision_feature_2_title' => 'nullable|string|max:255',
            'settings.vision_feature_2_title_en' => 'nullable|string|max:255',
            'settings.vision_feature_2_description' => 'nullable|string',
            'settings.vision_feature_2_description_en' => 'nullable|string',
            'settings.vision_feature_3_title' => 'nullable|string|max:255',
            'settings.vision_feature_3_title_en' => 'nullable|string|max:255',
            'settings.vision_feature_3_description' => 'nullable|string',
            'settings.vision_feature_3_description_en' => 'nullable|string',
            'settings.theme_primary_color' => 'nullable|string|max:50',
            'settings.theme_primary_light_color' => 'nullable|string|max:50',
            'settings.theme_primary_dark_color' => 'nullable|string|max:50',
            'settings.theme_secondary_color' => 'nullable|string|max:50',
            'settings.theme_secondary_light_color' => 'nullable|string|max:50',
            'settings.theme_accent_color' => 'nullable|string|max:50',
            'settings.theme_accent_light_color' => 'nullable|string|max:50',
            'settings.theme_font_family' => 'nullable|string|max:50',
            'settings.theme_border_radius' => 'nullable|string|max:50',
            'settings.theme_hero_align' => 'nullable|string|max:50',
            'settings.theme_hero_overlay_opacity' => 'nullable|string|max:50',
            'settings.theme_footer_layout' => 'nullable|string|max:50',
            'settings.theme_custom_css' => 'nullable|string|max:5000',
            'settings.theme_navbar_bg_color' => 'nullable|string|max:200',
            'settings.theme_navbar_text_color' => 'nullable|string|max:50',
            'settings.theme_navbar_scrolled_bg_color' => 'nullable|string|max:200',
            'settings.theme_navbar_scrolled_text_color' => 'nullable|string|max:50',
            'settings.theme_navbar_transparency' => 'nullable|string|max:10',
            'settings.theme_hero_btn_bg_color' => 'nullable|string|max:200',
            'settings.theme_hero_btn_text_color' => 'nullable|string|max:50',
            'settings.theme_hero_btn_secondary_bg_color' => 'nullable|string|max:200',
            'settings.theme_hero_btn_secondary_text_color' => 'nullable|string|max:50',
            'settings.theme_cart_btn_bg_color' => 'nullable|string|max:200',
            'settings.theme_cart_btn_text_color' => 'nullable|string|max:50',
            'settings.theme_footer_bg_color' => 'nullable|string|max:200',
            'settings.theme_footer_text_color' => 'nullable|string|max:50',
            'settings.theme_page_header_bg_color' => 'nullable|string|max:200',
            'settings.theme_page_header_text_color' => 'nullable|string|max:50',
            'settings.secondary_navbar_items' => 'nullable|string',
            'settings.inventory_cost_method' => ['nullable', 'string', 'in:FIFO,WEIGHTED_AVERAGE,LIFO,FEFO'],
            'settings.print_header_style' => ['nullable', 'string', 'in:official,banner,compact'],
            'settings.print_theme' => ['nullable', 'string', 'in:navy,emerald,charcoal,indigo'],
            'settings.print_density' => ['nullable', 'string', 'in:standard,compact'],
            'settings.print_show_cover' => 'sometimes|boolean',
            'settings.print_show_qr' => 'sometimes|boolean',
            'settings.print_show_logo' => 'sometimes|boolean',
            'settings.print_show_contacts' => 'sometimes|boolean',
            'settings.print_show_images' => 'sometimes|boolean',
            'settings.print_show_sku' => 'sometimes|boolean',
            'settings.print_show_customer_info' => 'sometimes|boolean',
            'settings.print_show_payment_details' => 'sometimes|boolean',
            'settings.print_show_notes' => 'sometimes|boolean',
            'settings.print_show_amount_in_words' => 'sometimes|boolean',
            'settings.print_show_signatures' => 'sometimes|boolean',
            'settings.print_show_footer' => 'sometimes|boolean',
            'settings.print_authorized_person' => 'nullable|string|max:255',
            'settings.print_authorized_title' => 'nullable|string|max:255',
            'settings.print_terms' => 'nullable|string|max:2000',
            'settings.print_watermark' => ['nullable', 'string', 'in:draft,approved,paid,official,'],
            ...collect(NumberFormat::OPTIONS)
                ->mapWithKeys(fn (array $allowed, string $key) => ["settings.$key" => ['nullable', 'string', Rule::in($allowed)]])
                ->all(),
            // Document-number prefixes: letters only, the separator is fixed.
            ...collect(DocumentNumbers::settingKeys())
                ->mapWithKeys(fn (string $key) => ["settings.$key" => ['nullable', 'string', 'max:'.DocumentNumbers::MAX_LENGTH, 'regex:'.DocumentNumbers::PATTERN]])
                ->all(),
        ];
    }

    private function updateSettingWithAliases(string $key, mixed $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);

        $aliasMap = [
            'logo' => ['site_logo'],
            'site_logo' => ['logo'],
            'address' => ['contact_address'],
            'contact_address' => ['address'],
            'address_en' => ['contact_address_en'],
            'contact_address_en' => ['address_en'],
            'facebook' => ['contact_facebook'],
            'contact_facebook' => ['facebook'],
            'instagram' => ['contact_instagram'],
            'contact_instagram' => ['instagram'],
            'twitter' => ['contact_twitter'],
            'contact_twitter' => ['twitter'],
            'youtube' => ['contact_youtube'],
            'contact_youtube' => ['youtube'],
            'linkedin' => ['contact_linkedin'],
            'contact_linkedin' => ['linkedin'],
        ];

        foreach ($aliasMap[$key] ?? [] as $aliasKey) {
            Setting::updateOrCreate(['key' => $aliasKey], ['value' => $value]);
        }
    }
}
