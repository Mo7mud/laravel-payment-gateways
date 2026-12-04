# دليل استخدام `mo7mud/laravel-payment-gateway`

> الدليل ده بيشرح الإصدار الحالي زي ما هو في الكود. أي حاجة لسه متعملتش متعلّم عليها **(مخطط)**، ورقمها من المراجعة (R1، R3، R16...).

## 1. الفكرة في سطرين
الحزمة بتغلّف أكتر من بوابة (حالياً Kashier وFawaterk وStripe وPayPal) ورا API واحد. **هي وحدها اللي بتغيّر حالة الدفع**، وبتبلّغ التطبيق بالـ Events. التطبيق عمره ما يصدّق صفحة الرجوع أو query string. التطبيق بيسمع `PaymentSucceeded` وينفّذ الطلب.

```
التطبيق ── createPayment ──► PaymentService ──► Gateway (Kashier/Fawaterk/Stripe/PayPal)
   ▲                              │  ▲
   │ Events (بعد الـ commit)       │  └── webhook / status query / reconcile
   └──────────────────────────────┘
```

## 2. التثبيت
```bash
composer require mo7mud/laravel-payment-gateway
php artisan migrate
# اختياري
php artisan vendor:publish --tag=payment-gateway-config
```
- المتطلبات: PHP ^8.2، Laravel 11/12/13، و`ext-json` و`ext-mbstring`
- الـ Provider بيتسجّل لوحده (auto-discovery)
- **الـ scheduler لازم يكون شغال** (`* * * * * php artisan schedule:run`)، لأن الحزمة بتسجّل `payments:reconcile` و`payments:redispatch-unfulfilled` كل 5 دقايق، و`payments:prune-webhooks` يومياً

### الجداول
| المفتاح | الاسم الافتراضي | المحتوى |
|---|---|---|
| `tables.payments` | `gateway_payments` | دفعة لكل reference |
| `tables.refunds` | `gateway_payment_refunds` | دفتر الـ refunds (ledger) |
| `tables.webhook_events` | `gateway_payment_webhook_events` | كل webhook جه، علشان الـ idempotency والمراجعة |
| — | `payment_integration_packages/gateways` | مفاتيح التشغيل في صفحة الأدمن |

الـ migrations بترفض تلمس جدول بنفس الاسم لو الحزمة مش هي اللي عاملاه.

## 3. الإعدادات (`.env`)
### Kashier
| المتغير | ملاحظة |
|---|---|
| `KASHIER_ENVIRONMENT` | `test` أو `live`، وبيختار أنهي مجموعة مفاتيح شغالة |
| `KASHIER_TEST_MERCHANT_ID` / `KASHIER_LIVE_MERCHANT_ID` | `MID-xxx` |
| `KASHIER_TEST_PAYMENT_API_KEY` / `KASHIER_LIVE_PAYMENT_API_KEY` | بيتحقق بيه من توقيع الـ webhook وصفحة الرجوع |
| `KASHIER_TEST_SECRET_KEY` / `KASHIER_LIVE_SECRET_KEY` | header اسمه `Authorization` في الـ API calls |
| `KASHIER_MERCHANT_ID` / `KASHIER_PAYMENT_API_KEY` / `KASHIER_SECRET_KEY` | القديمة: بتتستخدم لو مفتاح الوضع الحالي فاضي. وصفحة الإعدادات بتخليها نسخة من الوضع الشغال |
| `KASHIER_RETURN_URL` | الافتراضي لـ `merchantRedirect` (ممكن يتغيّر لكل دفع بـ `returnUrl`) |
| `KASHIER_SERVER_WEBHOOK_URL` | بيتبعت كـ `serverWebhook` مع كل session |
| `KASHIER_ALLOWED_METHODS` | الافتراضي `card,wallet`. التقسيط وBNPL ممنوعين عن قصد |
| `KASHIER_EXPIRE_MINUTES` | صلاحية الـ session (الافتراضي 30) |
| `KASHIER_DISPLAY` | `ar` أو `en` |
| `KASHIER_ENABLE_3DS` / `KASHIER_FAILURE_REDIRECT` / `KASHIER_MAX_FAILURE_ATTEMPTS` | |

### Fawaterk
| المتغير | ملاحظة |
|---|---|
| `FAWATERK_ENVIRONMENT` | `test` (staging.fawaterk.com) أو `live` (app.fawaterk.com)، وبيختار أنهي مجموعة مفاتيح شغالة |
| `FAWATERK_{TEST,LIVE}_CLIENT_ID` / `FAWATERK_{TEST,LIVE}_CLIENT_SECRET` | OAuth client credentials، والـ token بيتخزن في الـ cache |
| `FAWATERK_{TEST,LIVE}_VENDOR_API_KEY` | HMAC الـ webhooks |
| `FAWATERK_CLIENT_ID` / `FAWATERK_CLIENT_SECRET` / `FAWATERK_VENDOR_API_KEY` | القديمة: بتتستخدم لو مفتاح الوضع الحالي فاضي |
| `FAWATERK_SUCCESS_URL` / `FAIL_URL` / `PENDING_URL` / `BACK_URL` | الـ success والـ back بيتغيّروا لكل دفع. الـ fail والـ pending من الـ config بس (R4) |
| `FAWATERK_WEBHOOK_URL` | **لازم** يكون فيه `_json`، وإلا بيترفض |

### عامة
| المفتاح | الافتراضي | ملاحظة |
|---|---|---|
| `PAYMENT_GATEWAY_ROUTE_PREFIX` | `payment-gateway` | |
| `routes.middleware` | `['api','throttle:600,1']` | لو الـ `api` group عندك فيه middlewares بتعدّل في الردود، شيله (R5) |
| `PAYMENT_GATEWAY_RETURN_REDIRECT_URL` | فاضي ← JSON | قالب فيه `{reference}` و`{status}` و`{gateway}` و`{error}` |
| `PAYMENT_GATEWAY_RETURN_ALLOWED_HOSTS` | فاضي | الـ hosts المسموحة لـ `return_redirect_url` لكل دفع، ومفصولة بـ `,` |
| `PAYMENT_GATEWAY_RETURN_SYNC_STATUS` | `true` | بيسأل البوابة عن الحالة لما العميل يرجع والدفع لسه مفتوح |
| `PAYMENT_GATEWAY_LOG_CHANNEL` | القناة الافتراضية | الأفضل قناة `payments` لوحدها |
| `PAYMENT_GATEWAY_ADMIN_ENABLED` | `false` | صفحة إعدادات بتكتب في `.env`، ولازمها Gate ability (تحت: صفحة الإعدادات) |

### إعدادات من قاعدة البيانات بدل `.env`
لو التطبيق بيخزن المفاتيح في DB، حطها في `config()` من `boot()` في provider بتاعك **قبل** ما أي حاجة من الحزمة تتعملها resolve (الـ gateways بتتبني lazy):
```php
config(['payment-gateway.kashier.secret_key' => decrypt($row->value)]);
```

ولو المفاتيح بتختلف حسب المالك (مستأجر في SaaS)، استخدم `GatewayCredentialsResolver` بدل كده (القسم 13).

### صفحة الإعدادات (`GatewaySettingsManager`)
الحزمة فيها صفحة Blade جاهزة، وفيها كمان خدمة `Admin\GatewaySettingsManager` اللي فيها كل المنطق، علشان أي لوحة (Blade، أو Filament، أو Livewire، أو API) تبني الفورم بتاعها من غير ما تكرره.

**التفعيل:**
- `PAYMENT_GATEWAY_ADMIN_ENABLED=true` بيفعّل الصفحة الجاهزة (`{admin.route_prefix}`، والافتراضي `payment-gateway/settings`). والخدمة نفسها شغالة حتى لو الصفحة مقفولة.
- `PAYMENT_GATEWAY_ADMIN_PERMISSION=<ability>`: اسم Gate ability. ولو فاضي، الإعدادات مقفولة على الكل (403).
- الحفظ بيكتب في `.env`، فلازم يكون writable من الـ web user. وأي مفتاح فيه `BASE_URL` مقفول ومبيتحفظش.

**الدوال:**
| الدالة | بترجّع |
|---|---|
| `canAccess(?$user)` / `authorize(?$user)` | `bool` / بترمي 403 |
| `gateways()` | لكل بوابة: `display_name`، و`id`، و`enabled`، و`package_enabled`، و`mode` (فيه `current`)، و`credentials['test'\|'live']`، و`settings`، و`webhook_url`، و`return_url` |
| `fields()` | كل الحقول بمفتاح الـ env: `label`، و`type` (`text`/`secret`/`url`/`number`/`boolean`/`select`)، و`options`، و`min`/`max`، و`rules`، و`value` |
| `values()` | القيم الحالية. والـ secret المتخزن بيرجع `SECRET_PLACEHOLDER` ومبيرجعش قيمته أبداً |
| `packages()` | مفاتيح تشغيل الحزم والبوابات (البوابة بـ `id` الصف) |
| `rules()` | قواعد الـ validation لنفس شكل الـ input |
| `save($input, $context)` | `SettingsSaveResult` (`environmentKeys`، و`warnings`، و`firstWarning()`)، أو `ValidationException` (الأخطاء بـ `env.<KEY>`) |

**قواعد الحفظ:**
- القيمة الفاضية أو `SECRET_PLACEHOLDER` مبتمسحش القيمة المتخزنة.
- تغيير الوضع (`<GW>_ENVIRONMENT`) بيسيب مفاتيح الوضعين متخزنة، والمفاتيح القديمة (من غير `TEST`/`LIVE`) بتبقى نسخة من الوضع الشغال.
- بعد الحفظ بيتعمل `config:clear` لو الـ config متكيّش، و`queue:restart`، وأي حاجة محتاجة تدخّل منك بترجع في `warnings`.

**الترجمة:** الـ labels والخيارات والـ `display_name` بترجع مترجمة بلغة الطلب (ar/en جوه الحزمة). والقيم في `admin.packages` في الـ config هي مفاتيح `payment-gateway::admin.*`، ولو كتبت نص عادي بيتعرض زي ما هو. ولتعديل النصوص:
```bash
php artisan vendor:publish --tag=payment-gateway-translations
```

**مثال من أي لوحة (controller عادي):**
```php
use Illuminate\Http\Request;
use Mo7mud\LaravelPaymentGateway\Admin\GatewaySettingsManager;

final class PaymentSettingsController
{
    public function edit(GatewaySettingsManager $settings)
    {
        $settings->authorize();

        // كل بوابة tab: mode فوق، وبعده credentials['test'] و['live']، وبعده settings
        return view('admin.payment-settings', ['gateways' => $settings->gateways()]);
    }

    public function update(Request $request, GatewaySettingsManager $settings)
    {
        $settings->authorize();

        // input: env[KEY]، وgateways[id] => bool، وpackages[package] => bool
        $result = $settings->save($request->only('env', 'gateways', 'packages'), [
            'user_id' => $request->user()?->getAuthIdentifier(),
            'ip' => $request->ip(),
        ]);

        return back()
            ->with('success', __('payment-gateway::admin.messages.saved'))
            ->with('warning', $result->firstWarning());
    }
}
```
- **في Filament أو Livewire:** حوّل كل field لـ input حسب `type`، واسمه `env.<key>`. والـ `secret` يبقى password فاضي، والـ `select` من `options`. وبعدين مرّر الـ state لـ `save()`، والـ `ValidationException` بتتعرض على الحقول بنفس الأسماء.

## 4. إنشاء دفع
```php
use Mo7mud\LaravelPaymentGateway\Services\PaymentService;
use Mo7mud\LaravelPaymentGateway\DTOs\{CreatePaymentRequest, CustomerData};
use Mo7mud\LaravelPaymentGateway\ValueObjects\{Money, Currency};

$result = app(PaymentService::class)->createPayment('kashier', new CreatePaymentRequest(
    paymentReference: 'XP-01JB3...',                  // فريد ومش بيتكرر (ULID)
    amount: Money::fromDecimal('150.00', Currency::egp()),
    customer: new CustomerData(id: '42', name: 'Ahmed Ali', email: 'a@x.com', phone: '010...'),
    returnUrl: route('my.return', ['ref' => 'XP-01JB3...']),
    metadata: ['cart_item_name' => 'Ride #123'],      // Fawaterk بيستخدمها كاسم للمنتج
));

return redirect()->away($result->checkoutUrl);       // ⚠️ ممكن تبقى null (فوري direct)
```
**قواعد:**
- **متناديهاش جوه `DB::transaction`** بتاعك (R8): هيحصل HTTP call والـ locks ماسكة، والـ events هتتأجل
- نفس الـ reference بنفس المبلغ يرجّع نفس النتيجة (idempotent). لو المبلغ أو البوابة اختلفوا ← `PaymentReferenceConflictException`
- لو إنشاء فشل أو اتقطع، بيتعمل retry أوتوماتيك بـ merchant order id جديد (`<ref>-A2-xxxxxx`)
- المبلغ اللي البوابة رجّعته بيتقارن بالمطلوب ← `PaymentAmountMismatchException`

### Metadata خاصة بكل بوابة
| المفتاح | البوابة | التأثير |
|---|---|---|
| `fawaterk_payment_method_id` | Fawaterk | يختار وسيلة (من `getTrPaymentmethods`) |
| `fawaterk_redirect_option` | Fawaterk | `true` = يفضل على الصفحة الـ hosted حتى لو فيه وسيلة متختارة |
| `fawaterk_due_date` | Fawaterk | آخر ميعاد للدفع (الافتراضي عندهم +2 يوم) |
| `fawaterk_mobile_wallet_number` | Fawaterk | Meeza direct |
| `fawaterk_lang` / `fawaterk_list_style` | Fawaterk | لغة وشكل الصفحة |
| `fawaterk_tr_number` | Fawaterk | الرقم اللي بيظهر للتاجر |
| `return_redirect_url` | الكل | redirect خاص بالدفع ده بعد الرجوع (http/https، والـ host لازم يكون في `return.allowed_hosts`، وإلا `createPayment` بترمي `InvalidArgumentException`) |
| `cart_items` | Fawaterk | `[{name, price, quantity}]`، والمجموع **لازم** يساوي المبلغ |
| `forward_metadata_keys` (config) | الاتنين | مفاتيح إضافية بتتبعت للبوابة غير `payment_reference` |

### نتيجة فوري (Fawaterk direct)
`checkoutUrl = null`، و`metadata` جواها `fawaterk_payment_data_type = reference` و`fawaterk_reference_number` و`fawaterk_reference_expire_date`. اعرضهم للعميل، والدفع هيتأكد بعدين من الـ webhook.

## 5. الحالات
```
initiating → pending → processing → succeeded → partially_refunded → refunded
     ↓          ↓          ↓
creation_failed  failed / cancelled / expired ──(دفع اتأكد متأخر)──► succeeded (late_payment=true)
```
- `isPaid()`: succeeded، refunding، partially_refunded، refunded
- أي تحديث جاي متأخر أو بترتيب غلط (STALE) **بيتجاهل** ومبيرميش exception

## 6. الـ Events (بتطلع بعد الـ commit، وفيها scalars بس)
| Event | الحقول | تعمل إيه |
|---|---|---|
| `PaymentSucceeded` | `paymentReference`, `gateway`, `latePayment` | **نفّذ الطلب هنا**. لو `latePayment=true` طبّق سياسة الدفع المتأخر |
| `PaymentClosed` | + `status` (failed/cancelled/expired) | الغي الحجز أو ارجع لاختيار وسيلة الدفع |
| `PaymentAttemptFailed` | + `gatewayStatus`, `reason` | محاولة واحدة فشلت والدفع لسه مفتوح (العميل ممكن يحاول تاني) |
| `PaymentRefunded` | + `refundedMinor`, `currency`, `fullyRefunded`, `source` | حدّث حسابات التطبيق |
| `LatePaymentReceived` | + `previousStatus` | تنبيه للمراجعة |
| `PaymentStatusChanged` | + `from`, `to`, `source` | لوج أو audit |

### ⚠️ عقد الـ listener (Integration contract)
1. **Idempotent**: نفس الـ event ممكن يوصل أكتر من مرة (إعادة الإطلاق تحت، أو queue retry)
2. **أكّد التنفيذ بـ `markFulfilled()`**: بعد ما تتعامل مع `PaymentSucceeded` (نفّذت الطلب، أو قررت ترجّع الفلوس في حالة `latePayment`)، نادي `markFulfilled` **جوه نفس الـ transaction** بتاع التنفيذ:
   ```php
   DB::transaction(function () use ($event, $payments) {
       $order = Order::where('payment_reference', $event->paymentReference)->lockForUpdate()->firstOrFail();
       if (!$order->is_paid) {
           $order->markPaid();
       }
       $payments->markFulfilled($event->paymentReference); // idempotent: بترجّع false لو اتعلّم قبل كده
   });
   ```
   - لو الدفع مش `isPaid()` بترمي `PaymentNotPaidException`
   - أي دفع `succeeded` أو `refunding` أو `partially_refunded` من غير `fulfilled_at`، وعدّى عليه `fulfilment.older_than_minutes` (10)، بيطلع له `PaymentSucceeded` تاني من `payments:redispatch-unfulfilled`. ده بيحصل بـ backoff من 5 دقايق لحد 6 ساعات، ولحد `fulfilment.max_dispatches` (10) مرات، وبعدها log `critical` (`payment.fulfilment_redispatch_exhausted`) والقرار يدوي
   - الدفع اللي اترجّع بالكامل (`refunded`) مش بيتعاد إطلاقه
   - لو التطبيق مش عايز الآلية دي: `PAYMENT_GATEWAY_REDISPATCH_UNFULFILLED=false`
3. **الـ exception في الـ listener مش بتوقّع العملية**: الحالة اتعملها commit خلاص، فالحزمة بتسجّل log `critical` (`payment.listener_failed`) ومعاه الـ exception، وبتكمّل باقي الـ events، والـ webhook بيرجع 200. والتعافي بيحصل من إعادة الإطلاق مش من retry البوابة
4. متنفّذش الطلب من صفحة الرجوع

## 7. الـ Routes
| Route | الاستخدام |
|---|---|
| `POST {prefix}/webhooks/{gateway}/{type?}` | Kashier: `/webhooks/kashier`. Fawaterk: `/webhooks/fawaterk/paid_json` و`/failed` و`/cancel` و`/refund` | Stripe: `/webhooks/stripe`. PayPal: `/webhooks/paypal` 
| `GET\|POST {prefix}/return/{gateway}` | رجوع العميل. الـ query مش بيغيّر الحالة، بس ممكن يتسأل الـ API (تحت). وبعدها redirect أو JSON |
| `POST {prefix}/owners/{owner}/webhooks/{gateway}/{type?}` | نفس الـ webhook لمالك واحد (`payment-gateway.owner.webhook`). التوقيع بيتراجع بمفاتيح المالك ده (القسم 13) |
| `GET\|POST {prefix}/owners/{owner}/return/{gateway}` | نفس الرجوع لمالك واحد (`payment-gateway.owner.return`) |

أكواد الرد على الـ webhook: `401` توقيع غلط، و`200` اتعالج أو اتجاهل أو فشل بشكل نهائي، و`503` غلطة مؤقتة أو مشكلة في الإعدادات (هيتبعت تاني)، و`500` خطأ مش متوقع، و`409` مكرر (Kashier).

### صفحة الرجوع
1. **التوقيع:** البوابة بتتحقق منه (Kashier). والـ query عمره ما يغيّر الحالة
2. **الـ sync (`return.sync_status`، الافتراضي `true`):** لو الدفع لسه `pending` أو `processing`، الحزمة بتسأل البوابة مرة واحدة بـ `getPaymentStatus()` قبل الـ redirect، فالعميل بيشوف الحالة الحقيقية حتى لو الـ webhook لسه موصلش. ولو حصل نجاح، بيطلع `PaymentSucceeded` عادي
   - **الـ throttle:** مرة واحدة لكل دفع كل `return.sync_lock_seconds` (10) ثواني، عن طريق الـ cache
   - **لو البوابة مردّتش:** بيتسجل log `warning` (`payment.return_sync_failed`)، والـ redirect بيكمّل بالحالة المتخزنة
3. **الـ redirect:**
   - لو الدفع اتعمل بـ `metadata['return_redirect_url']`، والـ host بتاعه موجود في `return.allowed_hosts`، بيتعمل redirect عليه
   - غير كده، بيتعمل redirect على القالب `return.redirect_url`
   - ولو القالب فاضي، الرد بيبقى JSON: `payment_reference` و`status` و`error`
   - **الـ placeholders** في الاتنين: `{reference}` و`{status}` و`{gateway}` و`{error}`

لو عندك route خاص بيك (جسر مثلاً)، `handleReturn()` بيعمل الـ sync نفسه، ونتيجته في `localStatus`:
```php
$ret = $payments->handleReturn(new PaymentReturnRequest($request->query()), 'kashier'); // بيتحقق من التوقيع، وبيعمل sync لو مفعّل
$ret->localStatus; // الحالة المتخزنة بعد الـ sync (null لو الدفع متعرفش)
```

## 8. Status / Reconcile
```php
$payments->getPaymentStatus(new PaymentStatusRequest('XP-...'));  // Kashier: session، وFawaterk: getTransactionData
$payments->reconcilePayment(new PaymentStatusRequest('XP-...'));  // Kashier: بيدوّر في الـ orders (أدق)، وبيحدّث الـ refunds
```
- `payments:reconcile --limit= --minutes=`: المدفوعات المفتوحة اللي بقالها أكتر من `stale_minutes` (15) من غير تحديث، مع exponential backoff من 5 دقايق لحد 6 ساعات، ولمدة `max_age_days` (30). الأمر ده كمان بيعمل expire بعد الصلاحية + 30 دقيقة grace

## 9. Refund
```php
$payments->refund(new RefundPaymentRequest(
    paymentReference: 'XP-...',
    amount: Money::fromDecimal('50.00', Currency::egp()),   // null = الباقي كله
    reason: 'Ride cancelled',
    idempotencyKey: 'refund-booking-123',                   // مهم لو عملت retry
));
```
- بيتحجز صف `pending` في الـ ledger الأول، علشان مفيش refund أكتر من المبلغ حتى لو جم طلبين في نفس الوقت
- Kashier: الرد بيرجع على طول. Fawaterk: **pending** لحد ما webhook الـ refund يوصل (approval flow)
- لو النتيجة مش معروفة (timeout): الصف بيفضل pending و`outcome_unknown=true`، والقرار يتاخد يدوي بـ:
  `php artisan payments:resolve-refund {uuid} succeeded|failed --reference=`

## 10. الإلغاء
```php
$status = $payments->cancelPayment('XP-...'); // PaymentStatus بعد الإلغاء
if ($status->isPaid()) {
    // العميل دفع قبل الإلغاء بلحظة: PaymentSucceeded طلع، وطبّق سياستك (تنفيذ أو refund)
}
```
- **إمتى بيشتغل:** الدفع لازم يكون `pending` أو `processing` أو `creation_failed`، وبيتقفل `cancelled` وبيطلع `PaymentClosed`. ولو الدفع مش مفتوح، بيرجع حالته زي ما هي من غير أي تغيير
- **`initiating`:** بيرمي `PaymentCreationInProgressException`، فحاول تاني بعد شوية
- **Kashier:** بيحاول يترك الـ session (abandon بـ `PATCH`، ومفيش cancel في Kashier)، وبعدين بيقرا حالتها. لو كانت اتدفعت قبلها، الدفع بيفضل مدفوع (مش late). ولو الـ abandon فشل (على test بيفشل دايماً، E-K4)، بيتسجل log `warning` (`payment.kashier_abandon_failed`) والإلغاء بيبقى محلي بس، فالصفحة ممكن تفضل تقبل الدفع لحد ما مدتها تخلص
- **Fawaterk:** مفيش API للإلغاء، فالإلغاء محلي بس، والصفحة أو كود فوري بيفضل ينفع يتدفع لحد ما مدته تخلص
- **الدفع المتأخر:** أي دفع بيتأكد بعد الإلغاء بيتسجل `late_payment` ويطلع `LatePaymentReceived` + `PaymentSucceeded(latePayment: true)`
- **لو البوابة فشلت:** لو قراءة الحالة نفسها فشلت، الـ exception بيترمي ومفيش حاجة بتتغيّر، فحاول تاني

## 11. الاختبار
- `Testing\MockGateway` + `InMemory*Repository` + `InMemoryTransactionRunner` = اختبارات للتطبيق من غير DB ولا HTTP (الأمثلة في `tests/Unit/Webhooks/WebhookIdempotencyTest.php`)
- لو بتستخدم `Illuminate\Events\Dispatcher` من غير container في الاختبار: `$dispatcher->setTransactionManagerResolver(fn () => null)`
- اختبارات التكامل الحقيقية: `tests/Integration/*` + `tests/Fixtures/kashier.env` (ممنوع يترفع على Git)
- كروت وأرقام الاختبار في `docs/gateways/*.md`

## 12. Checklist الإطلاق
- [ ] مفاتيح live، و`*_ENVIRONMENT=live`، و`APP_DEBUG=false`
- [ ] الـ webhook URLs متسجلة في لوحة البوابة (Fawaterk: 4 URLs، والـ paid فيه `_json`)
- [ ] الـ cron بتاع `schedule:run` شغال، ومتأكد إن `payments:reconcile` بيشتغل (اتأكد من اللوج)
- [ ] قناة لوج `payments` + تنبيه على `critical`
- [ ] الـ listener بتاع `PaymentSucceeded` idempotent وبينادي `markFulfilled()`، وتنبيه على `payment.listener_failed` و`payment.fulfilment_redispatch_exhausted`
- [ ] دفعة حقيقية صغيرة + refund ليها على كل بوابة

## 13. أكتر من مالك (SaaS)
لو التطبيق فيه مستأجرين، وكل واحد ليه حساب تاجر ومفاتيح لوحده. والتطبيق الفردي مش محتاج أي حاجة من دي: كل حاجة بتشتغل زي الأول.

**1. المالك الحالي:** اربط `Contracts\PaymentOwnerContext`. الـ `current()` بترجع المفتاح العام للمستأجر الحالي (ULID مثلاً، لحد 64 حرف `[A-Za-z0-9_-]`)، و`run($owner, $callback)` بتدخل التطبيق في المستأجر ده وترجّعه زي ما كان، وبترمي `UnknownPaymentOwnerException` لو المالك مش موجود.
```php
$this->app->singleton(PaymentOwnerContext::class, TenantPaymentOwner::class);
```

**2. المفاتيح:** اربط `Contracts\GatewayCredentialsResolver`. الـ `resolve($gateway, $owner)` بترجع array بنفس مفاتيح `config('payment-gateway.<gateway>')` (`payment_api_key` و`secret_key` و`merchant_id` و`environment` و`webhook_url` و`return_url`...)، واللي ترجعه بيتحط فوق الـ config. وبتتنادى كل مرة الـ gateway بيتطلب، فخلّيها تقرا من كاش، وعمرها ما ترجّع مفاتيح مالك تاني.
```php
public function resolve(string $gateway, ?string $owner): array
{
    return $owner === null ? [] : $this->tenantSettings($owner)->gateway($gateway); // decrypted
}
```
الـ `GatewayManager` بيبني gateway لكل مالك ولكل مفاتيح، ولو المفاتيح اتغيرت بيتبني من جديد لوحده. و`GatewayManager::forget()` بيمسح المبني كله.

**3. الجداول:** كل صف في `gateway_payments` و`gateway_payment_refunds` و`gateway_payment_webhook_events` فيه `owner_key` (فاضي من غير مالك). وأي query بيتقيد بالمالك الحالي، وأي صف جديد بياخده، ومحدش يقدر يغيّره. ومنع تكرار الـ webhook بقى لكل مالك. والـ `reference` لازم يفضل فريد على مستوى التطبيق كله (استخدم ULID).

**4. الـ webhooks والرجوع:** كل مالك يحط في لوحة البوابة الروابط اللي فيها مفتاحه: `route('payment-gateway.owner.webhook', ['owner' => $tenant->ulid, 'gateway' => 'kashier'])`، وكذلك `payment-gateway.owner.return`. والأحسن ترجّعها من الـ resolver في `webhook_url` و`return_url`. والـ middleware `EnterPaymentOwner` بيدخل المالك من الرابط قبل التحقق، فالتوقيع بيتراجع بسره هو، ومحتوى الإشعار عمره ما بيحدد المالك.

**5. الأوامر المجدولة:** `payments:reconcile` و`payments:redispatch-unfulfilled` بيقروا كل الملاك، وبيعالجوا كل دفع جوه `run()` بتاع مالكه، فالـ queries والمفاتيح بتاعته هو. و`payments:resolve-refund` بيشتغل كمالك الاسترداد. و`payments:prune-webhooks` بيمسح لكل الملاك بنفس المدة.

**6. الـ events:** كل event فيه `owner` (المفتاح العام، أو null)، علشان الـ listener، حتى لو queued، يشتغل كمالك الدفع.

**7. الإغلاق عند الشك:** `PAYMENT_GATEWAY_OWNERS_REQUIRED=true` (`owners.required`). ساعتها أي query أو دفع جديد من غير مالك بيرمي `MissingPaymentOwnerException`، والـ webhooks والرجوع مش بتتقبل غير على روابط الملاك (غير كده `404`، والمالك المجهول `404`). والصفوف القديمة اللي اتعملت قبل الملاك (`owner_key` فاضي) مش بتتعالج في الوضع ده، فانقلها لمالكها قبل ما تفعّله.

**8. صفحة الإعدادات:** `GatewaySettingsManager` بيحفظ عن طريق `Contracts\GatewaySettingsStore` (الافتراضي `.env`). ولو ربطت store بتاعك (إعدادات مشفرة لكل مستأجر)، الحفظ بيروح له، ومن غير `config:clear` ولا `queue:restart`. ولو التطبيق ليه لوحته، سيب `admin.enabled` مقفول.

**9. التوافر:** لو ربطت `Contracts\GatewayAvailabilityInterface` (تفعيل البوابة لكل مستأجر مثلاً)، بيتستخدم بدل مفاتيح صفحة الإعدادات.

