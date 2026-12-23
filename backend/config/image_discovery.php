<?php

/**
 * Admin → Products → Image discovery (docs/IMAGE_DISCOVERY.md). Finds better pictures of the SAME product on the web and scores them;
 * nothing is applied without the admin's click. Free: reuses the image picker (config image_picker), the local embedder
 * (config image_search) and FreeLLMAPI vision (config product_ai). No paid API.
 */
return [
    'max_candidates' => (int) env('IMAGE_DISCOVERY_MAX_CANDIDATES', 24), // downloaded and scored per run
    'max_queries' => 3,                 // web searches per run (identified texts first, then "Brand Name")
    'min_side' => 500,                  // px: smaller pictures are dropped
    'full_resolution' => 1200,          // px of the short side that scores 100
    'judge_top' => (int) env('IMAGE_DISCOVERY_JUDGE_TOP', 6), // best candidates a vision model compares with the current photo (0 = off)
    // score = weighted mean of the parts that could be measured (0-100 each)
    'weights' => ['match' => 40, 'color' => 15, 'resolution' => 15, 'sharpness' => 10, 'background' => 10, 'professional' => 10],
    // Stock / watermark sites: never usable, apply is refused. Matches the domain and its subdomains.
    'restricted_domains' => ['shutterstock.com', 'gettyimages.com', 'istockphoto.com', 'alamy.com', 'dreamstime.com', '123rf.com',
        'depositphotos.com', 'stock.adobe.com', 'freepik.com', 'pinterest.com', 'pinimg.com'],
    // Sites whose pictures you ARE allowed to use (brand / supplier reseller media). Everything else is flagged "rights unknown".
    'trusted_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('IMAGE_DISCOVERY_TRUSTED_DOMAINS', ''))))),
];
