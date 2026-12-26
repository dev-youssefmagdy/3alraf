<?php

/**
 * Customer support for Facebook / Instagram messages and comments and TikTok comments: template replies (SupportReplies), and AI for what no template answers.
 * Secrets (Meta app secret, Claude API key), templates and the reply policy are edited in the marketer panel and stored encrypted in the `support` setting,
 * never here. Platform tokens are the ones of Social → Accounts.
 */
return [
    'model' => env('SUPPORT_CLAUDE_MODEL', 'claude-opus-5-5'),
    'openai_model' => env('SUPPORT_OPENAI_MODEL', 'gpt-4o-mini'),   // default only; the model name is editable in Support → Settings
    'openai_url' => env('SUPPORT_OPENAI_URL', 'https://api.openai.com/v1'),
    'effort' => env('SUPPORT_CLAUDE_EFFORT', 'low'),      // replies are short; low effort keeps answers fast
    'max_tokens' => 4000,
    'timeout' => (int) env('SUPPORT_LLM_TIMEOUT', 40),
    'history' => 12,          // last messages of the conversation sent to the model
    'products' => 6,          // products looked up per customer message
    'wait_seconds' => 20,     // several messages in a row are one turn and get one reply
    'tiktok' => ['pause_seconds' => 90, 'per_hour' => 10, 'per_day' => 40],   // automatic replies: TikTok hides many similar ones in a short time
    'reply_window_hours' => 24,   // Meta: a business may answer a DM within 24 h of the customer's last message
    'comment_window_days' => 7,   // Meta: one private / public reply to a comment within 7 days
    'intents' => ['price', 'availability', 'specs', 'recommendation', 'offers', 'shipping', 'payment', 'order_tracking', 'returns', 'complaint',
        'purchase_intent', 'positive_feedback', 'negative_feedback', 'spam', 'general'],
    // never answered by the AI in this phase: a person handles them (orders need customer verification, complaints need a decision)
    'human_intents' => ['order_tracking', 'returns', 'complaint', 'negative_feedback'],
];
