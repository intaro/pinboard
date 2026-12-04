FROM php:8.6-fpm-alpine@sha256:31d659619113bbf45ca69dfb04c7220f095c2b814d58ea373204aaa237eeb2a1
SHELL ["/bin/ash", "-o", "pipefail", "-c"]

# Latest release should be periodically revalidated against aptible/supercronic.
ENV SUPERCRONIC_VERSION=0.2.52
ENV SUPERCRONIC_URL=https://github.com/aptible/supercronic/releases/download/v${SUPERCRONIC_VERSION}/supercronic-linux-amd64 \
    SUPERCRONIC_SHA1SUM=ceb24d8f00dd413eae87e7ff0b3b10d065acbf98 \
    SUPERCRONIC=supercronic-linux-amd64

# Fuzzy pins (=~) hold the feature version but tolerate Alpine -rN security
# revisions; exact pins rot as soon as Alpine drops the old revision (same
# policy as Dockerfile.pinboard).
RUN apk add --no-cache \
    bash=~5.3 \
    curl=~8.23 \
    git=~2.54 \
    icu-dev=~78 \
    libzip-dev=~1.11 \
    libxslt-dev=~1.1 \
    oniguruma-dev=~6.9 \
    tzdata=~2026 \
    unzip=~6.0 \
    zip=~3.0 \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql intl mbstring xsl
RUN curl -fsSLO "${SUPERCRONIC_URL}" \
 && echo "${SUPERCRONIC_SHA1SUM}  ${SUPERCRONIC}" | sha1sum -c - \
 && chmod +x "${SUPERCRONIC}" \
 && mv "${SUPERCRONIC}" /usr/local/bin/${SUPERCRONIC} \
 && ln -s /usr/local/bin/${SUPERCRONIC} /usr/local/bin/supercronic

ARG INSTALL_XDEBUG=false
RUN if [ "${INSTALL_XDEBUG}" = "true" ]; then \
      pecl install xdebug && docker-php-ext-enable xdebug; \
    fi
COPY ./docker/php-fpm/xdebug.ini /usr/local/etc/php/conf.d/xdebug.ini

COPY --from=composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 /usr/bin/composer /usr/local/bin/composer

ARG PUID=1000
ARG PGID=1000
RUN deluser www-data 2>/dev/null || true \
 && delgroup www-data 2>/dev/null || true \
 && addgroup -g "${PGID}" -S www-data \
 && adduser -u "${PUID}" -S -D -G www-data www-data

WORKDIR /var/www

COPY ./docker/php-fpm/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm", "-F"]
