# مراجعة وإصلاحات Ruya Platform — v19

التاريخ: 2026-12-10

## ما تم تغييره

- إصلاح أخطاء PHP النحوية السابقة وإعادة فحص جميع ملفات PHP.
- جعل غياب سياق المؤسسة يفشل مغلقاً، ومنع تمرير `institution_id` من الطلب أو من payload المهمة لتجاوز سياق المستخدم.
- تضييق استعلامات المستخدمين والكورسات والدرجات والتسجيلات والاختبارات والطلبات والإيصالات وسجلات النشاط حسب المؤسسة.
- استعادة سياق المؤسسة عند تنفيذ المهام الخلفية، والتحقق من قائمة الوظائف المسموح بها.
- عزل ملاحظات المعلمين في migration 034، وفصل صلاحيات runtime عن DDL في migration 035.
- ربط الملفات الخاصة بسجل `upload_audit_log` والتحقق من المؤسسة والمالك، وإلغاء حفظ الملف عند فشل تسجيل التدقيق.
- فصل أدوار PostgreSQL إلى `ruya_app` (runtime DML)، و`ruya_migrate` (DDL)، و`ruya_readonly`، و`ruya_bootstrap` (superuser منفصل).
- تفعيل اتصال PostgreSQL مشفّر مع التحقق الكامل من الشهادة `sslmode=verify-full`، وإزالة PgBouncer غير المثبت الإصدار من المسار الافتراضي.
- إضافة GitHub Actions CI، وفحوص YAML/JSON/XML، وفحوص syntax لملفات PHP وshell.

## نتائج التحقق في بيئة العمل

- نجح `php -l` لجميع ملفات PHP وعددها 179.
- نجح تحليل `composer.json` و`docker-compose.yml` وGitHub Actions YAML و`phpunit.xml`.
- نجح `sh -n` و`bash -n` لملفات shell.
- نجحت اختبارات مباشرة لسلوك `TenantContext`: سياق المؤسسة، scope middleware، منع cross-tenant، منع تزوير tenant في المهام، والفشل المغلق عند غياب المؤسسة.
- شُغّل `tests/security_checks.sh` دون خادم محلي؛ نجحت فحوصتان ثابتتان، بينما تعذّر اجتياز فحوص HTTP الثمانية لعدم وجود خادم محلي. لا تعتبر هذه النتيجة اختباراً وظيفياً للتطبيق.

## ما لم يتم التحقق منه بعد

- لم تُشغّل PHPUnit: لا يوجد `vendor/` ولا Composer في بيئة العمل.
- لم تُنفّذ migrations على PostgreSQL: امتداد `PDO_PGSQL` وخدمة PostgreSQL غير متاحين.
- لم يُبنَ Docker ولم تُختبر حاويات PostgreSQL/TLS/ClamAV: Docker CLI غير متاح.
- `composer.lock` غير موجود؛ صورة الإنتاج ترفض البناء حتى يتم توليده ومراجعته وإضافته إلى Git.
- يلزم اختبار حي بمؤسستين مستقلتين لكل من API والملفات والدرجات والاختبارات والمهام الخلفية قبل الإنتاج.

## ملاحظة النشر

لا تنشر المنصة قبل نجاح GitHub Actions وPHPUnit وmigrations وDocker build على بيئة staging، والتحقق من أن ClamAV يعمل fail-closed، وأن `ruya_app` لا يملك صلاحيات DDL أو superuser.
