FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo pdo_pgsql pgsql \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html/

RUN echo "DirectoryIndex index.php index.html dashboard.html" > /etc/apache2/conf-enabled/directoryindex.conf \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html
