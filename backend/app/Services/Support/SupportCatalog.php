<?php

namespace App\Services\Support;

use App\Models\Bundle;
use App\Models\Category;
use App\Models\Product;
use App\Models\SocialPost;
use App\Services\Storefront\CatalogSearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a customer's message is about: the product or category of one of our own posts, of a store link, or of the customer's own words.
 * Only pages that open are returned: an active product with a price, an active category that has such products, a search with results.
 *
 * Words are compared without their spelling differences and endings (stem), and a rare word counts more than a common one, so "كريم شيرا" is
 * one product while "كريم" is many. Many equal products become the category they share, or the site's search page.
 *
 * @phpstan-type Target array{type: 'product'|'category'|'search', slug: string, name: array<string, string>, bundle?: true}  a bundle is answered like a product, the page of all bundles (no slug) like a category
 */
class SupportCatalog
{
    /** Words that say nothing about a product, as normalise() writes them. */
    private const NOISE = 'في من علي عن مع او ام يا انا انت انتي انتو انتوا انتم احنا هو هي هم ده دي دا ديه دول هذا هذه اللي الي كده كدا لو بس كمان برضه برضو عشان علشان لان ليه ايه اي هل حضرتك حضرتكم ممكن لازم '
        .'خلاص بعد قبل دلوقتي دلوقت النهارده انهارده بكره امبارح جدا اوي قوي خالص كل بعض حاجه حاجات الحاجه الحاجات شي نوع انواع موديل موديلات شكل اشكال صوره صور الصوره الصور بوست البوست منشور صفحه الصفحه موقع الموقع موقعكم '
        .'لينك اللينك رابط الرابط سمحت سمحتي فضلك ريت ياريت اريد ابغي بدي كنت كان كانت يكون تكون عندي عندنا ليا لي لك بتاع بتاعه بتاعت واحد واحده اتنين تاني تانيه زي زيه زيها مثل لا مش غير هنا هناك وقت يوم ايام مره كلمه رساله '
        .'رسايل مكان مصر فلوس فقط يعني طب اصل اصلا بقي بقا انه انها ان الا ولا والا لسه عليها عليه منه منها فيه فيها بيه بيها له لها اعرف عارف عارفه شفت شوفت شوف شوفي اشوف لقيت الاقي ابعت ابعتلي ابعتولي ابعتي ابعتيلي بعت ارسل '
        .'منتج منتجات المنتج المنتجات منتجاتكم بحب حب احب بحبك جديد جديده قديم مناسب مناسبه نفس نفسها اخر اول كويس كويسه حلو حلوه شيك فين امتي مين كام رد ردوا بخصوص بالنسبه سمعت قولي قوللي قولولي مشكله مشاكل لون الوان اللون الالوان مقاس مقاسات المقاس المقاسات حجم وزن خامه خامات ماركه اصلي اصليه الاصلي ضد معرفه المزيد عيد ميلاد جواز خطوبه تخرج سبوع فالنتاين مناسبه مناسبات '
        .'اسال سالت حبيت عجبني عجبتني عاجبني عاجباني شايف شايفه نزلتوا منزلين نازل نزلت اعلان الاعلان جربت جرب بستخدم اجيب جبت هجيب اختار رشحلي رشحولي رشحيلي انصحوني انصحيني تنصحوني محتار محتاره بدور لاقي لاقيه ملقتش احلي احسن افضل اجمل '
        .'اكتر اكثر اقل حوالي تقريبا جنيه جنيها جنيهات ميه الف فخم مميز مميزه راقي عملي كتير شويه دايما فندم استاذ استاذه مدام حبيبتي باشا امن امان ريحته ريحتها جوده '
        .'القاهره الجيزه اسكندريه الاسكندريه المنصوره طنطا دمياط بورسعيد السويس الاسماعيليه اسيوط سوهاج قنا الاقصر اسوان الفيوم المنيا بنها الزقازيق الشرقيه الغربيه الدقهليه البحيره المنوفيه القليوبيه مطروح الغردقه سينا الصعيد '
        .'a an the is are am do does did you your u have has i we my me it its of in on at to for from and or with this that these those please pls how much many what which where who when why can could would get any some there here '
        .'show send link product products item items one thing things about know tell more not no yes new el al da di de dy fe fi fel min w ya ana enta enti ento momken law sama7t keda eh eih msh mesh bas kman leh 3ala ma3 7aga 7agat';

    /** Spellings, plurals and everyday words for one thing: stem => words, as normalise() writes them. */
    private const SAME = [
        'ساع' => 'ووتش واتش sa3a sa3at', 'سلسل' => 'سلاسل كوليه selsela salasel', 'خاتم' => 'خواتم دبله دبل 5atem khatem', 'حلق' => 'حلقان اقراط 7ala2', 'اسور' => 'اساور انسيال انسيالات غوايش غويشه براسليت',
        'محفظ' => 'محافظ ma7faza', 'شنط' => 'shanta shonat', 'حزام' => 'احزمه', 'نظار' => 'نضاره نضارات', 'ميدال' => 'مداليه مداليات', 'عطر' => 'عطور برفان برفانات برفيوم بارفان بارفيوم 3etr barfan', 'كريم' => 'kreem krem',
        'زيت' => 'زيوت', 'ماسكارا' => 'ماسكرا مسكره مسكرا', 'مكياج' => 'ميكب ميكاب ميك mekab mekyaj makyaj', 'makeup' => 'make', 'روج' => 'ارواج', 'مناكير' => 'مانيكير مونيكير منيكير', 'sunscreen' => 'sunblock', 'سيروم' => 'سيرم سرم', 'شامبو' => 'شامبوهات shampo', 'مكوا' => 'مكوه', 'ماكين' => 'مكنه مكينه ماكنه', 'مدفا' => 'دفايه دفايات', 'تسبيح' => 'سبحه مسبحه', 'وجه' => 'وش وشي', 'شعر' => 'شعري sha3r', 'بشر' => 'بشرتي', 'جسم' => 'جسمي', 'فرش' => 'فرشاه',
        'قلم' => 'اقلام', 'كشكول' => 'كشاكيل', 'لعب' => 'العاب', 'دبدوب' => 'دباديب', 'دمي' => 'عروسه عرايس', 'اطفال' => 'طفل طفله بيبي اولاد ابني بنتي', 'هدي' => 'هدايا هديتي hedeya hadaya', 'مج' => 'مجات المج', 'كوب' => 'اكواب كوبايه كوبايات',
        'شاحن' => 'شواحن', 'كابل' => 'وصله وصلات', 'جراب' => 'كفر كفرات', 'لمب' => 'اباجوره اباجورات', 'رجال' => 'راجل رجاله شباب ولادي خطيبي جوزي بابا اخويا صاحبي regali rgali',
        'حريم' => 'نسايي نسا ستات بنت بنات بناتي سيدات سيده خطيبتي مراتي ماما امي اختي صاحبتي 7arimi harimi', 'men' => 'man male', 'women' => 'woman ladies lady girl girls female', 'اكسسوار' => 'اكسسورات اكسسوارت',
    ];

    /** One word of the customer for two of our names. */
    private const PHRASES = ['ديودرنت' => 'مزيل عرق', 'ديودرانت' => 'مزيل عرق', 'باوربانك' => 'باور بانك', 'powerbank' => 'power bank', 'فونديشن' => 'كريم اساس', 'فاونديشن' => 'كريم اساس', 'صن بلوك' => 'واقي شمس', 'صن سكرين' => 'واقي شمس'];

    /** Who it is for (stems). Often only the category says it. */
    private const AUDIENCE = ['رجال', 'حريم', 'اطفال', 'men', 'women', 'kid'];

    /** Words (stems) that describe a product and never name one alone: "متوفر منها اسود؟" is still about the watch. */
    private const DETAILS = [...self::AUDIENCE, 'اسود', 'سودا', 'ابيض', 'بيضا', 'احمر', 'حمرا', 'ازرق', 'زرقا', 'اخضر', 'خضرا', 'اصفر', 'وردي', 'بينك', 'بني', 'فضي', 'دهبي', 'ذهبي', 'رمادي', 'كبير', 'صغير', 'وسط', 'ميني', 'طويل', 'قصير', 'جلد', 'سريع',
        'black', 'white', 'red', 'blue', 'green', 'pink', 'gold', 'silver', 'big', 'small', 'mini', 'leather', 'fast'];

    /** Weight of a word that no product name has: it may be the very thing the customer wants, which we then do not have. */
    private const UNKNOWN = 4.0;

    /** @var array{names: array<int, array>, count: array<string, int>, spelling: array<string, string>}|null */
    private ?array $index = null;

    /** @var array<string, string> */
    private array $same = [];

    /** @var array<string, int> */
    private array $noise;

    public function __construct(private CatalogSearch $search)
    {
        $this->noise = array_flip(explode(' ', self::NOISE));
        foreach (self::SAME as $stem => $words) {
            $this->same += array_fill_keys(explode(' ', $words), $stem);
        }
    }

    /** One spelling for all: no diacritics or tatweel, أإآ→ا, ة→ه, ى→ي, no hamza, Latin digits, "بكاااام" → "بكام". */
    public static function normalise(string $text): string
    {
        $text = strtr(mb_strtolower($text), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ء' => '', 'ـ' => '', 'ی' => 'ي', 'ک' => 'ك', 'گ' => 'ج', 'چ' => 'ج', 'پ' => 'ب', 'ڤ' => 'ف',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);

        return (string) preg_replace(['/[\p{Mn}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '/(\p{L})\1{2,}/u'], ['', '$1'], $text);
    }

    /**
     * The product or category of our own post with one of these ids. A webhook can name a post by its photo or video, so only what follows
     * the last "_" is compared ({page}_{post}).
     *
     * @param  list<string>  $ids
     * @return ?Target
     */
    public function ofPost(string $platform, array $ids): ?array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => Str::afterLast((string) $id, '_'), $ids))));
        $post = $ids ? SocialPost::query()->with('suggestion')->where('platform', $platform)->whereIn(DB::raw("SUBSTRING_INDEX(external_id, '_', -1)"), $ids)->latest('id')->first() : null;

        return $post ? $this->ofSuggestion($post) : null;
    }

    /** @return ?Target */
    public function ofSuggestion(SocialPost $post): ?array
    {
        $s = $post->suggestion;

        return match ($s?->target_entity_type) {
            'product' => $this->product('id', $s->target_entity_id),
            'category' => $this->category(Category::query()->find($s->target_entity_id)),
            'bundle' => $this->bundle('id', $s->target_entity_id),
            default => null,
        } ?? $this->ofLink((string) ($s?->payload['link'] ?? ''));
    }

    /** The product or category of the first link to our own site in this text. */
    public function ofLink(string $text): ?array
    {
        $host = preg_quote(Str::after((string) parse_url((string) config('app.url'), PHP_URL_HOST), 'www.'), '~');
        if (! preg_match('~'.$host.'(?::\d+)?/(?:[a-z]{2}/)?(product|category|bundle)/([\p{L}\p{N}_-]+)~iu', rawurldecode($text), $m)) {
            return null;
        }

        return match (strtolower($m[1])) {
            'product' => $this->product('slug', $m[2]),
            'bundle' => $this->bundle('slug', $m[2]),
            default => $this->category(Category::query()->firstWhere('slug', $m[2])),
        };
    }

    /** Whether the text has a word that could name a product, one we sell or not. */
    public function says(string $text): bool
    {
        return $this->words($text) !== [];
    }

    /** Whether the text's words are already in this target's name ("الساعة دي" about a watch). */
    public function fits(string $text, array $target): bool
    {
        return array_intersect($this->words($text), $this->words(implode(' ', $target['name']))) !== [];
    }

    /** What the customer's own words name, or null when they name nothing we sell. */
    public function ofWords(string $text): ?array
    {
        if (preg_match('/(?<!\p{L})(?:ال|لل|بال)?(?:باكد?ي?دج|باكيج|بكج|باندل|باق)(?:ه|ات|ز)?(?!\p{L})(?! ورد)|\b(?:bundle|package)s?\b/u', self::normalise($text))) {
            return $this->bundle();
        }
        $words = $this->words($text);
        if (! $words) {
            return null;
        }
        $things = array_values(array_filter($words, fn ($w) => ! in_array($w, self::DETAILS, true) && ! ctype_digit((string) $w)));
        if ($named = $this->categoryNamed($words)) {
            return $named;
        }
        [$weights, $scores] = $this->scores($words);
        $best = $scores ? max($scores) : 0;
        $ids = array_keys(array_filter($scores, fn ($s) => $s > $best - 0.001));
        $name = fn (int $id) => array_map(strval(...), array_keys($this->index()['names'][$id]));
        $found = $ids ? array_intersect($words, $name($ids[0])) : [];
        if (array_diff($things, $found) && preg_match('/\p{Arabic}/u', $text)) {
            $ids = array_values(array_filter($ids, fn ($id) => in_array($name($id)[0], $words, true)));   // an Arabic name begins with what the thing is
        }
        if (! $ids || ! array_intersect($found, $things) || $best < 0.4 * array_sum($weights)) {
            return $things && $things !== $words ? $this->categoryNamed($things) : null;   // most of what was asked for, or the thing itself, is in no product name
        }
        $thing = array_slice($name($ids[0]), 0, 2);   // "شاحن سيارة …" is not simply the "شاحن" someone asks for
        $next = array_values($scores)[1] ?? 0;
        $clear = count($ids) === 1 && $best >= 0.6 * array_sum($weights) && $best - $next >= 0.1 * array_sum($weights) && (! array_diff($thing, $found) || count($found) > 2);

        return ($clear ? $this->product('id', $ids[0]) : null) ?? $this->shared($ids, $found);
    }

    /**
     * Product ids by how well their names fit the words, best first.
     *
     * @return list<int>
     */
    public function ranked(string $text, int $limit): array
    {
        return array_slice(array_keys($this->scores($this->words($text))[1]), 0, $limit);
    }

    /** @param  Target  $target */
    public function url(array $target, string $locale): string
    {
        if ($target['bundle'] ?? false) {
            return $target['slug'] === '' ? route('storefront.bundles.index', ['locale' => $locale]) : route('storefront.bundle.show', ['locale' => $locale, 'slug' => $target['slug']]);
        }

        return match ($target['type']) {
            'product' => route('storefront.product.show', ['locale' => $locale, 'slug' => $target['slug']]),
            'category' => route('storefront.category.show', ['locale' => $locale, 'slug' => $target['slug']]),
            'search' => route('storefront.search', ['locale' => $locale, 'q' => $target['slug']]),
        };
    }

    /** A live product, or the category of one that is switched off. */
    private function product(string $by, int|string $value): ?array
    {
        $p = Product::query()->with('categories')->firstWhere($by, $value);
        if ($p && $p->is_active && $p->price !== null) {
            return ['type' => 'product', 'slug' => $p->slug, 'name' => $this->name($p->getTranslations('name'))];
        }

        return $p ? $this->category($p->categories->first()) : null;
    }

    /** One bundle, or the page of all of them when it is not named or not on sale any more; null when there is none. */
    private function bundle(string $by = 'id', int|string $value = 0): ?array
    {
        $b = Bundle::query()->live()->firstWhere($by, $value);
        if ($b) {
            return ['type' => 'product', 'slug' => $b->slug, 'name' => $this->name($b->getTranslations('name')), 'bundle' => true];
        }

        return Bundle::query()->live()->exists() ? ['type' => 'category', 'slug' => '', 'name' => ['ar' => 'الباكدجات', 'en' => 'Bundles'], 'bundle' => true] : null;
    }

    private function category(?Category $c): ?array
    {
        return $c?->is_active && $this->search->scope($c)->exists() ? ['type' => 'category', 'slug' => $c->slug, 'name' => $this->name($c->getTranslations('name'))] : null;
    }

    /** @return array{ar: string, en: string} */
    private function name(array $translations): array
    {
        $ar = $translations['ar'] ?? reset($translations) ?: '';

        return ['ar' => $ar, 'en' => $translations['en'] ?? $ar];
    }

    /** The words of a text that can name a product, as stems in their order; a word no product has stays as it is. */
    private function words(string $text): array
    {
        $count = $this->index()['count'];
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', strtr(self::normalise($text), self::PHRASES), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (isset($this->noise[$w]) || mb_strlen($w) < 2) {
                continue;
            }
            $stem = $this->stem($w);
            if (! isset($count[$stem]) && preg_match('/^[وفبلك](\p{L}{3,})$/u', $w, $m)) {   // "بزيت", "لماما": the preposition is written on the word
                if (isset($this->noise[$m[1]])) {
                    continue;
                }
                $stem = isset($count[$this->stem($m[1])]) ? $this->stem($m[1]) : $stem;
            }
            $out[] = isset($count[$stem]) ? $stem : $this->closest($w) ?? $stem;
        }

        return array_values(array_unique($out));
    }

    private function stem(string $w): string
    {
        foreach (['/^(?:وال|بال|فال|كال|ولل|لل|ال)(?=\p{L}{3})/u', '/(?<=\p{Arabic}{3})(?:ات|ين|يه|ه)$|(?<=\p{Arabic}{4})ي$|(?<=ch|sh|x|ss)es$|(?<=[a-z][^s\W\d])s$/u'] as $ending) {
            if (isset($this->same[$w])) {
                break;
            }
            $w = (string) preg_replace($ending, '', $w);
        }

        return $this->same[$w] ?? $w;
    }

    /** A word written with one letter too many, too few or different ("جارنيه" → "جارنييه"). */
    private function closest(string $w): ?string
    {
        if (mb_strlen($w) < 6 || preg_match('/\d/', $w)) {   // shorter words are too close to other real words
            return null;
        }
        $bytes = fn (string $s) => (string) @iconv('UTF-8', 'ISO-8859-6//IGNORE', $s);   // one byte per letter: levenshtein() counts bytes
        $mine = $bytes($w);
        foreach ($this->index()['spelling'] as $theirs => $stem) {
            if (abs(mb_strlen((string) $theirs) - mb_strlen($w)) <= 1 && mb_substr((string) $theirs, 0, 1) === mb_substr($w, 0, 1) && levenshtein($mine, $bytes((string) $theirs)) === 1) {
                return $stem;
            }
        }

        return null;
    }

    /** Every sellable product's words. shortcut: all names are read for one message (about 1,200, ~30 ms), move to FULLTEXT ranking above 10,000. */
    private function index(): array
    {
        if ($this->index) {
            return $this->index;
        }
        $names = $count = $spelling = $audience = [];
        foreach (DB::table('category_product as cp')->join('categories as c', 'c.id', '=', 'cp.category_id')->get(['cp.product_id', 'c.name']) as $row) {
            foreach (preg_split('/[^\p{L}]+/u', self::normalise(implode(' ', (array) json_decode((string) $row->name, true))), -1, PREG_SPLIT_NO_EMPTY) as $w) {
                if (in_array($stem = $this->stem($w), self::AUDIENCE, true)) {
                    $audience[$row->product_id][$stem] = null;
                }
            }
        }
        foreach (Product::query()->where('is_active', true)->whereNotNull('price')->orderBy('id')->toBase()->get(['id', 'name']) as $p) {
            $words = [];
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(implode(' ', (array) json_decode((string) $p->name, true))), -1, PREG_SPLIT_NO_EMPTY) as $raw) {
                $w = self::normalise($raw);
                $stem = $this->stem($w);
                $words[$stem] ??= $raw;
                $spelling[$w] = $stem;
            }
            $names[$p->id] = $words + ($audience[$p->id] ?? []);
        }
        $plain = array_merge(...array_values($names));
        foreach ($names as &$words) {
            foreach ($words as $stem => $raw) {   // "وساعة", "بزيت": also the word itself, when another name has it alone
                if (preg_match('/^[وفبلك]\p{L}{3,}$/u', (string) $stem) && array_key_exists($bare = $this->stem(mb_substr((string) $stem, 1)), $plain)) {
                    $words[$bare] ??= mb_substr((string) $raw, 1);
                }
            }
            foreach ($words as $stem => $_) {
                $count[$stem] = ($count[$stem] ?? 0) + 1;
            }
        }
        unset($words);

        return $this->index = compact('names', 'count', 'spelling');
    }

    /**
     * How well every product's words fit: a rare word weighs more than a common one, and the word for the thing itself (first in Arabic, last
     * in English) more than what describes it. Products without that word do not count.
     *
     * @return array{0: array<string, float>, 1: array<int, float>} the weight of each word, and product id => sum of the words its name has, best first
     */
    private function scores(array $words): array
    {
        ['names' => $names, 'count' => $count] = $this->index();
        $weights = [];
        foreach ($words as $w) {
            $weights[$w] = ctype_digit((string) $w) ? 1.0 : (isset($count[$w]) ? log(1 + count($names) / $count[$w]) : self::UNKNOWN);
        }
        $known = array_intersect_key($weights, $count);
        $things = array_diff(array_keys($known), self::DETAILS);
        if ($things) {
            $thing = preg_match('/\p{Arabic}/u', (string) reset($things)) ? reset($things) : end($things);
            $weights[$thing] = $known[$thing] *= 1.5;
            $names = array_filter($names, fn ($name) => array_key_exists($thing, $name));
        }
        $scores = array_filter(array_map(fn ($name) => array_sum(array_intersect_key($known, $name)), $names));
        arsort($scores);

        return [$weights, $scores];
    }

    /** The category whose name (or one part of it: "سيروم" of "سيروم وتونر") is exactly what was asked for. */
    private function categoryNamed(array $stems): ?array
    {
        sort($stems);
        $whole = $part = $within = [];
        foreach (Category::query()->where('is_active', true)->orderBy('depth')->get() as $c) {
            foreach ($c->getTranslations('name') as $name) {
                $stemsOf = function (string $s) {
                    $all = array_values(array_unique(array_map(fn ($w) => $this->stem($w), array_filter(preg_split('/[^\p{L}\p{N}]+/u', self::normalise($s), -1, PREG_SPLIT_NO_EMPTY), fn ($w) => mb_strlen($w) > 1))));
                    sort($all);

                    return $all;
                };
                if ($stemsOf($name) === $stems) {
                    $whole[$c->id] = $c;
                } elseif (in_array($stems, array_map($stemsOf, preg_split('/ و(?=\p{L}{3})| & | and /u', $name)), true)) {
                    $part[$c->id] = $c;
                } elseif (count($stems) > 1 && ! array_diff($stems, $stemsOf($name))) {
                    $within[$c->id] = $c;
                }
            }
        }
        foreach ([$whole, $part, $within] as $found) {
            if (count($found) === 1) {
                return $this->category(reset($found));
            }
        }

        return null;
    }

    /**
     * Several products fit equally: the deepest category that holds nearly all of them, when it is about them and not about many other things.
     * Otherwise the site's own search for the words these names have in common, and that wider category when the search finds nothing.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $words  the customer's words that these products have
     */
    private function shared(array $ids, array $words): ?array
    {
        if ($named = $this->categoryNamed($words)) {
            return $named;
        }
        $wanted = array_flip($ids);
        $size = $hits = [];
        foreach (DB::table('category_product as cp')->join('categories as c', 'c.id', '=', 'cp.category_id')->where('c.is_active', true)->get(['cp.product_id', 'c.path']) as $row) {
            if (! isset($this->index()['names'][$row->product_id])) {
                continue;
            }
            foreach (explode('/', $row->path) as $level => $id) {
                $size[$id] = ($size[$id] ?? 0) + 1;
                if (isset($wanted[$row->product_id])) {
                    $hits[$level][$id] = ($hits[$level][$id] ?? 0) + 1;
                }
            }
        }
        krsort($hits);
        $wide = null;
        foreach ($hits as $level) {
            arsort($level);
            $id = array_key_first($level);
            if ($level[$id] >= 0.85 * count($ids)) {
                $wide = $this->category(Category::query()->find($id));
                if ($wide && $level[$id] >= 0.25 * $size[$id]) {
                    return $wide;
                }
                break;
            }
        }
        // the words as most of these names write them: the site's search compares whole beginnings ("إسورة" finds no "أساور")
        $asWritten = array_count_values(array_map(function ($id) use ($words) {
            $raw = array_filter(array_map(fn ($w) => $this->index()['names'][$id][$w] ?? null, $words));

            return implode(' ', array_filter($raw, fn ($w) => mb_strlen($w) > 2) ?: $raw);
        }, $ids));
        arsort($asWritten);
        foreach (array_map(strval(...), array_keys($asWritten)) as $q) {
            if ($q !== '' && $this->search->scope(null, $q)->exists()) {
                $name = (string) preg_replace('/(?<!\p{L})(?:وال|بال|لل|ال)(?=\p{L}{3})/u', '', $q);

                return ['type' => 'search', 'slug' => $q, 'name' => ['ar' => $name, 'en' => $name]];
            }
        }

        return $wide;
    }
}
