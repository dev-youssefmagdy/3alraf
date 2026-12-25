<?php

namespace App\Console\Commands;

use App\Services\QrCodeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * The QR code of any page as a PNG file, in the style of the stored product / category codes (store logo in the centre): the home page,
 * the offers page, a blog post. For campaign images whose page has no stored code. Nothing is saved in the database.
 */
class WriteUrlQrCode extends Command
{
    protected $signature = 'qr:url {url : full address of the page the code opens, e.g. https://3alraf.com/offers}
        {--out= : PNG file to write (default: storage/app/qr/<address>.png)}';

    protected $description = 'Write the QR code PNG (store logo in the centre) of any page address';

    public function handle(QrCodeService $qr): int
    {
        $url = trim((string) $this->argument('url'));
        if (! preg_match('#^https?://[^\s/?\#]+\S*$#iu', $url)) {
            $this->error('Give the full address of the page, starting with https://');

            return self::FAILURE;
        }
        $out = $this->option('out') ?: storage_path('app/qr/'.trim((string) preg_replace('/[^a-z0-9]+/i', '-', (string) preg_replace('#^https?://#i', '', $url)), '-').'.png');
        File::ensureDirectoryExists(dirname($out));
        File::put($out, $qr->png($url));
        $this->info('QR code of '.$url.' written to '.$out);

        return self::SUCCESS;
    }
}
