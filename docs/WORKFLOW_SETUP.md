# Workflow Setup Guide — منصة رؤية

## متطلبات GitHub Secrets

### Repository Secrets (Settings → Secrets → Actions)

```
# SSH Access — Staging
STAGING_HOST          IP أو hostname للسيرفر
STAGING_USER          اسم المستخدم (مثال: deploy)
STAGING_SSH_KEY       Private SSH key (PEM format)

# SSH Access — Production  
PRODUCTION_HOST       IP أو hostname للسيرفر
PRODUCTION_USER       اسم المستخدم
PRODUCTION_SSH_KEY    Private SSH key
```

### Repository Variables (Settings → Variables → Actions)

```
STAGING_URL           https://staging.ruya.edu
PRODUCTION_URL        https://ruya.edu
PRODUCTION_DOMAIN     ruya.edu
```

### GitHub Environments Setup

1. اذهب إلى: Settings → Environments
2. أنشئ بيئة **staging** — بدون approval requirement
3. أنشئ بيئة **production** — أضف Required Reviewers (شخص واحد على الأقل)

هذا يعني: أي deployment لـ production يتطلب موافقة يدوية قبل التنفيذ.

---

## كيف يعمل الـ Pipeline

```
Push to develop
     ↓
  CI Pipeline (lint + analyse + test + security + docker-build)
     ↓ إذا نجح كل شيء
  Build Docker Image → ghcr.io
     ↓
  Deploy to Staging (تلقائي)
     ↓
  Run migrations (cli/migrate.php)
     ↓
  Health check → إذا فشل: rollback تلقائي

Push to main (عبر PR)
     ↓
  نفس خطوات CI
     ↓
  Build Docker Image
     ↓
  Deploy to Production (يدوي عبر workflow_dispatch + تأكيد DEPLOY)
     ↓
  Backup → Deploy → Migrations → Health check × 3
     ↓ إذا فشل
  Rollback لآخر image
```

---

## أول استخدام

### 1. إعداد Server للـ Staging

```bash
# على الـ staging server
mkdir -p /var/www/ruya-staging
cd /var/www/ruya-staging

# انسخ docker-compose files
scp docker-compose.yml docker-compose.staging.yml .env.staging \
    user@staging:/var/www/ruya-staging/

# أنشئ .env.staging من .env.example
cp .env.example .env.staging
# ← عدّل القيم المناسبة للـ staging

# أنشئ مجلدات الـ volumes
mkdir -p /var/www/ruya-data/uploads
```

### 2. أول migration على staging

```bash
# على staging server
cd /var/www/ruya-staging
docker-compose exec app php cli/migrate.php --status
docker-compose exec app php cli/migrate.php
```

### 3. تشغيل CI محلياً قبل push

```bash
# Lint
find core/ app/ src/ -name "*.php" | xargs php -l

# Tests
composer test

# PHPStan
composer analyse

# Code style
composer cs
```

---

## Branch Strategy

```
main      ← production-ready فقط (via PR من develop)
develop   ← staging يتزامن معها تلقائياً
feature/* ← branches للتطوير (تُدمج في develop)
hotfix/*  ← إصلاحات طارئة (تُدمج في main + develop)
```
