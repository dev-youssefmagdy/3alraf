<?php

use App\Models\StaticPage;
use Illuminate\Database\Migrations\Migration;

/**
 * Public "Exchange & Returns Policy" page: /{locale}/page/returns-policy (linked from the footer with the other static pages
 * and from the checkout note). Created only when missing, so text an admin already wrote under this slug is never overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        StaticPage::firstOrCreate(['slug' => 'returns-policy'], [
            'is_active' => true,
            'title' => ['ar' => 'سياسة الاستبدال والاسترجاع', 'en' => 'Exchange & Returns Policy'],
            'content' => [
                'ar' => <<<'AR'
نحرص في «ع الرف» على أن يصلك طلبك سليماً ومطابقاً لما اخترته. برجاء قراءة السياسة التالية قبل تأكيد الطلب.

المعاينة عند الاستلام:
- من حقك معاينة الشحنة في وجود مندوب التوصيل قبل استلامها.
- إذا وجدت منتجاً تالفاً أو مختلفاً عن طلبك، أبلغ المندوب في نفس الوقت وارفض استلام الشحنة.
- يمكنك رفض استلام الطلب وقت التسليم إذا لم يكن مطابقاً.

بعد الاستلام:
- بعد استلام الطلب وقبوله من المندوب، لا يوجد استرجاع ولا استبدال.
- أي ملاحظة عن منتج تالف أو خطأ في الطلب يجب إبلاغها للمندوب وقت الاستلام؛ لا تُقبل البلاغات بعد انصراف المندوب.

الحد الأدنى للطلب:
- الحد الأدنى لقيمة الطلب 300 جنيه مصري (قيمة المنتجات من غير مصاريف الشحن).

للاستفسار:
تواصل معنا من خلال وسائل الاتصال الموضحة أسفل الموقع وسنكون سعداء بمساعدتك.
AR,
                'en' => <<<'EN'
At 3alraf we want your order to arrive intact and exactly as you chose it. Please read this policy before placing an order.

Inspection on delivery:
- You may inspect your parcel in the presence of the courier before accepting it.
- If an item is damaged or is not what you ordered, tell the courier on the spot and refuse the parcel.
- You may refuse the order at the time of delivery if it does not match what you ordered.

After delivery:
- Once the order has been delivered and accepted, it cannot be returned or exchanged.
- A damaged or wrong item must be reported to the courier at delivery; reports made after the courier has left are not accepted.

Minimum order:
- The minimum order value is 300 EGP (products value, shipping not included).

Questions:
Contact us through the channels listed at the bottom of the site and we will be glad to help.
EN,
            ],
        ]);
    }

    public function down(): void
    {
        // Kept on purpose: the page is store content (an admin may have edited it); nothing is deleted on rollback.
    }
};
