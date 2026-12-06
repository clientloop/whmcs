# PHP 8.3 because the imap extension WHMCS requires left PHP core in 8.4.
FROM php:8.3-apache-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      libpng-dev libjpeg-dev libfreetype6-dev libicu-dev libgmp-dev \
      libxml2-dev libzip-dev libc-client-dev libkrb5-dev \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-configure imap --with-kerberos --with-imap-ssl \
 && docker-php-ext-install -j"$(nproc)" \
      gd imap intl gmp soap zip bcmath pdo_mysql mysqli

RUN case "$(uname -m)" in \
      aarch64) arch=aarch64 ;; \
      x86_64) arch=x86-64 ;; \
      *) echo "no ionCube loader for $(uname -m)" >&2; exit 1 ;; \
    esac \
 && curl -fsSL "https://downloads.ioncube.com/loader_downloads/ioncube_loaders_lin_${arch}.tar.gz" \
      | tar -xz -C /tmp \
 && cp /tmp/ioncube/ioncube_loader_lin_8.3.so "$(php-config --extension-dir)/" \
 && echo "zend_extension=ioncube_loader_lin_8.3.so" > /usr/local/etc/php/conf.d/00-ioncube.ini \
 && rm -rf /tmp/ioncube

RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini" \
 && echo "memory_limit=256M" > /usr/local/etc/php/conf.d/whmcs.ini \
 && a2enmod rewrite ssl

COPY vhost.conf /etc/apache2/sites-available/000-default.conf
