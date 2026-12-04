# syntax=docker/dockerfile:1
# Ein Image für Website (Apache + PHP 8.4), Messenger-Worker und Scheduler.
# Build-Kontext ist der Repo-Hauptordner, das Symfony-Projekt liegt in html/.

# --- Stufe 1: Abhängigkeiten im offiziellen Composer-Image laden (bringt git/unzip mit) ---
FROM composer:2 AS vendor
WORKDIR /app
COPY html/composer.json html/composer.lock html/symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress --no-interaction --ignore-platform-reqs

# --- Stufe 2: Laufzeit-Image ---
FROM php:8.4-apache

# PHP-Erweiterungen: pdo_mysql für die DB, opcache für Performance, pcntl für sauberes Beenden der Worker.
# sodium ist im offiziellen Image bereits enthalten.
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql opcache pcntl \
 && a2enmod rewrite headers \
 && rm -rf /tmp/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/apache/vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache/security.conf /etc/apache2/conf-enabled/zz-security.conf
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

WORKDIR /var/www/app
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    COMPOSER_ALLOW_SUPERUSER=1

COPY html/ .
COPY --from=vendor /app/vendor ./vendor
RUN rm -f public/test.php composer.phar \
 && composer check-platform-reqs --no-dev \
 && composer dump-autoload --no-dev --classmap-authoritative \
 && composer run-script --no-dev post-install-cmd \
 && ln -sf /secrets/runtime.env .env.local \
 && mkdir -p var/cache var/log /data/edi \
 && chown -R www-data:www-data var /data/edi

ENTRYPOINT ["app-entrypoint"]
CMD ["apache2-foreground"]
