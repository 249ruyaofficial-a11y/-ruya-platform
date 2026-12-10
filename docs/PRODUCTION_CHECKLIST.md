# Production Deployment Checklist — منصة رؤية

## قبل النشر

### الإعدادات الإلزامية في config/app.php
- [ ] `APP_ENV` → `'production'`
- [ ] `APP_HTTPS` → `true`
- [ ] `APP_URL` → URL الفعلي
- [ ] `DB_PASS` → كلمة مرور قوية غير افتراضية ولا تحتوي CHANGE_ME
- [ ] `DB_USER=ruya_app` → حساب runtime غير superuser ولا يملك DDL
- [ ] `DB_SSLMODE=verify-full` و`DB_SSLROOTCERT` قابل للقراءة؛ تحقق من SAN `DNS:postgres`
- [ ] حساب `ruya_migrate` منفصل للـ DDL عبر `.env.migrate`، وحساب bootstrap محفوظ في `.env.postgres` ولا يُمرّر لحاويات التطبيق
- [ ] `ALLOWED_ORIGINS` → domains حقيقية فقط
- [ ] حذف `DB_USER=root` واستخدام مستخدم محدود الصلاحيات

### متغيرات البيئة المطلوبة
```bash
openssl rand -hex 64  # استخدم الناتج لقيمتي SESSION_SECRET وRUYA_API_SECRET
# عيّن DB_PASS وPOSTGRES_PASSWORD وMIGRATION_DB_PASS وREADONLY_DB_PASS
# وREDIS_PASSWORD قيماً مستقلة قوية؛ لا تعِد استخدام الأسرار. افصل كلمة مرور Grafana في .env.monitoring
# طابق DB_PASS في .env.migrate مع MIGRATION_DB_PASS في .env.postgres
# لا تضع أي قيمة سرية حقيقية في Git أو في ملفات CI
```

### قاعدة البيانات
- [ ] أخذ نسخة احتياطية ثم تشغيل `docker compose run --rm migrate` والتحقق بـ `docker compose run --rm migrate php cli/migrate.php --status` (الملفات الحالية من 001 إلى 035)
- [ ] لا تشغّل migrations بحساب `ruya_app`؛ هذا الحساب runtime فقط. `ruya_migrate` يملك DDL، و`ruya_readonly` للقراءة فقط
- [ ] التأكد من وجود foreign keys ومن أن `ruya_app` لا يملك SUPERUSER/CREATEDB/CREATEROLE/BYPASSRLS
- [ ] التأكد من أن PostgreSQL لا يعرّض منفذ 5432 للعامة، وأن الاتصال من التطبيق يستخدم `verify-full`
- [ ] مراجعة إعدادات `config/postgresql.conf` وتفعيل مراقبة الاستعلامات البطيئة بما يتوافق مع PostgreSQL

### PHP
- [ ] نسخ `.user.ini` إلى root المشروع
- [ ] `display_errors = Off` في php.ini
- [ ] `expose_php = Off`
- [ ] OPcache مفعّل
- [ ] PHP 8.5 وComposer 2
- [ ] إنشاء ومراجعة `composer.lock` قبل بناء صورة الإنتاج

### Nginx/Apache
- [ ] HTTPS مفعّل (Let's Encrypt)
- [ ] HTTP → HTTPS redirect
- [ ] تفعيل HSTS في `.htaccess` (إزالة التعليق)
- [ ] إخفاء Server header: `ServerTokens Prod`
- [ ] منع الوصول لـ `.git/`, `logs/`, `config/`

### الملفات
- [ ] `UPLOAD_DIR` على volume خارجي خارج DocumentRoot ومشترك بين app/worker/cron
- [ ] `logs/` محمي من الوصول العام وبصلاحيات كتابة محدودة
- [ ] `.env` أو `config/app.php` غير قابل للقراءة من الويب

### الأمان
- [ ] تغيير كلمات مرور الحسابات التجريبية أو حذفها
- [ ] إزالة `DEVELOPMENT_REPORT.html`
- [ ] التحقق من عدم وجود `?api_token=` في الـ logs
- [ ] تشغيل ClamAV كخدمة سليمة، وضبط `CLAMAV_ENABLED=true` و`CLAMAV_FAIL_CLOSED=true`؛ لا تُقبل الملفات عند تعذّر الفحص
- [ ] تخصيص 3–4 GiB RAM على الأقل لـ ClamAV ومراقبة OOM/health
- [ ] عند تفعيل monitoring: تعيين `GF_SECURITY_ADMIN_PASSWORD` في `.env.monitoring` منفصل عن `.env`؛ منفذ Grafana مربوط بـ localhost فقط
- [ ] اختبار عزل tenant A عن tenant B في API والمهام الخلفية والملفات، بما يشمل الطلبات المباشرة بمعرّفات سجلات من مؤسسة أخرى

## بعد النشر

### التحقق الفوري
- [ ] `curl -I https://yourdomain.com` — فحص headers
- [ ] فحص CSP في browser console (لا يجب أن يكون هناك violations)
- [ ] تسجيل دخول وخروج ناجح
- [ ] اختبار API: `POST /api/v1/auth/login`
- [ ] فحص `logs/security.log` — يجب أن يُسجّل LOGIN_OK

### Monitoring
- [ ] إعداد alerts على `security.log` للـ LOGIN_FAIL المتكررة
- [ ] إعداد rotation للـ logs (logrotate)
- [ ] نسخ احتياطية يومية لـ DB

### Rollback
- [ ] snapshot لـ DB قبل كل migration
- [ ] احتفاظ بنسخة من الكود السابق 30 يوماً
