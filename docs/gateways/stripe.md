# Stripe: مرجع الربط

> **الرموز:** 📘 من التوثيق الرسمي · 🧪 اتأكد بالتجربة (رقم التجربة في `docs/experiments.md`) · ❓ لسه محتاج تجربة
> **آخر مراجعة للتوثيق:** 2026-12-04 · **المصدر:** https://docs.stripe.com/api (Checkout Sessions، وRefunds، وWebhooks)

## 1. البيئات والمفاتيح
| | Test | Live |
|---|---|---|
| API | `https://api.stripe.com` | `https://api.stripe.com` |

📘 العنوان واحد للبيئتين، والمفتاح هو اللي بيحدد البيئة: `sk_test_…` أو `sk_live_…`.

| المفتاح | بيستخدم في إيه | الـ header |
|---|---|---|
| **Secret Key** | كل الـ API calls | `Authorization: Bearer <secret>` |
| **Webhook Signing Secret** (`whsec_…`) | 📘 توقيع الـ webhook، ولكل endpoint سر خاص بيه | — |

📘 الطلبات `application/x-www-form-urlencoded`، والـ arrays بالأقواس (`line_items[0][quantity]=1`).
📘 `Idempotency-Key` header على أي `POST`: نفس المفتاح بيرجّع نفس النتيجة، فالتكرار مبيعملش session أو refund تاني.

## 2. Checkout Sessions (اللي الحزمة بتستخدمه)
| العملية | الطلب |
|---|---|
| إنشاء | `POST /v1/checkout/sessions` |
| القراءة (التأكيد من السيرفر) | `GET /v1/checkout/sessions/{id}?expand[]=payment_intent.latest_charge` |
| القفل (expire) | `POST /v1/checkout/sessions/{id}/expire` 📘 للـ session المفتوحة (`open`) بس، وغير كده بيرجع خطأ |

الحزمة بتبعت: `mode=payment`، و`success_url` (رابط الرجوع + `session_id={CHECKOUT_SESSION_ID}`)، و`cancel_url`، و`client_reference_id` (رقم الطلب عندنا)، و`customer_email`، وسطر واحد `line_items[0]` فيه `price_data.currency` و`unit_amount` (بالـ minor units) و`product_data.name`، و`metadata.payment_reference` على الـ session وعلى الـ payment intent.
الرد: `id` (`cs_…`) + `url` (صفحة الدفع) + `status` + `expires_at`.

📘 `{CHECKOUT_SESSION_ID}` بيتكتب كما هو، وStripe بيحط مكانه رقم الـ session لما يرجّع العميل.
📘 الـ session بتنتهي بعد 24 ساعة افتراضياً.

## 3. الحالات
| `status` / `payment_status` | الحزمة |
|---|---|
| `open` | `pending` |
| `complete` / `paid` | `succeeded` (والمبلغ من `amount_total`) |
| `complete` / `unpaid` | `processing` 📘 طرق الدفع المؤجلة، والنتيجة بتيجي بعدين |
| `expired` | `expired` |
| مدفوع و`latest_charge.amount_refunded` > 0 | `partially_refunded` أو `refunded` لو اترد المبلغ كله |

الحزمة بتقارن `client_reference_id` برقم الطلب، والمبلغ بالمبلغ المتوقع (في `PaymentService`).

## 4. صفحة الرجوع
- 📘 فيها `session_id` بس، ومن غير توقيع. فالحزمة بتستخدمه علشان تلاقي الدفع، وبعدين بتسأل Stripe (`return.sync_status`). والـ query عمره ما بيغيّر الحالة.

## 5. الـ webhook
- 📘 header `Stripe-Signature: t=<timestamp>,v1=<hex>[,v1=…]`، و`v1` = HMAC-SHA256 hex بسر الـ endpoint على `"{t}.{raw body}"` (الـ body زي ما وصل بالظبط).
- الحزمة بترفض التوقيع الغلط، والقديم أكتر من `webhook_tolerance` ثانية (300 افتراضياً، زي مكتبات Stripe)، وبترفض أي webhook لو السر مش متضبط.
- الأحداث اللي بتحرّك الدفع: `checkout.session.completed`، و`checkout.session.async_payment_succeeded`، و`checkout.session.async_payment_failed`، و`checkout.session.expired`. وأي حدث تاني بيتسجل `ignored`.
- حتى بعد التوقيع، الحالة بتتأكد بقراءة الـ session (`requiresVerification`).
- 📘 Stripe ممكن يبعت نفس الحدث أكتر من مرة، أو بترتيب مختلف. والحزمة بتمنع التكرار بـ `event.id`.

## 6. الاسترداد (refund)
- `POST /v1/refunds` بـ `payment_intent`، و`amount` (minor units، ومن غيره بيترد الكل)، و`metadata`، و`Idempotency-Key` من الحزمة.
- 📘 الحالات: `succeeded`، و`pending`، و`requires_action`، و`failed`، و`canceled`. والحزمة: `succeeded` ← نجح، و`pending`/`requires_action` ← معلّق، والباقي فشل.
- 📘 `reason` عند Stripe قيم محددة بس (`duplicate`، `fraudulent`، `requested_by_customer`)، فالسبب النصي بيتحط في `metadata.reason`.

## 7. لسه محتاج تجربة
❓ دفع حقيقي على test من أوله لآخره (الإنشاء، والدفع بكارت test، والرجوع، والـ webhook، والاسترداد).
❓ العملات اللي Stripe بيعاملها معاملة خاصة في الـ minor units (زي `HUF` و`TWD` و`ISK`): الحزمة بتبعت حسب ISO.
