# التقدّم

المرجع: `04-package-review.md` (ملفات المشروع). النطاق: R1 ← R3 ← R16 ← `v0.2.0` ✅، والباقي مؤجّل.

**الإصدار الحالي:** `v0.2.0` (2026-10-22). والحزمة مقفولة لحد ما مشروع يطلب حاجة.
**الجاي:** (`v0.3.0` بتعدد الملاك اترفع 2026-11-29.) رد دعم Kashier على شكل الـ abandon (E-K4)، وبعده باقي تجارب `docs/experiments.md`. والمشروع التجريبي: `pg-playground` على pg.rawajai.click.

## الحالة
| البند | الحالة | ملاحظة |
|---|---|---|
| R1 تنفيذ الطلب لو الـ listener فشل | ✅ | `markFulfilled()` + `payments:redispatch-unfulfilled`، والـ listener exception بقت log `critical` |
| R2 ربط webhook فواتيرك | ✅ من التوثيق | فاضل اختبار `findByGatewayReference` + log `warning` لـ `PaymentNotFound` |
| R3 الرجوع: status sync + redirect لكل دفع | ✅ | `return.sync_status` و`return.allowed_hosts` و`{status}`/`{gateway}` |
| R16 `cancelPayment()` | ✅ | E-K4: الـ abandon بيفشل على Kashier test، فالإلغاء بيكمّل محلياً. ومستنيين رد الدعم |
| طبقة الإعدادات لأي لوحة (`package-admin-refactor.md`) | ✅ الخطوات 1–4 | `GatewaySettingsManager` + `SettingsSaveResult`، ومفاتيح test/live لكل بوابة، والكونترولر بقى رفيع، والترجمة (ar/en)، وإرشادات Boost، والتوثيق في `docs/usage.md` |
| التنظيف قبل Packagist | ✅ | Pint على الكود كله، وphpstan level 6 من غير baseline |
| تعدد الملاك (طلب القالب `filament-starter`، قراره D9) | ✅ مستني الإصدار | عقد المالك وعقد المفاتيح، و`owner_key` في الجداول، وروابط webhook ورجوع لكل مالك، والأوامر بتشتغل كمالك كل دفع، و`owner` في الـ events، و`owners.required`، وعقد تخزين لصفحة الإعدادات. والتوثيق في `docs/usage.md` القسم 13 |
| بوابتا Stripe وPayPal (طلب القالب `filament-starter`) | ✅ مستني الإصدار | Checkout Sessions وOrders v2، والـ webhook بالتوقيع (Stripe) وبتأكيد PayPal، وكله بيتأكد بقراءة الدفع. والمرجع `docs/gateways/stripe.md` و`paypal.md`. ❓ دفع حقيقي على test/sandbox لسه |
| الباقي (R2 الاختبار، R4–R15، R17–R19) | ⏸️ مؤجّل | بيتعمل بس لو مشروع طلبه |

## تجربة تعدد الملاك في `pg-playground` (2026-11-28، محلي على SQLite ومفاتيح Kashier test)
- **الترقية:** دفع اتعمل بالإصدار القديم، وبعد الـ migration الجديدة فضل شغال (`owner_key` فاضي)، و`getPaymentStatus()` و`payments:reconcile` اشتغلوا عادي.
- **مالكين (`acme` بمفاتيح test الحقيقية، و`nile` بمفاتيح غلط، و`owners.required` شغال):** دفع `acme` اتعمل على Kashier واتسجل بمالكه، و`nile` مش شايفه (`PaymentNotFoundException`)، و`nile` لما عمل دفع Kashier رد "Invalid secret key" (يعني مفاتيحه هو اللي اتستخدمت)، والـ query من غير مالك رمى `MissingPaymentOwnerException`.
- **الـ webhook:** موقّع بمفتاح `acme` على رابط `acme` ‏200، وعلى رابط `nile` ‏401، ومن غير مالك 404، ومالك مجهول 404.
- **`payments:reconcile`:** دفع `acme` اتعالج كمالكه، والدفعين القديمين من غير مالك فشلوا مقفولين (متوقع مع `required`، ومكتوب في `docs/usage.md`).
- **دفع حقيقي (2026-11-29):** صاحب المشروع دفع دفعة `acme` في صفحة Kashier test بنفسه، و`payments:reconcile` (من غير webhook محلي) قراها من Kashier وخلاها `succeeded` بمالكها `acme` ومعاها رقم العملية، و`nile` مش شايفها، والـ query من غير مالك اترفض. والدفع الآلي في صفحة Kashier مش ممكن: بترجع فاضية للمتصفح الآلي وبعدها بتحظر العنوان دقيقتين، فالدفع في التجارب الجاية بيتعمل يدوي. ووصول الـ webhook الحقيقي من Kashier لسه بيتجرب على النسخة المنشورة بعد الرفع.

## قرارات
- **تعدد الملاك:** المالك بيتحدد من `PaymentOwnerContext` بس (والرابط في الـ webhook)، وعمره ما بيتاخد من محتوى الإشعار. والـ scope global على الموديلات الثلاثة، فأي query في الحزمة بيتقيد لوحده من غير ما نغيّر الـ repositories. والقراءة عبر الملاك بس في الأوامر المجدولة (`PaymentOwnership::acrossOwners`)، وبعدها كل دفع جوه `runAs()` بتاع مالكه. و`owner_key` نص مش null (فاضي من غير مالك) علشان الـ unique يفضل شغال على MySQL. والـ `reference` فضل فريد على مستوى التطبيق، ومعرّفات البوابة كمان (الـ lookup متقيد بالمالك، والتكرار بيفشل مقفول). ومنع تكرار الـ webhook بقى لكل مالك.
- **مفاتيح المالك:** `GatewayCredentialsResolver` بيرجّع مفاتيح بتتحط فوق الـ config، وخدمات البوابات بقت `bind`، و`GatewayManager` بيخزن نسخة لكل (مالك + hash الإعدادات)، فتغيير المفاتيح بيبني نسخة جديدة من غير restart.
- **R1:** الآلية مفعّلة افتراضياً (مفيش تطبيقات شغالة بالحزمة لسه). والدفع `refunded` بالكامل مش بيتعاد إطلاقه.
- **R16:** `cancelPayment()` بيرجّع `PaymentStatus`، ومبيرميش exception لو الدفع مش مفتوح. وفي Kashier بنقرا الـ session بعد الـ abandon علشان الدفع اللي اتعمل قبلها بلحظة يفضل مدفوع. والـ client capability منفصلة (`KashierSessionCancellationInterface`) علشان منكسرش أي implementation موجودة.
- **R3:** الـ sync عن طريق `getPaymentStatus()` بتاع الـ service (نفس قواعد الثقة)، والـ throttle بـ `cache->add` من غير ما نعمل release. والـ redirect لكل دفع بيتأكد منه مرتين: وقت الإنشاء (exception)، ووقت الرجوع (fallback للقالب).
- **R1:** أي exception في الـ listener بعد الـ commit بتتسجل ومبتترميش، لأن الـ retry من البوابة بيرجع duplicate ومبيفيدش.
- **E-K4:** فشل الـ abandon في Kashier مش بيوقّف `cancelPayment()`: قراءة الـ session هي اللي بتقرر، والـ session المفتوحة بتتلغي محلياً زي Fawaterk. وطلب الـ abandon نفسه متغيّرش (بيبعت `Authorization` زي ما هو) لحد ما الدعم يرد.

- **الإعدادات:** الحفظ بيرجّع كل التحذيرات (`warnings`)، والكونترولر بيعرض أولها زي الأول. ومفاتيح الـ gateways في الحفظ بتفضل `id` الصف. وأي secret بييجي بقيمة الـ placeholder بيتجاهل.
- **PHPStan:** level 6 من غير baseline، وأي كود جديد لازم يعدّي نضيف. والـ arrays اللي جاية من البوابات أو الـ metadata نوعها `array<mixed>`.
- **الترجمة:** الـ `label` و`display_name` والخيارات في الـ config مفاتيح `payment-gateway::admin.*`، و`Support\Translation::get()` بيرجّع القيمة زي ما هي لو مفيش ترجمة. والمدير بيرجّع النصوص مترجمة جاهزة لأي لوحة. ورسائل `EnvironmentManager` الداخلية فضلت إنجليزي.
- **مفاتيح test/live:** بتتحسب في `config/payment-gateway.php` (مفتاح الوضع الأول، وبعده القديم)، فمفيش تعديل في الـ gateways. والحفظ بينقل القيم القديمة لوضعها، وبيخلّي المفاتيح القديمة نسخة من الوضع الشغال (أو فاضية)، عشان أي config منشور قديم يفضل شغال. وأي مفتاح فيه `BASE_URL` مقفول.

## آخر إيداع
- `chore(phpstan): fix level-6 findings and drop the baseline` (فوق `style: apply pint`)
- `chore(release): v0.2.0` (babe4f5)، وبعده E-K4: `cancelPayment()` في Kashier بيكمّل لو الـ abandon فشل
