FROM php:8.4-apache-bookworm

ARG VERSION=dev
LABEL org.opencontainers.image.title="BitcoLi Node" \
      org.opencontainers.image.description="Lightning wallet node for small groups of people who trust each other" \
      org.opencontainers.image.source="https://github.com/DocentJaryn/BitcoLi-Node" \
      org.opencontainers.image.licenses="AGPL-3.0" \
      org.opencontainers.image.version="${VERSION}"

# GD kvůli QR kódům, 7za a klient MariaDB kvůli zálohám
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpng-dev \
        libjpeg-dev \
        libfreetype6-dev \
        mariadb-client \
        p7zip-full \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd pdo_mysql \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY src/docker/php.ini /usr/local/etc/php/conf.d/zz-bitcoli.ini
COPY src/docker/apache.conf /etc/apache2/ports.conf
COPY src/www /var/www
# Verze se čte ze souboru, takže funguje i build bez build-argu (docker compose up --build)
COPY VERSION /etc/bitcoli-version

# Oba porty jsou nad 1024, root není potřeba
USER 1000:1000
EXPOSE 27608 27609

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS http://127.0.0.1:27609/status > /dev/null || exit 1
