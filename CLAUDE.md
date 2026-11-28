# CLAUDE.md

حزمة Laravel مستقلة (`mo7mud/laravel-payment-gateway`) بتربط بوابات الدفع المصرية (Kashier وFawaterk) ورا API واحد.

## الأوامر
```bash
composer install
vendor/bin/phpunit --exclude-group integration
vendor/bin/phpstan analyse
vendor/bin/pint
```
الاختبارات بتشتغل على SQLite in-memory افتراضياً. ولو عايز MySQL أو PostgreSQL: `DB_TEST_DRIVER` (التفاصيل في `tests/bootstrap.php`).

## الخريطة
- `src/Services/PaymentService.php`: المكان **الوحيد** اللي بيغيّر الحالة
- `src/Gateways/<Name>/`: الـ gateway والـ client والـ mapper والتوقيع
- `src/Repositories/`: نسخة Eloquent ونسخة InMemory (للاختبارات). أي method جديدة لازم تتعمل في الاتنين
- `src/Ownership/`: تعدد الملاك (المالك الحالي، والـ scope على الموديلات، والقراءة عبر الملاك للأوامر بس). والعقود في `src/Contracts/` (`PaymentOwnerContext` و`GatewayCredentialsResolver` و`GatewaySettingsStore`)
- `database/migrations/`: بنضيف بس، وممنوع نعدّل migration نزلت
- `docs/usage.md`: العقد مع التطبيقات. و`docs/gateways/<name>.md`: المصدر الوحيد لمعلومات البوابة (اللي عليه ❓ ممنوع نبني عليه)

## القواعد
- **الحالة:** بتتغيّر جوه `atomic()` (transaction + `findByReferenceForUpdate`)، والـ events بتطلع بعد الـ commit. والـ exception في الـ listener بتتسجل ومبتترميش
- **الثقة:** أي webhook أو return ميتصدقش غير بعد التوقيع، ولو التوقيع مش بيغطي الحالة والمبلغ يبقى لازم تأكيد من الـ API. والـ query بتاع الـ return عمره ما يغيّر الحالة (الـ return ممكن يسأل الـ API بس)
- **الملاك:** المالك من `PaymentOwnerContext` أو رابط الـ webhook بس، وعمره ما بيتاخد من الـ payload. وأي query عبر الملاك لازم يبقى جوه `PaymentOwnership::acrossOwners()`، وكل دفع بعدها يتعالج جوه `runAs()` بتاع مالكه. وأي جدول جديد للحزمة لازم يبقى فيه `owner_key` والـ trait `BelongsToPaymentOwner`
- **الفلوس:** `Money` بـ minor units بس، ومفيش float
- **عامة:** مفيش أي حاجة خاصة بتطبيق معين. اللي التطبيق محتاجه بيتعمل بـ events أو contracts أو config
- **التوافق:** النسخ PHP ^8.2، وLaravel 11–13، وPHPUnit 11–12. وأي breaking change بيتكتب في `CHANGELOG.md` تحت "Breaking"، ومعاه migration path
- **سلوك البوابة اللي مش موثّق:** بيتجرب ويتسجل في `docs/experiments.md` الأول، وبعدين يتحدّث ملف البوابة
- **التقدّم:** بنحدّث `PROGRESS.md` و`CHANGELOG.md` مع كل تغيير
