# منصة رؤية التعليمية — Ruya Platform

> النسخة الحالية: v19 — راجع `PROJECT_STATE.md` و`docs/PRODUCTION_CHECKLIST.md` قبل أي نشر.

منصة تعليمية متعددة المؤسسات (Multi-tenant SaaS) مبنية باستخدام PHP 8.5 وPostgreSQL، مع واجهات API، طابور مهام، تخزين ملفات خارج مجلد الويب، وتكامل ClamAV لفحص الملفات.

## المتطلبات

- PHP 8.5 أو أحدث مع `pdo_pgsql`, `pgsql`, `mbstring`, `gd`, `zip`, `curl`.
- Composer 2.
- PostgreSQL 16.
- Redis 7 (اختياري للطابور؛ يوجد مسار احتياطي عبر قاعدة البيانات).
- Docker Compose (المسار الموصى به للتشغيل المتكامل).
- ClamAV daemon لفحص الملفات المرفوعة في الإنتاج.

## التشغيل باستخدام Docker

1. انسخ `.env.example` إلى `.env`، و`.env.postgres.example` إلى `.env.postgres`، و`.env.migrate.example` إلى `.env.migrate`، و`.env.monitoring.example` إلى `.env.monitoring` (يُمرّر هذا الملف إلى Grafana فقط).
2. أنشئ أسراراً مختلفة قوية لـ `DB_PASS` (حساب التطبيق)، `POSTGRES_PASSWORD` (bootstrap superuser)، `MIGRATION_DB_PASS` (DDL role)، `READONLY_DB_PASS`، `REDIS_PASSWORD`، `SESSION_SECRET`، و`RUYA_API_SECRET`. عيّن كلمة مرور Grafana مستقلة قوية داخل `.env.monitoring`. يجب أن تتطابق قيمة `DB_PASS` في `.env.migrate` مع `MIGRATION_DB_PASS` في `.env.postgres`.
3. حدّث `APP_URL`, `ALLOWED_ORIGINS`، وإعدادات البريد حسب البيئة.
4. أنشئ `composer.lock` باستخدام Composer 2، راجع الإصدارات وشغّل الاختبارات، ثم أضف lockfile إلى Git؛ Dockerfile يرفض بناء صورة إنتاج بدونه.
5. شغّل الخدمات: `docker compose up -d --build`.
6. خدمة PostgreSQL تجهّز CA خاصاً وشهادة باسم DNS `postgres`؛ التطبيق يتحقق منها عبر `sslmode=verify-full`.
7. بعد أخذ نسخة احتياطية، شغّل migrations بحساب DDL المنفصل: `docker compose run --rm migrate` (لا تشغّلها بحساب التطبيق `ruya_app`).
8. تحقق من الحالة: `docker compose run --rm migrate php cli/migrate.php --status`.
9. لا توجّه حركة المستخدمين إلى المنصة قبل نجاح migrations وفحوصات health وClamAV.

**قاعدة بيانات موجودة مسبقاً:** ملفات `docker-entrypoint-initdb.d` لا تُعاد تلقائياً على volume قديم. عيّن `POSTGRES_USER` في `.env.postgres` مؤقتاً إلى اسم superuser الحالي، واترك `DB_BOOTSTRAP_USER=ruya_bootstrap`، ثم شغّل قاعدة البيانات ونفّذ `docker compose exec db sh /docker-entrypoint-initdb.d/00_create_app_role.sh`. بعد نجاحه أعد `POSTGRES_USER=ruya_bootstrap`، أعد تشغيل خدمة DB، ثم نفّذ migrations. لا تشغّل `01_load_schema.sh` على قاعدة بيانات تحتوي بيانات؛ هذا الملف خاص بتهيئة volume جديد فقط.
لا يوجد PgBouncer في الإعداد الافتراضي؛ التطبيق يتصل مباشرة بقاعدة PostgreSQL عبر TLS متحقق منه لتقليل الاعتماديات غير الضرورية. حساب `ruya_app` لا يملك صلاحيات DDL؛ الترحيلات والاستعادة اليدوية تعمل عبر خدمة `migrate` وحساب `ruya_migrate`، وكلمة مرور bootstrap لا تُمرر إلى حاويات التطبيق.

خدمة ClamAV مطلوبة افتراضياً، ويجب أن تبقى `CLAMAV_ENABLED=true` و`CLAMAV_FAIL_CLOSED=true` في الإنتاج. إذا تعذّر الفحص، يُرفض الملف بدلاً من تمريره. خصّص ذاكرة كافية لخدمة ClamAV (يوصي دليل المشروع الرسمي بتخصيص 4GB لأن 2GB قد لا تكفي).

## الاختبارات

```bash
composer install
# إذا لم يكن composer.lock موجوداً بعد: راجع نتيجة الحلّ، شغّل الاختبارات، ثم أضف composer.lock إلى Git قبل بناء صورة الإنتاج.
vendor/bin/phpunit --testsuite All
find . -path ./vendor -prune -o -name '*.php' -type f -print0 | xargs -0 -n1 php -l
bash -n tests/security_checks.sh
sh -n docker/postgres/entrypoint.sh
for f in docker/postgres/init/*.sh; do sh -n "$f"; done
```

يوجد GitHub Actions workflow في `.github/workflows/ci.yml` لتشغيل lint وتهيئة PostgreSQL وmigrations وPHPUnit عند push أو pull request إلى `main` أو `develop`.

## قواعد أمان أساسية

- لا ترفع `.env` أو كلمات المرور أو مفاتيح API أو ملفات النسخ الاحتياطية إلى Git.
- لا تسمح باستعلام tenant-bound عند غياب سياق المؤسسة؛ `TenantContext` مصمم للفشل المغلق.
- تُستعاد المؤسسة من payload موثوق عند تنفيذ المهام، وتُرفض المهام التي لا تحمل نطاقاً صريحاً.
- تُخزّن الملفات خارج DocumentRoot وتُقدّم عبر endpoint يتحقق من سجل الرفع والملكية والمؤسسة.
- لا تنشر إلى الإنتاج قبل نجاح CI واختبار tenant A ضد tenant B على API والملفات والمهام الخلفية.

## الحالة الحالية

راجع `PROJECT_STATE.md` و`docs/PRODUCTION_CHECKLIST.md` لمعرفة حالة الإصلاحات والتحقق وما تبقى قبل الإنتاج.
