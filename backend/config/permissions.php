<?php

/**
 * Permission matrix seeded by PermissionSeeder: guard => module => actions. Names are "{module}.{action}".
 * Two guards: `admin` (/admin) and `marketer` (/marketer, own accounts in `marketers`). Append modules here and re-run
 * `php artisan db:seed --class=PermissionSeeder`.
 */
$crud = ['view', 'create', 'edit', 'delete'];

return [
    'admin' => [
        'admins' => $crud,
        'roles' => $crud,
        'settings' => ['view', 'edit'],
        'whatsapp' => ['view', 'manage'],
        'whatsapp.chat' => ['view', 'send', 'manage', 'media'],
        'audit' => ['view'],
        'reports' => ['view', 'export'],
        // Phase 3 operations
        'cities' => $crud,
        'branches' => $crud,
        'suppliers' => $crud,
        'shipping' => $crud,
        'payment_methods' => $crud,
        'banners' => $crud,
        'expense_categories' => $crud,
        'expenses' => $crud,
        'stock' => ['view'],
        'purchases' => ['view', 'create', 'edit', 'delete', 'receive'],
        'stock_transfers' => ['view', 'create', 'edit', 'delete', 'send', 'receive'],
        'stock_adjustments' => ['view', 'create'],
        // Phase 4 orders
        'orders' => ['view', 'edit', 'payments', 'email_notifications'],
        'pos' => ['use'],
        // ERP / accounting
        'erp.dashboard' => ['view'],
        'erp.accounts' => ['view', 'manage'],
        'erp.journals' => ['view', 'create', 'post', 'reverse'],
        'erp.expenses' => ['manage'],
        'erp.reports' => ['view', 'export'],
        'erp.profits' => ['view', 'distribute'],
        'erp.owners' => ['view', 'manage'],
        'erp.branches' => ['view'],
        'erp.settings' => ['manage'],
        'erp.periods' => ['view', 'close', 'reopen'],
        'erp.assets' => ['view', 'manage'],
        'erp.audit' => ['view'],
        'returns' => ['view', 'create', 'approve', 'refund'],
        'customers' => ['view'],
        'discount_codes' => $crud,
        'flash_sales' => $crud,
        'bundles' => $crud,
        'packaging' => $crud,
        // Phase 5 marketing (lang group `growth` = affiliates / reviews / pages, not the removed n8n system)
        'affiliates' => ['view', 'edit', 'delete'],
        'affiliate_tiers' => $crud,
        'affiliate_payouts' => ['view', 'edit'],
        'product_lists' => ['view', 'edit'],
        'reviews' => ['view', 'edit', 'delete'],
        'stock_requests' => ['view', 'edit', 'delete'],
        'custom_pages' => $crud,
        'static_pages' => $crud,
        'blog_posts' => $crud,
        // master catalog: products, categories, brands, tags, attributes
        'products' => $crud, // products + selling fields + activate-many + QR (merged former catalog.*)
        'categories' => $crud,
        'brands' => $crud,
        'tags' => $crud,
        'attributes' => $crud,
        // settings: Settings → General (name, country, currency, locales, timezone, Gift Finder / customer-cancel switches) + languages
        'general_settings' => ['view', 'edit'],
        'languages' => $crud,
    ],
    // Marketer panel (/marketer): guard `marketer` only — admins hold none of these (ADMIN_REDESIGN_MARKETER_SPLIT_PLAN.md B2).
    'marketer' => [
        'marketers' => ['view', 'manage'],                                             // marketer accounts + their roles (marketer-owner)
        // marketing tools shared with /admin (owner decision Q1): same module names on this guard
        'banners' => $crud,
        'discount_codes' => $crud,
        'flash_sales' => $crud,
        'bundles' => $crud,
        'blog_posts' => $crud,
        'static_pages' => $crud,
        'custom_pages' => $crud,
        'seo' => ['view', 'edit'],                                                     // SEO settings (admin gates these with settings.*)
        'affiliates' => ['view', 'edit', 'delete'],
        'product_lists' => ['view', 'edit'],
        'reviews' => ['view', 'edit', 'delete'],
        'gift_finder' => ['view', 'manage'],
        'integration_clients' => ['view', 'manage'],
        'marketing' => ['view', 'analytics', 'tokens.manage', 'audit.view'],          // panel dashboard, analytics, API tokens, API request log
        'ai_suggestions' => ['view', 'create', 'edit', 'approve', 'reject', 'apply', 'archive'], // Suggestions Center (approve/apply = dashboard only)
        'ai_products' => ['approve'],                                                  // approve / apply NEW product suggestions (creates catalog data)
        'ai_seo' => ['approve'],
        'ai_blog' => ['approve'],
        'ai_theme' => ['approve'],
        'social' => ['view', 'connect', 'publish'],                                   // social accounts (connect = add / test / disconnect) + publishing approved posts
        'ai_agents' => ['view', 'manage'],                                             // AI department: agent profiles + run history (manage = edit instructions, tools, limits)
        'ai_memory' => ['view', 'manage'],                                             // AI department: business memory (manage = add / archive notes)
        'support' => ['view', 'reply', 'manage'],                                     // AI support inbox: read, answer / take over, settings + reply policy
    ],
];
