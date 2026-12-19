<?php

use App\Modules\Integrations\Ai\AiProviders;

/*
|--------------------------------------------------------------------------
| Admin settings schema
|--------------------------------------------------------------------------
|
| Every group renders as its own page under /admin/settings/{group}. Field
| keys are scoped to their group before they are stored ({group}.{key}).
| A field with a "config" entry is applied to Laravel configuration at
| runtime, so values saved in the admin console override environment
| defaults without editing .env or restarting the queue.
|
| Supported types: text, textarea, email, url, tel, number, boolean,
| select, multiselect, color, password, list, json.
|
*/

$mingalarparCurrency = (string) env('ATUTU_MINGALARPAR_CURRENCY', env('ATUTU_PRICE_CURRENCY', 'MMK'));
// Wallet rails — the money the system holds — are always ATT.
$currency = (string) env('ATUTU_CURRENCY', 'ATT');
// Prices a customer browses are quoted in the market price currency.
$priceCurrency = (string) env('ATUTU_PRICE_CURRENCY', 'MMK');

/*
 * One settings section per AI provider, from the same registry that builds
 * services.ai. Every key is stored encrypted, and switching provider does
 * not lose the keys saved for the others.
 */
$aiProviderSections = [];

foreach (AiProviders::all() as $aiName => $aiProvider) {
    $aiEnv = $aiProvider['env'];
    $aiKeyless = $aiProvider['keyless'];

    $aiFields = [
        $aiName.'_api_key' => [
            'label' => $aiProvider['label'].' API key'.($aiKeyless ? ' (optional)' : ''),
            'type' => 'password',
            'default' => '',
            'rules' => ['nullable', 'string', 'max:255'],
            'config' => 'services.ai.'.$aiName.'.api_key',
            'help' => $aiKeyless
                ? 'Needed only when the server was started with an API key. Stored encrypted; blank keeps the current value.'
                : 'Stored encrypted. Leave blank to keep the current key (the '.$aiEnv.'_API_KEY environment value is the default).',
        ],
        $aiName.'_model' => [
            'label' => $aiProvider['label'].' model',
            'type' => 'text',
            'default' => (string) env($aiEnv.'_MODEL', $aiProvider['model']),
            'rules' => ['nullable', 'string', 'max:100'],
            'config' => 'services.ai.'.$aiName.'.model',
            'help' => 'Model id sent with every request.',
        ],
        $aiName.'_base_url' => [
            'label' => $aiProvider['label'].' API base URL',
            'type' => 'url',
            'default' => (string) env($aiEnv.'_BASE_URL', $aiProvider['base_url']),
            'rules' => ['nullable', 'url', 'max:255'],
            'config' => 'services.ai.'.$aiName.'.base_url',
            'help' => $aiKeyless
                ? 'Address of the local server, for example http://127.0.0.1:11434/v1.'
                : 'Vendor APIs reject requests from unsupported regions. Point this at a proxy in a supported region if the server is blocked.',
            'width' => 'full',
        ],
        $aiName.'_timeout' => [
            'label' => 'Request timeout (seconds)',
            'type' => 'number',
            'default' => (int) env($aiEnv.'_TIMEOUT', 30),
            'rules' => ['nullable', 'integer', 'min:5', 'max:120'],
            'config' => 'services.ai.'.$aiName.'.timeout',
        ],
    ];

    $aiProviderSections[] = [
        'title' => $aiProvider['label'],
        'description' => $aiProvider['style'] === AiProviders::OPENAI
            ? 'OpenAI-compatible chat completion endpoint.'
            : 'Native '.$aiProvider['label'].' request.',
        'fields' => $aiFields,
    ];
}

return [

    'groups' => [

        'general' => [
            'label' => 'General',
            'description' => 'Brand identity, contact details and regional defaults.',
            'sections' => [
                [
                    'title' => 'Site identity',
                    'description' => 'Used across the admin console, emails and the public website.',
                    'fields' => [
                        'app_name' => [
                            'label' => 'Application name',
                            'type' => 'text',
                            'default' => env('APP_NAME', 'Atutu'),
                            'rules' => ['required', 'string', 'max:80'],
                            'config' => 'app.name',
                            'help' => 'Shown in page titles, email signatures and the app header.',
                        ],
                        'tagline' => [
                            'label' => 'Tagline',
                            'type' => 'text',
                            'default' => 'Chat, call and stay close.',
                            'rules' => ['nullable', 'string', 'max:150'],
                            'help' => 'A short sentence that can appear under the brand name.',
                        ],
                        'description' => [
                            'label' => 'Description',
                            'type' => 'textarea',
                            'default' => 'Atutu keeps friends, family and teams connected with fast messaging and voice calls.',
                            'rules' => ['nullable', 'string', 'max:600'],
                            'help' => 'Used on the landing page and as the default site description.',
                            'width' => 'full',
                        ],
                    ],
                ],
                [
                    'title' => 'Contact details',
                    'description' => 'Public support channels shown to users and visitors.',
                    'fields' => [
                        'support_email' => [
                            'label' => 'Support email',
                            'type' => 'email',
                            'default' => 'support@atutu.app',
                            'rules' => ['nullable', 'email', 'max:255'],
                        ],
                        'support_phone' => [
                            'label' => 'Support phone',
                            'type' => 'tel',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:40'],
                        ],
                        'support_url' => [
                            'label' => 'Help center URL',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                        'contact_address' => [
                            'label' => 'Office address',
                            'type' => 'textarea',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:300'],
                            'width' => 'full',
                        ],
                    ],
                ],
                [
                    'title' => 'Regional defaults',
                    'description' => 'Timezone and display formats for dates and times.',
                    'fields' => [
                        'timezone' => [
                            'label' => 'Timezone',
                            'type' => 'select',
                            'default' => env('APP_TIMEZONE', 'UTC'),
                            'option_source' => 'timezones',
                            'config' => 'app.timezone',
                        ],
                        'date_format' => [
                            'label' => 'Date format',
                            'type' => 'select',
                            'default' => 'M j, Y',
                            'options' => [
                                'M j, Y' => 'Mar 14, 2026',
                                'j M Y' => '14 Mar 2026',
                                'Y-m-d' => '2026-03-14',
                                'd/m/Y' => '14/03/2026',
                                'm/d/Y' => '03/14/2026',
                            ],
                        ],
                        'time_format' => [
                            'label' => 'Time format',
                            'type' => 'select',
                            'default' => 'H:i',
                            'options' => [
                                'H:i' => '24-hour (14:30)',
                                'h:i A' => '12-hour (2:30 PM)',
                            ],
                        ],
                    ],
                ],
            ],
        ],

        'theme' => [
            'label' => 'Theme',
            'description' => 'Brand colours, typography and application chrome.',
            'sections' => [
                [
                    'title' => 'Colours',
                    'description' => 'These values drive the admin console palette and are available to the frontend.',
                    'fields' => [
                        'primary_color' => [
                            'label' => 'Primary colour',
                            'type' => 'color',
                            'default' => '#4f46e5',
                            'rules' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
                            'config' => 'atutu.theme.primary_color',
                        ],
                        'accent_color' => [
                            'label' => 'Accent colour',
                            'type' => 'color',
                            'default' => '#7c3aed',
                            'rules' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
                            'config' => 'atutu.theme.accent_color',
                        ],
                        'surface_color' => [
                            'label' => 'Surface colour',
                            'type' => 'color',
                            'default' => '#f4f5f8',
                            'rules' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
                            'config' => 'atutu.theme.surface_color',
                        ],
                        'dark_mode' => [
                            'label' => 'Default appearance',
                            'type' => 'select',
                            'default' => 'system',
                            'options' => [
                                'system' => 'Follow the device',
                                'light' => 'Light',
                                'dark' => 'Dark',
                            ],
                            'config' => 'atutu.theme.dark_mode',
                        ],
                    ],
                ],
                [
                    'title' => 'Typography and chrome',
                    'description' => 'Font, corner radius and branding assets used across surfaces. Uploading a branding image replaces the current one; leaving the box empty keeps it.',
                    'fields' => [
                        'font_family' => [
                            'label' => 'Font family',
                            'type' => 'select',
                            'default' => 'Instrument Sans',
                            'options' => [
                                'Instrument Sans' => 'Instrument Sans',
                                'Inter' => 'Inter',
                                'Poppins' => 'Poppins',
                                'Roboto' => 'Roboto',
                                'System UI' => 'System UI',
                            ],
                            'config' => 'atutu.theme.font_family',
                        ],
                        'border_radius' => [
                            'label' => 'Corner radius (px)',
                            'type' => 'number',
                            'default' => 14,
                            'rules' => ['required', 'integer', 'min:0', 'max:32'],
                            'config' => 'atutu.theme.border_radius',
                        ],
                        'logo_url' => [
                            'label' => 'Logo',
                            'type' => 'image',
                            'default' => '',
                            'config' => 'atutu.theme.logo_url',
                            'help' => 'Used in the admin sidebar wherever the brand mark appears. Leave blank for the built-in mark.',
                        ],
                        'favicon_url' => [
                            'label' => 'Favicon',
                            'type' => 'image',
                            'default' => '',
                            'config' => 'atutu.theme.favicon_url',
                            'help' => 'The browser tab icon. A square PNG is read by every browser.',
                        ],
                        'sidebar_style' => [
                            'label' => 'Sidebar style',
                            'type' => 'select',
                            'default' => 'dark',
                            'options' => [
                                'dark' => 'Dark',
                                'light' => 'Light',
                                'brand' => 'Brand gradient',
                            ],
                            'config' => 'atutu.theme.sidebar_style',
                        ],
                        'login_background_url' => [
                            'label' => 'Login background',
                            'type' => 'image',
                            'default' => '',
                            'config' => 'atutu.theme.login_background_url',
                            'help' => 'Full-bleed image behind the sign-in card.',
                        ],
                    ],
                ],
            ],
        ],

        'language' => [
            'label' => 'Language',
            'description' => 'Locales offered to users and translation fallbacks.',
            'sections' => [
                [
                    'title' => 'Locales',
                    'description' => 'Choose the default language and the languages users can switch between.',
                    'fields' => [
                        'default_locale' => [
                            'label' => 'Default locale',
                            'type' => 'select',
                            'default' => env('APP_LOCALE', 'en'),
                            'option_source' => 'locales',
                            'config' => 'app.locale',
                        ],
                        'fallback_locale' => [
                            'label' => 'Fallback locale',
                            'type' => 'select',
                            'default' => env('APP_FALLBACK_LOCALE', 'en'),
                            'option_source' => 'locales',
                            'config' => 'app.fallback_locale',
                        ],
                        'enabled_locales' => [
                            'label' => 'Enabled languages',
                            'type' => 'multiselect',
                            'default' => ['en', 'my'],
                            'option_source' => 'locales',
                            'help' => 'Languages shown in the app language picker.',
                            'width' => 'full',
                        ],
                    ],
                ],
                [
                    'title' => 'Behaviour',
                    'description' => 'How the interface detects and applies language preferences.',
                    'fields' => [
                        'auto_detect' => [
                            'label' => 'Detect device language',
                            'type' => 'boolean',
                            'default' => true,
                            'help' => 'Use the device locale for first-time visitors.',
                        ],
                        'rtl_support' => [
                            'label' => 'Right-to-left support',
                            'type' => 'boolean',
                            'default' => false,
                            'help' => 'Mirror layouts when an RTL language is selected.',
                        ],
                    ],
                ],
            ],
        ],

        'website' => [
            'label' => 'Website',
            'description' => 'Public landing page, search metadata and social profiles.',
            'sections' => [
                [
                    'title' => 'Site',
                    'description' => 'Canonical URL and footer content for the marketing website.',
                    'fields' => [
                        'frontend_url' => [
                            'label' => 'Frontend URL',
                            'type' => 'url',
                            'default' => env('APP_URL', 'http://localhost'),
                            'rules' => ['nullable', 'url', 'max:255'],
                            'config' => 'atutu.website.url',
                        ],
                        'footer_text' => [
                            'label' => 'Footer text',
                            'type' => 'textarea',
                            'default' => '© {year} Atutu. All rights reserved.',
                            'rules' => ['nullable', 'string', 'max:300'],
                            'help' => '{year} is replaced with the current year.',
                            'width' => 'full',
                        ],
                        'robots_index' => [
                            'label' => 'Allow search indexing',
                            'type' => 'boolean',
                            'default' => true,
                            'help' => 'Turn off to add a noindex directive to the public website.',
                        ],
                    ],
                ],
                [
                    'title' => 'Search metadata',
                    'description' => 'Titles and descriptions used by search engines and link previews.',
                    'fields' => [
                        'meta_title' => [
                            'label' => 'Meta title',
                            'type' => 'text',
                            'default' => 'Atutu — Chat, call and stay close',
                            'rules' => ['nullable', 'string', 'max:120'],
                        ],
                        'meta_description' => [
                            'label' => 'Meta description',
                            'type' => 'textarea',
                            'default' => 'Fast, private messaging and voice calls for the people who matter.',
                            'rules' => ['nullable', 'string', 'max:300'],
                            'width' => 'full',
                        ],
                        'meta_keywords' => [
                            'label' => 'Meta keywords',
                            'type' => 'text',
                            'default' => 'atutu, messaging, voice calls, chat',
                            'rules' => ['nullable', 'string', 'max:255'],
                        ],
                        'og_image_url' => [
                            'label' => 'Social preview image',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                    ],
                ],
                [
                    'title' => 'Legal and social',
                    'description' => 'Links surfaced in the website header, footer and app settings.',
                    'fields' => [
                        'terms_url' => [
                            'label' => 'Terms of service URL',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                        'privacy_url' => [
                            'label' => 'Privacy policy URL',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                        'facebook_url' => [
                            'label' => 'Facebook',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                        'instagram_url' => [
                            'label' => 'Instagram',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                        'x_url' => [
                            'label' => 'X (Twitter)',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                        'youtube_url' => [
                            'label' => 'YouTube',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                        'telegram_url' => [
                            'label' => 'Telegram',
                            'type' => 'url',
                            'default' => '',
                            'rules' => ['nullable', 'url', 'max:255'],
                        ],
                    ],
                ],
            ],
        ],

        'shop' => [
            'label' => 'Shop',
            'description' => 'Marketplace fees and seller defaults.',
            'sections' => [
                [
                    'title' => 'Platform fee',
                    'description' => 'The platform fee is deducted from every seller sale before earnings are credited to the seller wallet.',
                    'fields' => [
                        'platform_fee_percent' => [
                            'label' => 'Platform fee (%)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_PLATFORM_FEE_PERCENT', 10),
                            'rules' => ['required', 'integer', 'min:0', 'max:100'],
                            'config' => 'atutu.shop.platform_fee_percent',
                            'help' => 'Defaults to 10%. Individual sellers can still be given a different rate from their vendor page.',
                        ],
                    ],
                ],
                [
                    'title' => 'Storefront and checkout',
                    'description' => 'Store name, checkout ranges and shipping defaults.',
                    'fields' => [
                        'currency' => [
                            'label' => 'Currency',
                            'type' => 'text',
                            'default' => $priceCurrency,
                            'rules' => ['required', 'string', 'max:8'],
                            'config' => 'atutu.shop.currency',
                        ],
                        'store_name' => [
                            'label' => 'Store name',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_SHOP_NAME', 'ATUTU'),
                            'rules' => ['required', 'string', 'max:60'],
                            'config' => 'atutu.shop.store_name',
                        ],
                        'shipping_fee' => [
                            'label' => 'Flat shipping fee ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_SHOP_SHIPPING_FEE', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000'],
                            'config' => 'atutu.shop.shipping_fee',
                        ],
                        'delivery_fee_min' => [
                            'label' => 'Standard delivery minimum ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_SHOP_DELIVERY_FEE_MIN', 0),
                            'rules' => ['nullable', 'integer', 'min:0', 'max:1000000'],
                            'config' => 'atutu.shop.delivery_fee_min',
                            'help' => 'Clamps every charged seller delivery fee at checkout. 0 disables the minimum; free delivery stays free.',
                        ],
                        'delivery_fee_max' => [
                            'label' => 'Standard delivery maximum ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_SHOP_DELIVERY_FEE_MAX', 0),
                            'rules' => ['nullable', 'integer', 'min:0', 'max:1000000'],
                            'config' => 'atutu.shop.delivery_fee_max',
                            'help' => 'Caps charged seller delivery fees at checkout. 0 disables the maximum.',
                        ],
                        'max_quantity' => [
                            'label' => 'Maximum quantity per line item',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_SHOP_MAX_QUANTITY', 99),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000'],
                            'config' => 'atutu.shop.max_quantity',
                        ],
                    ],
                ],
                [
                    'title' => 'Seller onboarding',
                    'description' => 'One-time fee charged when a seller application is submitted.',
                    'fields' => [
                        'registration_fee' => [
                            'label' => 'Seller registration fee ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_SELLER_REGISTRATION_FEE', 30000),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000000'],
                            'config' => 'atutu.shop.registration_fee',
                            'help' => 'Charged from the Atutu wallet. A paid application never expires.',
                        ],
                    ],
                ],
                [
                    'title' => 'Digital downloads',
                    'description' => 'Paid music tracks and eBooks are delivered through signed links.',
                    'fields' => [
                        'digital_url_ttl' => [
                            'label' => 'Download link lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_SHOP_DIGITAL_URL_TTL', 3600),
                            'rules' => ['required', 'integer', 'min:60', 'max:86400'],
                            'config' => 'atutu.shop.digital_url_ttl',
                        ],
                        'digital_max_kb' => [
                            'label' => 'Maximum digital file size (KB)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_SHOP_DIGITAL_MAX_KB', 102400),
                            'rules' => ['required', 'integer', 'min:1', 'max:1048576'],
                            'config' => 'atutu.shop.digital_max_kb',
                        ],
                    ],
                ],
            ],
        ],

        'music' => [
            'label' => 'Music',
            'description' => 'Artist onboarding, fan tips and play royalties for the Music module.',
            'sections' => [
                [
                    'title' => 'Artist onboarding',
                    'description' => 'Any member can apply; these controls decide the fee, identity checks and whether applications are reviewed.',
                    'fields' => [
                        'artist_registration_fee' => [
                            'label' => 'Artist registration fee ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_ARTIST_REGISTRATION_FEE', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000000'],
                            'config' => 'atutu.music.artist_registration_fee',
                            'help' => 'Charged from the Atutu wallet. Set 0 to let artists join for free.',
                        ],
                        'artist_auto_approve' => [
                            'label' => 'Auto-approve artist applications',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_ARTIST_AUTO_APPROVE', true),
                            'config' => 'atutu.music.artist_auto_approve',
                            'help' => 'When off, applications wait for an admin approval before the studio opens.',
                        ],
                        'artist_nrc_required' => [
                            'label' => 'Require NRC for artists',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_ARTIST_NRC_REQUIRED', false),
                            'config' => 'atutu.music.artist_nrc_required',
                            'help' => 'NRC images are stored privately and only shown to the owner and admins.',
                        ],
                        'artist_track_limit' => [
                            'label' => 'Free artist track slots',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MUSIC_ARTIST_TRACK_LIMIT', 100),
                            'rules' => ['required', 'integer', 'min:1', 'max:100000'],
                            'config' => 'atutu.music.artist_track_limit',
                            'help' => 'Artists without a business plan can publish up to this many tracks for free.',
                        ],
                    ],
                ],
                [
                    'title' => 'Preview clips',
                    'description' => 'Artists upload a short MP3 preview that anyone can stream while the full track stays paid.',
                    'fields' => [
                        'preview_max_kb' => [
                            'label' => 'Maximum preview file size (KB)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MUSIC_PREVIEW_MAX_KB', 10240),
                            'rules' => ['required', 'integer', 'min:1024', 'max:1048576'],
                            'config' => 'atutu.music.preview_max_kb',
                        ],
                    ],
                ],
                [
                    'title' => 'Fan tips',
                    'description' => 'Fans can send money from their Atutu wallet; the platform keeps a small fee.',
                    'fields' => [
                        'tip_min_amount' => [
                            'label' => 'Minimum tip ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MUSIC_TIP_MIN', 500),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000000'],
                            'config' => 'atutu.music.tip_min_amount',
                        ],
                        'tip_max_amount' => [
                            'label' => 'Maximum tip ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MUSIC_TIP_MAX', 500000),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.music.tip_max_amount',
                        ],
                        'tip_fee_percent' => [
                            'label' => 'Tip platform fee (%)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MUSIC_TIP_FEE_PERCENT', 5),
                            'rules' => ['required', 'integer', 'min:0', 'max:100'],
                            'config' => 'atutu.music.tip_fee_percent',
                        ],
                    ],
                ],
                [
                    'title' => 'Play royalties',
                    'description' => 'Royalties are paid from platform revenue for eligible full streams. One play per listener, track and day counts; the daily cap protects the budget.',
                    'fields' => [
                        'royalty_per_play' => [
                            'label' => 'Royalty per eligible play ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MUSIC_ROYALTY_PER_PLAY', 5),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000'],
                            'config' => 'atutu.music.royalty_per_play',
                            'help' => 'Set 0 to disable play royalties and keep one-time sales plus tips.',
                        ],
                        'royalty_daily_cap' => [
                            'label' => 'Daily royalty cap per artist ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MUSIC_ROYALTY_DAILY_CAP', 10000),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000000'],
                            'config' => 'atutu.music.royalty_daily_cap',
                            'help' => '0 removes the cap. Accruals wait until platform revenue can fund them.',
                        ],
                    ],
                ],
            ],
        ],

        'delivery' => [
            'label' => 'Delivery',
            'description' => 'Parcel delivery service fees. Quotes start from the courier partner rates, then every service is clamped into its own range.',
            'sections' => [
                [
                    'title' => 'Standard service',
                    'description' => 'Everyday parcel runs. The quoted fee is kept between these two amounts.',
                    'fields' => [
                        'standard_min_fee' => [
                            'label' => 'Minimum fee ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DELIVERY_STANDARD_MIN_FEE', 5000),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                            'config' => 'delivery.services.standard.min_fee',
                            'help' => 'A Standard quote is never charged below this amount. 0 disables the minimum.',
                        ],
                        'standard_max_fee' => [
                            'label' => 'Maximum fee ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DELIVERY_STANDARD_MAX_FEE', 10000),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                            'config' => 'delivery.services.standard.max_fee',
                            'help' => 'A Standard quote is capped at this amount. 0 disables the cap.',
                        ],
                    ],
                ],
                [
                    'title' => 'Same day service',
                    'description' => 'Priority same-day collection with a higher courier multiplier.',
                    'fields' => [
                        'same_day_min_fee' => [
                            'label' => 'Minimum fee ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DELIVERY_SAME_DAY_MIN_FEE', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                            'config' => 'delivery.services.same_day.min_fee',
                            'help' => '0 disables the minimum.',
                        ],
                        'same_day_max_fee' => [
                            'label' => 'Maximum fee ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DELIVERY_SAME_DAY_MAX_FEE', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                            'config' => 'delivery.services.same_day.max_fee',
                            'help' => '0 disables the cap.',
                        ],
                    ],
                ],
                [
                    'title' => 'Express service',
                    'description' => 'Fastest parcel option reserved for urgent deliveries.',
                    'fields' => [
                        'express_min_fee' => [
                            'label' => 'Minimum fee ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DELIVERY_EXPRESS_MIN_FEE', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                            'config' => 'delivery.services.express.min_fee',
                            'help' => '0 disables the minimum.',
                        ],
                        'express_max_fee' => [
                            'label' => 'Maximum fee ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DELIVERY_EXPRESS_MAX_FEE', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                            'config' => 'delivery.services.express.max_fee',
                            'help' => '0 disables the cap.',
                        ],
                    ],
                ],
            ],
        ],

        'jobs' => [
            'label' => 'Jobs',
            'description' => 'Job board fees and posting lifetime.',
            'sections' => [
                [
                    'title' => 'Posting fee',
                    'description' => 'Employers pay this fee from their Atutu wallet for each published job posting.',
                    'fields' => [
                        'posting_fee' => [
                            'label' => 'Posting fee ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_JOB_POSTING_FEE', 10000),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                            'config' => 'atutu.jobs.posting_fee',
                            'help' => 'Defaults to 10,000 A per post. The fee is non-refundable.',
                        ],
                        'posting_days' => [
                            'label' => 'Default posting lifetime (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_JOB_POSTING_DAYS', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'atutu.jobs.posting_days',
                        ],
                    ],
                ],
            ],
        ],

        'mingalarpar' => [
            'label' => 'Mingalarpar',
            'description' => 'Discount cards, the merchant marketplace and redemption limits.',
            'sections' => [
                [
                    'title' => 'Marketplace',
                    'description' => 'Controls the deals catalogue members browse and redeem from.',
                    'fields' => [
                        'market_enabled' => [
                            'label' => 'Marketplace enabled',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_MINGALARPAR_MARKET_ENABLED', true),
                            'config' => 'mingalarpar.market.enabled',
                            'help' => 'When off, members cannot browse or redeem market offers. Admin moderation and merchant tools stay available.',
                        ],
                        'currency' => [
                            'label' => 'Currency',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_MINGALARPAR_CURRENCY', env('ATUTU_CURRENCY', 'ATT')),
                            'rules' => ['required', 'string', 'max:8'],
                            'config' => 'mingalarpar.currency',
                            'help' => 'Currency label shown on cards, offers and savings.',
                        ],
                        'timezone' => [
                            'label' => 'Usage timezone',
                            'type' => 'select',
                            'option_source' => 'timezones',
                            'default' => (string) env('ATUTU_MINGALARPAR_TIMEZONE', env('ATUTU_BUSINESS_TIMEZONE', 'Asia/Yangon')),
                            'config' => 'mingalarpar.timezone',
                            'help' => 'Evaluates daily and monthly redemption windows in the same timezone as store staff.',
                        ],
                    ],
                ],
                [
                    'title' => 'Offers and coupons',
                    'description' => 'Caps applied to merchant offers, branches and coupon images.',
                    'fields' => [
                        'coupon_ttl_days' => [
                            'label' => 'Coupon lifetime (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MINGALARPAR_COUPON_TTL_DAYS', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'mingalarpar.market.coupon_ttl_days',
                        ],
                        'max_offer_media' => [
                            'label' => 'Offer photos per offer',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MINGALARPAR_MAX_OFFER_MEDIA', 8),
                            'rules' => ['required', 'integer', 'min:1', 'max:20'],
                            'config' => 'mingalarpar.market.max_offer_media',
                        ],
                        'max_locations' => [
                            'label' => 'Branches per merchant',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MINGALARPAR_MAX_LOCATIONS', 20),
                            'rules' => ['required', 'integer', 'min:1', 'max:100'],
                            'config' => 'mingalarpar.market.max_locations',
                        ],
                        'image_url_ttl' => [
                            'label' => 'Offer image URL lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MINGALARPAR_IMAGE_URL_TTL', 21600),
                            'rules' => ['required', 'integer', 'min:60', 'max:86400'],
                            'config' => 'mingalarpar.market.image_url_ttl',
                            'help' => 'Signed links for offer photos expire after this many seconds.',
                        ],
                    ],
                ],
                [
                    'title' => 'Cards and redemptions',
                    'description' => 'Signed QR lifetime and the bill range staff can validate.',
                    'fields' => [
                        'qr_ttl' => [
                            'label' => 'QR lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MINGALARPAR_QR_TTL', 300),
                            'rules' => ['required', 'integer', 'min:30', 'max:3600'],
                            'config' => 'mingalarpar.qr_ttl',
                            'help' => 'Short lifetimes stop a screenshot from being reused. Minimum 30 seconds.',
                        ],
                        'min_bill' => [
                            'label' => 'Minimum bill ('.$mingalarparCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MINGALARPAR_MIN_BILL', 1),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000000', 'lte:settings.max_bill'],
                            'config' => 'mingalarpar.min_bill',
                        ],
                        'max_bill' => [
                            'label' => 'Maximum bill ('.$mingalarparCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MINGALARPAR_MAX_BILL', 100000000),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000000', 'gte:settings.min_bill'],
                            'config' => 'mingalarpar.max_bill',
                        ],
                    ],
                ],
            ],
        ],

        'ads' => [
            'label' => 'Advertise',
            'description' => 'Ad pricing, campaign review policy and delivery limits.',
            'sections' => [
                [
                    'title' => 'Pricing',
                    'description' => 'Campaign budgets are prepaid from the advertiser wallet at the cost per thousand impressions.',
                    'fields' => [
                        'base_cpm' => [
                            'label' => 'Base CPM ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_ADS_BASE_CPM', 5000),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000000'],
                            'config' => 'atutu.ads.base_cpm',
                            'help' => 'Local multipliers for location and audience are applied on top of this rate.',
                        ],
                        'min_budget' => [
                            'label' => 'Minimum campaign budget ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_ADS_MIN_BUDGET', 5000),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.ads.min_budget',
                        ],
                        'max_budget' => [
                            'label' => 'Maximum campaign budget ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_ADS_MAX_BUDGET', 10000000),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000000'],
                            'config' => 'atutu.ads.max_budget',
                        ],
                        'min_days' => [
                            'label' => 'Minimum campaign length (days)',
                            'type' => 'number',
                            'default' => 1,
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'atutu.ads.min_days',
                        ],
                        'max_days' => [
                            'label' => 'Maximum campaign length (days)',
                            'type' => 'number',
                            'default' => 90,
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'atutu.ads.max_days',
                        ],
                    ],
                ],
                [
                    'title' => 'Review and delivery',
                    'description' => 'Approval workflow and per-user frequency cap.',
                    'fields' => [
                        'require_review' => [
                            'label' => 'Require campaign approval',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_ADS_REQUIRE_REVIEW', false),
                            'config' => 'atutu.ads.require_review',
                            'help' => 'New campaigns wait in the review queue before delivery starts.',
                        ],
                        'max_active_campaigns' => [
                            'label' => 'Active campaigns per advertiser',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_ADS_MAX_ACTIVE', 3),
                            'rules' => ['required', 'integer', 'min:1', 'max:100'],
                            'config' => 'atutu.ads.max_active_campaigns',
                        ],
                        'frequency_cap_minutes' => [
                            'label' => 'Frequency cap (minutes)',
                            'type' => 'number',
                            'default' => 30,
                            'rules' => ['required', 'integer', 'min:0', 'max:1440'],
                            'config' => 'atutu.ads.frequency_cap_minutes',
                        ],
                        'image_max_kb' => [
                            'label' => 'Maximum creative size (KB)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_ADS_IMAGE_MAX_KB', 1024),
                            'rules' => ['required', 'integer', 'min:1', 'max:20480'],
                            'config' => 'atutu.ads.image_max_kb',
                        ],
                    ],
                ],
            ],
        ],

        'business' => [
            'label' => 'Business accounts',
            'description' => 'Free tier limits, broadcast caps and subscription renewals.',
            'sections' => [
                [
                    'title' => 'Free tier',
                    'description' => 'Limits applied while a business account has no paid plan.',
                    'fields' => [
                        'free_max_products' => [
                            'label' => 'Products on the free tier',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_BUSINESS_FREE_MAX_PRODUCTS', 25),
                            'rules' => ['required', 'integer', 'min:1', 'max:100000'],
                            'config' => 'atutu.business_accounts.free_max_products',
                        ],
                        'free_broadcast_monthly_limit' => [
                            'label' => 'Free broadcasts per month',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_BUSINESS_FREE_BROADCAST_LIMIT', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                            'config' => 'atutu.business_accounts.free_broadcast_monthly_limit',
                        ],
                        'free_channel_slots' => [
                            'label' => 'Free channel slots',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_BUSINESS_FREE_CHANNEL_SLOTS', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000'],
                            'config' => 'atutu.business_accounts.free_channel_slots',
                        ],
                    ],
                ],
                [
                    'title' => 'Broadcasts',
                    'description' => 'Recipient and scheduling limits for paid broadcasts.',
                    'fields' => [
                        'broadcast_recipient_limit' => [
                            'label' => 'Maximum recipients per broadcast',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_BUSINESS_BROADCAST_RECIPIENTS', 1000),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000'],
                            'config' => 'atutu.business_accounts.broadcast_recipient_limit',
                        ],
                        'broadcast_schedule_ahead_days' => [
                            'label' => 'Schedule ahead (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_BUSINESS_BROADCAST_SCHEDULE_DAYS', 60),
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'atutu.business_accounts.broadcast_schedule_ahead_days',
                        ],
                    ],
                ],
                [
                    'title' => 'Renewals',
                    'description' => 'Automatic wallet renewals shortly before a plan expires.',
                    'fields' => [
                        'auto_renew_default' => [
                            'label' => 'Auto-renew new subscriptions',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_BUSINESS_AUTO_RENEW', true),
                            'config' => 'atutu.business_accounts.auto_renew_default',
                        ],
                        'renewal_ahead_days' => [
                            'label' => 'Renew this many days before expiry',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_BUSINESS_RENEW_AHEAD_DAYS', 3),
                            'rules' => ['required', 'integer', 'min:0', 'max:30'],
                            'config' => 'atutu.business_accounts.renewal_ahead_days',
                        ],
                        'max_renewal_failures' => [
                            'label' => 'Failed renewal attempts before lapse',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_BUSINESS_MAX_RENEWAL_FAILURES', 3),
                            'rules' => ['required', 'integer', 'min:1', 'max:30'],
                            'config' => 'atutu.business_accounts.max_renewal_failures',
                        ],
                        'proration_enabled' => [
                            'label' => 'Prorate plan changes',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_BUSINESS_PRORATION', true),
                            'config' => 'atutu.business_accounts.proration_enabled',
                        ],
                    ],
                ],
            ],
        ],

        'devices' => [
            'label' => 'Devices',
            'description' => 'Device event ingestion and anonymous install retention.',
            'sections' => [
                [
                    'title' => 'Ingestion',
                    'description' => 'Batch caps applied to device sync requests.',
                    'fields' => [
                        'event_batch_limit' => [
                            'label' => 'Events per batch',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DEVICE_EVENT_BATCH', 100),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000'],
                            'config' => 'atutu.devices.event_batch_limit',
                        ],
                    ],
                ],
            ],
        ],

        'donations' => [
            'label' => 'Donations',
            'description' => 'Campaign amounts, receipts and recurring giving rules.',
            'sections' => [
                [
                    'title' => 'Amounts',
                    'description' => 'Accepted one-time donation range.',
                    'fields' => [
                        'min_amount' => [
                            'label' => 'Minimum donation ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DONATION_MIN', 500),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.donations.min_amount',
                        ],
                        'max_amount' => [
                            'label' => 'Maximum donation ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DONATION_MAX', 5000000),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000000000'],
                            'config' => 'atutu.donations.max_amount',
                        ],
                    ],
                ],
                [
                    'title' => 'Campaigns',
                    'description' => 'Receipt numbering and donor notifications.',
                    'fields' => [
                        'list_limit' => [
                            'label' => 'Campaigns per page',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DONATION_LIST_LIMIT', 20),
                            'rules' => ['required', 'integer', 'min:1', 'max:100'],
                            'config' => 'atutu.donations.list_limit',
                        ],
                        'receipt_prefix' => [
                            'label' => 'Receipt prefix',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_DONATION_RECEIPT_PREFIX', 'DON'),
                            'rules' => ['required', 'string', 'max:12'],
                            'config' => 'atutu.donations.receipt_prefix',
                        ],
                        'thank_you_notifications' => [
                            'label' => 'Send thank-you notifications',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_DONATION_THANKS', true),
                            'config' => 'atutu.donations.thank_you_notifications',
                        ],
                        'milestone_notifications' => [
                            'label' => 'Announce campaign milestones',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_DONATION_MILESTONES', true),
                            'config' => 'atutu.donations.milestone_notifications',
                        ],
                    ],
                ],
                [
                    'title' => 'Recurring giving',
                    'description' => 'Weekly and monthly recurring donations.',
                    'fields' => [
                        'recurring_enabled' => [
                            'label' => 'Enable recurring donations',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_DONATION_RECURRING', true),
                            'config' => 'atutu.donations.recurring.enabled',
                        ],
                        'recurring_max_active_plans' => [
                            'label' => 'Active recurring plans per donor',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DONATION_RECURRING_MAX_PLANS', 5),
                            'rules' => ['required', 'integer', 'min:1', 'max:100'],
                            'config' => 'atutu.donations.recurring.max_active_plans',
                        ],
                        'recurring_max_failures' => [
                            'label' => 'Failed debits before pausing',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DONATION_RECURRING_MAX_FAILURES', 3),
                            'rules' => ['required', 'integer', 'min:1', 'max:30'],
                            'config' => 'atutu.donations.recurring.max_failures',
                        ],
                    ],
                ],
            ],
        ],

        'hireme' => [
            'label' => 'HireMe',
            'description' => 'Professional services commission, budgets and job rules.',
            'sections' => [
                [
                    'title' => 'Commission and fees',
                    'description' => 'Platform share and customer posting fees.',
                    'fields' => [
                        'commission_percent' => [
                            'label' => 'Platform commission (%)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HIRE_ME_COMMISSION', 10),
                            'rules' => ['required', 'integer', 'min:0', 'max:100'],
                            'config' => 'atutu.hire_me.commission_percent',
                        ],
                        'posting_fee' => [
                            'label' => 'Request posting fee ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HIRE_ME_POSTING_FEE', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000000'],
                            'config' => 'atutu.hire_me.posting_fee',
                        ],
                    ],
                ],
                [
                    'title' => 'Requests and offers',
                    'description' => 'Budget range, open request caps and offer lifetime.',
                    'fields' => [
                        'min_budget' => [
                            'label' => 'Minimum budget ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HIRE_ME_MIN_BUDGET', 1000),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.hire_me.min_budget',
                        ],
                        'max_budget' => [
                            'label' => 'Maximum budget ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HIRE_ME_MAX_BUDGET', 5000000),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000000000'],
                            'config' => 'atutu.hire_me.max_budget',
                        ],
                        'max_open_requests' => [
                            'label' => 'Open requests per customer',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HIRE_ME_MAX_OPEN_REQUESTS', 3),
                            'rules' => ['required', 'integer', 'min:1', 'max:100'],
                            'config' => 'atutu.hire_me.max_open_requests',
                        ],
                        'offer_ttl_minutes' => [
                            'label' => 'Offer lifetime (minutes)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HIRE_ME_OFFER_TTL', 1440),
                            'rules' => ['required', 'integer', 'min:5', 'max:10080'],
                            'config' => 'atutu.hire_me.offer_ttl_minutes',
                        ],
                        'invoice_due_days' => [
                            'label' => 'Invoice due (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HIRE_ME_INVOICE_DUE_DAYS', 7),
                            'rules' => ['required', 'integer', 'min:1', 'max:90'],
                            'config' => 'atutu.hire_me.invoice_due_days',
                        ],
                        'payment_confirmation_hours' => [
                            'label' => 'Customer payment confirmation window (hours)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HIRE_ME_PAYMENT_CONFIRM_HOURS', 48),
                            'rules' => ['required', 'integer', 'min:1', 'max:720'],
                            'config' => 'atutu.hire_me.payment_confirmation_hours',
                        ],
                    ],
                ],
                [
                    'title' => 'Approvals',
                    'description' => 'Professional profile review and rating requirements.',
                    'fields' => [
                        'auto_approve_profiles' => [
                            'label' => 'Auto-approve professional profiles',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HIRE_ME_AUTO_APPROVE', env('APP_ENV', 'production') !== 'production'),
                            'config' => 'atutu.hire_me.auto_approve_profiles',
                            'help' => 'Keep this off in production so credentials are reviewed from the console.',
                        ],
                        'rating_required' => [
                            'label' => 'Require a rating before a new request',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HIRE_ME_RATING_REQUIRED', true),
                            'config' => 'atutu.hire_me.rating_required',
                        ],
                    ],
                ],
            ],
        ],

        'learning' => [
            'label' => 'Learning',
            'description' => 'Course pricing, platform share and catalogue limits.',
            'sections' => [
                [
                    'title' => 'Courses',
                    'description' => 'Instructor payouts and price caps.',
                    'fields' => [
                        'platform_fee_percent' => [
                            'label' => 'Platform fee (%)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_LEARNING_FEE_PERCENT', 30),
                            'rules' => ['required', 'integer', 'min:0', 'max:100'],
                            'config' => 'atutu.learning.platform_fee_percent',
                            'help' => 'The remainder is credited to the instructor wallet on enrolment.',
                        ],
                        'max_price' => [
                            'label' => 'Maximum course price ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_LEARNING_MAX_PRICE', 10000000),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.learning.max_price',
                        ],
                        'list_limit' => [
                            'label' => 'Courses per page',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_LEARNING_LIST_LIMIT', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:200'],
                            'config' => 'atutu.learning.list_limit',
                        ],
                    ],
                ],
            ],
        ],

        'locations' => [
            'label' => 'Locations',
            'description' => 'Location pings, history retention and live map limits.',
            'sections' => [
                [
                    'title' => 'Pings and retention',
                    'description' => 'Batch caps and how long location history is kept.',
                    'fields' => [
                        'location_batch_limit' => [
                            'label' => 'Location pings per batch',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DEVICE_LOCATION_BATCH', 50),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000'],
                            'config' => 'atutu.devices.location_batch_limit',
                        ],
                        'location_retention_days' => [
                            'label' => 'History retention (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_DEVICE_LOCATION_RETENTION_DAYS', 90),
                            'rules' => ['required', 'integer', 'min:1', 'max:3650'],
                            'config' => 'atutu.devices.location_retention_days',
                            'help' => 'Older pings are removed by the scheduled cleanup job.',
                        ],
                    ],
                ],
            ],
        ],

        'maps' => [
            'label' => 'Maps',
            'description' => 'The tile server every map in the product draws from, for web and mobile alike.',
            'sections' => [
                [
                    'title' => 'Basemap tiles',
                    'description' => 'One host serves every surface: taxi, bus, territory, agent console and flight radar.',
                    'fields' => [
                        'tile_url' => [
                            'label' => 'Tile URL template',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_TAXI_MAP_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
                            'rules' => ['nullable', 'string', 'max:500', 'regex:/^https:\/\/(?=\S*\{z\})(?=\S*\{x\})(?=\S*\{y\})/'],
                            'config' => 'atutu.taxi.map.tile_url',
                            'null_when_empty' => true,
                            'help' => 'Must be https:// and carry {z}, {x} and {y}. A tile host that answers a blocked request with its own "Access blocked" picture still needs no change here — clients detect that and step to the fallback.',
                            'width' => 'full',
                        ],
                        'tile_attribution' => [
                            'label' => 'Attribution',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_TAXI_MAP_ATTRIBUTION', '© OpenStreetMap contributors'),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'atutu.taxi.map.tile_attribution',
                            'help' => 'Shown on every map. Most tile licences, OpenStreetMap included, require the credit to stay visible.',
                            'width' => 'full',
                        ],
                        'tile_fallback_url' => [
                            'label' => 'Fallback tile URL template',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_TAXI_MAP_FALLBACK_URL', 'https://basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}.png'),
                            'rules' => ['nullable', 'string', 'max:500', 'regex:/^https:\/\/(?=\S*\{z\})(?=\S*\{x\})(?=\S*\{y\})/'],
                            'config' => 'atutu.taxi.map.tile_fallback_url',
                            'null_when_empty' => true,
                            'help' => 'Used when the primary host refuses or returns placeholder artwork. Clear it to keep clients on the built-in OpenStreetMap-derived list.',
                            'width' => 'full',
                        ],
                        'tile_fallback_attribution' => [
                            'label' => 'Fallback attribution',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_TAXI_MAP_FALLBACK_ATTRIBUTION', '© OpenStreetMap contributors © CARTO'),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'atutu.taxi.map.tile_fallback_attribution',
                        ],
                        'max_zoom' => [
                            'label' => 'Maximum zoom',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TAXI_MAP_MAX_ZOOM', 19),
                            'rules' => ['required', 'integer', 'min:14', 'max:22'],
                            'config' => 'atutu.taxi.map.max_zoom',
                            'help' => 'How deep a client may zoom before the tiles stop being requested. Set it to the deepest zoom the tile host actually serves.',
                        ],
                    ],
                ],
            ],
        ],

        'marketplace' => [
            'label' => 'Marketplace',
            'description' => 'Classified listings, expiry windows and photo limits.',
            'sections' => [
                [
                    'title' => 'Listings',
                    'description' => 'How long consumer classifieds stay visible.',
                    'fields' => [
                        'list_limit' => [
                            'label' => 'Listings per page',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKETPLACE_LIST_LIMIT', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:200'],
                            'config' => 'atutu.marketplace.list_limit',
                        ],
                        'default_expiry_days' => [
                            'label' => 'Default expiry (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKETPLACE_DEFAULT_EXPIRY_DAYS', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'atutu.marketplace.default_expiry_days',
                        ],
                        'max_expiry_days' => [
                            'label' => 'Maximum expiry (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKETPLACE_MAX_EXPIRY_DAYS', 90),
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'atutu.marketplace.max_expiry_days',
                        ],
                        'max_active_listings' => [
                            'label' => 'Active listings per seller',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKETPLACE_MAX_ACTIVE', 50),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000'],
                            'config' => 'atutu.marketplace.max_active_listings',
                        ],
                    ],
                ],
                [
                    'title' => 'Photos',
                    'description' => 'Upload limits and signed URL lifetime for listing photos.',
                    'fields' => [
                        'max_images' => [
                            'label' => 'Photos per listing',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKETPLACE_MAX_IMAGES', 8),
                            'rules' => ['required', 'integer', 'min:1', 'max:30'],
                            'config' => 'atutu.marketplace.max_images',
                        ],
                        'image_max_kb' => [
                            'label' => 'Maximum photo size (KB)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKETPLACE_IMAGE_MAX_KB', 5120),
                            'rules' => ['required', 'integer', 'min:1', 'max:51200'],
                            'config' => 'atutu.marketplace.image_max_kb',
                        ],
                        'image_url_ttl' => [
                            'label' => 'Photo URL lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKETPLACE_IMAGE_URL_TTL', 21600),
                            'rules' => ['required', 'integer', 'min:60', 'max:86400'],
                            'config' => 'atutu.marketplace.image_url_ttl',
                        ],
                    ],
                ],
            ],
        ],

        'market_prices' => [
            'label' => 'Market prices',
            'description' => 'Daily commodity prices, community reports and price alerts.',
            'sections' => [
                [
                    'title' => 'Catalogue',
                    'description' => 'Public availability and the default region shown first.',
                    'fields' => [
                        'enabled' => [
                            'label' => 'Enable the price finder',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_MARKET_PRICES_ENABLED', true),
                            'config' => 'market_prices.enabled',
                            'help' => 'When disabled, all /prices API routes answer 404.',
                        ],
                        'default_region' => [
                            'label' => 'Default region',
                            'type' => 'select',
                            'default' => (string) env('ATUTU_MARKET_PRICES_DEFAULT_REGION', 'yangon'),
                            'options' => [
                                'yangon' => 'Yangon',
                                'mandalay' => 'Mandalay',
                                'naypyidaw' => 'Naypyidaw',
                                'mawlamyine' => 'Mawlamyine',
                                'taunggyi' => 'Taunggyi',
                                'pathein' => 'Pathein',
                            ],
                            'config' => 'market_prices.default_region',
                        ],
                        'history_days' => [
                            'label' => 'Default price history (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKET_PRICES_HISTORY_DAYS', 30),
                            'rules' => ['required', 'integer', 'min:7', 'max:180'],
                            'config' => 'market_prices.history_days',
                        ],
                        'nearby_radius_km' => [
                            'label' => 'Nearby shop radius (km)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKET_PRICES_RADIUS_KM', 5),
                            'rules' => ['required', 'integer', 'min:1', 'max:50'],
                            'config' => 'market_prices.nearby_radius_km',
                        ],
                    ],
                ],
                [
                    'title' => 'Community reports',
                    'description' => 'How crowdsourced prices are reviewed and which amounts are accepted.',
                    'fields' => [
                        'require_approval' => [
                            'label' => 'Require admin approval for community reports',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_MARKET_PRICES_REQUIRE_APPROVAL', true),
                            'config' => 'market_prices.require_approval',
                            'help' => 'Disabled publishes a user report immediately. Keep enabled for public deployments.',
                        ],
                        'alerts_enabled' => [
                            'label' => 'Send price change alerts',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_MARKET_PRICES_ALERTS', true),
                            'config' => 'market_prices.alerts_enabled',
                        ],
                        'report_min' => [
                            'label' => 'Minimum accepted price ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKET_PRICES_REPORT_MIN', 50),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000'],
                            'config' => 'market_prices.report_min',
                        ],
                        'report_max' => [
                            'label' => 'Maximum accepted price ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MARKET_PRICES_REPORT_MAX', 50000000),
                            'rules' => ['required', 'integer', 'min:1000', 'max:1000000000'],
                            'config' => 'market_prices.report_max',
                        ],
                    ],
                ],
            ],
        ],

        'memberships' => [
            'label' => 'Memberships',
            'description' => 'Plan currency and catalogue caching.',
            'sections' => [
                [
                    'title' => 'Plans',
                    'description' => 'Display currency and how long plan reads are cached.',
                    'fields' => [
                        'currency' => [
                            'label' => 'Currency',
                            'type' => 'text',
                            'default' => $priceCurrency,
                            'rules' => ['required', 'string', 'max:8'],
                            'config' => 'atutu.memberships.currency',
                        ],
                        'plans_cache_ttl' => [
                            'label' => 'Plan cache lifetime (seconds)',
                            'type' => 'number',
                            'default' => 300,
                            'rules' => ['required', 'integer', 'min:0', 'max:3600'],
                            'config' => 'atutu.cache.membership_plans_ttl',
                        ],
                    ],
                ],
            ],
        ],

        'miniapps' => [
            'label' => 'Mini apps',
            'description' => 'Business opening hours timezone and cached area reads.',
            'sections' => [
                [
                    'title' => 'Local business hours',
                    'description' => 'Timezone used to evaluate "open now" filters and the area cache.',
                    'fields' => [
                        'timezone' => [
                            'label' => 'Timezone',
                            'type' => 'select',
                            'option_source' => 'timezones',
                            'default' => (string) env('ATUTU_BUSINESS_TIMEZONE', 'Asia/Yangon'),
                            'config' => 'atutu.mini_apps.timezone',
                        ],
                        'areas_cache_ttl' => [
                            'label' => 'Area cache lifetime (seconds)',
                            'type' => 'number',
                            'default' => 300,
                            'rules' => ['required', 'integer', 'min:0', 'max:3600'],
                            'config' => 'atutu.cache.areas_ttl',
                        ],
                    ],
                ],
            ],
        ],

        'payments' => [
            'label' => 'Payments',
            'description' => 'Wallet top-ups, gateway driver and manual bank accounts.',
            'sections' => [
                [
                    'title' => 'Gateway',
                    'description' => 'Settlement driver and mock safety switch.',
                    'fields' => [
                        'driver' => [
                            'label' => 'Payment driver',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_PAYMENT_DRIVER', 'mock'),
                            'rules' => ['required', 'string', 'max:40'],
                            'config' => 'atutu.payments.driver',
                            'help' => 'Registered gateway name. The bundled local driver is "mock".',
                        ],
                        'allow_mock' => [
                            'label' => 'Allow the mock gateway',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_ALLOW_MOCK_PAYMENTS', false),
                            'config' => 'atutu.payments.allow_mock',
                            'help' => 'The mock gateway settles instantly and must stay off in production.',
                        ],
                        'currency' => [
                            'label' => 'Currency',
                            'type' => 'text',
                            'default' => $currency,
                            'rules' => ['required', 'string', 'max:8'],
                            'config' => 'atutu.payments.currency',
                        ],
                    ],
                ],
                [
                    'title' => 'Wallet top-ups',
                    'description' => 'Accepted top-up range and receipt storage.',
                    'fields' => [
                        'min_topup' => [
                            'label' => 'Minimum top-up ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_MIN_TOPUP', 1000),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000000'],
                            'config' => 'atutu.payments.min_topup',
                        ],
                        'max_topup' => [
                            'label' => 'Maximum top-up ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_MAX_TOPUP', 5000000),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000000000'],
                            'config' => 'atutu.payments.max_topup',
                        ],
                        'receipt_disk' => [
                            'label' => 'Receipt storage disk',
                            'type' => 'select',
                            'default' => (string) env('ATUTU_RECEIPT_DISK', 'local'),
                            'options' => [
                                'local' => 'Private local disk',
                                'public' => 'Public disk',
                                's3' => 'S3',
                            ],
                            'config' => 'atutu.payments.receipt_disk',
                        ],
                    ],
                ],
                [
                    'title' => 'Receive accounts',
                    'description' => 'Bank and mobile wallet accounts shown to users who pay by transfer.',
                    'fields' => [
                        'receive_accounts' => [
                            'label' => 'Accounts (JSON)',
                            'type' => 'json',
                            'default' => config('atutu.payments.receive_accounts', []),
                            'rules' => ['nullable', 'string', 'json'],
                            'config' => 'atutu.payments.receive_accounts',
                            'help' => 'Array of objects with type, provider, account_name, account_number and note.',
                            'width' => 'full',
                        ],
                    ],
                ],
            ],
        ],

        'taxi' => [
            'label' => 'Taxi',
            'description' => 'Dispatch, fare estimation and surge rules.',
            'sections' => [
                [
                    'title' => 'Dispatch',
                    'description' => 'Offer lifetimes and driver search radius.',
                    'fields' => [
                        'enabled' => [
                            'label' => 'Enable taxi bookings',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_TAXI_ENABLED', true),
                            'config' => 'atutu.taxi.enabled',
                        ],
                        'search_ttl_seconds' => [
                            'label' => 'Driver search lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TAXI_SEARCH_TTL', 120),
                            'rules' => ['required', 'integer', 'min:10', 'max:1800'],
                            'config' => 'atutu.taxi.search_ttl_seconds',
                        ],
                        'offer_ttl_seconds' => [
                            'label' => 'Dispatch offer lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TAXI_OFFER_TTL', 25),
                            'rules' => ['required', 'integer', 'min:5', 'max:300'],
                            'config' => 'atutu.taxi.offer_ttl_seconds',
                        ],
                        'offer_radius_km' => [
                            'label' => 'Dispatch radius (km)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_TAXI_OFFER_RADIUS_KM', 8),
                            'rules' => ['required', 'numeric', 'min:0.5', 'max:100'],
                            'config' => 'atutu.taxi.offer_radius_km',
                        ],
                        'auto_approve_drivers' => [
                            'label' => 'Auto-approve driver applications',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_TAXI_AUTO_APPROVE_DRIVERS', false),
                            'config' => 'atutu.taxi.auto_approve_drivers',
                            'help' => 'Keep this off in production so documents are reviewed.',
                        ],
                    ],
                ],
                [
                    'title' => 'Fares',
                    'description' => 'Distance estimation, rounding and commission.',
                    'fields' => [
                        'road_factor' => [
                            'label' => 'Road distance factor',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_TAXI_ROAD_FACTOR', 1.3),
                            'rules' => ['required', 'numeric', 'min:1', 'max:3'],
                            'config' => 'atutu.taxi.road_factor',
                            'help' => 'Converts straight-line kilometres into an estimated road distance.',
                        ],
                        'average_speed_kmh' => [
                            'label' => 'Average speed (km/h)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_TAXI_AVERAGE_SPEED', 24),
                            'rules' => ['required', 'numeric', 'min:1', 'max:120'],
                            'config' => 'atutu.taxi.average_speed_kmh',
                        ],
                        'rounding_step' => [
                            'label' => 'Fare rounding step ('.$priceCurrency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TAXI_ROUNDING', 50),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000'],
                            'config' => 'atutu.taxi.rounding_step',
                        ],
                        'platform_fee_bps' => [
                            'label' => 'Platform commission (basis points)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TAXI_PLATFORM_FEE_BPS', 1500),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                            'config' => 'atutu.taxi.platform_fee_bps',
                            'help' => '1500 = 15%. Vehicle types can override this rate.',
                        ],
                    ],
                ],
                [
                    'title' => 'Surge and waiting',
                    'description' => 'Demand pricing and time allowances.',
                    'fields' => [
                        'surge_enabled' => [
                            'label' => 'Enable surge pricing',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_TAXI_SURGE_ENABLED', true),
                            'config' => 'atutu.taxi.surge_enabled',
                        ],
                        'surge_max_multiplier' => [
                            'label' => 'Maximum surge multiplier',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_TAXI_SURGE_MAX', 2),
                            'rules' => ['required', 'numeric', 'min:1', 'max:10'],
                            'config' => 'atutu.taxi.surge_max_multiplier',
                        ],
                        'waiting_grace_minutes' => [
                            'label' => 'Free waiting (minutes)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TAXI_WAITING_GRACE', 3),
                            'rules' => ['required', 'integer', 'min:0', 'max:60'],
                            'config' => 'atutu.taxi.waiting_grace_minutes',
                        ],
                        'cancellation_grace_seconds' => [
                            'label' => 'Free cancellation window (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TAXI_CANCELLATION_GRACE', 120),
                            'rules' => ['required', 'integer', 'min:0', 'max:3600'],
                            'config' => 'atutu.taxi.cancellation_grace_seconds',
                        ],
                    ],
                ],
            ],
        ],

        'trades' => [
            'label' => 'Trade',
            'description' => 'B2B listings, expiry windows and photo limits.',
            'sections' => [
                [
                    'title' => 'Listings',
                    'description' => 'Board page size and expiry range.',
                    'fields' => [
                        'list_limit' => [
                            'label' => 'Listings per page',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TRADE_LIST_LIMIT', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:200'],
                            'config' => 'atutu.trades.list_limit',
                        ],
                        'default_expiry_days' => [
                            'label' => 'Default expiry (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TRADE_DEFAULT_EXPIRY_DAYS', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'atutu.trades.default_expiry_days',
                        ],
                        'max_expiry_days' => [
                            'label' => 'Maximum expiry (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TRADE_MAX_EXPIRY_DAYS', 180),
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'atutu.trades.max_expiry_days',
                        ],
                    ],
                ],
                [
                    'title' => 'Photos',
                    'description' => 'Listing photo uploads and signed URL lifetime.',
                    'fields' => [
                        'max_images' => [
                            'label' => 'Photos per listing',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TRADE_MAX_IMAGES', 8),
                            'rules' => ['required', 'integer', 'min:1', 'max:30'],
                            'config' => 'atutu.trades.max_images',
                        ],
                        'image_max_kb' => [
                            'label' => 'Maximum photo size (KB)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TRADE_IMAGE_MAX_KB', 5120),
                            'rules' => ['required', 'integer', 'min:1', 'max:51200'],
                            'config' => 'atutu.trades.image_max_kb',
                        ],
                        'image_url_ttl' => [
                            'label' => 'Photo URL lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_TRADE_IMAGE_URL_TTL', 21600),
                            'rules' => ['required', 'integer', 'min:60', 'max:86400'],
                            'config' => 'atutu.trades.image_url_ttl',
                        ],
                    ],
                ],
            ],
        ],

        'wallet' => [
            'label' => 'Wallet',
            'description' => 'Transfers, withdrawals, reserve balance and payment codes.',
            'sections' => [
                [
                    'title' => 'Transfers and withdrawals',
                    'description' => 'Amount range for peer transfers and cash-outs.',
                    'fields' => [
                        'transfer_min' => [
                            'label' => 'Minimum transfer ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_TRANSFER_MIN', 100),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000000'],
                            'config' => 'atutu.wallet.transfer_min',
                        ],
                        'transfer_max' => [
                            'label' => 'Maximum transfer ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_TRANSFER_MAX', 5000000),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000000000'],
                            'config' => 'atutu.wallet.transfer_max',
                        ],
                        'transfer_expiry_hours' => [
                            'label' => 'Transfer request lifetime (hours)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_TRANSFER_EXPIRY_HOURS', 24),
                            'rules' => ['required', 'integer', 'min:1', 'max:720'],
                            'config' => 'atutu.wallet.transfer_expiry_hours',
                        ],
                        'withdraw_min' => [
                            'label' => 'Minimum withdrawal ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_WITHDRAW_MIN', 1000),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000000'],
                            'config' => 'atutu.wallet.withdraw_min',
                        ],
                        'withdraw_max' => [
                            'label' => 'Maximum withdrawal ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_WITHDRAW_MAX', 5000000),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000000000'],
                            'config' => 'atutu.wallet.withdraw_max',
                        ],
                        'min_balance' => [
                            'label' => 'Locked reserve balance ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_MIN_BALANCE', 10000),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.wallet.min_balance',
                        ],
                    ],
                ],
                [
                    'title' => 'Fees',
                    'description' => 'Flat fees plus basis-point fees (100 bps = 1%) charged on outgoing money.',
                    'fields' => [
                        'transfer_fee_flat' => [
                            'label' => 'Transfer flat fee ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_TRANSFER_FEE_FLAT', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.wallet.transfer_fee_flat',
                        ],
                        'transfer_fee_bps' => [
                            'label' => 'Transfer fee (basis points)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_TRANSFER_FEE_BPS', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                            'config' => 'atutu.wallet.transfer_fee_bps',
                        ],
                        'withdraw_fee_flat' => [
                            'label' => 'Withdrawal flat fee ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_WITHDRAW_FEE_FLAT', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.wallet.withdraw_fee_flat',
                        ],
                        'withdraw_fee_bps' => [
                            'label' => 'Withdrawal fee (basis points)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_WITHDRAW_FEE_BPS', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                            'config' => 'atutu.wallet.withdraw_fee_bps',
                        ],
                    ],
                ],
                [
                    'title' => 'Payment codes and red packets',
                    'description' => 'Short-lived pay codes and red packet limits.',
                    'fields' => [
                        'pay_code_ttl' => [
                            'label' => 'Pay code lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_PAY_CODE_TTL', 3600),
                            'rules' => ['required', 'integer', 'min:30', 'max:86400'],
                            'config' => 'atutu.wallet.pay_code_ttl',
                        ],
                        'red_packet_min' => [
                            'label' => 'Minimum red packet ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_RED_PACKET_MIN', 100),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000000'],
                            'config' => 'atutu.wallet.red_packet_min',
                        ],
                        'red_packet_max' => [
                            'label' => 'Maximum red packet ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_RED_PACKET_MAX', 5000000),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000000000'],
                            'config' => 'atutu.wallet.red_packet_max',
                        ],
                        'red_packet_max_count' => [
                            'label' => 'Recipients per red packet',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_RED_PACKET_MAX_COUNT', 100),
                            'rules' => ['required', 'integer', 'min:1', 'max:10000'],
                            'config' => 'atutu.wallet.red_packet_max_count',
                        ],
                        'red_packet_expiry_hours' => [
                            'label' => 'Red packet lifetime (hours)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WALLET_RED_PACKET_EXPIRY_HOURS', 24),
                            'rules' => ['required', 'integer', 'min:1', 'max:720'],
                            'config' => 'atutu.wallet.red_packet_expiry_hours',
                        ],
                    ],
                ],
            ],
        ],

        'mail' => [
            'label' => 'Mail',
            'description' => 'Outgoing email transport, sender identity and reply-to address.',
            'sections' => [
                [
                    'title' => 'Transport',
                    'description' => 'SMTP credentials used for verification and notification email.',
                    'fields' => [
                        'mailer' => [
                            'label' => 'Mailer',
                            'type' => 'select',
                            'default' => env('MAIL_MAILER', 'log'),
                            'options' => [
                                'smtp' => 'SMTP',
                                'log' => 'Log file (development)',
                                'sendmail' => 'Sendmail',
                            ],
                            'config' => 'mail.default',
                        ],
                        'host' => [
                            'label' => 'SMTP host',
                            'type' => 'text',
                            'default' => env('MAIL_HOST', '127.0.0.1'),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'mail.mailers.smtp.host',
                        ],
                        'port' => [
                            'label' => 'SMTP port',
                            'type' => 'number',
                            'default' => (int) env('MAIL_PORT', 2525),
                            'rules' => ['nullable', 'integer', 'min:1', 'max:65535'],
                            'config' => 'mail.mailers.smtp.port',
                        ],
                        'scheme' => [
                            'label' => 'Encryption',
                            'type' => 'select',
                            'default' => (string) env('MAIL_SCHEME', ''),
                            'options' => [
                                '' => 'Auto (STARTTLS on 587, SSL on 465)',
                                'smtp' => 'STARTTLS (usually port 587)',
                                'smtps' => 'SSL/TLS (usually port 465)',
                            ],
                            'config' => 'mail.mailers.smtp.scheme',
                            'null_when_empty' => true,
                            'help' => 'Gmail and most providers use STARTTLS on port 587. Legacy tls/ssl values are mapped to smtp/smtps automatically.',
                        ],
                        'timeout' => [
                            'label' => 'SMTP timeout (seconds)',
                            'type' => 'number',
                            'default' => (int) env('MAIL_TIMEOUT', 15),
                            'rules' => ['required', 'integer', 'min:1', 'max:120'],
                            'config' => 'mail.mailers.smtp.timeout',
                            'help' => 'How long to wait for the SMTP server before the send fails.',
                        ],
                        'username' => [
                            'label' => 'SMTP username',
                            'type' => 'text',
                            'default' => (string) env('MAIL_USERNAME', ''),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'mail.mailers.smtp.username',
                        ],
                        'password' => [
                            'label' => 'SMTP password',
                            'type' => 'password',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'mail.mailers.smtp.password',
                            'help' => 'Stored encrypted. Leave blank to keep the current password. Gmail requires a 16-character App Password (with 2-Step Verification on), not your normal account password.',
                        ],
                    ],
                ],
                [
                    'title' => 'Sender identity',
                    'description' => 'From and reply-to addresses applied to all outgoing mail.',
                    'fields' => [
                        'from_address' => [
                            'label' => 'From address',
                            'type' => 'email',
                            'default' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
                            'rules' => ['required', 'email', 'max:255'],
                            'config' => 'mail.from.address',
                        ],
                        'from_name' => [
                            'label' => 'From name',
                            'type' => 'text',
                            'default' => env('MAIL_FROM_NAME', env('APP_NAME', 'Atutu')),
                            'rules' => ['required', 'string', 'max:120'],
                            'config' => 'mail.from.name',
                        ],
                        'reply_to_address' => [
                            'label' => 'Reply-to address',
                            'type' => 'email',
                            'default' => '',
                            'rules' => ['nullable', 'email', 'max:255'],
                            'config' => 'mail.reply_to.address',
                        ],
                        'reply_to_name' => [
                            'label' => 'Reply-to name',
                            'type' => 'text',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:120'],
                            'config' => 'mail.reply_to.name',
                        ],
                    ],
                ],
                [
                    'title' => 'Delivery channels',
                    'description' => 'Which transactional email the platform sends.',
                    'fields' => [
                        'email_otp' => [
                            'label' => 'Email sign-in codes',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_EMAIL_OTP_LOGIN', true),
                            'config' => 'atutu.otp.email_login',
                            'help' => 'Allow six-digit sign-in codes to be requested and verified by email.',
                        ],
                        'notification_mail' => [
                            'label' => 'Notification email',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_NOTIFY_MAIL', false),
                            'config' => 'atutu.notifications.channels.mail.enabled',
                            'help' => 'Mirror in-app notifications to the member inbox. Off by default.',
                        ],
                        'notification_types' => [
                            'label' => 'Notification email types',
                            'type' => 'list',
                            'default' => [],
                            'config' => 'atutu.notifications.channels.mail.types',
                            'help' => 'One notification type per line (for example security.alert). Leave blank to email every type.',
                            'width' => 'full',
                        ],
                    ],
                ],
            ],
        ],

        'calls' => [
            'label' => 'Calls',
            'description' => 'Voice call availability, timeouts and WebRTC relay configuration.',
            'sections' => [
                [
                    'title' => 'Availability',
                    'description' => 'Control whether calls can be started and how long they may ring.',
                    'fields' => [
                        'enabled' => [
                            'label' => 'Enable calls',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'atutu.calls.enabled',
                            'help' => 'When disabled, new call attempts are rejected.',
                        ],
                        'video_enabled' => [
                            'label' => 'Video calls',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'atutu.calls.video_enabled',
                            'help' => 'Exposed to clients that support video. Audio calls remain available.',
                        ],
                        'ringing_timeout' => [
                            'label' => 'Ringing timeout (seconds)',
                            'type' => 'number',
                            'default' => 90,
                            'rules' => ['required', 'integer', 'min:10', 'max:300'],
                            'config' => 'atutu.calls.ringing_timeout',
                        ],
                        'max_duration_minutes' => [
                            'label' => 'Maximum call duration (minutes)',
                            'type' => 'number',
                            'default' => 0,
                            'rules' => ['required', 'integer', 'min:0', 'max:1440'],
                            'config' => 'atutu.calls.max_duration_minutes',
                            'help' => '0 means no server-side limit.',
                        ],
                    ],
                ],
                [
                    'title' => 'WebRTC relays',
                    'description' => 'STUN and TURN servers supplied to call participants.',
                    'fields' => [
                        'stun_urls' => [
                            'label' => 'STUN servers',
                            'type' => 'list',
                            'default' => ['stun:stun.l.google.com:19302'],
                            'help' => 'One server URL per line.',
                            'config' => 'atutu.calls.stun_urls',
                            'width' => 'full',
                        ],
                        'turn_url' => [
                            'label' => 'TURN URL',
                            'type' => 'text',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'atutu.calls.turn_url',
                        ],
                        'turn_username' => [
                            'label' => 'TURN username',
                            'type' => 'text',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'atutu.calls.turn_username',
                        ],
                        'turn_password' => [
                            'label' => 'TURN password',
                            'type' => 'password',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'atutu.calls.turn_password',
                            'help' => 'Stored encrypted. Leave blank to keep the current password.',
                        ],
                        'turn_secret' => [
                            'label' => 'TURN shared secret',
                            'type' => 'password',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'atutu.calls.turn_secret',
                            'help' => 'The coturn "use-auth-secret" of the realm. When set, phones get a credential that expires instead of a permanent password.',
                        ],
                        'turn_ttl' => [
                            'label' => 'Relay credential lifetime (seconds)',
                            'type' => 'number',
                            'default' => 3600,
                            'rules' => ['nullable', 'integer', 'min:60', 'max:86400'],
                            'config' => 'atutu.calls.turn_ttl',
                            'help' => 'How long a minted relay credential stays valid. Clients re-read it before a long call runs out.',
                        ],
                        'force_relay' => [
                            'label' => 'Force relay',
                            'type' => 'boolean',
                            'default' => false,
                            'config' => 'atutu.calls.force_relay',
                            'help' => 'Require TURN for all calls instead of allowing direct peer connections.',
                        ],
                        'recording_enabled' => [
                            'label' => 'Call recording',
                            'type' => 'boolean',
                            'default' => false,
                            'config' => 'atutu.calls.recording.enabled',
                            'help' => 'Offer the record control and accept the captures phones upload. The audio is recorded on the devices, never here, so switch this on only where your members expect it.',
                        ],
                    ],
                ],
            ],
        ],

        'cloud' => [
            'label' => 'Cloud Storage',
            'description' => 'The paid locker: what a member keeps free, what extra gigabytes cost, and what happens when they hold more than they pay for.',
            'sections' => [
                [
                    'title' => 'The product',
                    'description' => 'Switches the whole locker off without touching the bytes already stored.',
                    'fields' => [
                        'enabled' => [
                            'label' => 'Sell cloud storage',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_CLOUD_ENABLED', true),
                            'config' => 'atutu.cloud.enabled',
                            'help' => 'When off, the storage screen still reports what a member holds but purchases and uploads are refused.',
                        ],
                        'disk' => [
                            'label' => 'Storage disk',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_CLOUD_DISK', 'local'),
                            'rules' => ['required', 'string', 'max:60'],
                            'config' => 'atutu.cloud.disk',
                            'help' => 'A name from config/filesystems.php. The locker always writes to a private disk, so changing this moves where new bytes land — it never moves bytes already stored.',
                        ],
                        'prefix' => [
                            'label' => 'Path prefix',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_CLOUD_PREFIX', 'cloud'),
                            'rules' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_-]+$/i'],
                            'config' => 'atutu.cloud.prefix',
                            'help' => 'The folder every stored file lives under, ahead of the member segment.',
                        ],
                    ],
                ],
                [
                    'title' => 'Price',
                    'description' => 'The free allowance and what a member pays from their wallet for more.',
                    'fields' => [
                        'free_gb' => [
                            'label' => 'Free gigabytes per member',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_FREE_GB', 1),
                            'rules' => ['required', 'integer', 'min:0', 'max:1024'],
                            'config' => 'atutu.cloud.free_gb',
                            'help' => 'Everyone gets this much whether or not they buy anything.',
                        ],
                        'price_per_gb_monthly' => [
                            'label' => 'Price per gigabyte per month ('.$currency.')',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_GB_MONTHLY', 6000),
                            'rules' => ['required', 'integer', 'min:0', 'max:1000000000'],
                            'config' => 'atutu.cloud.price_per_gb_monthly',
                            'help' => 'Used when a member buys gigabytes directly. A named plan in Cloud > Plans is priced on the plan instead.',
                        ],
                        'yearly_discount_pct' => [
                            'label' => 'Yearly discount (%)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_YEARLY_DISCOUNT_PCT', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:90'],
                            'config' => 'atutu.cloud.yearly_discount_pct',
                            'help' => 'Zero means a year costs twelve months at the monthly rate, which is the honest default until you decide otherwise.',
                        ],
                        'min_gb' => [
                            'label' => 'Smallest purchase (GB)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_MIN_GB', 1),
                            'rules' => ['required', 'integer', 'min:1', 'max:1024'],
                            'config' => 'atutu.cloud.min_gb',
                        ],
                        'max_gb' => [
                            'label' => 'Largest purchase (GB)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_MAX_GB', 100),
                            'rules' => ['required', 'integer', 'min:1', 'max:102400'],
                            'config' => 'atutu.cloud.max_gb',
                        ],
                    ],
                ],
                [
                    'title' => 'When a member is over',
                    'description' => 'Applies the moment an expired window or a lowered allowance leaves someone holding more than their quota.',
                    'fields' => [
                        'over_quota_policy' => [
                            'label' => 'Over-quota policy',
                            'type' => 'select',
                            'default' => (string) env('ATUTU_CLOUD_OVER_QUOTA', 'grace'),
                            'options' => [
                                'lock' => 'Lock — keep every byte, block new writes',
                                'grace' => 'Grace — lock now, trim after the grace window',
                                'trim' => 'Trim — purge bytes over the allowance on the next pass',
                            ],
                            'config' => 'atutu.cloud.over_quota.policy',
                            'help' => 'Nothing is ever purged without the member being told first, except under Trim.',
                        ],
                        'over_quota_grace_days' => [
                            'label' => 'Grace days before trimming',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_OVER_QUOTA_GRACE_DAYS', 30),
                            'rules' => ['required', 'integer', 'min:0', 'max:3650'],
                            'config' => 'atutu.cloud.over_quota.grace_days',
                            'help' => 'Only used by the Grace policy. Counted from the day the member went over.',
                        ],
                        'trim_order' => [
                            'label' => 'Trim order',
                            'type' => 'select',
                            'default' => (string) env('ATUTU_CLOUD_TRIM_ORDER', 'oldest'),
                            'options' => [
                                'oldest' => 'Oldest files first',
                                'newest' => 'Newest files first',
                                'largest' => 'Largest files first',
                            ],
                            'config' => 'atutu.cloud.over_quota.trim_order',
                        ],
                        'protect_favorites' => [
                            'label' => 'Never trim favourited files',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_CLOUD_PROTECT_FAVORITES', true),
                            'config' => 'atutu.cloud.over_quota.protect_favorites',
                            'help' => 'Off means a favourite is a trim candidate like any other file.',
                        ],
                        'enforce_batch' => [
                            'label' => 'Files examined per member per pass',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_ENFORCE_BATCH', 200),
                            'rules' => ['required', 'integer', 'min:1', 'max:5000'],
                            'config' => 'atutu.cloud.over_quota.batch',
                            'help' => 'The enforcement command keeps its runtime with this; a member with more files finishes on a later pass.',
                        ],
                        'trash_days' => [
                            'label' => 'Days a trashed file can be restored',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_TRASH_DAYS', 30),
                            'rules' => ['required', 'integer', 'min:0', 'max:3650'],
                            'config' => 'atutu.cloud.trash_days',
                            'help' => 'Trashed bytes still count against the allowance until this window closes.',
                        ],
                    ],
                ],
                [
                    'title' => 'Counted sources',
                    'description' => 'The locker always counts. Everything else is a switch, and the storage screen names every source it counts and every source it ignores.',
                    'fields' => [
                        'meter_docscan' => [
                            'label' => 'Count DocScan exports',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_CLOUD_METER_DOCSCAN', false),
                            'config' => 'atutu.cloud.meter.docscan',
                        ],
                        'meter_grabit' => [
                            'label' => 'Count GrabIT deliveries',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_CLOUD_METER_GRABIT', false),
                            'config' => 'atutu.cloud.meter.grabit',
                        ],
                        'meter_chat' => [
                            'label' => 'Count chat attachments',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_CLOUD_METER_CHAT', false),
                            'config' => 'atutu.cloud.meter.chat',
                            'help' => 'Members have been accumulating these since launch, so switching it on immediately puts some of them over.',
                        ],
                        'meter_moments' => [
                            'label' => 'Count Moments media',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_CLOUD_METER_MOMENTS', false),
                            'config' => 'atutu.cloud.meter.moments',
                        ],
                        'meter_voice' => [
                            'label' => 'Count voice notes and call recordings',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_CLOUD_METER_VOICE', false),
                            'config' => 'atutu.cloud.meter.voice',
                        ],
                        'meter_ttl' => [
                            'label' => 'Seconds a reading is reused',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_METER_TTL', 300),
                            'rules' => ['required', 'integer', 'min:0', 'max:86400'],
                            'config' => 'atutu.cloud.meter.cache_ttl',
                            'help' => 'Sources outside the locker are counted by scanning tables. Zero re-reads on every request, which is honest but slow.',
                        ],
                    ],
                ],
                [
                    'title' => 'Billing window',
                    'description' => 'How a paid window is sized, renewed, and reminded.',
                    'fields' => [
                        'auto_renew_default' => [
                            'label' => 'Renew automatically by default',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_CLOUD_AUTO_RENEW', true),
                            'config' => 'atutu.cloud.billing.auto_renew_default',
                            'help' => 'A member can still turn it off for their own window.',
                        ],
                        'period_days' => [
                            'label' => 'Days in a monthly window',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_PERIOD_DAYS', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:366'],
                            'config' => 'atutu.cloud.billing.period_days',
                        ],
                        'yearly_period_days' => [
                            'label' => 'Days in a yearly window',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_YEARLY_PERIOD_DAYS', 365),
                            'rules' => ['required', 'integer', 'min:2', 'max:3660'],
                            'config' => 'atutu.cloud.billing.yearly_period_days',
                        ],
                        'renewal_ahead_days' => [
                            'label' => 'Charge this many days before expiry',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_RENEWAL_AHEAD_DAYS', 3),
                            'rules' => ['required', 'integer', 'min:0', 'max:60'],
                            'config' => 'atutu.cloud.billing.renewal_ahead_days',
                        ],
                        'renewal_grace_days' => [
                            'label' => 'Renewal grace days',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_RENEWAL_GRACE_DAYS', 3),
                            'rules' => ['required', 'integer', 'min:0', 'max:90'],
                            'config' => 'atutu.cloud.billing.grace_days',
                            'help' => 'How long a missed wallet charge is retried before the window is declared expired.',
                        ],
                        'max_renewal_failures' => [
                            'label' => 'Failed charges before the window ends',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_MAX_RENEWAL_FAILURES', 3),
                            'rules' => ['required', 'integer', 'min:1', 'max:30'],
                            'config' => 'atutu.cloud.billing.max_renewal_failures',
                        ],
                    ],
                ],
                [
                    'title' => 'Request limits',
                    'description' => 'Bounds on a single request, kept under the web server\'s own limits.',
                    'fields' => [
                        'max_file_bytes' => [
                            'label' => 'Largest single file (bytes)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_MAX_FILE_BYTES', 256 * 1024 * 1024),
                            'rules' => ['required', 'integer', 'min:1024', 'max:21474836470'],
                            'config' => 'atutu.cloud.max_file_bytes',
                        ],
                        'max_files' => [
                            'label' => 'Most files per member',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_MAX_FILES', 20000),
                            'rules' => ['required', 'integer', 'min:1', 'max:1000000'],
                            'config' => 'atutu.cloud.max_files',
                        ],
                        'page_limit' => [
                            'label' => 'Files per page',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_PAGE_LIMIT', 30),
                            'rules' => ['required', 'integer', 'min:1', 'max:100'],
                            'config' => 'atutu.cloud.page_limit',
                        ],
                        'url_minutes' => [
                            'label' => 'Minutes a download link stays valid',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_CLOUD_URL_MINUTES', 20),
                            'rules' => ['required', 'integer', 'min:1', 'max:1440'],
                            'config' => 'atutu.cloud.url_minutes',
                            'help' => 'Every link is minted per member per file, so a long window only widens the time a stolen link works.',
                        ],
                    ],
                ],
            ],
        ],

        'conversations' => [
            'label' => 'Conversations',
            'description' => 'Messaging features, limits and retention policy.',
            'sections' => [
                [
                    'title' => 'Message rules',
                    'description' => 'Limits applied by the messaging API.',
                    'fields' => [
                        'message_max_length' => [
                            'label' => 'Maximum message length',
                            'type' => 'number',
                            'default' => 4096,
                            'rules' => ['required', 'integer', 'min:100', 'max:20000'],
                            'config' => 'atutu.conversations.message_max_length',
                        ],
                        'attachments_enabled' => [
                            'label' => 'Allow attachments',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                        'max_attachment_mb' => [
                            'label' => 'Maximum attachment size (MB)',
                            'type' => 'number',
                            'default' => 25,
                            'rules' => ['required', 'integer', 'min:1', 'max:200'],
                        ],
                        'edit_enabled' => [
                            'label' => 'Message editing',
                            'type' => 'boolean',
                            'default' => false,
                        ],
                        'delete_for_everyone' => [
                            'label' => 'Delete for everyone',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                    ],
                ],
                [
                    'title' => 'Presence and retention',
                    'description' => 'Receipts, typing state and how long message history is kept.',
                    'fields' => [
                        'read_receipts' => [
                            'label' => 'Read receipts',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                        'typing_indicators' => [
                            'label' => 'Typing indicators',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                        'group_chats_enabled' => [
                            'label' => 'Group conversations',
                            'type' => 'boolean',
                            'default' => false,
                        ],
                        'auto_delete' => [
                            'label' => 'Automatically delete old messages',
                            'type' => 'boolean',
                            'default' => false,
                        ],
                        'retention_days' => [
                            'label' => 'Retention period (days)',
                            'type' => 'number',
                            'default' => 0,
                            'rules' => ['required', 'integer', 'min:0', 'max:3650'],
                            'help' => '0 keeps messages forever. Applied by the scheduled cleanup job.',
                        ],
                    ],
                ],
            ],
        ],

        'conversions' => [
            'label' => 'Analytics & conversions',
            'description' => 'Google Analytics, advertising tags and conversion events for the public website.',
            'sections' => [
                [
                    'title' => 'Google Analytics & tags',
                    'description' => 'Third-party tags loaded by the public web app when tracking is enabled.',
                    'fields' => [
                        'tracking_enabled' => [
                            'label' => 'Enable conversion tracking',
                            'type' => 'boolean',
                            'default' => false,
                            'config' => 'atutu.analytics.enabled',
                            'help' => 'Loads Google Analytics and the advertising tags below in the public web app.',
                        ],
                        'ga_measurement_id' => [
                            'label' => 'Google Analytics measurement ID',
                            'type' => 'text',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:40', 'regex:/^G-[A-Z0-9-]+$/i'],
                            'config' => 'atutu.analytics.google_analytics_id',
                            'placeholder' => 'G-XXXXXXXXXX',
                            'help' => 'The GA4 data stream measurement ID from Google Analytics → Admin → Data streams. Leave blank to keep the tag off.',
                        ],
                        'gtm_container_id' => [
                            'label' => 'Google Tag Manager container ID',
                            'type' => 'text',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:40'],
                            'placeholder' => 'GTM-XXXXXXX',
                        ],
                        'meta_pixel_id' => [
                            'label' => 'Meta Pixel ID',
                            'type' => 'text',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:40'],
                        ],
                        'tiktok_pixel_id' => [
                            'label' => 'TikTok Pixel ID',
                            'type' => 'text',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:40'],
                        ],
                        'conversion_currency' => [
                            'label' => 'Reporting currency',
                            'type' => 'select',
                            'default' => 'USD',
                            'options' => [
                                'USD' => 'USD — US Dollar',
                                'ATT' => 'ATT — Atutu',
                                'MMK' => 'MMK — Myanmar Kyat',
                                'THB' => 'THB — Thai Baht',
                                'SGD' => 'SGD — Singapore Dollar',
                                'EUR' => 'EUR — Euro',
                                'GBP' => 'GBP — Pound Sterling',
                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Conversion events',
                    'description' => 'Which product moments count as a conversion.',
                    'fields' => [
                        'track_registration' => [
                            'label' => 'Account registration',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                        'track_first_message' => [
                            'label' => 'First message sent',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                        'track_first_call' => [
                            'label' => 'First call placed',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                        'conversion_event_name' => [
                            'label' => 'Primary event name',
                            'type' => 'text',
                            'default' => 'signup',
                            'rules' => ['nullable', 'string', 'max:60'],
                        ],
                    ],
                ],
            ],
        ],

        'sms' => [
            'label' => 'SMS & OTP',
            'description' => 'Verification codes, SMS gateway credentials and phone normalization.',
            'sections' => [
                [
                    'title' => 'Gateway',
                    'description' => 'Provider used to deliver one-time passwords.',
                    'fields' => [
                        'driver' => [
                            'label' => 'SMS driver',
                            'type' => 'select',
                            'default' => env('SMS_DRIVER', 'log'),
                            'options' => [
                                'log' => 'Log file (development)',
                                'twilio' => 'Twilio',
                                'firebase' => 'Firebase Phone Authentication',
                            ],
                            'config' => 'services.sms.driver',
                            'help' => 'With Firebase, the client SDK sends the SMS and the server verifies the Firebase ID token. Twilio fields are unused.',
                        ],
                        'twilio_sid' => [
                            'label' => 'Twilio account SID',
                            'type' => 'text',
                            'default' => (string) env('TWILIO_ACCOUNT_SID', ''),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'services.sms.twilio.sid',
                        ],
                        'twilio_token' => [
                            'label' => 'Twilio auth token',
                            'type' => 'password',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'services.sms.twilio.token',
                            'help' => 'Stored encrypted. Leave blank to keep the current token.',
                        ],
                        'twilio_from' => [
                            'label' => 'Twilio sender number',
                            'type' => 'text',
                            'default' => (string) env('TWILIO_FROM_NUMBER', ''),
                            'rules' => ['nullable', 'string', 'max:40'],
                            'config' => 'services.sms.twilio.from',
                        ],
                    ],
                ],
                [
                    'title' => 'Firebase Phone Authentication',
                    'description' => 'Web SDK config from Firebase Console → Project settings → Your apps (the Web app, not Android/iOS). Used when the SMS driver is Firebase. Enable the Phone sign-in provider and add the site hostname (IP addresses are not supported) to Authentication → Settings → Authorized domains.',
                    'fields' => [
                        'firebase_api_key' => [
                            'label' => 'API key',
                            'type' => 'text',
                            'default' => (string) env('FIREBASE_API_KEY', ''),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'services.firebase.api_key',
                            'help' => 'Copy apiKey from the Web app firebaseConfig. The key must belong to the same project and be allowed to call Identity Toolkit.',
                        ],
                        'firebase_auth_domain' => [
                            'label' => 'Auth domain',
                            'type' => 'text',
                            'default' => (string) env('FIREBASE_AUTH_DOMAIN', ''),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'services.firebase.auth_domain',
                            'help' => 'Usually <project-id>.firebaseapp.com. Defaults to the project id domain when blank.',
                        ],
                        'firebase_project_id' => [
                            'label' => 'Project ID',
                            'type' => 'text',
                            'default' => (string) env('FIREBASE_PROJECT_ID', ''),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'services.firebase.project_id',
                            'help' => 'Also used to verify ID token signatures server-side (aud/iss checks).',
                        ],
                        'firebase_app_id' => [
                            'label' => 'App ID',
                            'type' => 'text',
                            'default' => (string) env('FIREBASE_APP_ID', ''),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'services.firebase.app_id',
                            'help' => 'Use the Web app ID (1:…:web:…). An Android/iOS app ID is ignored by the web client and causes auth/configuration-not-found.',
                        ],
                        'firebase_messaging_sender_id' => [
                            'label' => 'Messaging sender ID',
                            'type' => 'text',
                            'default' => (string) env('FIREBASE_MESSAGING_SENDER_ID', ''),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'services.firebase.messaging_sender_id',
                        ],
                    ],
                ],
                [
                    'title' => 'Verification codes',
                    'description' => 'Lifetime, throttling and message template for OTP delivery.',
                    'fields' => [
                        'default_country_code' => [
                            'label' => 'Default country code',
                            'type' => 'text',
                            'default' => env('ATUTU_DEFAULT_COUNTRY_CODE', '95'),
                            'rules' => ['required', 'string', 'max:4'],
                            'config' => 'atutu.default_country_code',
                        ],
                        'otp_ttl' => [
                            'label' => 'Code lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_OTP_TTL', 300),
                            'rules' => ['required', 'integer', 'min:60', 'max:3600'],
                            'config' => 'atutu.otp.ttl',
                        ],
                        'otp_resend_cooldown' => [
                            'label' => 'Resend cooldown (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_OTP_RESEND_COOLDOWN', 60),
                            'rules' => ['required', 'integer', 'min:1', 'max:3600'],
                            'config' => 'atutu.otp.resend_cooldown',
                        ],
                        'otp_max_attempts' => [
                            'label' => 'Maximum wrong attempts',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_OTP_MAX_ATTEMPTS', 5),
                            'rules' => ['required', 'integer', 'min:1', 'max:20'],
                            'config' => 'atutu.otp.max_attempts',
                        ],
                        'otp_message' => [
                            'label' => 'SMS template',
                            'type' => 'textarea',
                            'default' => 'Your {app} verification code is {code}. It expires in {minutes} minutes.',
                            'rules' => ['required', 'string', 'max:400'],
                            'config' => 'atutu.otp.message',
                            'help' => 'Available placeholders: {app}, {code}, {minutes}.',
                            'width' => 'full',
                        ],
                    ],
                ],
            ],
        ],

        'notifications' => [
            'label' => 'Notifications',
            'description' => 'Push delivery and notification channels.',
            'sections' => [
                [
                    'title' => 'Push transport',
                    'description' => 'Firebase Cloud Messaging credentials used for device notifications.',
                    'fields' => [
                        'push_driver' => [
                            'label' => 'Push driver',
                            'type' => 'select',
                            'default' => env('PUSH_DRIVER', 'log'),
                            'options' => [
                                'log' => 'Log file (development)',
                                'fcm' => 'Firebase Cloud Messaging',
                            ],
                            'config' => 'services.push.driver',
                        ],
                        'fcm_credentials_path' => [
                            'label' => 'Firebase credentials path',
                            'type' => 'text',
                            'default' => (string) env('FCM_CREDENTIALS_PATH', ''),
                            'rules' => ['nullable', 'string', 'max:500'],
                            'config' => 'services.push.fcm.credentials_path',
                            'help' => 'Absolute path to a service-account JSON file on the server.',
                        ],
                        'fcm_credentials_json' => [
                            'label' => 'Firebase credentials JSON',
                            'type' => 'textarea',
                            'default' => '',
                            'rules' => ['nullable', 'string', 'max:20000'],
                            'config' => 'services.push.fcm.credentials_json',
                            'help' => 'Stored encrypted. Takes precedence over the credentials path.',
                            'width' => 'full',
                            'secret' => true,
                        ],
                    ],
                ],
                [
                    'title' => 'Channels',
                    'description' => 'Which events produce notifications.',
                    'fields' => [
                        'message_push_enabled' => [
                            'label' => 'Message notifications',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                        'call_push_enabled' => [
                            'label' => 'Incoming call notifications',
                            'type' => 'boolean',
                            'default' => true,
                        ],
                        'email_notifications_enabled' => [
                            'label' => 'Email notifications',
                            'type' => 'boolean',
                            'default' => false,
                        ],
                        'sms_notifications_enabled' => [
                            'label' => 'SMS notifications',
                            'type' => 'boolean',
                            'default' => false,
                        ],
                        'feed_limit' => [
                            'label' => 'Notification feed size',
                            'type' => 'number',
                            'default' => 30,
                            'rules' => ['required', 'integer', 'min:1', 'max:200'],
                            'config' => 'atutu.notifications.feed_limit',
                        ],
                    ],
                ],
            ],
        ],

        'security' => [
            'label' => 'Security',
            'description' => 'Transport, session and rate-limit policies.',
            'sections' => [
                [
                    'title' => 'Access and sessions',
                    'description' => 'Protect the API and control account creation.',
                    'fields' => [
                        'force_https' => [
                            'label' => 'Force HTTPS',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_FORCE_HTTPS', false),
                            'config' => 'atutu.security.force_https',
                            'help' => 'Redirect plain HTTP requests. Enable only behind TLS termination.',
                        ],
                        'registration_enabled' => [
                            'label' => 'Allow new registrations',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'atutu.security.registration_enabled',
                            'help' => 'When disabled, only existing phone numbers can request a code.',
                        ],
                        'session_lifetime' => [
                            'label' => 'Session lifetime (minutes)',
                            'type' => 'number',
                            'default' => 120,
                            'rules' => ['required', 'integer', 'min:5', 'max:43200'],
                            'config' => 'session.lifetime',
                        ],
                        'token_expiration_minutes' => [
                            'label' => 'API token lifetime (minutes)',
                            'type' => 'number',
                            'default' => (int) env('SANCTUM_TOKEN_EXPIRATION', 43200),
                            'rules' => ['required', 'integer', 'min:0', 'max:525600'],
                            'config' => 'sanctum.expiration',
                            'help' => '0 means tokens never expire.',
                        ],
                        'admin_login_attempts' => [
                            'label' => 'Admin login attempts per minute',
                            'type' => 'number',
                            'default' => 5,
                            'rules' => ['required', 'integer', 'min:1', 'max:60'],
                            'config' => 'atutu.security.admin_login_attempts',
                        ],
                        'cors_allowed_origins' => [
                            'label' => 'Allowed browser origins',
                            'type' => 'list',
                            'default' => array_values(array_filter(array_map(
                                'trim',
                                explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')),
                            ))),
                            'help' => 'One origin per line, for example https://app.atutu.com.',
                            'config' => 'cors.allowed_origins',
                            'width' => 'full',
                        ],
                    ],
                ],
                [
                    'title' => 'Rate limits',
                    'description' => 'Per-minute request budgets enforced by the API.',
                    'fields' => [
                        'api_rate_limit' => [
                            'label' => 'Authenticated API requests per minute',
                            'type' => 'number',
                            'default' => 240,
                            'rules' => ['required', 'integer', 'min:10', 'max:10000'],
                            'config' => 'atutu.limits.user_api',
                        ],
                        'message_rate_limit' => [
                            'label' => 'Messages per minute',
                            'type' => 'number',
                            'default' => 60,
                            'rules' => ['required', 'integer', 'min:1', 'max:1000'],
                            'config' => 'atutu.limits.messages',
                        ],
                        'otp_rate_limit' => [
                            'label' => 'OTP requests per minute',
                            'type' => 'number',
                            'default' => 5,
                            'rules' => ['required', 'integer', 'min:1', 'max:100'],
                            'config' => 'atutu.limits.otp_request',
                        ],
                    ],
                ],
            ],
        ],

        'integrations' => [
            'label' => 'Integrations',
            'description' => 'Webhooks, realtime connection details and the AI provider.',
            'sections' => [
                [
                    'title' => 'Webhooks',
                    'description' => 'Send signed events to external services.',
                    'fields' => [
                        'webhook_endpoints' => [
                            'label' => 'Endpoints (JSON)',
                            'type' => 'json',
                            'default' => json_decode((string) env('WEBHOOK_ENDPOINTS', '[]'), true) ?: [],
                            'rules' => ['nullable', 'string', 'json'],
                            'config' => 'services.webhooks.endpoints',
                            'help' => 'Array of objects with url, secret and optional events, for example [{"url":"https://example.com/hook","secret":"…","events":["message.created"]}].',
                            'width' => 'full',
                        ],
                    ],
                ],
                [
                    'title' => 'Realtime',
                    'description' => 'Connection details shared with clients. The Reverb server still reads these from the environment.',
                    'fields' => [
                        'reverb_app_key' => [
                            'label' => 'Reverb app key',
                            'type' => 'text',
                            'default' => (string) env('REVERB_APP_KEY', ''),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'broadcasting.connections.reverb.key',
                        ],
                        'reverb_host' => [
                            'label' => 'Reverb host',
                            'type' => 'text',
                            'default' => (string) env('REVERB_HOST', '127.0.0.1'),
                            'rules' => ['nullable', 'string', 'max:255'],
                            'config' => 'broadcasting.connections.reverb.options.host',
                        ],
                        'reverb_port' => [
                            'label' => 'Reverb port',
                            'type' => 'number',
                            'default' => (int) env('REVERB_PORT', 8080),
                            'rules' => ['nullable', 'integer', 'min:1', 'max:65535'],
                            'config' => 'broadcasting.connections.reverb.options.port',
                        ],
                        'reverb_scheme' => [
                            'label' => 'Reverb scheme',
                            'type' => 'select',
                            'default' => (string) env('REVERB_SCHEME', 'http'),
                            'options' => [
                                'http' => 'http',
                                'https' => 'https',
                            ],
                            'config' => 'broadcasting.connections.reverb.options.scheme',
                        ],
                    ],
                ],
                [
                    'title' => 'Client API',
                    'description' => 'Endpoint mobile and web clients use to reach the API.',
                    'fields' => [
                        'api_url' => [
                            'label' => 'API URL',
                            'type' => 'url',
                            'default' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api',
                            'rules' => ['nullable', 'url', 'max:255'],
                            'config' => 'atutu.api.url',
                            'help' => 'Generated from the current network address and saved on first open. Change it only when clients reach the API through another host.',
                            'width' => 'full',
                        ],
                    ],
                ],
                [
                    'title' => 'AI provider',
                    'description' => 'One provider answers for the whole platform. Keys and models are set per provider below and stay saved when you switch.',
                    'fields' => [
                        'ai_driver' => [
                            'label' => 'AI provider',
                            'type' => 'select',
                            'default' => (string) env('AI_DRIVER', 'gemini'),
                            'options' => AiProviders::options(),
                            'config' => 'services.ai.driver',
                        ],
                    ],
                ],
                ...$aiProviderSections,
                [
                    'title' => 'AI layout automation',
                    'description' => 'Scheduled passes ask the active provider for business page, theme and cinema seating layouts.',
                    'fields' => [
                        'ai_layout_enabled' => [
                            'label' => 'AI layout automation',
                            'type' => 'boolean',
                            'default' => filter_var(env('ATUTU_AI_LAYOUT_ENABLED', false), FILTER_VALIDATE_BOOL),
                            'help' => 'Let the scheduler ask the provider for business page, theme and cinema seating layouts.',
                            'config' => 'atutu.ai_layout.enabled',
                        ],
                        'ai_layout_apply' => [
                            'label' => 'Apply layouts automatically',
                            'type' => 'boolean',
                            'default' => filter_var(env('ATUTU_AI_LAYOUT_APPLY', false), FILTER_VALIDATE_BOOL),
                            'help' => 'Off stores suggestions only. On writes them onto the record, never over an existing layout.',
                            'config' => 'atutu.ai_layout.apply',
                        ],
                        'ai_layout_auto_queue' => [
                            'label' => 'Queue subjects automatically',
                            'type' => 'boolean',
                            'default' => filter_var(env('ATUTU_AI_LAYOUT_AUTO_QUEUE', false), FILTER_VALIDATE_BOOL),
                            'help' => 'Each run looks for featured businesses and upcoming showtimes that still have no layout.',
                            'config' => 'atutu.ai_layout.auto_queue',
                        ],
                        'ai_layout_max_per_run' => [
                            'label' => 'Maximum AI calls per run',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_AI_LAYOUT_MAX_PER_RUN', 6),
                            'rules' => ['required', 'integer', 'min:0', 'max:50'],
                            'config' => 'atutu.ai_layout.max_per_run',
                        ],
                    ],
                ],
            ],
        ],

        'weather' => [
            'label' => 'Natural disasters & alerts',
            'description' => 'Hazard feeds, forecast provider behaviour, sample fallback and alert thresholds.',
            'sections' => [
                [
                    'title' => 'Forecast service',
                    'description' => 'Open-Meteo is queried directly; these values control caching and failure behaviour.',
                    'fields' => [
                        'sample_fallback' => [
                            'label' => 'Use a sample forecast when the provider fails',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_WEATHER_SAMPLE_FALLBACK', true),
                            'config' => 'weather.sample_fallback',
                            'help' => 'When disabled, the weather endpoint answers 503 instead of a labelled sample forecast.',
                        ],
                        'default_city' => [
                            'label' => 'Default city',
                            'type' => 'select',
                            'default' => (string) env('ATUTU_WEATHER_DEFAULT_CITY', 'yangon'),
                            'options' => [
                                'yangon' => 'Yangon',
                                'mandalay' => 'Mandalay',
                                'naypyidaw' => 'Naypyidaw',
                                'mawlamyine' => 'Mawlamyine',
                                'taunggyi' => 'Taunggyi',
                                'sittwe' => 'Sittwe',
                                'myitkyina' => 'Myitkyina',
                                'dawei' => 'Dawei',
                            ],
                            'config' => 'weather.default_city',
                        ],
                        'cache_ttl' => [
                            'label' => 'Forecast cache lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WEATHER_CACHE_TTL', 900),
                            'rules' => ['required', 'integer', 'min:60', 'max:86400'],
                            'config' => 'weather.cache_ttl',
                        ],
                        'sample_ttl' => [
                            'label' => 'Sample forecast cache lifetime (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WEATHER_SAMPLE_TTL', 60),
                            'rules' => ['required', 'integer', 'min:15', 'max:3600'],
                            'config' => 'weather.sample_ttl',
                        ],
                        'timeout' => [
                            'label' => 'Provider timeout (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WEATHER_TIMEOUT', 8),
                            'rules' => ['required', 'integer', 'min:2', 'max:30'],
                            'config' => 'weather.timeout',
                        ],
                    ],
                ],
                [
                    'title' => 'Alert thresholds',
                    'description' => 'Forecast-derived in-app alerts. These are not official government warnings.',
                    'fields' => [
                        'heavy_rain_mm' => [
                            'label' => 'Heavy rain (mm)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_WEATHER_HEAVY_RAIN_MM', 50),
                            'rules' => ['required', 'numeric', 'min:0', 'max:500'],
                            'config' => 'weather.thresholds.heavy_rain_mm',
                        ],
                        'short_rain_mm' => [
                            'label' => 'Short heavy rain (mm)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_WEATHER_SHORT_RAIN_MM', 25),
                            'rules' => ['required', 'numeric', 'min:0', 'max:500'],
                            'config' => 'weather.thresholds.short_rain_mm',
                        ],
                        'strong_wind_kmh' => [
                            'label' => 'Strong wind (km/h)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_WEATHER_WIND_KMH', 40),
                            'rules' => ['required', 'numeric', 'min:0', 'max:300'],
                            'config' => 'weather.thresholds.strong_wind_kmh',
                        ],
                        'heat_c' => [
                            'label' => 'Extreme heat (°C)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_WEATHER_HEAT_C', 38),
                            'rules' => ['required', 'numeric', 'min:0', 'max:60'],
                            'config' => 'weather.thresholds.heat_c',
                        ],
                        'flood_3day_mm' => [
                            'label' => 'Flood risk, 3-day rain (mm)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_WEATHER_FLOOD_MM', 100),
                            'rules' => ['required', 'numeric', 'min:0', 'max:1000'],
                            'config' => 'weather.thresholds.flood_3day_mm',
                        ],
                        'cold_c' => [
                            'label' => 'Cold snap (°C)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_WEATHER_COLD_C', 12),
                            'rules' => ['required', 'numeric', 'min:-30', 'max:40'],
                            'config' => 'weather.thresholds.cold_c',
                            'help' => 'A night at or below this raises a cold-weather alert for the Shan plateau and central dry zone.',
                        ],
                        'thunderstorm_probability' => [
                            'label' => 'Thunderstorm chance (%)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_WEATHER_STORM_CHANCE', 70),
                            'rules' => ['required', 'integer', 'min:0', 'max:100'],
                            'config' => 'weather.thresholds.thunderstorm_probability',
                        ],
                        'cyclone_kmh' => [
                            'label' => 'Cyclone-force wind (km/h)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_WEATHER_CYCLONE_KMH', 119),
                            'rules' => ['required', 'numeric', 'min:0', 'max:400'],
                            'config' => 'weather.thresholds.cyclone_kmh',
                            'help' => 'Sustained wind at or above this is reported as cyclone force rather than a gale.',
                        ],
                        'storm_watch_kmh' => [
                            'label' => 'Severe gale watch (km/h)',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_WEATHER_STORM_WATCH_KMH', 63),
                            'rules' => ['required', 'numeric', 'min:0', 'max:400'],
                            'config' => 'weather.thresholds.storm_watch_kmh',
                        ],
                    ],
                ],
                [
                    'title' => 'Disaster feeds',
                    'description' => 'Each source fails on its own: switching one off only drops the alerts it can raise, and the response reports the feed as disabled.',
                    'fields' => [
                        'hazards_enabled' => [
                            'label' => 'Multi-hazard alerts',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HAZARDS_ENABLED', true),
                            'config' => 'weather.hazards.enabled',
                            'help' => 'Earthquakes, tsunami flags, air quality, river surges and operator bulletins. Forecast-derived rain, wind, heat and cold alerts stay on either way.',
                        ],
                        'hazard_max_alerts' => [
                            'label' => 'Alerts per report',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HAZARDS_MAX_ALERTS', 12),
                            'rules' => ['required', 'integer', 'min:1', 'max:50'],
                            'config' => 'weather.hazards.max_alerts',
                            'help' => 'Most severe first; the rest are left out of the response.',
                        ],
                        'earthquake_enabled' => [
                            'label' => 'USGS earthquake feed',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HAZARDS_QUAKE_ENABLED', true),
                            'config' => 'weather.hazards.earthquake.enabled',
                        ],
                        'earthquake_min_magnitude' => [
                            'label' => 'Earthquake alert magnitude',
                            'type' => 'decimal',
                            'default' => (float) env('ATUTU_HAZARDS_QUAKE_MAG', 4.5),
                            'rules' => ['required', 'numeric', 'min:2', 'max:9.5'],
                            'config' => 'weather.hazards.earthquake.min_magnitude',
                        ],
                        'air_quality_enabled' => [
                            'label' => 'Air quality feed',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HAZARDS_AIR_ENABLED', true),
                            'config' => 'weather.hazards.air_quality.enabled',
                        ],
                        'river_enabled' => [
                            'label' => 'River surge feed',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HAZARDS_RIVER_ENABLED', true),
                            'config' => 'weather.hazards.river.enabled',
                        ],
                        'landslide_enabled' => [
                            'label' => 'Derived landslide risk',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HAZARDS_LANDSLIDE_ENABLED', true),
                            'config' => 'weather.hazards.landslide.enabled',
                            'help' => 'Estimated from the terrain relief around each area plus the rain arriving over three days. Flat districts never alert.',
                        ],
                        'bulletins_enabled' => [
                            'label' => 'Operator bulletins',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HAZARDS_BULLETINS_ENABLED', true),
                            'config' => 'weather.hazards.bulletins.enabled',
                            'help' => 'Volcano, dam and official warnings published by staff, since no public feed covers them for Myanmar.',
                        ],
                    ],
                ],
            ],
        ],

        'harvest' => [
            'label' => 'Internet harvest',
            'description' => 'What the platform may read for itself, how often, and what still needs an approval.',
            'sections' => [
                [
                    'title' => 'Collecting',
                    'description' => 'Switching collection off leaves the approval queue open — what was already offered can still be decided.',
                    'fields' => [
                        'harvesting_enabled' => [
                            'label' => 'Let sources be fetched',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HARVEST_RUN', true),
                            'config' => 'harvest.harvesting_enabled',
                            'help' => 'The scheduler and the Run-now button both obey this. Approvals keep working either way.',
                        ],
                        'max_items_per_run' => [
                            'label' => 'Rows one source may queue per run',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_MAX_ITEMS', 120),
                            'rules' => ['required', 'integer', 'min:1', 'max:500'],
                            'config' => 'harvest.max_items_per_run',
                            'help' => 'Each source also names its own smaller number; the lower of the two is used.',
                        ],
                        'history_days' => [
                            'label' => 'Keep decided proposals for (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_HISTORY_DAYS', 120),
                            'rules' => ['required', 'integer', 'min:7', 'max:730'],
                            'config' => 'harvest.history_days',
                            'help' => 'Only rows that were never written are pruned; approved and rejected ones stay because the audit log points at them.',
                        ],
                    ],
                ],
                [
                    'title' => 'Requests',
                    'description' => 'Nothing is fetched from a host that is not named here, and never over plain http.',
                    'fields' => [
                        'hosts' => [
                            'label' => 'Allowed hosts',
                            'type' => 'list',
                            'default' => [
                                'overpass-api.de',
                                'api.openstreetmap.org',
                                'commons.wikimedia.org',
                                'en.wiktionary.org',
                                'upload.wikimedia.org',
                            ],
                            'config' => 'harvest.hosts',
                            'help' => 'One host per line, no scheme. A source may add its own hosts, but only these are trusted by default.',
                            'width' => 'full',
                        ],
                        'proxy' => [
                            'label' => 'Outbound proxy',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_HARVEST_PROXY', ''),
                            'rules' => ['nullable', 'string', 'max:200'],
                            'config' => 'harvest.proxy',
                            'help' => 'For feeds unreachable from this region, e.g. http://127.0.0.1:8075. Leave blank to connect directly.',
                        ],
                        'user_agent' => [
                            'label' => 'User agent',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_HARVEST_USER_AGENT', 'AtutuBot/1.0 (+https://atutu.app)'),
                            'rules' => ['required', 'string', 'max:160'],
                            'config' => 'harvest.user_agent',
                            'help' => 'A feed owner should be able to tell who is calling and how to object.',
                        ],
                        'timeout_seconds' => [
                            'label' => 'Request timeout (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_TIMEOUT', 20),
                            'rules' => ['required', 'integer', 'min:1', 'max:120'],
                            'config' => 'harvest.timeout_seconds',
                        ],
                        'max_response_bytes' => [
                            'label' => 'Largest response to accept (bytes)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_MAX_BYTES', 3145728),
                            'rules' => ['required', 'integer', 'min:65536', 'max:33554432'],
                            'config' => 'harvest.max_response_bytes',
                            'help' => 'Harvest reads feeds and pages, not archives. A bigger response is refused, not buffered.',
                        ],
                    ],
                ],
                [
                    'title' => 'Shaping with the assistant',
                    'description' => 'Web grounding is a fetch; the assistant only gives what it fetched a shape — a Myanmar gloss, a category, a date. Without it a row still queues, just with lower confidence.',
                    'fields' => [
                        'ai_enabled' => [
                            'label' => 'Use the AI driver to shape rows',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_HARVEST_AI', true),
                            'config' => 'harvest.ai.enabled',
                        ],
                        'ai_max_calls_per_run' => [
                            'label' => 'Assistant calls per run',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_AI_CALLS', 40),
                            'rules' => ['required', 'integer', 'min:0', 'max:500'],
                            'config' => 'harvest.ai.max_calls_per_run',
                            'help' => 'Shaping costs a call per row, so a run spends a fixed budget and the rest queue as the feed stated them.',
                        ],
                        'ai_max_prompt_chars' => [
                            'label' => 'Largest prompt (characters)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_AI_MAX_CHARS', 24000),
                            'rules' => ['required', 'integer', 'min:2000', 'max:200000'],
                            'config' => 'harvest.ai.max_prompt_chars',
                        ],
                    ],
                ],
                [
                    'title' => 'Video and ownership',
                    'description' => 'Shorts are the only target that copies bytes, because the clip has to be served by Atutu.',
                    'fields' => [
                        'media_max_bytes' => [
                            'label' => 'Largest clip to copy (bytes)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_MEDIA_MAX_BYTES', 26214400),
                            'rules' => ['required', 'integer', 'min:1048576', 'max:268435456'],
                            'config' => 'harvest.media.max_bytes',
                            'help' => 'A file bigger than this is never queued, so no source can fill the disk.',
                        ],
                        'media_disk' => [
                            'label' => 'Disk clips are stored on',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_HARVEST_MEDIA_DISK', 'local'),
                            'rules' => ['required', 'string', 'max:40'],
                            'config' => 'harvest.media.disk',
                        ],
                        'curator_user_id' => [
                            'label' => 'Member id that owns harvested clips',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_CURATOR_USER_ID', 0),
                            'rules' => ['required', 'integer', 'min:0', 'max:100000000'],
                            'config' => 'harvest.curator_user_id',
                            'help' => 'Clip ownership cannot be null, so a harvested clip is filed under a named curator. Zero blocks clip publishing until one is set.',
                        ],
                    ],
                ],
                [
                    'title' => 'Which catalogues may be filled',
                    'description' => 'A closed target hides its queue tab and refuses new sources; the rest of the harvest keeps running.',
                    'fields' => [
                        'businesses_enabled' => [
                            'label' => 'Businesses',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'harvest.targets.businesses.enabled',
                        ],
                        'bus_routes_enabled' => [
                            'label' => 'Bus Guide',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'harvest.targets.bus_routes.enabled',
                        ],
                        'events_enabled' => [
                            'label' => 'Events',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'harvest.targets.events.enabled',
                        ],
                        'dictionary_enabled' => [
                            'label' => 'Dictionary',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'harvest.targets.dictionary.enabled',
                        ],
                        'market_prices_enabled' => [
                            'label' => 'Market prices',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'harvest.targets.market_prices.enabled',
                        ],
                        'live_enabled' => [
                            'label' => 'Live sports',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'harvest.targets.live.enabled',
                        ],
                        'shorts_enabled' => [
                            'label' => 'Shorts',
                            'type' => 'boolean',
                            'default' => true,
                            'config' => 'harvest.targets.shorts.enabled',
                        ],
                        'events_max_days_ahead' => [
                            'label' => 'How far ahead an event may be dated (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_EVENTS_MAX_DAYS', 240),
                            'rules' => ['required', 'integer', 'min:7', 'max:1000'],
                            'config' => 'harvest.targets.events.max_days_ahead',
                        ],
                        'live_max_days_ahead' => [
                            'label' => 'How far ahead a fixture may be dated (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_LIVE_MAX_DAYS', 21),
                            'rules' => ['required', 'integer', 'min:1', 'max:180'],
                            'config' => 'harvest.targets.live.max_days_ahead',
                        ],
                        'prices_max_age_days' => [
                            'label' => 'Oldest price worth showing (days)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_HARVEST_PRICES_MAX_AGE_DAYS', 45),
                            'rules' => ['required', 'integer', 'min:1', 'max:365'],
                            'config' => 'harvest.targets.market_prices.max_age_days',
                            'help' => 'A quote older than this is dated today or not queued at all — prices move faster than anything else here.',
                        ],
                    ],
                ],
            ],
        ],

        'grabit' => [
            'label' => 'GrabIT',
            'description' => 'What the paste box may open, how much one file is allowed to cost, and how long a copy is kept.',
            'sections' => [
                [
                    'title' => 'Switches',
                    'description' => 'Switching GrabIT off hides the tile and answers every member endpoint with a 404. Copies already stored stay on the disk until their retention runs out.',
                    'fields' => [
                        'enabled' => [
                            'label' => 'Let members grab links',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_GRABIT_ENABLED', true),
                            'config' => 'grabit.enabled',
                        ],
                        'search_enabled' => [
                            'label' => 'In-app search',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_GRABIT_SEARCH', true),
                            'config' => 'grabit.sources.search',
                            'help' => 'Search reads one public results page. With it off, members still paste a link and grab it.',
                        ],
                        'allow_private_hosts' => [
                            'label' => 'Allow hosts inside a private network',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_GRABIT_ALLOW_PRIVATE_HOSTS', false),
                            'config' => 'grabit.allow_private_hosts',
                            'help' => 'Leave this off. With it on, a pasted address can make the server read its own internal services.',
                        ],
                    ],
                ],
                [
                    'title' => 'Which sites may be opened',
                    'description' => 'A closed source refuses before it touches the network, so a member is told the site is switched off rather than watching a job fail. Links that point straight at a file still work through Direct.',
                    'fields' => [
                        'youtube_enabled' => [
                            'label' => 'YouTube',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_GRABIT_YOUTUBE', true),
                            'config' => 'grabit.sources.youtube',
                        ],
                        'tiktok_enabled' => [
                            'label' => 'TikTok',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_GRABIT_TIKTOK', true),
                            'config' => 'grabit.sources.tiktok',
                        ],
                        'facebook_enabled' => [
                            'label' => 'Facebook',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_GRABIT_FACEBOOK', true),
                            'config' => 'grabit.sources.facebook',
                        ],
                        'x_enabled' => [
                            'label' => 'X',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_GRABIT_X', true),
                            'config' => 'grabit.sources.x',
                        ],
                        'blocked_hosts' => [
                            'label' => 'Never open these hosts',
                            'type' => 'list',
                            'default' => [],
                            'config' => 'grabit.blocked_hosts',
                            'help' => 'One host per line, no scheme. A paste naming one of these is refused before any request is made.',
                            'width' => 'full',
                        ],
                        'proxy' => [
                            'label' => 'Outbound proxy',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_GRABIT_PROXY', env('ATUTU_HARVEST_PROXY', '')),
                            'rules' => ['nullable', 'string', 'max:200'],
                            'config' => 'grabit.proxy',
                            'help' => 'For sites unreachable from this region, e.g. http://127.0.0.1:8075. Blank means connect directly.',
                        ],
                    ],
                ],
                [
                    'title' => 'What one file may cost',
                    'description' => 'These are the walls the engine cannot be asked past, whatever a member has chosen in their own settings.',
                    'fields' => [
                        'max_file_bytes' => [
                            'label' => 'Largest file to save (bytes)',
                            'type' => 'number',
                            'default' => max(1048576, (int) env('ATUTU_GRABIT_MAX_FILE_MB', 512) * 1048576),
                            'rules' => ['required', 'integer', 'min:1048576', 'max:8589934592'],
                            'config' => 'grabit.limits.max_file_bytes',
                            'help' => '536870912 is 512 MB. A link that declares more than this is turned down at the head, before any bytes move.',
                        ],
                        'active_jobs' => [
                            'label' => 'Downloads one member may have running',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_ACTIVE_JOBS', 3),
                            'rules' => ['required', 'integer', 'min:1', 'max:6'],
                            'config' => 'grabit.quota.active_jobs',
                        ],
                        'daily_jobs' => [
                            'label' => 'Downloads per member per day (0 is unlimited)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_DAILY_JOBS', 60),
                            'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                            'config' => 'grabit.quota.daily_jobs',
                        ],
                        'monthly_bytes' => [
                            'label' => 'Bytes per member per month (0 is unlimited)',
                            'type' => 'number',
                            'default' => max(0, (int) env('ATUTU_GRABIT_MONTHLY_GB', 20) * 1073741824),
                            'rules' => ['required', 'integer', 'min:0', 'max:10995116277760'],
                            'config' => 'grabit.quota.monthly_bytes',
                            'help' => '1073741824 is 1 GB. The count is what the engine pulled, not what the member kept.',
                        ],
                        'max_slices' => [
                            'label' => 'Most parts one file may be split into',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_MAX_SLICES', 12),
                            'rules' => ['required', 'integer', 'min:1', 'max:16'],
                            'config' => 'grabit.parallel.max_slices',
                            'help' => 'A member asks for a number; this is the highest ask that is honoured.',
                        ],
                    ],
                ],
                [
                    'title' => 'The pump',
                    'description' => 'One pump pass pulls a bounded slice of each file, then yields. Smaller passes mean a member sees progress and a cancel takes effect sooner; more passes mean a big file finishes in fewer wakes.',
                    'fields' => [
                        'pump_seconds' => [
                            'label' => 'Longest one pass may run (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_PUMP_SECONDS', 8),
                            'rules' => ['required', 'integer', 'min:2', 'max:120'],
                            'config' => 'grabit.limits.pump_seconds',
                        ],
                        'pump_bytes' => [
                            'label' => 'Most bytes one pass may write',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_PUMP_BYTES', 8388608),
                            'rules' => ['required', 'integer', 'min:262144', 'max:268435456'],
                            'config' => 'grabit.limits.pump_bytes',
                        ],
                        'max_attempts' => [
                            'label' => 'Attempts before a file is marked failed',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_MAX_ATTEMPTS', 4),
                            'rules' => ['required', 'integer', 'min:1', 'max:20'],
                            'config' => 'grabit.limits.max_attempts',
                        ],
                        'retry_backoff_seconds' => [
                            'label' => 'Wait between attempts (seconds)',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_RETRY_BACKOFF', 30),
                            'rules' => ['required', 'integer', 'min:5', 'max:3600'],
                            'config' => 'grabit.limits.retry_backoff_seconds',
                            'help' => 'The wait grows with each attempt. Hammering a host that is already refusing you is how the whole server gets rate limited.',
                        ],
                        'stale_grab_seconds' => [
                            'label' => 'Seconds without a heartbeat before a download is considered stuck',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_STALE_SECONDS', 900),
                            'rules' => ['required', 'integer', 'min:120', 'max:86400'],
                            'config' => 'grabit.stale_grab_seconds',
                        ],
                    ],
                ],
                [
                    'title' => 'Stored copies',
                    'description' => 'A grab is a temporary copy, not a locker. The sweep deletes what retention has passed and what nobody ever finished.',
                    'fields' => [
                        'retention_days' => [
                            'label' => 'Days a finished file is kept',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_GRABIT_RETENTION_DAYS', 7),
                            'rules' => ['required', 'integer', 'min:1', 'max:90'],
                            'config' => 'grabit.retention_days',
                        ],
                        'disk' => [
                            'label' => 'Disk copies are stored on',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_GRABIT_DISK', env('FILESYSTEM_DISK', 'local')),
                            'rules' => ['required', 'string', 'max:40'],
                            'config' => 'grabit.disk',
                            'help' => 'Must be a private disk. A member file on a public disk can be read by anybody who guesses the name.',
                        ],
                    ],
                ],
            ],
        ],

        'meetup' => [
            'label' => 'Meetup',
            'description' => 'Interest groups, the events they schedule, and what a member may post on their wall.',
            'sections' => [
                [
                    'title' => 'Switches',
                    'description' => 'Switching Meetup off hides the tile and answers every member endpoint with a 404. Groups, their rosters and past events stay on the database untouched, so a group that was mid-week is exactly where it was when the vertical comes back on.',
                    'fields' => [
                        'enabled' => [
                            'label' => 'Let members join groups',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_MEETUP_ENABLED', true),
                            'config' => 'atutu.meetup.enabled',
                        ],
                        'members_may_schedule' => [
                            'label' => 'Any member may schedule an event',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_MEETUP_MEMBERS_MAY_SCHEDULE', true),
                            'config' => 'atutu.meetup.members_may_schedule',
                            'help' => 'With this off only the owner and organisers can put a gathering on the calendar. A running club usually wants it on; a venue with a ticket desk wants it off.',
                        ],
                    ],
                ],
                [
                    'title' => 'What a wall holds',
                    'description' => 'Posts and photos are member content, so the caps are stated here rather than buried in a controller. A photo goes on the disk named below, which is the same disk the lost-and-found and marketplace photos use.',
                    'fields' => [
                        'max_post_length' => [
                            'label' => 'Longest post, in characters',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MEETUP_MAX_POST_LENGTH', 4000),
                            'rules' => ['required', 'integer', 'min:200', 'max:20000'],
                            'config' => 'atutu.meetup.max_post_length',
                        ],
                        'max_photo_kb' => [
                            'label' => 'Largest photo, in kilobytes',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MEETUP_MAX_PHOTO_KB', 8192),
                            'rules' => ['required', 'integer', 'min:256', 'max:20480'],
                            'config' => 'atutu.meetup.max_photo_kb',
                        ],
                        'photo_disk' => [
                            'label' => 'Photos are stored on',
                            'type' => 'text',
                            'default' => (string) env('ATUTU_MEETUP_PHOTO_DISK', 'public'),
                            'rules' => ['required', 'string', 'max:40'],
                            'config' => 'atutu.meetup.photo_disk',
                            'help' => 'A group cover and its wall photos are public by intent, which is why the default is the public disk. Point it at a private disk only if this box serves no public URL for it.',
                        ],
                    ],
                ],
                [
                    'title' => 'Discovery',
                    'description' => 'The feed answers "what is happening near me", so these are the defaults a member gets before they move the map or widen a radius.',
                    'fields' => [
                        'discover_radius_km' => [
                            'label' => 'Default radius, in kilometres',
                            'type' => 'number',
                            'default' => (float) env('ATUTU_MEETUP_DISCOVER_RADIUS_KM', 30),
                            'rules' => ['required', 'numeric', 'min:1', 'max:200'],
                            'config' => 'atutu.meetup.discover_radius_km',
                        ],
                        'feed_limit' => [
                            'label' => 'Events on the opening screen',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MEETUP_FEED_LIMIT', 12),
                            'rules' => ['required', 'integer', 'min:3', 'max:50'],
                            'config' => 'atutu.meetup.feed_limit',
                        ],
                        'schedule_backfill_hours' => [
                            'label' => 'Hours an event may be backdated',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_MEETUP_BACKFILL_HOURS', 24),
                            'rules' => ['required', 'integer', 'min:0', 'max:720'],
                            'config' => 'atutu.meetup.schedule_backfill_hours',
                            'help' => 'An organiser who forgot to post the run they led yesterday needs to record it. Anything further back is history the group should not be rewriting.',
                        ],
                    ],
                ],
            ],
        ],
        'vpn' => [
            'label' => 'VPN',
            'description' => 'How many Shadowsocks servers a member may keep, and how much of a tunnel they may carve up.',
            'sections' => [
                [
                    'title' => 'Switches',
                    'description' => 'Switching VPN off answers every member endpoint with a 404 and hides the tile. The profiles a member saved stay encrypted on the database, so the vertical comes back with the library intact.',
                    'fields' => [
                        'enabled' => [
                            'label' => 'Let members keep their own servers',
                            'type' => 'boolean',
                            'default' => (bool) env('ATUTU_VPN_ENABLED', true),
                            'config' => 'atutu.vpn.enabled',
                            'help' => 'Atutu only stores the links its members bring and the tunnel shape they want on each. It is not an exit node and never connects to a server on anyone\'s behalf.',
                        ],
                    ],
                ],
                [
                    'title' => 'Limits',
                    'description' => 'The ceilings a member\'s own screens read back from `GET /vpn/servers`, so a form states the limit it is going to refuse at rather than discovering it on save.',
                    'fields' => [
                        'max_servers' => [
                            'label' => 'Servers per member',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_VPN_MAX_SERVERS', 24),
                            'rules' => ['required', 'integer', 'min:1', 'max:200'],
                            'config' => 'atutu.vpn.max_servers',
                            'help' => 'A library past what one phone can scroll stops being a choice and becomes a search. Lowering this never deletes anything; it only refuses the next add.',
                        ],
                        'max_bypass_apps' => [
                            'label' => 'Apps excluded from one tunnel',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_VPN_MAX_BYPASS_APPS', 128),
                            'rules' => ['required', 'integer', 'min:1', 'max:512'],
                            'config' => 'atutu.vpn.max_bypass_apps',
                            'help' => 'Per-app proxy on the profile itself, which is the shape of the exclusion list a phone has to apply at once.',
                        ],
                        'max_bypass_subnets' => [
                            'label' => 'CIDR ranges bypassed by one tunnel',
                            'type' => 'number',
                            'default' => (int) env('ATUTU_VPN_MAX_BYPASS_SUBNETS', 64),
                            'rules' => ['required', 'integer', 'min:1', 'max:256'],
                            'config' => 'atutu.vpn.max_bypass_subnets',
                            'help' => 'Every bypassed range is a hole in the tunnel, so the ceiling is the point where a member should be told rather than allowed.',
                        ],
                    ],
                ],
            ],
        ],

    ],

];
