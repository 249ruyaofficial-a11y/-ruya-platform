# Ruya Platform — Deployment Guide

## Requirements
- PHP 8.1+ with extensions: pdo_pgsql, gd, zip, opcache, apcu
- PostgreSQL 14+
- Composer 2
- Apache/Nginx with mod_rewrite

## Quick Start (Docker)
```bash
cp .env.example .env
# Fill in .env values
docker-compose up -d
docker-compose exec app php artisan migrate
```

## Manual Setup
```bash
# 1. Clone and install
git clone <repo> /var/www/ruya
cd /var/www/ruya
composer install --no-dev --optimize-autoloader

# 2. Environment
cp .env.example .env
nano .env  # fill DB_PASS, RUYA_API_SECRET, etc.

# 3. Storage directories
mkdir -p storage/{uploads,logs,cache}
chown -R www-data:www-data storage/
chmod -R 750 storage/

# 4. Database
createdb -U postgres ruya
psql -U ruya_app -d ruya -f ruya_v3.sql
php artisan migrate

# 5. Web server — point DocumentRoot to /var/www/ruya/public/
# 6. Security check
php artisan security:check
```

## Production Checklist
- [ ] APP_ENV=production in .env
- [ ] APP_HTTPS=true
- [ ] DB_SSLMODE=require
- [ ] RUYA_API_SECRET set (64+ random chars)
- [ ] SESSION_SECRET set
- [ ] ALLOWED_ORIGINS set to your domain
- [ ] Cron: `* * * * * php /var/www/ruya/artisan queue:work --limit=20`
- [ ] Log rotation configured
- [ ] DB backups scheduled

## Architecture Overview
```
public/index.php         ← Single entry point
├── bootstrap.php        ← App init, env, core classes
├── src/Router/          ← URL routing
├── app/Controllers/     ← Request handlers
├── app/Models/          ← DB models
├── core/                ← Framework classes
├── src/Cache/           ← Caching layer
├── src/Queue/           ← Async job queue
├── src/Mail/            ← Email system
└── views/               ← Templates
```
