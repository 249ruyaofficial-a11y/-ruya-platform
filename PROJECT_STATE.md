# PROJECT_STATE.md — Ruya Platform
**آخر تحديث:** v19 — Security hardening + tenant isolation enforcement
**التاريخ:** 2026-12-10

---

## v19 — إصلاحات هذه الجولة

- إصلاح أخطاء PHP النحوية التي كانت تمنع تحميل `config/app.php` وملفات أخرى.
- جعل غياب TenantContext يفشل مغلقاً؛ لا يوجد تجاوز تلقائي لسياق CLI أو جلسة مجهولة.
- تقييد تجاوز العزل إلى Owner/Admin مصادق عليه أو system bypass صريح، وحصر `force()` في CLI.
- رفض تمرير `institution_id` مخالف إلى Job payload، واستعادة tenant scope عند تنفيذ المهام.
- إضافة allowlist لفئات Jobs لمنع إنشاء فئات PHP عشوائية من بيانات الطابور.
- عزل استعلامات المستخدمين والكورسات والاختبارات والدرجات والتسجيلات حسب المؤسسة، وتقييد شاشات الطالب وولي الأمر والمعلم ومسؤول المؤسسة، وإزالة cache قديم كان قد يعيد تفاصيل عابرة للمؤسسات.
- ربط المستخدم الجديد بالمؤسسة الحالية داخل transaction، وجعل حذف المستخدم soft-delete.
- ربط ملفات الرفع بوحدة `UPLOAD_DIR` المشتركة، وفرض ClamAV fail-closed في الإنتاج، وفحص ملكية الملفات الخاصة عبر `upload_audit_log`، وإلغاء الملف إذا فشل تسجيل audit.
- جعل ClamAV خدمة افتراضية مطلوبة في Docker Compose، تشغيل worker/cron بامتيازات أقل، وإصلاح cron binary ومسارات السجلات.
- منع إعدادات أسرار الإنتاج الافتراضية، وإضافة GitHub Actions CI وتحديث قائمة النشر، وإضافة migration 034 لعزل ملاحظات المعلمين و035 لفصل صلاحيات runtime عن DDL.
- فصل حساب runtime `ruya_app` عن حساب DDL `ruya_migrate` وbootstrap `ruya_bootstrap`، وإضافة `ruya_readonly`؛ لا تُمرر كلمة مرور bootstrap إلى حاويات التطبيق.
- إضافة PostgreSQL TLS داخلياً مع CA خاص وشهادة SAN `DNS:postgres`، واستخدام PDO `sslmode=verify-full`؛ إزالة PgBouncer غير المثبت الإصدار من الإعداد الافتراضي.

## نتائج التحقق المتاحة محلياً

- `php -l`: نجح لجميع ملفات PHP الموجودة في شجرة العمل (سيُذكر العدد النهائي بعد الفحص الأخير).
- `bash -n tests/security_checks.sh`: نجح.
- تحليل YAML: نجح لملفات Docker Compose وGitHub Actions.
- اختبارات TenantContext مباشرة: نجح fail-closed، tenant scope، رفض tenant override، واستعادة سياق المهمة.

## ما لم يتم تشغيله بعد

- PHPUnit لم يُشغّل: Composer و`vendor/` غير متوفرين في بيئة العمل. تمت ترقية المشروع إلى PHP 8.5 وPHPUnit 13 مع تحويل data providers إلى Attributes.
- `composer.lock` غير موجود في الحزمة الأصلية؛ Dockerfile يمنع بناء صورة إنتاج غير قابلة لإعادة الإنتاج حتى يُنشأ lockfile ويُختبر ثم يُرفع إلى Git.
- اختبارات PostgreSQL والمigrations لم تُشغّل: لا توجد خدمة PostgreSQL/امتداد PDO_PGSQL في بيئة العمل.
- Docker build/compose لم يُشغّل: Docker CLI غير متوفر.
- يجب أن تنفّذ GitHub Actions CI هذه الاختبارات عند رفع المشروع.
- لا يُعتبر المشروع جاهزاً للإنتاج قبل نجاح CI، تطبيق migrations على نسخة staging، واختبار عزل tenant A عن tenant B على API والملفات والمهام الخلفية.

---

## ⚠️ v18 — راجع docs/architecture/IMMEDIATE_DECISIONS_AND_BLOCKERS.md
جلسة تدقيق أمني/معماري مطوَّلة غطت: Router → API → Authentication → RBAC
→ TenantContext → Services → Repositories → Database. وجدت وأصلحت 14
ثغرة/خطأ حقيقي، أخطرها: (1) institution_id مفقودة على مساري API-token
وMFA — كانت تُبطل عزل المؤسسات بصمت لأي طلب عبرهما؛ (2) خطآن فادحان في
PHP (method مكررة في Gate.php وValidator.php) كانا يمنعان تحميل الملفين
بالكامل؛ (3) IDOR عابر للمؤسسات في `files/serve.php` سمح لأي مسؤول
مؤسسة بالوصول لملفات خاصة (واجبات/إيصالات/امتحانات) تخص مؤسسات أخرى؛
(4) قبول/رفض الإيصالات في AdminController كان معطوباً بالكامل (أعمدة
غير موجودة في الجدول). قرار نطاق Admin (Owner+Admin = عالمي) معتمد
ونهائي. كل الإصلاحات كود-مُراجَعة فقط، لم يُنفَّذ أي اختبار فعلي — لا
بيئة PHP/PostgreSQL/Docker متاحة. راجع الملف أعلاه للتفاصيل الكاملة.

---

## Current Version
v19 — Security hardening + tenant isolation enforcement

---

## الملفات الجديدة في v17

| الملف | الوصف |
|-------|-------|
| `src/Process/ProcessRunner.php` | PHASE 1: طبقة موحدة لأوامر النظام |
| `src/Tenant/TenantContext.php` | PHASE 2: Tenant Isolation مركزي |
| `src/Tenant/TenantAwareRepository.php` | PHASE 2: Repository Base مع Tenant |
| `tests/Unit/ProcessRunnerTest.php` | PHASE 1: اختبارات |
| `migrations/032_audit_tables.sql` | PHASE 1+4: جداول Audit |

---

## الملفات المُعدَّلة في v17

| الملف | التعديل |
|-------|---------|
| `app/Services/BackupService.php` | PHASE 1: exec() → ProcessRunner |
| `app/Services/RestoreService.php` | PHASE 1: exec() → ProcessRunner |
| `cli/worker-health.php` | PHASE 1: exec() → ProcessRunner |
| `cli/set-owner-password.php` | PHASE 1: system() → popen آمن |
| `app/Models/BaseModel.php` | PHASE 2: tenantId() → TenantContext |
| `src/Queue/JobQueue.php` | PHASE 2: institution_id في كل Job |
| `src/Queue/Jobs/RefreshMaterializedViewsJob.php` | PHASE 2: payload awareness |
| `src/Database/QueryBuilder.php` | PHASE 3: Whitelist شاملة |
| `src/Upload/FileUpload.php` | PHASE 4: Magic bytes + PDF + Polyglot + Antivirus hook |
| `core/Database.php` | PHASE 5+6: Read-After-Write + Metrics |
| `app/Services/AuditService.php` | PHASE 9: TenantContext |
| `api/v1/search.php` | PHASE 8: TenantContext |

---

## ملخص الإصلاحات

| الفئة | العدد |
|-------|-------|
| exec()/shell_exec() محذوفة | 7 |
| Tenant Isolation مُصلَحة | 6 طبقات |
| Upload security checks | +6 فحوصات |
| SQL injection vectors | 3 محجوبة |
| Read-After-Write races | 1 مُصلَح |
| API tenant leaks | 2 مُصلَحة |
| Audit trails | 2 جديدة |

---

## Deploy v17

```bash
php cli/migrate.php   # يُشغّل 030, 031, 032
docker-compose up -d
```

---

## Remaining (v18)

- L1: js/app.js code splitting
- L2: ClamAV متصل فعلياً (CLAMAV_ENABLED=true)
- L3: activity_log PARTITION BY date  
- L4: PgBouncer connection pooling
- M4: /api/v1/grades tenant isolation review
