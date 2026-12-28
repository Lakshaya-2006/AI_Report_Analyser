FROM php:8.2-apache

# Install PHP extensions and document/OCR utilities
RUN apt-get update && apt-get install -y \
    libzip-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    poppler-utils \
    tesseract-ocr \
    unzip \
    git \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install gd zip mysqli \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy application
COPY . .

# Install PHP dependencies
RUN composer install --no-dev --optimize-autoloader

# Create writable directories
RUN mkdir -p uploads storage \
    && chown -R www-data:www-data uploads storage

# Expose Hugging Face port
ENV PORT=7860

EXPOSE 7860

# Start Apache
CMD ["bash", "-c", "sed -i 's/Listen 80/Listen 7860/' /etc/apache2/ports.conf && sed -i 's/:80>/:7860>/' /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
