FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends default-mysql-client libzip-dev \
    && docker-php-ext-install pdo_mysql mysqli \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY docker/courtbook-apache.conf /etc/apache2/conf-available/courtbook-apache.conf
RUN a2enconf courtbook-apache

COPY docker/courtbook-entrypoint.sh /usr/local/bin/courtbook-entrypoint
RUN chmod +x /usr/local/bin/courtbook-entrypoint

WORKDIR /var/www/html
COPY . /var/www/html

RUN rm -f /var/www/html/check.php \
    && mkdir -p /var/www/html/uploads/avatars /var/www/html/uploads/proofs /var/www/html/uploads/qr \
    && chown -R www-data:www-data /var/www/html/uploads

EXPOSE 8080
ENTRYPOINT ["courtbook-entrypoint"]
CMD ["apache2-foreground"]
