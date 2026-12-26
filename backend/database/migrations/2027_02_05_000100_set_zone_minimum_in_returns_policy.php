<?php

use App\Models\StaticPage;
use Illuminate\Database\Migrations\Migration;

/** A governorate can have a minimum order of its own now, so the policy page says that the general one may differ. A line an admin has edited is left alone. */
return new class extends Migration
{
    private const LINES = [
        'ar' => [
            '- الحد الأدنى لقيمة الطلب 300 جنيه مصري (قيمة المنتجات من غير مصاريف الشحن).',
            '- الحد الأدنى لقيمة الطلب 300 جنيه مصري (قيمة المنتجات من غير مصاريف الشحن)، وقد يختلف في بعض المحافظات، ويظهر لك قبل تأكيد الطلب.',
        ],
        'en' => [
            '- The minimum order value is 300 EGP (products value, shipping not included).',
            '- The minimum order value is 300 EGP (products value, shipping not included). It may differ in some governorates; you will see it before you confirm the order.',
        ],
    ];

    public function up(): void
    {
        $this->swap(0, 1);
    }

    public function down(): void
    {
        $this->swap(1, 0);
    }

    private function swap(int $from, int $to): void
    {
        if (! $page = StaticPage::firstWhere('slug', 'returns-policy')) {
            return;
        }
        foreach (self::LINES as $locale => $line) {
            $text = explode("\n", (string) $page->getTranslation('content', $locale, false));   // whole lines: the new English one starts with the old one
            $at = array_search($line[$from], $text, true);
            if ($at !== false) {
                $text[$at] = $line[$to];
                $page->setTranslation('content', $locale, implode("\n", $text));
            }
        }
        $page->save();
    }
};
