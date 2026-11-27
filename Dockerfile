FROM php:8.2-cli

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    ca-certificates \
    && update-ca-certificates \
    && docker-php-ext-install pdo pdo_mysql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY . .

RUN composer install --no-dev --optimize-autoloader

EXPOSE 8080

CMD php -S 0.0.0.0:${PORT:-8080} -t public
