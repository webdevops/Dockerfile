#+++++++++++++++++++++++++++++++++++++++
# Dockerfile for webdevops/php-apache:8.3-alpine
#    -- automatically generated  --
#+++++++++++++++++++++++++++++++++++++++

FROM webdevops/php:8.3-alpine

ENV WEB_DOCUMENT_ROOT=/app \
    WEB_DOCUMENT_INDEX=index.php \
    WEB_ALIAS_DOMAIN=*.vm \
    WEB_PHP_TIMEOUT=600 \
    WEB_PHP_SOCKET=""
ENV WEB_PHP_SOCKET=127.0.0.1:9000

COPY conf/ /opt/docker/

RUN set -x \
    # Install apache
    && apk-install \
        apache2 \
        apache2-ctl \
        apache2-utils \
        apache2-proxy \
        apache2-ssl \
        apache2-brotli \
        zstd-libs \
        apache2-dev \
        build-base \
        git \
        zstd-dev \
    # Build mod_zstd as dynamic module linked against the system libzstd
    && git clone --depth 1 https://github.com/nono303/mod_zstd.git /usr/src/mod_zstd \
    && cd /usr/src/mod_zstd \
    && apxs -c -lzstd mod_zstd.c \
    && install -m 0644 .libs/mod_zstd.so "$(apxs -q LIBEXECDIR)/mod_zstd.so" \
    && install -Dm 0644 LICENSE /usr/share/doc/mod_zstd/LICENSE \
    && printf 'LoadModule zstd_module %s\n' "$(apxs -q LIBEXECDIR)/mod_zstd.so" \
        > /etc/apache2/conf.d/zstd.conf \
    && cd / \
    && rm -rf /usr/src/mod_zstd \
    && apk del -f --purge \
        apache2-dev \
        build-base \
        zstd-dev \
    # Fix issue with module loading order of lbmethod_* (see https://serverfault.com/questions/922573/apache2-fails-to-start-after-recent-update-to-2-4-34-no-clue-why)
    && sed -i '2,5{H;d}; ${p;x;s/^\n//}' /etc/apache2/conf.d/proxy.conf \
    && sed -ri ' \
        s!^(\s*CustomLog)\s+\S+!\1 /proc/self/fd/1!g; \
        s!^(\s*ErrorLog)\s+\S+!\1 /proc/self/fd/2!g; \
        ' /etc/apache2/httpd.conf \
    && docker-run-bootstrap

EXPOSE 80 443
