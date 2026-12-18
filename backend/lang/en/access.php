<?php

// Phase 6 roles / staff accounts UI
return [
    'audit_log' => 'Audit log',
    'roles' => 'Roles',
    'admins' => 'Staff accounts',
    'permissions' => 'Permissions',
    'users' => 'Users',
    'system' => 'System',
    'all' => 'All',
    'select_all' => 'Select all',
    'role_in_use' => 'This role is assigned to staff accounts.',
    'role_not_assignable' => 'You cannot assign a role with permissions you do not have.',
    'cannot_delete_self' => 'You cannot delete your own account.',
    'password_hint' => 'Leave blank to keep the current password.',
    'fields' => ['name' => 'Name', 'email' => 'Email', 'phone' => 'Phone', 'country' => 'Country', 'password' => 'Password', 'permissions' => 'Permissions', 'roles' => 'Roles'],
    'modules' => ['general_settings' => 'General settings', 'whatsapp' => 'WhatsApp connection', 'whatsapp_chat' => 'WhatsApp chat', 'tags' => 'Tags', 'audit' => 'Audit log', 'languages' => 'Languages', 'brands' => 'Brands', 'attributes' => 'Attributes', 'categories' => 'Categories', 'products' => 'Products', 'admins' => 'Staff accounts', 'roles' => 'Roles', 'reports' => 'Reports', 'settings' => 'Settings', 'cities' => 'Cities', 'branches' => 'Branches', 'suppliers' => 'Suppliers', 'shipping' => 'Shipping', 'payment_methods' => 'Payment methods', 'banners' => 'Banners', 'expense_categories' => 'Expense categories', 'expenses' => 'Expenses', 'stock' => 'Stock', 'purchases' => 'Purchases', 'stock_transfers' => 'Stock transfers', 'stock_adjustments' => 'Stock adjustments', 'orders' => 'Orders', 'pos' => 'Point of sale', 'returns' => 'Returns', 'customers' => 'Customers', 'discount_codes' => 'Discount codes', 'flash_sales' => 'Flash sales', 'bundles' => 'Bundles', 'packaging' => 'Special packaging', 'affiliates' => 'Affiliates', 'affiliate_tiers' => 'Affiliate tiers', 'affiliate_payouts' => 'Affiliate payouts', 'product_lists' => 'Product lists', 'reviews' => 'Reviews', 'stock_requests' => 'Stock requests', 'custom_pages' => 'Custom pages', 'static_pages' => 'Static pages', 'blog_posts' => 'Blog posts', 'growth' => 'Growth system (n8n)', 'marketing' => 'Marketing panel', 'ai_suggestions' => 'Claude suggestions (Suggestions Center)', 'social' => 'Social publishing', 'support' => 'Customer support (AI inbox)', 'ai_products' => 'New product suggestions', 'ai_seo' => 'SEO suggestions', 'ai_blog' => 'Blog suggestions', 'ai_theme' => 'Colour & season suggestions', 'gift_finder' => 'Gift Finder', 'integration_clients' => 'Integration clients (n8n)'],
    'actions' => ['view' => 'View', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete', 'receive' => 'Receive', 'send' => 'Send', 'approve' => 'Approve', 'refund' => 'Refund', 'payments' => 'Payments', 'email_notifications' => 'E-mail notifications', 'manage' => 'Manage', 'media' => 'Media', 'use' => 'Use', 'analytics' => 'Analytics', 'tokens_manage' => 'Manage API tokens', 'audit_view' => 'View API log', 'reject' => 'Reject', 'apply' => 'Apply', 'archive' => 'Archive', 'upload' => 'Upload', 'draft' => 'Draft', 'publish' => 'Publish', 'reply' => 'Reply & take over', 'connect' => 'Connect accounts'],
    'audit_when' => 'When', 'audit_who' => 'Who', 'audit_area' => 'Area', 'audit_event' => 'Event', 'audit_subject' => 'Subject', 'audit_changes' => 'Changes',
    'cannot_remove_own_system_role' => 'You cannot remove your own owner role.',
    'otp_exempt' => 'Log in without OTP (password only)',
    'otp_exempt_hint' => 'Less secure: this admin will not be asked for a WhatsApp code.',
];
