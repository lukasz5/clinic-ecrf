FROM node:22-alpine@sha256:16e22a550f3863206a3f701448c45f7912c6896a62de43add43bb9c86130c3e2 AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY resources ./resources
COPY public ./public
COPY vite.config.js ./
RUN npm run build

FROM composer:2@sha256:5946476338742b200bb9ff88f8be56275ddae4b3949c72305cb0dbf10cfcb760 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction

FROM php:8.4-fpm-alpine@sha256:913ddd6934a805429618a16aa36da47cd8a8aec8b2f111c294936ba4003fded6 AS runtime
RUN apk upgrade --no-cache brotli-libs \
    && apk add --no-cache icu-libs libpq libzip oniguruma postgresql-client \
    && apk add --no-cache --virtual .build-deps icu-dev postgresql-dev libzip-dev oniguruma-dev $PHPIZE_DEPS \
    && docker-php-ext-install -j"$(nproc)" intl mbstring opcache pcntl pdo_pgsql zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps
WORKDIR /var/www/html
COPY --from=vendor /app /var/www/html
COPY --from=frontend /app/public/build /var/www/html/public/build
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 9000
CMD ["php-fpm"]

FROM nginx:1.30.3-alpine@sha256:0d3b80406a13a767339fbe2f41406d6c7da727ab89cf8fae399e81f780f814d1 AS web
RUN apk upgrade --no-cache libcrypto3 libssl3 brotli-libs
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY public /var/www/html/public
COPY --from=frontend /app/public/build /var/www/html/public/build
EXPOSE 80

FROM vendor AS public-render
ARG ECRF_RELEASE=public-site
ENV APP_ENV=production \
    APP_URL=https://clinic.strefaankiet.pl \
    CACHE_STORE=array \
    CLINIC_DOMAIN=clinic.strefaankiet.pl \
    CLINIC_PUBLIC_MARKETING_ONLY=true \
    ECRF_RELEASE=${ECRF_RELEASE} \
    LOG_CHANNEL=stderr \
    QUEUE_CONNECTION=sync \
    SESSION_DRIVER=array
COPY --from=frontend /app/public/build /app/public/build
RUN APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    php artisan clinic:build-public-site --no-interaction

FROM nginx:1.30.3-alpine@sha256:0d3b80406a13a767339fbe2f41406d6c7da727ab89cf8fae399e81f780f814d1 AS public
RUN apk upgrade --no-cache libcrypto3 libssl3 brotli-libs \
    && sed -i '/^user[[:space:]]/d' /etc/nginx/nginx.conf \
    && sed -i 's!^[[:space:]]*pid[[:space:]].*;!pid /tmp/nginx.pid;!' /etc/nginx/nginx.conf \
    && mkdir -p /var/cache/nginx/client_temp /var/cache/nginx/proxy_temp /var/cache/nginx/fastcgi_temp /var/cache/nginx/uwsgi_temp /var/cache/nginx/scgi_temp \
    && chown -R nginx:nginx /var/cache/nginx
COPY docker/nginx/public.conf /etc/nginx/conf.d/default.conf
COPY --from=public-render --chown=nginx:nginx /app/storage/app/public-site /usr/share/nginx/html
# Blog states and the date map that selects one of them. The map compares UTC times.
ENV TZ=UTC
COPY --from=public-render --chown=nginx:nginx /app/storage/app/public-site-states/states /usr/share/nginx/states
COPY --from=public-render /app/storage/app/public-site-states/site-state.conf /etc/nginx/conf.d/site-state.conf
USER nginx
# An invalid configuration must fail the build, not the deployment.
RUN nginx -t && rm -f /tmp/nginx.pid
EXPOSE 8080
