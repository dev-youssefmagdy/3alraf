<?php

return [
    'title' => 'Push notifications',
    'compose' => 'Write a notification',
    'devices' => 'Goes to every registered device: :android Android, :ios iPhone, :web browser.',
    'send' => 'Send to everyone',
    'queued' => 'Notification queued; it is being sent now.',
    'not_live' => 'Sending is not switched on yet: the Firebase service-account file is missing on the server (MOBILE_PUSH_DRIVER=fcm). Notifications are only logged.',
    'history' => 'Sent notifications',
    'none' => 'Nothing sent yet.',
    'fields' => ['title' => 'Title', 'body' => 'Message', 'url' => 'Link to open (optional)', 'url_help' => 'A page of the store, opened when the notification is tapped.', 'source' => 'Source', 'sent' => 'Sent', 'failed' => 'Failed', 'date' => 'Date'],
    'sources' => ['manual' => 'Written', 'flash_sale' => 'Flash sale', 'bundle' => 'New bundle', 'new_products' => 'New products'],
    'enable' => 'Get offers first: turn on notifications',
    'enabled' => 'Notifications are on.',
    'auto' => [
        'heading' => 'Automatic notifications',
        'hint' => 'Sent on their own, once, shortly after the item goes live in the store.',
        'flags' => ['flash_sale' => 'A flash sale starts', 'bundle' => 'A new bundle is added', 'new_products' => 'New products are added (one notification a day at most)'],
        'flash_sale' => ['title' => 'Flash sale is on ⚡', 'body' => ':name — limited time, shop before it ends.'],
        'bundle' => ['title' => 'New bundle 🎁', 'body' => ':name is now available.'],
        'new_product' => ['title' => 'New arrival ✨', 'body' => ':name just landed.'],
        'new_products' => ['title' => 'New arrivals ✨', 'body' => ':name and :more more just landed.'],
    ],
];
