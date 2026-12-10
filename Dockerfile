FROM php:8.5-apache

# System deps + PostgreSQL 16 client from the official PGDG repository.
# Debian Bookworm ships PostgreSQL client 15 by default; pg_dump must match
# the PostgreSQL 16 server major version used by docker-compose.
RUN apt-get update && apt-get install -y \
    ca-certificates curl gnupg \
    && install -d /usr/share/postgresql-common/pgdg \
    && curl --fail --silent --show-error --location \
       https://www.postgresql.org/media/keys/ACCC4CF8.asc \
       -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc \
    && fingerprint="$(gpg --show-keys --with-colons /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc | awk -F: '$1 == "fpr" { print $10; exit }')" \
    && test "$fingerprint" = "B97B0AFCAA1A47F044F244A07FCC7D46ACCC4CF8" \
    && . /etc/os-release \
    && printf 'Types: deb\nURIs: https://apt.postgresql.org/pub/repos/apt\nSuites: %s-pgdg\nComponents: main\nSigned-By: /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc\n' "$VERSION_CODENAME" > /etc/apt/sources.list.d/pgdg.sources \
    && apt-get update && apt-get install -y \
    libpq-dev libzip-dev libpng-dev libjpeg-dev libwebp-dev \
    zip unzip git cron postgresql-client-16 \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_pgsql pgsql gd zip opcache \
    && pecl install apcu redis \
    && docker-php-ext-enable apcu redis \
    && apt-get clean && rm -rf /var/lib/apt/lists/*
# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Apache config
RUN a2enmod rewrite headers ssl
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

# PHP config
COPY docker/php.ini     /usr/local/etc/php/conf.d/ruya.ini
COPY docker/php-cli.ini /usr/local/etc/php/conf.d/ruya-cli.ini

WORKDIR /var/www/ruya

# Copy app
COPY . .

# Install dependencies
RUN test -f composer.lock || (echo 'composer.lock is required for a reproducible production image' >&2; exit 1) \
    && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction \
    && mkdir -p storage/uploads storage/logs storage/cache /var/www/ruya-data/uploads backups \
    && chown -R www-data:www-data storage/ /var/www/ruya-data/ backups/ \
    && chmod -R 750 storage/ /var/www/ruya-data/ backups/

# Document root → public/
RUN sed -i 's|/var/www/html|/var/www/ruya/public|g' \
    /etc/apache2/sites-available/000-default.conf

EXPOSE 80 443

HEALTHCHECK --interval=30s --timeout=10s --retries=3 \
    CMD curl -f http://localhost/login || exit 1
