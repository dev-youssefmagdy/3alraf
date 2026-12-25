<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // never write generated files (QR codes, uploads) into the real media directory
        Storage::fake(config('media.disk'));
        // the real minimum order (config checkout.min_order_default = 300) is off by default: most tests place small orders; MinOrderTest turns it on
        config(['checkout.min_order_default' => 0]);
    }
}
