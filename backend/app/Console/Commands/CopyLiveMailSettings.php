<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Copies the live shop's mail settings (Admin → System settings → Mail, rows `sys_mail_*`) into the current database, so a dev / staging
 * copy sends through the same mailbox. The live database lives on the same MySQL server (same credentials, other schema) and is encrypted
 * with the same APP_KEY; values are decrypted and re-encrypted, so the password never leaves the two databases.
 */
class CopyLiveMailSettings extends Command
{
    protected $signature = 'settings:copy-live-mail {--from=3alraf : name of the live database on the same MySQL server}';

    protected $description = 'Copy the live mail settings (sys_mail_*) into this database';

    public function handle(): int
    {
        $from = (string) $this->option('from');
        if ($from === DB::connection()->getDatabaseName()) {
            $this->error("Refusing to copy {$from} onto itself.");

            return self::FAILURE;
        }

        config(['database.connections.live_copy' => array_merge(config('database.connections.'.config('database.default')), ['database' => $from])]);

        try {
            $rows = DB::connection('live_copy')->table('settings')->where('key', 'like', 'sys\_mail\_%')->get();
        } catch (\Throwable $e) {
            $this->warn("Live mail settings not copied: cannot read {$from}.settings ({$e->getMessage()}).");

            return self::FAILURE;
        } finally {
            DB::purge('live_copy');
        }

        if ($rows->isEmpty()) {
            $this->warn("No mail settings stored in {$from}.");

            return self::SUCCESS;
        }

        DB::transaction(function () use ($rows) {
            foreach ($rows as $r) {
                $raw = $r->encrypted ? Crypt::decryptString($r->value) : $r->value; // fails loudly if the APP_KEYs differ
                $s = Setting::query()->firstOrNew(['key' => $r->key]);
                $s->forceFill(['value' => $r->encrypted ? Crypt::encryptString($raw) : $raw, 'encrypted' => (bool) $r->encrypted])->save();
            }
        });

        $this->info("Copied {$rows->count()} mail settings from {$from}: ".$rows->pluck('key')->implode(', ').'.');

        return self::SUCCESS;
    }
}
