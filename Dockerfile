# WaveSpace on Render (or any Docker host): PHP 8.3 + Apache + pdo_pgsql.
# public/ is the web root; config/ and src/ sit next to it, exactly like on gnomo.
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo_pgsql \
 && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/app/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
 && a2enmod rewrite \
 && printf '<Directory /var/www/app/public>\n  AllowOverride FileInfo\n</Directory>\n' > /etc/apache2/conf-enabled/wavespace.conf

WORKDIR /var/www/app
COPY config/ config/
COPY src/ src/
COPY public/ public/

# Render tells the container which port to listen on via $PORT (default 10000)
CMD sed -i "s/Listen 80/Listen ${PORT:-10000}/" /etc/apache2/ports.conf \
 && sed -i "s/:80>/:${PORT:-10000}>/" /etc/apache2/sites-available/000-default.conf \
 && apache2-foreground
