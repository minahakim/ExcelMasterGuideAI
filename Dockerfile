FROM php:8.2-apache

RUN apt-get update && apt-get install -y \
    libcurl4-openssl-dev \
    && docker-php-ext-install curl mbstring \
    && rm -rf /var/lib/apt/lists/*

RUN a2enmod headers

WORKDIR /var/www/html

COPY public/ /var/www/html/

RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
