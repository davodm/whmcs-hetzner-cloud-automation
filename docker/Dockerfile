FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpng-dev libjpeg-dev libfreetype6-dev libicu-dev libzip-dev libxml2-dev libonig-dev libgmp-dev curl ca-certificates cron \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd intl zip pdo_mysql mysqli mbstring bcmath soap gmp \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# ionCube loader (WHMCS ships encoded)
RUN set -eux; \
    arch="$(uname -m)"; \
    case "$arch" in aarch64) f=ioncube_loaders_lin_aarch64.tar.gz;; *) f=ioncube_loaders_lin_x86-64.tar.gz;; esac; \
    curl -fsSL "https://downloads.ioncube.com/loader_downloads/$f" -o /tmp/ioncube.tgz; \
    tar -xzf /tmp/ioncube.tgz -C /tmp; \
    ext="$(php-config --extension-dir)"; \
    cp /tmp/ioncube/ioncube_loader_lin_8.3.so "$ext/"; \
    echo "zend_extension=ioncube_loader_lin_8.3.so" > /usr/local/etc/php/conf.d/00-ioncube.ini; \
    rm -rf /tmp/ioncube /tmp/ioncube.tgz

RUN { echo "memory_limit=512M"; echo "max_execution_time=120"; echo "date.timezone=UTC"; } > /usr/local/etc/php/conf.d/whmcs.ini
