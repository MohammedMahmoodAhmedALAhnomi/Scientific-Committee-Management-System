FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip ca-certificates \
    && update-ca-certificates \
    && docker-php-ext-install pdo pdo_mysql opcache \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY . .
RUN composer install --no-dev --optimize-autoloader --no-interaction

ENV PORT=8080

# Render provides PORT at runtime. Apache expands this environment variable.
RUN printf '%s\n' 'Listen ${PORT}' > /etc/apache2/ports.conf \
    && printf '%s\n' \
    '<VirtualHost *:${PORT}>' \
    '    ServerName localhost' \
    '    DocumentRoot /app/public' \
    '    DirectoryIndex index.php index.html' \
    '    LimitRequestBody 545259520' \
    '    <Directory /app/public>' \
    '        Options -Indexes +FollowSymLinks' \
    '        AllowOverride None' \
    '        Require all granted' \
    '        FallbackResource /index.php' \
    '    </Directory>' \
    '    <Directory /app/public/uploads>' \
    '        FallbackResource disabled' \
    '        php_admin_flag engine Off' \
    '        <FilesMatch "(?i)\.(php[0-9]*|phtml|phar)(\.|$)">' \
    '            Require all denied' \
    '        </FilesMatch>' \
    '    </Directory>' \
    '    <FilesMatch "^\.">' \
    '        Require all denied' \
    '    </FilesMatch>' \
    '    ErrorLog /proc/self/fd/2' \
    '    CustomLog /proc/self/fd/1 combined' \
    '</VirtualHost>' > /etc/apache2/sites-available/000-default.conf \
    && a2enmod deflate \
    && printf '%s\n' \
    'ServerName localhost' \
    'ServerTokens Prod' \
    'ServerSignature Off' \
    'Timeout 600' \
    'KeepAlive On' \
    'KeepAliveTimeout 2' \
    'AddOutputFilterByType DEFLATE text/html text/plain text/css text/javascript application/javascript application/json application/xml image/svg+xml' \
    > /etc/apache2/conf-available/committee-performance.conf \
    && a2enconf committee-performance \
    && printf '%s\n' \
    '<IfModule mpm_prefork_module>' \
    '    StartServers 1' \
    '    MinSpareServers 1' \
    '    MaxSpareServers 2' \
    '    MaxRequestWorkers 3' \
    '    MaxConnectionsPerChild 300' \
    '</IfModule>' > /etc/apache2/mods-available/mpm_prefork.conf

# Keep the upload settings already working on Render.
RUN printf '%s\n' \
    'upload_max_filesize=500M' \
    'post_max_size=520M' \
    'max_execution_time=600' \
    'max_input_time=600' \
    'memory_limit=128M' \
    'opcache.enable=1' \
    'opcache.memory_consumption=48' \
    'opcache.interned_strings_buffer=8' \
    'opcache.max_accelerated_files=10000' \
    'opcache.validate_timestamps=1' \
    'opcache.revalidate_freq=60' \
    > /usr/local/etc/php/conf.d/committee-performance.ini \
    && mkdir -p /app/public/uploads/files /app/public/uploads/settings \
    && chown -R www-data:www-data /app/public/uploads \
    && apache2ctl configtest

EXPOSE 8080
CMD ["apache2-foreground"]
