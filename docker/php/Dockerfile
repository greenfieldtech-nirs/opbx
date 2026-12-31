# Exact version: a floating tag lets a cached build stay on a vulnerable patch release (8.5.14 is a security release; 8.5.12 fixes
# CVE-2026-109618 / CVE-2026-109619; 8.5.0-8.5.11 are affected). Dependabot watches this directory.
FROM php:8.5.14-fpm-alpine3.24

# Install system dependencies
RUN apk add --no-cache \
    git \
    curl \
    libpng-dev \
    libzip-dev \
    oniguruma-dev \
    mysql-client \
    bash \
    supervisor \
    icu-dev \
    su-exec \
    ffmpeg \
    && docker-php-ext-install \
    pdo_mysql \
    mbstring \
    zip \
    exif \
    pcntl \
    bcmath \
    intl

# Install Redis extension
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps

# Install Composer
COPY --from=composer:2.10.3 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy composer files first for better layer caching
COPY composer.json composer.lock ./

# Install PHP dependencies (production mode)
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

# Copy application code
COPY . .

# Clear Laravel package cache to ensure clean state
RUN rm -f bootstrap/cache/packages.php bootstrap/cache/services.php

# Generate optimized autoloader (triggers package discovery)
# Set dummy env vars to prevent broadcasting errors during build
ENV BROADCAST_DRIVER=log \
    PUSHER_APP_KEY=dummy \
    PUSHER_APP_SECRET=dummy \
    PUSHER_APP_ID=dummy

RUN composer dump-autoload --optimize --no-dev

# Set permissions
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html/storage \
    && chmod -R 755 /var/www/html/bootstrap/cache

# Copy PHP configuration
COPY docker/php/php.ini /usr/local/etc/php/conf.d/custom.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/php/zz-custom.conf /usr/local/etc/php-fpm.d/zz-custom.conf
RUN chmod 644 /usr/local/etc/php/conf.d/custom.ini /usr/local/etc/php/conf.d/opcache.ini /usr/local/etc/php-fpm.d/zz-custom.conf

# Copy entrypoint script
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod 755 /usr/local/bin/entrypoint.sh

# Copy scheduler script
COPY docker/php/scheduler.sh /usr/local/bin/scheduler.sh
RUN chmod 755 /usr/local/bin/scheduler.sh

# NOTE: We intentionally do NOT switch to `USER www-data` here.
# The entrypoint starts as root so it can create/chown the bind-mounted
# runtime directories (storage/*, bootstrap/cache), then drops privileges
# to www-data via su-exec before exec-ing php-fpm.
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]
