<?php

// Default texts of the automatic replies on Facebook, Instagram and TikTok (App\Services\Support\SupportReplies). Edited in the marketer panel → support settings.
// A line with only --- separates several wordings of one reply. Never write a price. Arabic: lang/ar/support_replies.php.
return [
    // private messages
    'greeting' => "Welcome to 3alraf 🌸 Happy to help.\nSend the product's name or a photo and you will get its link. All our products are here:\n{link}",
    'product' => "Thank you for your message 🌸 All details, photos and what is available of \"{product}\" are here:\n{link}\nAny question, we are here.",
    'price' => "Thank you for your message 🌸 The current price of \"{product}\" and all its details are on its page:\n{link}\nAny question, we are here.",
    'category' => "Thank you for your message 🌸 The whole \"{category}\" section, with photos and prices, is here:\n{link}\nLooking for one product? Its name or a photo is enough.",
    'search' => "Thank you for your message 🌸 Everything we have close to \"{words}\" is here:\n{link}\nLooking for one product? A photo of it is enough.",
    'more' => "And here is \"{name}\":\n{link}",
    'order' => "Happy to have your order 🌸 Start here:\n{link}\nThen \"Add to cart\", \"Checkout\", your address and the payment method, and finally \"Place order\".",
    'ask' => "Thank you for your message 🌸 Which product is it? Its name or a photo is enough.\nAll our products are here:\n{link}",
    'offers' => "Our offers are published on the website 🌸 Start here:\n{link}",
    'coupon' => 'A discount code counts on products at their full price, one code per order. Reduced products and bundles already have their discount, so a code does not count on them.',
    'shipping' => 'We deliver safely and quickly to all governorates of Egypt. The shipping cost shows at checkout for your governorate, before you place the order.',
    'payment' => 'You can pay with an e-wallet such as Vodafone Cash, with InstaPay or with your bank card. You choose at checkout on the website.',
    'returns' => "Our full return and exchange policy is here:\n{link}\nOur team has your message and will follow up with you here.",
    'human' => 'We have your message and want to help. Someone from the 3alraf team will follow up with you here as soon as possible. Thank you for your patience.',
    'thanks' => 'You are welcome, any time 🌸',
    'footer' => '(Automatic reply. To talk to our team, just write "agent" here.)',

    // public answers to comments, never with a link
    'comment_sent' => "Thank you for your interest 🌸 We sent you the details in a private message.\n---\nThank you 🌸 The details are in your messages, maybe under \"Message requests\".",
    'comment_site' => 'Thank you for your interest 🌸 All details of {name} are on our website, 3alraf, and our messages are open for any question.',
    // TikTok: no link, no price, several wordings because TikTok hides similar replies
    'tiktok_site' => "Thank you for your interest 🌸 All details of {name} are on our website, 3alraf.\n---\nGlad you like it! You can find {name} with photos and details on the 3alraf website.\n---\nHello 🌸 The current price and all details of {name} are on the 3alraf website.",
    'comment_human' => 'We saw your comment and want to help. Our messages are open, and someone from our team will follow up with you there.',
    'comment_thanks' => "Thank you 🌸\n---\nThat is kind of you 🌸",

    'bio' => 'The link is in our bio.',

    // instead of {name} when the product is not known
    'our_products' => 'our products',
];
