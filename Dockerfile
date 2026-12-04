# ==============================================================================
# EspoCRM v10.0.11 Production Dockerfile
# Base: PHP 8.3 with Apache on Debian Bookworm
# Includes: Full Microsoft 365 OAuth 2.0 Integration & SASL XOAUTH2 Support
# ==============================================================================

FROM php:8.3-apache-bookworm

LABEL maintainer="SoapBox Asia / EspoCRM Engineering Team"
LABEL description="EspoCRM v10.0.11 with Microsoft 365 OAuth2 Integration"
LABEL version="10.0.11"

# Set environment defaults
ENV DEBIAN_FRONTEND=noninteractive \
    APACHE_DOCUMENT_ROOT=/var/www/html/public \
    LANG=C.UTF-8 \
    LC_ALL=C.UTF-8

# Install system dependencies & build libraries required for EspoCRM extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        cron \
        unzip \
        git \
        libpng-dev \
        libjpeg62-turbo-dev \
        libwebp-dev \
        libfreetype6-dev \
        libzip-dev \
        libxml2-dev \
        libldap2-dev \
        libicu-dev \
        libonig-dev \
    && update-ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# Configure and compile required PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-configure ldap --with-libdir=lib/x86_64-linux-gnu/ \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        ldap \
        opcache \
        pcntl \
        pdo_mysql \
        zip

# Enable mandatory Apache modules
RUN a2enmod rewrite headers expires remoteip

# Copy custom Apache virtual host and PHP configurations
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/espocrm.ini

# Set working directory
WORKDIR /var/www/html

# Copy project source code into container
COPY . /var/www/html/

# Copy entrypoint script and ensure execute permissions
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html \
    && chmod -R 775 /var/www/html/data /var/www/html/custom /var/www/html/client/custom 2>/dev/null || true

# Declare persistent volumes
VOLUME ["/var/www/html/data", "/var/www/html/custom", "/var/www/html/client/custom"]

# Expose HTTP port
EXPOSE 80

# Configure container healthcheck
HEALTHCHECK --interval=30s --timeout=10s --start-period=30s --retries=3 \
    CMD curl -f http://localhost/ || exit 1

# Set entrypoint and default command
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]

