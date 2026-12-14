#+++++++++++++++++++++++++++++++++++++++
# Dockerfile for webdevops/php-apache:8.3
#    -- automatically generated  --
#+++++++++++++++++++++++++++++++++++++++

FROM webdevops/php:8.3

ENV WEB_DOCUMENT_ROOT=/app \
    WEB_DOCUMENT_INDEX=index.php \
    WEB_ALIAS_DOMAIN=*.vm \
    WEB_PHP_TIMEOUT=600 \
    WEB_PHP_SOCKET=""
ENV WEB_PHP_SOCKET=127.0.0.1:9000

COPY conf/ /opt/docker/

RUN set -x \
    # Install apache
    && apt-install \
        apache2 \
        libzstd1 \
        apache2-dev \
        build-essential \
        git \
        libzstd-dev \
    # Build mod_zstd as dynamic module linked against the system libzstd
    && git clone --depth 1 https://github.com/nono303/mod_zstd.git /usr/src/mod_zstd \
    && cd /usr/src/mod_zstd \
    && apxs -c -lzstd mod_zstd.c \
    && install -m 0644 .libs/mod_zstd.so "$(apxs -q LIBEXECDIR)/mod_zstd.so" \
    && install -Dm 0644 LICENSE /usr/share/doc/mod_zstd/LICENSE \
    && printf 'LoadModule zstd_module %s\n' "$(apxs -q LIBEXECDIR)/mod_zstd.so" \
        > /etc/apache2/mods-available/zstd.load \
    && cd / \
    && rm -rf /usr/src/mod_zstd \
    && apt-get purge -y -f --force-yes \
        apache2-dev \
        build-essential \
        libzstd-dev \
    && sed -ri ' \
        s!^(\s*CustomLog)\s+\S+!\1 /proc/self/fd/1!g; \
        s!^(\s*ErrorLog)\s+\S+!\1 /proc/self/fd/2!g; \
        ' /etc/apache2/apache2.conf \
    && rm -f /etc/apache2/sites-enabled/* \
    && a2enmod actions proxy proxy_fcgi ssl rewrite headers expires deflate brotli asis zstd \
    # Load mod_deflate, but not Debian's default configuration, which would compress text types for every client
    && rm -f /etc/apache2/mods-enabled/deflate.conf \
    && docker-run-bootstrap \
    && docker-image-cleanup

EXPOSE 80 443
