<?php

namespace App\Services\Support;

use App\Models\CustomPage;
use App\Models\StaticPage;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\Storefront\CustomPageProducts;
use Illuminate\Support\Arr;

/**
 * The automatic replies: plain rules read what a message wants, SupportCatalog finds what it is about, and a template is the answer. No AI.
 * The default texts are in lang/{ar,en}/support_replies.php, changed ones in Support → Settings; "---" on a line of its own separates several
 * wordings of one template, and one of them is taken at random.
 *
 * A price is never in a reply: the link is the answer. Nobody gets the same template twice within 12 hours, a person takes over instead.
 *
 * @phpstan-import-type Target from SupportCatalog
 */
class SupportReplies
{
    /** Template => its placeholders. A {link} is required where it is named; a public text never has one, Facebook counts the links of a Page. */
    public const TEMPLATES = [
        'private' => ['greeting' => ['link'], 'product' => ['product', 'link'], 'price' => ['product', 'link'], 'category' => ['category', 'link'], 'search' => ['words', 'link'],
            'more' => ['name', 'link'], 'order' => ['link'], 'ask' => ['link'], 'offers' => ['link'], 'coupon' => [], 'shipping' => [], 'payment' => [], 'returns' => ['link'],
            'human' => [], 'thanks' => [], 'footer' => []],
        'public' => ['comment_sent' => [], 'comment_site' => ['name'], 'tiktok_site' => ['name'], 'comment_human' => [], 'comment_thanks' => []],
    ];

    public const REPEAT_HOURS = 12;

    /** What a message can want: whole words as SupportCatalog::normalise() writes them, in Arabic, Franco-Arabic and English. */
    private const RULES = [
        'spam' => 'اربح|ربح يومي|قروض|زياده متابعين|متابعين حقيقيين|bitcoin|crypto|forex|(?:earn|make) money|work from home|loans?|followers|community standards|copyright infringement|meta (?:support|business) team'
            .'|your page (?:has been|will be)|verify your (?:page|account)|سيتم (?:تعطيل|اغلاق|حذف) (?:ال)?(?:صفح|حساب)\p{L}*|انتهاك (?:ال)?(?:حقوق|معايير)\p{L}*',
        'coupon' => '(?:ال|لل)?(?:كود|كوبون)(?: \p{L}+){0,3} (?:مش|مو|ما|م\p{L}+ش|بي?رفض|مرفوض)(?: \p{L}+)?|(?:مش|م\p{L}+ش)(?: \p{L}+){0,2} (?:ال)?(?:كود|كوبون)|(?:كود|كوبون)ين|(?:اكتر|اكثر) من (?:كود|كوبون)|(?:code|coupon)s?\b.*\b(?:not|doesn t|isn t|invalid|won t)\b.*|(?:two|2) (?:codes|coupons)',
        'complaint' => 'شكوي|اشتكي|هشتكي|مشكله|مشاكل|نصب|نصاب(?:ه|ين)?|حرامي(?:ه)?|سرقه|بتسرقوا|وحش(?:ه|ين)?|سيي(?:ه|ين)?|سي جدا|زفت|زباله|اسوا|مقرف(?:ه)?|قرف|كداب(?:ين)?|كذاب(?:ين)?|كذب|زعلان(?:ه)?|زهقت|فاشل(?:ه|ين)?'
            .'|مكسور(?:ه)?|تالف(?:ه)?|بايظ(?:ه)?|خربان(?:ه)?|عطلان(?:ه)?|مش (?:شغال|شغاله|بيشتغل|بتشتغل|محترم|محترمين|زي الصور|زي الصوره)|م(?:ا ?)?(?:بيشتغل|بتشتغل|اشتغل)ش|ناقص(?:ه)?|غلط|مضروب(?:ه)?|حسبي الله|منكم لله|قله ذوق'
            .'|محدش (?:بيرد|رد|رد عليا)|مش بتردوا?|مبتردوش|scam(?:mers?)?|fraud|broken|damaged|defective|wrong (?:item|product|order)|complain(?:t)?|terrible|worst|awful|angry|disappointed',
        'order' => 'طلبي|طلبيت?ي|(?:ال)?طلبيه|اوردري|شحنتي|(?:ال)?شحنه|(?:ال)?(?:اوردر|طلب) (?:بتاعي|رقم|فين|وصل|اتاخر|متاخر|لسه)|رقم (?:ال)?(?:اوردر|طلب|بوليصه)|فين (?:ال)?(?:اوردر|طلب)|م(?:ا ?)?وصلت?(?:ني|لي)?ش|لم (?:يصل|تصل)|(?:ا?ت|م)اخرت?(?:وا)?'
            .'|متاخر(?:ه)?|(?:انا )?طلبت|تم الطلب|عملت (?:اوردر|طلب|شرا)|اشتريت|استلمت|دفعت|حولت|(?:ال)?تحويل|ايصال|الغي(?:ه|ها)?|(?:ال)?الغا|ا?كنسل|استرداد|فلوسي|track(?:ing)?|my order|order (?:status|number)|where is my|not arrived|i (?:ordered|paid|bought|received)|delayed|cancel(?:lation)?|refund|money back',
        'asks_person' => 'موظف(?:ه|ين)?|خدمه (?:ال)?عملا|(?:اكلم|اتكلم مع|اتواصل(?: مع)?) ?\p{L}+|رد(?:وا)? (?:ع|علي|في)? ?(?:ال)?(?:خاص|رسايل|رساله|انبوكس)|شوف(?:وا|ي)? (?:ال)?(?:خاص|رسايل|انبوكس)|غالي(?:ه|ين)?|ارخص|موثوق(?:ين)?|مضمون(?:ه|ين)?|(?:ال)?ثقه|امان|حد (?:يرد|يكلمني|يتواصل|يساعدني)(?: \p{L}+)?|كلم(?:و|ي)?ني|اتصل(?:وا)?(?: بيا)?|مسوول|المدير|رقم(?:كم|كو)|(?:ال)?رقم (?:ال|لل)?(?:تليفون|تلفون|موبايل|واتس|واتساب|هاتف|تواصل|اتصال)(?:كم|كو)?|(?:ال)?واتس(?:اب| اب)?'
            .'|(?:ال|بال)?جمله|كميات|موزع(?:ين)?|تاجر|وظيفه|وظايف|توظيف|شغل عندكم|اشتغل مع\p{L}*|تعاون|شراكه|مندوب|تسويق|(?:ال)?ضمان|(?:ال)?(?:فرع|فروع)(?:كم|كو)?|(?:ال)?عنوان(?:كم|كو)?|مكان(?:كم|كو)|(?:ال)?(?:مكان|محل|معرض) فين|فين (?:ال)?(?:مكان|محل|معرض)(?:كم)?|محل(?:كم|كو)|انتو?ا? فين|مواعيد(?:كم)?(?: العمل)?'
            .'|اصلي(?:ه|ين)?(?= ?(?:ولا|او|[؟?]|$))|اوريجينال|تقليد|مقلد(?:ه)?|(?:هاي )?كوبي|للحامل|انا حامل|حامل في|(?:ال|لل)?حوامل|مرضع(?:ه)?|حساسيه|wholesale|bulk|distributor|jobs?|hiring|vacanc(?:y|ies)|warranty|guarantee|collaborat\w+|partnership|marketing|branch(?:es)?|address|your location|where are you|(?:opening|working) hours|phone number|whats ?app'
            .'|customer service|human|real person|agent|representative|call me|(?:talk|speak) (?:to|with)|original(?= ?(?:[?]|$))|authentic|high copy|pregnan(?:t|cy)|breastfeeding|allerg(?:y|ic)',
        'returns' => '(?:ال|لل)?(?:استرجاع|استبدال|ارجاع)|ارجع(?:ه|ها)?|(?:ا|است)بدل(?:ه|ها)?|(?:ال)?مرتجع(?:ات)?|تبديل|[اي]غير(?:ه|ها)?|تغيير|سياسه(?: \p{L}+)?|returns?|exchange|replace',
        'delivery_time' => 'مده (?:ال)?(?:شحن|توصيل)|(?:في|خلال|بعد) كام يوم|كام يوم|(?:يوصل|هيوصل|بيوصل|توصل|هتوصل|بتوصل)\p{L}* (?:امتي|في كام|بعد كام)|امتي (?:هي|بي|هت|بت|ي|ت)وصل\p{L}*|(?:how long|how many days|when)\b.*\b(?:deliver\w*|arrive|shipping|take)|delivery time',
        'shipping' => '(?:ال|لل|بال|ب|ل)?(?:شحن|توصيل|دليفري|ديليفري)(?:كم|كو)?|[به]?[تي]وصل(?:و|وا)?(?:ني|لي|ولي)?|ب?تشحنوا?|لحد البيت|shipping|delivery|deliver|ship|taw[s9]ee?l|(?:el ?)?(?:sha7n|sh7n|shahn)|be?twa[s9]alo',
        'payment' => '(?:ال|لل|بال|ب)?دفع|[اهب]د?دفع(?:ه|ها)?|(?:ال|ب|بال)?(?:فودافون(?: كاش)?|انستا ?باي|فيزا|ماستر ?كارد|تقسيط|قسط|اقساط|فاليو|كاش)|(?:عند|وقت|بعد) (?:ال)?استلام|محف[ظض]ه (?:ال)?(?:كاش|الكترونيه)|vodafone(?: ?cash)?|insta ?pay|visa|master ?card|installments?|pay|payments?|cod|cash|(?:el)?daf3|valu',
        'offers' => '(?:ال|ب|بال|لل)?(?:عرض|عروض|خصم|خصومات|تخفيض|تخفيضات|اوفر|اوفرات|كوبون|كوبونات)(?:كم|كو)?|كود (?:ال)?خصم|offers?|discounts?|sale|deals?|coupons?|promo(?: code)?|3oroo?u?d|[5k]h?asm',
        'price' => 'بي?كام|كام|ب?كم|(?:ال|بال|ب|ل|لل)?(?:سعر|اسعار|تمن|ثمن)(?:ه|ها|هم|كم|كو|كام)?|ب?قد ايه|b[ie]?kam|kam|(?:el ?)?(?:se3r|s3r|as3ar)\w*|prices?|how much|costs?',
        'buy' => '(?:ال|لل|ل)?(?:اطلب|طلب|احجز|حجز|اشتري|شرا|اوردر)(?:ه|ها|هم)?|هاخد(?:ه|ها)?|orders?|buy|purchase|a[t6]lob|ashter?e?i',
        'details' => '(?:ال)?(?:تفاصيل|معلومات|مواصفات|وصف|مميزات)(?:ه|ها)?|(?:متوفر|متاح|موجود)(?:ه|ين)?|عند(?:كم|كو|ك)(?! (?:ال)?(?:توصيل|شحن|دليفري|عرض|عروض|خصم|فرع|ضمان))|(?:في|فيه) منه(?:ا|م)?|(?:عا[يو]ز|محتاج)(?:ه|ين|ا?ها|ينها)?(?! [انت](?:عرف|سال|ستفسر|فهم))|نفسي في|حاب(?:ه|ب|به)?|اريد|ابغي'
            .'|بدور علي|بتبيعوا|مش لاقي(?:ه)?|ملق[ي]?تش|(?:ال)?(?:لينك|رابط)(?:ه|ها)?|link|(?:ال)?خاص|انبوكس|استفس(?:ار|ر)|(?:ال)?صور(?:ه|ها)?|(?:ال)?كتالوج|طريقه (?:ال)?(?:استخدام|استعمال)|[تي]ستخدم|مكونات(?:ه|ها)?|فوايد(?:ه|ها)?|details?|info(?:rmation)?|availab(?:le|ility)|in stock|do you (?:have|sell)|i (?:want|need)|looking for|interested|inbox|dm|pm|maw?go?o?u?d\w?|mwgod\w?|3a[yw][ei]?z\w*|a[yw]za?|3a?ndo?k\w*|metwaf\w*|tafa[s9]ee?l',
        'question' => 'هل|اي|ايه|فين|ازاي|امتي|كيف|ليه|(?:ال)?(?:لون|الوان|مقاس|مقاسات|خامه|حجم|وزن)(?:ه|ها)?|ب?ينفع\p{L}*|مناسب(?:ه)?|what|which|where|how|when|does|can|is (?:it|this|there)|are|sizes?|colou?rs?|material|eh|ezz?ay|fe[ie]?n|emta',
        'other' => 'عند(?:كم|كو|ك)|بتبيعوا|do you (?:have|sell)|3a?ndo?k\w*',
        'greeting' => '(?:ال|و ?عليكم ال)?سلام(?: ?عليكم)?(?: ورحمه الله)?(?: وبركاته)?|(?:صباح|مسا) (?:ال)?(?:خير|نور|فل|ورد)|اهلا(?: وسهلا| بيكم| بيك)?|مرحبا|ها+ي|هلا|هلو|الو|ازيك(?:م|و)?|اخبار(?:ك|كم|كو)(?: ايه)?|عامل(?:ين|ه)? ايه|كل (?:سنه|عام) وان\p{L}{1,2}(?: طيب(?:ين|ه)?| بخير)?|رمضان كريم|عيد (?:سعيد|مبارك)'
            .'|جمعه مباركه|hi+|hello|hey+|good (?:morning|evening|afternoon)|(?:el)?salam\w*(?: 3?a?lee?i?ko?u?m)?|ezz?aya?[kn]\w*|happy (?:eid|new year|ramadan)',
        'received' => '(?:(?:ال)?(?:اوردر|طلب|منتج|حاجه|حاجات) )?وصلت?(?:ني|لي)?(?: (?:ال)?(?:اوردر|طلب|منتج|حاجه|حاجات))?|(?:i )?(?:got|received) (?:it|my order)',
        'thanks' => 'شكرا(?: جزيلا| ليك(?:م|و)?| لك(?:م)?| لحضرتك(?:م)?)?|متشكر(?:ه|ين)?|مشكور(?:ه|ين)?|تسلم(?:وا|ي|و)?(?: ايد\p{L}{1,3})?|ربنا (?:يبارك|يخلي|يوفق|يكرم)\p{L}*(?: \p{L}+)?|جزاك(?:م)? الله(?: خيرا?)?|ميرسي|merci|thanks?(?: you| u)?|thx|sho?u?kran|mersi',
        'praise' => 'جميل(?:ه|ين)?|حلو(?:ه|ين)?|روعه|رايع(?:ه|ين)?|تحفه|[تي]جنن|ممتاز(?:ه|ين)?|جامد(?:ه|ين)?|ما ?شا ?الله|تبارك الله|بالتوفيق|موفقين|(?:الف )?مبروك|برافو|شيك|nice|beautiful|great|amazing|cool|love(?:ly)?|wow|perfect|gameel\w?|7elwa?|to7fa',
        'ack' => 'تمام|ها?(?:طلب|شوف|دخل|فكر|بص)(?:ه|ها)?|اوك(?:ي|يه)?|ok(?:ay|k)?|حاضر|طيب|ماشي|ان ?شا ?الله|باذن الله|خلاص|فهمت|ايوه|اه|نعم|لا|yes|yep|no|done|ta?mam|mashy|aywa',
    ];

    /** "كابل شحن" and "شحن سريع" are about a charger, not about delivery. */
    private const CHARGER = '/(?:كابل|كبل|وصله|سلك|محطه|قاعده|حامل|ستاند|منفذ|علبه|راس|فيشه) (?:ال)?شحن|شحن (?:سريع|لاسلكي|مغناطيسي|(?:ال)?(?:موبايل|ايفون|سماعه)|تايب|type|usb)/u';

    /** "الشحن كام" and "مقاس كام" do not ask for the price of a product. */
    private const NO_PRICE = '/(?:مقاس|حجم|وزن|طول|عدد)(?:ه|ها)? كام|كام (?:مقاس|لون|قطعه|سم|مل|متر|واط)|(?:sha7n|sh7n|shahn|tawsil) b?i?kam|(?:(?:سعر|اسعار|تكلفه|مصاريف|ب?كام) )?(?:ال)?(?:شحن|توصيل|دليفري)(?:(?: \p{L}+){0,3} (?:ب?كام|ب?كم|قد ايه))?|(?:shipping|delivery) (?:costs?|fees?|prices?)|how much (?:is |for )?(?:the )?(?:shipping|delivery)/u';

    /** A skin or hair "problem" is a question about a product, not a complaint. */
    private const CARE = '/بشر|شعر|حبوب|قشر|هالات|تساقط|تصبغ|جفاف|skin|hair|acne/u';

    private const HAPPY = '/[❤♥💕💖💗💙💚💛🧡💜🤍🖤😍🥰😘👏👍🔥💯🌹🌸🌺🌷💐✨⭐🌟🙏👌😊😻]/u';

    private const ANGRY = '/[😡🤬😠👎🤮💩]/u';

    public function __construct(private SupportCatalog $catalog, private CustomPageProducts $pages) {}

    /**
     * The answer to everything the customer wrote since our last message, as one reply.
     *
     * @return array{intent: string, confidence: null, reply: string, needs_human: bool, reason: string, provider: string, tokens: array, rule: ?string, templates: list<string>, target: ?Target, link: ?string, matched: bool}
     */
    public function answer(SupportConversation $c, bool $auto = true): array
    {
        $in = $c->messages()->where('direction', 'in')->where('id', '>', (int) $c->messages()->where('direction', 'out')->where('status', 'sent')->whereNull('meta->comment')->max('id'))
            ->latest('id')->limit(10)->get();
        $in = $in->filter(fn (SupportMessage $m) => $m->created_at->gt($in->first()->created_at->subHours(self::REPEAT_HOURS)))->reverse();
        $refs = ['posts' => array_filter([$c->post_id, ...$in->flatMap(fn ($m) => $m->meta['posts'] ?? [])]), 'links' => $in->map(fn ($m) => $m->meta['links'] ?? '')->implode(' '),
            'files' => $in->contains(fn ($m) => $m->meta['files'] ?? false)];

        return $this->decide($c->platform, $c->kind, $in->where('body', '!=', '[attachment]')->pluck('body')->implode("\n"), $refs, $this->past($c), $auto);
    }

    /**
     * @param  array{posts?: list<string>, links?: string, files?: bool}  $refs  what came with the text: ids of our posts, links, files only a person can look at
     * @param  array{templates?: list<string>, links?: list<string>, target?: ?Target}  $past  what this person got from us in the last hours (past())
     */
    public function decide(string $platform, string $kind, string $text, array $refs = [], array $past = [], bool $auto = true): array
    {
        $past += ['templates' => [], 'links' => [], 'target' => null];
        $public = $kind === 'comment';
        $lang = $this->language($text);
        ['intent' => $intent, 'keys' => $keys, 'why' => $why, 'about' => $about, 'matched' => $matched] = $this->choose($platform, $public, $text, $refs, $past['target']);
        if ($public && $platform === 'tiktok') {   // no private replies there and no links: say where to find it
            $keys = array_values(array_unique(array_map(fn ($key) => match (true) {
                $key === 'returns' => 'comment_human',
                in_array('link', self::TEMPLATES['private'][$key] ?? [], true) => 'tiktok_site',
                default => $key
            }, $keys)));
        }
        $link = $this->link($keys[0] ?? '', $about, $lang);

        $wanted = $keys;
        if (in_array($keys[0] ?? '', $past['templates'], true) && $keys[0] !== 'tiktok_site' && $about && ! in_array($link, $past['links'], true)) {
            $keys[0] = 'more';   // a second product for the same person
        }
        $keys = array_values(array_diff($keys, $past['templates']));
        if ($wanted && ! $keys && $why === null && ! in_array($wanted[0], ['thanks', 'comment_thanks'], true)) {
            $why = 'repeated';
            $keys = array_values(array_diff([$public ? 'comment_human' : 'human'], $past['templates']));
        }
        $texts = array_map(fn ($key) => $this->text($key, $lang, $about['name'][$lang] ?? '', $link).($key === 'tiktok_site' && SupportSettings::get('tiktok_bio') ? ' '.__('support_replies.bio', [], $lang) : ''), $keys);
        if ($texts && $why === null && $keys !== ['thanks'] && $auto && ! in_array('footer', $past['templates'], true) && (! $public || preg_match('~https?://~', implode($texts)))) {
            $keys[] = 'footer';
            $texts[] = $this->text('footer', $lang);
        }

        $reply = implode("\n\n", $texts);

        return ['intent' => $intent, 'confidence' => null, 'reply' => $reply, 'needs_human' => $why !== null, 'reason' => '', 'provider' => 'template', 'tokens' => [], 'rule' => $why,
            'templates' => $keys, 'target' => $about, 'link' => $link && str_contains($reply, $link) ? $link : null, 'matched' => $matched];
    }

    /**
     * What this person already got from us in the last hours, in messages and comments together.
     *
     * @return array{templates: list<string>, links: list<string>, target: ?Target}
     */
    public function past(SupportConversation $c): array
    {
        $meta = SupportMessage::query()->where(['direction' => 'out', 'status' => 'sent'])->where('created_at', '>', now()->subHours(self::REPEAT_HOURS))
            ->whereHas('conversation', fn ($q) => $q->where(['platform' => $c->platform, 'customer_id' => $c->customer_id]))->latest('id')->pluck('meta')->filter();

        return ['templates' => $meta->flatMap(fn ($m) => $m['templates'] ?? [])->unique()->values()->all(), 'links' => $meta->pluck('link')->filter()->unique()->values()->all(), 'target' => $meta->pluck('target')->filter()->first()];
    }

    /** One wording of a template with its placeholders filled in. */
    public function text(string $key, string $lang, string $name = '', ?string $link = null): string
    {
        $wordings = array_filter(array_map(trim(...), preg_split('/^\s*-{3,}\s*$/m', $this->templates()[$key][$lang])));

        return strtr(Arr::random($wordings), ['{product}' => $name, '{category}' => $name, '{words}' => $name, '{name}' => $name !== '' ? $name : __('support_replies.our_products', [], $lang), '{link}' => (string) $link]);
    }

    /** @return array<string, array{ar: string, en: string}> every template as it is used now */
    public function templates(): array
    {
        $changed = SupportSettings::get('templates');
        $all = [];
        foreach (array_keys(self::TEMPLATES['private'] + self::TEMPLATES['public']) as $key) {
            foreach (['ar', 'en'] as $lang) {
                $all[$key][$lang] = $changed[$key][$lang] ?? trans('support_replies.'.$key, [], $lang);
            }
        }

        return $all;
    }

    /** Why this text cannot be used for the template (a key of support.tpl_errors), or null. */
    public static function problem(string $key, string $text): ?string
    {
        $allowed = self::TEMPLATES['private'][$key] ?? self::TEMPLATES['public'][$key];
        preg_match_all('/\{(\w*)\}/', $text, $m);

        return match (true) {
            (bool) array_diff($m[1], $allowed) => 'placeholder',
            in_array('link', $allowed, true) && collect(preg_split('/^\s*-{3,}\s*$/m', $text))->contains(fn ($wording) => ! str_contains($wording, '{link}')) => 'link_missing',
            isset(self::TEMPLATES['public'][$key]) && preg_match('~https?://|www\.|\.(?:com|net|shop|store)\b~i', $text) === 1 => 'link_public',
            self::statesPrice($text) => 'price',
            default => null,
        };
    }

    /** A price in words: a number with a currency, or after "سعر", "بـ", "price" … unless it is a size or a quantity ("100 مل"). */
    public static function statesPrice(string $text): bool
    {
        $t = SupportCatalog::normalise((string) preg_replace('~https?://\S+~u', ' ', $text));
        $number = '(?>\d[\d.,٫]*)(?!\s*(?:مل|مللي|لتر|جم|جرام|كجم|سم|مم|متر|قطع|قطعه|واط|امبير|ml|l|g|gm|kg|cm|mm|m|pcs|pieces|w|mah)(?!\p{L}))';

        return (bool) preg_match('/\d\s*(?:جنيه|ج\.? ?م(?!\p{L})|ج(?!\p{L})|egp|l\.?e\.?(?!\p{L})|pounds?)|(?:جنيه|egp)\s*\d|(?:سعر|تمن|ثمن|تكلف|شحن|توصيل|price|cost|shipping|delivery|only|فقط)[^\d\n]{0,25}'.$number.'|(?<!\p{L})ب\s?'.$number.'/u', $t);
    }

    /**
     * What the message wants (template keys) and what it is about. `why` = a person must take over (support.rule.*); `matched` = false when no
     * rule understood it, so that the AI may try if it is switched on.
     *
     * @param  ?Target  $before  what we last talked about with this person
     * @return array{intent: string, keys: list<string>, why: ?string, about: ?Target, matched: bool}
     */
    private function choose(string $platform, bool $public, string $text, array $refs, ?array $before): array
    {
        $t = SupportCatalog::normalise((string) preg_replace('~https?://\S+~u', ' ', $text));
        $t = (string) preg_replace('/(?:ايه |اي )?راي(?:ك|كم|كو)(?: يا \p{L}+)?/u', ' ', $t);   // asked of a friend, not of us
        $pick = fn (string $intent, array $keys = [], ?string $why = null, ?array $about = null, bool $matched = true) => compact('intent', 'keys', 'why', 'about', 'matched');
        $person = [$public ? 'comment_human' : 'human'];
        $target = $this->catalog->ofPost($platform, $refs['posts'] ?? []) ?? $this->catalog->ofLink($text.' '.($refs['links'] ?? ''));

        if ($this->has('spam', $t)) {
            return $pick('spam');
        }
        if (preg_match(self::CARE, $t)) {
            $t = str_replace(['مشكله', 'مشاكل'], ' ', $t);
        }
        $thanks = $this->has('thanks', $t);
        $happy = $this->has('praise', (string) preg_replace('/(?:مش|مو|not) \p{L}+/u', ' ', $t)) || preg_match(self::HAPPY, $text);
        if ($this->has('coupon', $t)) {
            return $pick('offers', ['coupon']);
        }
        foreach (['complaint' => 'complaint', 'order' => 'order_tracking', 'asks_person' => 'general'] as $rule => $intent) {
            if ($this->has($rule, $t) || ($rule === 'complaint' && preg_match(self::ANGRY, $text))) {
                return $pick($intent, $person, $rule);
            }
            if ($rule === 'complaint' && ($thanks || $happy) && $this->has('received', $t)) {
                return $pick('positive_feedback', [$public ? 'comment_thanks' : 'thanks']);
            }
        }
        if (($refs['files'] ?? false) && ! $target) {
            return $pick('general', $person, 'attachment');
        }
        if ($this->has('returns', $t)) {
            return $pick('returns', $this->link('returns', null, 'ar') ? ['returns'] : $person, 'returns');
        }
        if ($this->has('delivery_time', $t)) {
            return $pick('shipping', ['shipping', ...$person], 'delivery_time');
        }

        $shipping = $this->has('shipping', (string) preg_replace(self::CHARGER, ' ', $t));
        $info = array_keys(array_filter(['shipping' => $shipping, 'payment' => $this->has('payment', $t)]));
        $price = $this->has('price', (string) preg_replace(self::NO_PRICE, ' ', $t));
        [$buy, $offers, $details] = [$this->has('buy', $t), $this->has('offers', $t), $this->has('details', $t)];
        $question = preg_match('/[?؟]/u', $text) || $this->has('question', $t);
        $wants = $price || $buy || $offers || $details;
        $asks = $wants || ($question && ! $info);

        // the customer's own words, when nothing surer is known or they ask for something else ("عندكم شنط؟" under a watch)
        $rest = $t;
        foreach (['price', 'buy', 'offers', 'details', 'payment', 'question', 'greeting', 'thanks', 'praise', 'ack', ...($shipping ? ['shipping'] : [])] as $rule) {
            $rest = (string) preg_replace($this->pattern($rule), ' ', $rest);
        }
        $named = ($wants || (! $public && ! $thanks)) && (! $target || $this->has('other', $t)) ? $this->catalog->ofWords($rest) : null;
        if ($named && ! ($target && $this->catalog->fits($rest, $target))) {
            $target = $named;
        }
        $unknown = ! $target && $this->catalog->says($rest);
        $about = $target ?? ($asks && ! $unknown && ($before['type'] ?? '') === 'product' ? $before : null);

        $main = match (true) {
            $about && ($price || $offers) && $about['type'] === 'product' => 'price',
            $about && $buy => 'order',
            $about && ($asks || ! $public) => $about['type'],
            $buy => 'order',
            $offers => 'offers',
            $price, $details && ! $info => 'ask',
            default => null,
        };
        if ($main === 'ask' && $unknown && $before) {
            return $pick('general', $person, 'question', matched: false);   // more than the link we sent: a person knows
        }
        if ($main || $info) {
            return $pick(match (true) {
                $price => 'price', $buy => 'purchase_intent', $offers => 'offers', $main !== null => 'availability', default => $info[0]
            }, array_values(array_filter([$main, ...$info])), about: $about, matched: $main !== 'ask' || ! $unknown);
        }
        if ($public) {
            return match (true) {
                $thanks || $happy => $pick('positive_feedback', ['comment_thanks']),
                (bool) $question => $pick('general', [], 'question', matched: false),
                default => $pick('general'),   // a tagged friend, a dot, "متابعة"
            };
        }

        return match (true) {
            $this->has('greeting', $t) => $pick('general', ['greeting']),
            $thanks => $pick('positive_feedback', ['thanks']),
            ! $question && ! $unknown => $pick('general'),   // "تمام", a heart
            $before !== null => $pick('general', $person, 'question', matched: false),
            default => $pick('general', ['ask'], matched: false),
        };
    }

    private function has(string $rule, string $text): bool
    {
        return (bool) preg_match($this->pattern($rule), $text);
    }

    private function pattern(string $rule): string
    {
        return '/(?<![\p{L}\p{N}])[وف]?(?:'.self::RULES[$rule].')(?![\p{L}\p{N}])/u';
    }

    /** Arabic, also when it is written in Latin letters ("bkam el sa3a"); English only for English. */
    private function language(string $text): string
    {
        $t = mb_strtolower((string) preg_replace('~https?://\S+~u', ' ', $text));
        $franco = '/[a-z][2357][a-z]|\b[37][a-z]{2,}|\b(?:b[ie]?kam|kam|momken|a[yw]za?|mwgod|maw?go?o?d|salam|sho?u?kran|ezz?ay\w*|me?sh|tamam|eh|regali|7?harimi|shanta|barfan|mekab|selsela|3?and\w*ko)\b/';

        return ! preg_match('/\p{Arabic}/u', $t) && preg_match('/[a-z]/', $t) && ! preg_match($franco, $t) ? 'en' : 'ar';
    }

    /** The address a template's {link} stands for. Only pages that open. */
    private function link(string $key, ?array $about, string $lang): ?string
    {
        $locale = in_array($lang, (array) setting('locales', ['ar', 'en']), true) ? $lang : (string) (setting('default_locale') ?: 'ar');
        if ($about) {
            return $this->catalog->url($about, $locale);
        }
        if ($key === 'returns') {
            return StaticPage::query()->where(['slug' => 'returns-policy', 'is_active' => true])->exists() ? route('storefront.pages.show', ['locale' => $locale, 'slug' => 'returns-policy']) : null;
        }
        $offers = $key === 'offers' ? CustomPage::query()->firstWhere(['slug' => 'offers', 'is_active' => true]) : null;

        return $offers && $this->pages->paginate($offers, [], 1)->total() > 0 ? route('storefront.custom-page', ['locale' => $locale, 'slug' => 'offers']) : route('storefront.products.index', ['locale' => $locale]);
    }
}
