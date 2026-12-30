# Imagen base pineada por DIGEST (no por tag): el mismo digest que construye CI es el que corre en
# prod, y un cambio de base image entra como PR revisable (Dependabot `docker`, ver .github/dependabot.yml).
FROM php:8.5-fpm-alpine@sha256:5773ad51c021843cfb14c27c52b65ac090eb246ff49e46431379dee1b4cefe9c AS builder

ARG COMPOSER_AUTH=''

# Composer instalado de forma verificable: versión fijada + sha256 (mismo criterio que gitleaks en
# ci.yml). Para actualizar: https://getcomposer.org/download/<version>/composer.phar.sha256sum
ARG COMPOSER_VERSION=2.11.4
ARG COMPOSER_SHA256=564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de

RUN apk update && apk add --no-cache \
    libzip-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libxml2-dev \
    oniguruma-dev \
    postgresql-dev \
    curl \
    git \
    icu-dev \
    unzip \
    nodejs \
    npm \
    zlib \
    zlib-dev \
    libjpeg \
    freetype \
    pkgconfig

RUN docker-php-ext-configure gd --with-freetype --with-jpeg && \
    docker-php-ext-configure intl && \
    docker-php-ext-install -j$(nproc) \
    pdo pdo_pgsql pgsql mbstring xml gd zip bcmath intl

RUN curl -sSfL -o /tmp/composer.phar "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar" \
    && echo "${COMPOSER_SHA256}  /tmp/composer.phar" | sha256sum -c - \
    && install -m 0755 /tmp/composer.phar /usr/local/bin/composer \
    && rm -f /tmp/composer.phar \
    && composer --version

WORKDIR /var/www/html

COPY composer.json composer.lock ./

COPY package.json package-lock.json ./
RUN npm ci

COPY . .
RUN if [ -n "$COMPOSER_AUTH" ]; then export COMPOSER_AUTH="$COMPOSER_AUTH"; fi; \
    composer install --no-dev --optimize-autoloader --no-scripts && \
    npm run build && \
    node -e "const m=require('./public/build/manifest.json'); for (const k of ['resources/css/filament/tenant/theme.css','resources/css/filament/tenant/dashboard.css','resources/js/app.js']) { if (!m[k]) { console.error('FALTA en el manifest de Vite: '+k); process.exit(1); } } console.log('manifest OK: entradas Vite verificadas')" && \
    rm -rf node_modules

FROM php:8.5-fpm-alpine@sha256:5773ad51c021843cfb14c27c52b65ac090eb246ff49e46431379dee1b4cefe9c

RUN apk add --no-cache \
    libzip-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libxml2-dev \
    oniguruma-dev \
    postgresql-dev \
    postgresql-client \
    icu-dev \
    zlib-dev \
    unzip \
    pkgconfig

RUN docker-php-ext-configure gd --with-freetype --with-jpeg && \
    docker-php-ext-configure intl && \
    docker-php-ext-install -j$(nproc) \
    pdo pdo_pgsql pgsql mbstring xml gd zip bcmath intl

COPY ./docker/php/php.ini /usr/local/etc/php/conf.d/php.ini

WORKDIR /var/www/html

COPY --from=builder /var/www/html/vendor ./vendor
COPY --from=builder /var/www/html/public/build ./public/build
COPY --from=builder /var/www/html/bootstrap ./bootstrap
COPY --from=builder /var/www/html/config ./config
COPY --from=builder /var/www/html/database ./database
COPY --from=builder /var/www/html/resources ./resources
COPY --from=builder /var/www/html/routes ./routes
COPY --from=builder /var/www/html/app ./app
COPY --from=builder /var/www/html/public ./public
COPY --from=builder /var/www/html/storage ./storage
COPY --from=builder /var/www/html/composer.json ./
COPY --from=builder /var/www/html/artisan ./

COPY ./docker/scripts/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

RUN mkdir -p /var/www/html/storage/framework/sessions \
    && mkdir -p /var/www/html/storage/framework/views \
    && mkdir -p /var/www/html/storage/framework/cache/data \
    && mkdir -p /var/www/html/storage/app/public \
    && mkdir -p /var/www/html/storage/logs \
    && mkdir -p /var/www/html/bootstrap/cache \
    && mkdir -p /var/www/html/.config/psysh

RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache /var/www/html/.config

USER www-data

EXPOSE 9000

ENTRYPOINT ["/entrypoint.sh"]
CMD ["php-fpm", "-F"]
