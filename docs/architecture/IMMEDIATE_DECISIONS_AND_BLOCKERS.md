# IMMEDIATE_DECISIONS_AND_BLOCKERS.md — Ru'ya Platform

**ملاحظة:** يحتوي هذا الملف على قرارات وتاريخ إصلاحات سابقة. أضيفت أدناه
حالة v19 المحدثة؛ لا تعتبر أي إصلاح جاهزاً للإنتاج قبل نجاح CI واختبارات
PostgreSQL وDocker على بيئة staging.

---

## ✅ القرار المعتمد: نموذج الصلاحية الزمنية (Tenant Scope) لـ Admin

**معتمد ونهائي:**
- `ROLE_OWNER` و`ROLE_ADMIN` كلاهما دور عالمي (platform-level) بصلاحية
  عبر-كل-المؤسسات لأي مورد مُقيَّد بمؤسسة.
- `ROLE_INSTITUTION` وكل الأدوار الأخرى مُقيَّدة بمؤسستها دائماً.
- صلاحية RBAC ونطاق المؤسسة (tenant scope) مفهومان منفصلان — Admin
  العالمي لا يرث تلقائياً كل صلاحيات Owner الحصرية.
- التطبيق المركزي: `TenantContext::id()` يُعيد `null` لـ Owner/Admin
  (بلا قيد)، ومعرّف المؤسسة الفعلي لأي دور آخر.

---

## BLOCKING — تم إصلاحه (ملخص كل الثغرات الأمنية المُكتشَفة والمُصلَحة)

### 1. institution_id مفقودة على مسارات تأسيس الجلسة
- **`core/ApiToken.php::verify()`**: كل طلب API عبر Bearer token كان
  `$_SESSION['institution_id']` يُضبَط null دائماً — TenantContext
  يعامل الجميع كغير مقيّد. أُصلح بإضافة subquery على
  `institution_users`. كذلك u.deleted_at لم تكن تُختار فتحقق
  soft-delete كان معطَّلاً بصمت — أُصلح أيضاً.
- **`api/v1/mfa/index.php`**: نفس الثغرة على مسار إتمام دخول 2FA — أُصلح
  بنفس المنطق.

### 2. أخطاء PHP فادحة (Fatal Errors)
- **`core/Gate.php`**: `authorizeApiTenant()` معرَّفة مرتين — Cannot
  redeclare، يكسر كل طلب يمر عبر Gate. أُزيلت النسخة المكررة.
- **`core/Validator.php`**: تعارض اسم بين `required()` instance وstatic
  — نفس نوع الخطأ الفادح. أُعيدت تسمية النسخة static إلى `isPresent()`.

### 3. ثغرة توجيه: /api/v1/audit كان لا يزال قابلاً للوصول
`src/Router/routes.php` كان يحتوي كامل جدول التوجيه مكرراً مرتين، والنسخة
المكررة أعادت تسجيل `/api/v1/audit` رغم أنه "مُزال" حسب التعليق. أُزيلت
النسخة المكررة بالكامل.

### 4. عزل المؤسسات — مركزة AuditRepository
`query()` و`count()` كانتا تستخدمان فلاتر مختلفة (count تتجاهل
institution_id/entity_id/from/to) — عزل مركزي الآن عبر
`buildFilterConditions()` مشتركة.

### 5. حقن institution_id من العميل (4 مواضع مستقلة)
- `ParentController::submitReceipt()` و`submitRequest()`
- `StudentController::submitReceipt()` و`submitRequest()`

كل الأربعة كانت تأخذ institution_id مباشرة من POST بدون تحقق. أُصلحت
جميعاً باشتقاق القيمة من الخادم (`TenantContext::id()` أو
`institution_users` مباشرة حسب السياق).

### 6. عدم اتساق نطاق Admin (5+ مواضع)
`notifications/index.php` (broadcast)، `AdminController::approveReceipt/
rejectReceipt/toggleCourse/deleteAnnouncement/replyRequest/
addAnnouncement` — كانت تستثني Owner فقط أو تفحص يدوياً بدل التفويض
لـ TenantContext. كلها موحَّدة الآن عبر `TenantContext::id()`.

### 7. IDOR عابر للمؤسسات على ملفات خاصة (الأخطر في هذه الجلسة)
`api/v1/files/serve.php`: مسارات `assignments/receipts/exams` كانت
تستثني `ROLE_INSTITUTION` بالكامل من فحص الملكية بلا أي فحص بديل لحدود
المؤسسة — أي مسؤول مؤسسة كان يستطيع الوصول لملفات خاصة بأي مؤسسة أخرى.
أُصلح بفحص مؤسسة صاحب الملف عبر `institution_users`.

### 8. تسجيل عابر للمؤسسات في الكورسات
`CourseService::enrollStudent()`: لا قاعدة البيانات ولا التطبيق كانا
يتحققان من تطابق مؤسسة الطالب مع مؤسسة الكورس. أُصلح بفحص المؤسسة
(يُسمح بالتسجيل حراً في كورسات institution_id=NULL العامة).

### 9. حذف مستخدم حقيقي (DELETE) يدمّر سجلات أكاديمية عبر CASCADE
`AdminController::deleteUser()` كان `DELETE FROM users` فعلياً —
`ON DELETE CASCADE` على grades/attendance/quiz_attempts/
institution_users وغيرها كان يدمّر نهائياً كل السجلات الأكاديمية لأي
مستخدم محذوف. `UserModel::softDelete()` كانت موجودة مسبقاً (تتبع نفس
نمط `deleted_at` في ExamModel/CourseModel) لكن لم تُستدعَ من أي مكان.
أُصلح بالتحويل لاستخدامها.

### 10. مشكلة توافق PgBouncer
`core/Database.php`: `PDO::ATTR_EMULATE_PREPARES => false` غير متوافق
مع `PGBOUNCER_POOL_MODE=transaction` — كان سيسبب أخطاء "prepared
statement does not exist" متقطعة تحت الحمل. أُصلح لـ `true`.

### 11. منفذ PgBouncer الخاطئ
`docker-compose.yml`: `PGBOUNCER_PORT` لم يكن مضبوطاً — صورة bitnami
تستمع افتراضياً على 6432 وليس 5432 كما توثّقه التعليقات. أُصلح بالضبط
الصريح.

### 12. ClamAV كان stub غير فعّال
كان الفحص القديم يعتمد على `clamscan` CLI غير مثبَّت في صورة Docker —
يمر بصمت بلا تنفيذ. أُعيد بناؤه كعميل clamd حقيقي عبر بروتوكول INSTREAM
(`src/Upload/ClamAvScanner.php`) مع سياسة fail-closed افتراضية.

### 13. schema/code mismatch حقيقي — قبول/رفض الإيصالات معطوب بالكامل
`AdminController::approveReceipt()/rejectReceipt()` كانتا تكتبان لأعمدة
غير موجودة إطلاقاً (`reviewed_by`/`reviewed_at`/`notes`) ولقيمة
`status='approved'` تخالف CHECK constraint الفعلي. أي استدعاء كان سيفشل
بخطأ DB مؤكد. أُصلح بمطابقة النمط الصحيح المستخدم فعلياً في
`InstitutionController::verifyReceipt()`.

### 14. activity_log بلا partitioning وبلا institution_id
`migrations/033_activity_log_partitioning.sql`: تقسيم شهري حقيقي +
إضافة عمود institution_id المفقود (كان `AdminController::
getActivityLogs()` يفلتر عليه رغم عدم وجوده).

---

## NON-BLOCKING — DEFER (موثَّقة، غير مُصلَحة، تحتاج قرار منتج/معمارية)

- **ازدواجية تنفيذ إشعارات البث**: `Notify::broadcast()` (طابور) و
  `NotificationService::broadcast()` (متزامن) — تطبيقان مستقلان لنفس
  الوظيفة. لم يُدمَجا.
- **`QueryBuilder` و`TenantAwareRepository`**: كلاهما مبنيان جيداً لكن
  غير مُستخدَمين في أي مكان حقيقي في التطبيق (كل الـ Repositories
  الفعلية تستخدم `TenantContext::addScope()` مباشرة). سؤال معماري:
  اعتماد النمط أو حذفه.
- **صلاحية `system.roles` غير مقيَّدة داخلياً**: من يملكها يستطيع منح أي
  صلاحية أخرى (حتى `system.roles` نفسها) لأي دور — غير قابل للاستغلال
  من مستخدم غير مُخوَّل أصلاً، لكن بلا طبقة حماية إضافية.
- **حاوية Apache الرئيسية تبدأ كـ root** (مطلوب عادةً لإدارة Apache ثم إسقاط الامتيازات إلى www-data). تم ضبط worker على www-data، وتثبيت cron لتشغيل الجدولة عبر crontab الخاص بـ www-data؛ لم يُختبر Docker build بعد.
- **Tar slip** نظري في `RestoreService::restoreUploads()` — خطر منخفض
  جداً عملياً (الأرشيف مولَّد من الخادم نفسه).

---

## v19 — التحديث الأمني الحالي (2026-12-10)

- `TenantContext::id()` يفشل مغلقاً عند غياب user/tenant؛ لا يوجد تجاوز تلقائي في CLI. `force()` محصور في CLI، و`withoutScope()` يتطلب Owner/Admin مصادقاً أو سياق CLI موثوقاً.
- `TenantMiddleware`, `Gate`, وعمليات Admin/Institution/Teacher/Student/Parent أصبحت تستخدم tenant context إلزامياً؛ استعلامات المستخدمين والكورسات والدرجات والاختبارات والتسجيلات جرى تضييقها حسب المؤسسة.
- `JobQueue` يستعيد tenant context من payload موثوق، يرفض payload المتعارض، ويستخدم allowlist لأصناف الوظائف. أضيف `RecordUsageJob` وربطت به عملية تسجيل الاستخدام.
- ملفات `assignments/receipts/exams/lessons` تتطلب سجل `upload_audit_log` وتحققاً من المؤسسة والمالك. فشل تسجيل audit يلغي حفظ الملف.
- أضيف migration 034 لعزل `teacher_notes` (والسجلات القديمة الملتبسة تبقى محجوبة)، و035 لفصل صلاحيات runtime عن DDL.
- PHP 8.5 وPHPUnit 13 هما خط التشغيل المستهدف؛ تم تحويل data providers إلى Attributes. أضيف GitHub Actions CI.
- Dockerfile يستخدم PGDG للتحقق من مفتاح المستودع وتثبيت `postgresql-client-16` المطابق لقاعدة PostgreSQL 16. كما يمنع بناء صورة إنتاج بلا `composer.lock`.
- حُذِف PgBouncer غير المثبت الإصدار من المسار الافتراضي. PostgreSQL يجهّز CA خاصاً وشهادة SAN لخدمة `postgres`، وPDO يتصل بـ `sslmode=verify-full`.
- فصلنا حسابات `ruya_app` runtime و`ruya_migrate` DDL و`ruya_readonly` قراءة و`ruya_bootstrap` superuser؛ ملفا `.env.postgres` و`.env.migrate` منفصلان عن `.env` الخاص بالتطبيق.

## PRODUCTION VERIFICATION REQUIRED

تم تنفيذ `php -l` لجميع ملفات PHP، وفحص Bash/YAML، واختبارات مباشرة لسلوك `TenantContext`. **لم يتم تشغيل PHPUnit أو migrations أو Docker build**: Composer وامتداد PDO_PGSQL وخدمة PostgreSQL وDocker غير متاحة في بيئة العمل.

قبل الإنتاج يجب:
1. إنشاء `composer.lock` باستخدام Composer 2، مراجعة الحل، تشغيل الاختبارات، ثم رفع lockfile إلى Git.
2. تشغيل GitHub Actions حتى تنجح migrations وPHPUnit على PostgreSQL.
3. بناء Docker وتشغيله على staging، والتأكد من أن ClamAV سليم ومخصص له 3–4 GiB RAM على الأقل.
4. اختبار tenant A ضد tenant B على API والملفات والدرجات والاختبارات والإشعارات والمهام الخلفية، باستخدام مستخدمين حقيقيين من كل دور.
5. مراجعة سجلات `teacher_notes` القديمة ذات `institution_id IS NULL` قبل ترحيلها يدوياً.

