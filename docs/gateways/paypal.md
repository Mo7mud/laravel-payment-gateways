# PayPal: مرجع الربط

> **الرموز:** 📘 من التوثيق الرسمي · 🧪 اتأكد بالتجربة (رقم التجربة في `docs/experiments.md`) · ❓ لسه محتاج تجربة
> **آخر مراجعة للتوثيق:** 2026-12-04 · **المصدر:** https://developer.paypal.com/docs/api/orders/v2/ (ومعاه Payments v2، وWebhooks)

## 1. البيئات والمفاتيح
| | Sandbox (test) | Live |
|---|---|---|
| API | `https://api-m.sandbox.paypal.com` | `https://api-m.paypal.com` |

| المفتاح | بيستخدم في إيه |
|---|---|
| **Client ID** + **Client Secret** | 📘 `POST /v1/oauth2/token` (Basic auth، `grant_type=client_credentials`) ← `access_token` بيتبعت `Authorization: Bearer` |
| **Webhook ID** | 📘 التحقق من الـ webhook، وهو رقم الـ webhook اللي اتعمل في التطبيق على PayPal |

📘 `PayPal-Request-Id` header على الإنشاء والـ capture والـ refund: نفس القيمة بترجّع نفس النتيجة. والحزمة بتبعت `create-<order>`، و`capture-<orderId>`، ومفتاح الـ refund من الحزمة.

## 2. Orders v2 (اللي الحزمة بتستخدمه)
| العملية | الطلب |
|---|---|
| إنشاء | `POST /v2/checkout/orders` |
| القراءة | `GET /v2/checkout/orders/{id}` |
| التحصيل (capture) | `POST /v2/checkout/orders/{id}/capture` بـ body `{}` |

الحزمة بتبعت: `intent=CAPTURE`، و`purchase_units[0]` فيه `reference_id` (رقم الطلب عندنا)، و`custom_id` (رقم الدفع)، و`description`، و`amount{currency_code, value}`. والقيمة عشرية بعدد خانات العملة (`150.00`، ومن غير كسور لـ `JPY`). و`payment_source.paypal.experience_context` فيه `return_url`، و`cancel_url`، و`user_action=PAY_NOW`، و`shipping_preference=NO_SHIPPING`، و`locale` لو متضبط.
الرد: `id` + `status` + `links`، وصفحة الدفع هي الرابط اللي `rel=payer-action`.

📘 الطلب بيبقى `APPROVED` بعد ما العميل يوافق، والفلوس مبتتحصلش غير بالـ capture. فالحزمة بتعمل capture لما تقرا الطلب ويطلع `APPROVED` (من الرجوع أو الـ webhook أو المراجعة).
📘 مفيش API لقفل طلب العميل موافقش عليه، فـ `cancelPayment()` بيلغي محلياً بس، ولو اتحصل بعد كده بيتسجل late payment.

## 3. الحالات
| الطلب / الـ capture | الحزمة |
|---|---|
| `CREATED`، `SAVED`، `PAYER_ACTION_REQUIRED` | `pending` |
| `APPROVED` (قبل الـ capture) | `processing` |
| capture `COMPLETED` | `succeeded` (والمبلغ من الـ capture) |
| capture `PENDING` | `processing` 📘 (مراجعة عند PayPal) |
| capture `DECLINED` أو `FAILED` | `failed` |
| capture `PARTIALLY_REFUNDED` / `REFUNDED` | `partially_refunded` / `refunded`، والمبلغ المرتجع = مجموع `payments.refunds` المكتملة |
| الطلب `VOIDED` | `failed` |

الحزمة بتقارن `reference_id` برقم الطلب، والمبلغ بالمبلغ المتوقع (في `PaymentService`).

## 4. صفحة الرجوع
- 📘 PayPal بيضيف `token` (رقم الطلب) و`PayerID`، ومن غير توقيع. فالحزمة بتستخدم `token` علشان تلاقي الدفع، وبعدين بتسأل PayPal (اللي بيعمل الـ capture). والـ query عمره ما بيغيّر الحالة.

## 5. الـ webhook
- 📘 التحقق: `POST /v1/notifications/verify-webhook-signature` بـ `auth_algo`، و`cert_url`، و`transmission_id`، و`transmission_sig`، و`transmission_time` (من الـ headers `PAYPAL-AUTH-ALGO`، و`PAYPAL-CERT-URL`، و`PAYPAL-TRANSMISSION-ID`، و`PAYPAL-TRANSMISSION-SIG`، و`PAYPAL-TRANSMISSION-TIME`)، ومعاهم `webhook_id` و`webhook_event`، والرد `verification_status: SUCCESS`.
- الحزمة بتبعت الحدث زي ما وصل بالظبط (من غير إعادة ترميز)، لأن إعادة الترميز ممكن تغيّر اللي اتوقّع. وبترفض أي webhook لو `webhook_id` مش متضبط، أو header ناقص، أو PayPal مأكدش.
- الأحداث اللي بتحرّك الدفع: `CHECKOUT.ORDER.APPROVED`، و`CHECKOUT.ORDER.COMPLETED`، و`PAYMENT.CAPTURE.COMPLETED`، و`PAYMENT.CAPTURE.PENDING`، و`PAYMENT.CAPTURE.DENIED`. ورقم الطلب من `resource.id` (أحداث الطلب) أو `resource.supplementary_data.related_ids.order_id` (أحداث الـ capture). وأي حدث تاني بيتسجل `ignored`.
- حتى بعد التحقق، الحالة بتتأكد بقراءة الطلب (`requiresVerification`).

## 6. الاسترداد (refund)
- `POST /v2/payments/captures/{capture_id}/refund` بـ `amount` (ومن غيره بيترد الكل)، و`note_to_payer`.
- 📘 الحالات: `COMPLETED`، و`PENDING`، و`CANCELLED`، و`FAILED`. والحزمة: `COMPLETED` ← نجح، و`PENDING` ← معلّق، والباقي فشل.

## 7. لسه محتاج تجربة
❓ دفع حقيقي على sandbox من أوله لآخره (الإنشاء، والموافقة، والرجوع، والـ capture، والـ webhook، والاسترداد).
❓ هل التحقق من الـ webhook بينجح دايماً لما الحدث يتبعت زي ما وصل؟ (فيه تقارير إن إعادة الترميز بتفشّله)
