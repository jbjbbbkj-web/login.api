FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo pdo_pgsql pgsql \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html/

RUN echo "DirectoryIndex signup.html index.php index.html dashboard.html" > /etc/apache2/conf-enabled/directoryindex.conf \
    && sed -ri 's!/var/www/html!/var/www/html!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html

COPY <<'EOF' /usr/local/bin/start-apache.sh
#!/bin/sh
set -e
PORT="${PORT:-80}"
sed -ri "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -ri "s/:80>/:${PORT}>/g" /etc/apache2/sites-available/*.conf
exec apache2-foreground
EOF
RUN chmod +x /usr/local/bin/start-apache.sh

CMD ["/usr/local/bin/start-apache.sh"]
