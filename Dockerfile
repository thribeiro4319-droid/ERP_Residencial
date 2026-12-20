# ERP Residencial - imagem da aplicação (Apache + PHP 8.3)
FROM composer:2 AS dependencias
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts \
        --ignore-platform-reqs --optimize-autoloader

FROM php:8.3-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends libxml2-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libzip-dev mariadb-client \
 && docker-php-ext-configure gd --with-jpeg --with-freetype \
 && docker-php-ext-install -j"$(nproc)" soap pdo_mysql gd zip \
 && apt-get purge -y --auto-remove libxml2-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libzip-dev \
 && apt-get install -y --no-install-recommends libxml2 libpng16-16 libjpeg62-turbo libfreetype6 libzip4 \
 && rm -rf /var/lib/apt/lists/*

# Certificados A1 antigos usam algoritmos que o OpenSSL 3 só aceita com o provedor "legacy"
COPY docker/openssl-legacy.cnf /etc/ssl/openssl-legacy.cnf
ENV OPENSSL_CONF=/etc/ssl/openssl-legacy.cnf

COPY docker/php.ini /usr/local/etc/php/conf.d/erp.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
RUN a2enmod headers rewrite remoteip

WORKDIR /var/www/erp
COPY --from=dependencias /app/vendor ./vendor
COPY . .
RUN mkdir -p storage/documentos storage/logs \
 && chown -R www-data:www-data storage && chmod +x docker/entrypoint.sh

ENV ERP_STORAGE=/var/www/erp/storage
VOLUME ["/var/www/erp/storage"]
ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["apache2-foreground"]
