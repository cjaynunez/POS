FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite

WORKDIR /var/www/html

COPY index.html styles.css api.php dbconnect.php .htaccess ./

EXPOSE 80
