# Apache + PHP, the same stack XAMPP gives you, with the PDO MySQL driver the DAL uses.
FROM php:8.2-apache

RUN docker-php-ext-install pdo_mysql \
 && mkdir -p /var/www/html/EIS_2627-G03_MEEC/Project/uploads/pod \
 && chown -R www-data:www-data /var/www/html/EIS_2627-G03_MEEC/Project/uploads
# (the uploads volume copies this ownership on first start, so Apache can save e-POD photos)

# Show errors in the browser while developing (debug is also set in config.docker.php)
RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# No browser caching while developing (see no-cache.conf)
COPY no-cache.conf /etc/apache2/conf-available/no-cache.conf
RUN a2enmod headers && a2enconf no-cache
