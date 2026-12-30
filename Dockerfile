FROM php:8.2-apache

ARG DEBIAN_FRONTEND=noninteractive

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PORT=7860

# System packages + PHP extensions required by the application and Composer dependencies
# (phpspreadsheet / phpword / phppresentation need mbstring, gd, zip, xml, dom, fileinfo)
RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev \
        libpng-dev \
        libjpeg-dev \
        libwebp-dev \
        libfreetype6-dev \
        libonig-dev \
        poppler-utils \
        tesseract-ocr \
        unzip \
        git \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd zip mysqli mbstring \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# PHP runtime configuration (upload limits, memory, execution time)
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

# Copy the application code, then install production dependencies
COPY . .

RUN composer install \
        --no-dev \
        --optimize-autoloader \
        --no-interaction \
        --prefer-dist \
    && mkdir -p uploads storage storage/sessions \
    && chown -R www-data:www-data uploads storage

EXPOSE 7860

# Listen on the platform-provided PORT (defaults to 7860)
CMD ["bash", "-c", "PORT=${PORT:-7860}; sed -ri \"s/Listen 80/Listen ${PORT}/g\" /etc/apache2/ports.conf; sed -ri \"s/:80>/:${PORT}>/g\" /etc/apache2/sites-available/000-default.conf; exec apache2-foreground"]
