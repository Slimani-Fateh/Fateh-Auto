FROM php:8.4-apache
RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite \
    && { echo 'display_errors=Off'; echo 'log_errors=On'; echo 'expose_php=Off'; } > "$PHP_INI_DIR/conf.d/app.ini"
COPY deployment/apache.conf /etc/apache2/sites-available/000-default.conf
COPY deployment/prefork.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY app /var/www/html/app
COPY config /var/www/html/config
COPY public /var/www/html/public
COPY router.php /var/www/html/router.php
