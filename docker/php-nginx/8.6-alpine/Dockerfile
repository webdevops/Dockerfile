#+++++++++++++++++++++++++++++++++++++++
# Dockerfile for webdevops/php-nginx:8.6-alpine
#    -- automatically generated  --
#+++++++++++++++++++++++++++++++++++++++

FROM webdevops/php:8.6-alpine

ENV WEB_DOCUMENT_ROOT=/app \
    WEB_DOCUMENT_INDEX=index.php \
    WEB_ALIAS_DOMAIN=*.vm \
    WEB_PHP_TIMEOUT=600 \
    WEB_PHP_SOCKET=""
ENV WEB_PHP_SOCKET=127.0.0.1:9000
ENV SERVICE_NGINX_CLIENT_MAX_BODY_SIZE="50m"

COPY conf/ /opt/docker/

RUN set -x \
    # Install nginx
    && apk-install \
        nginx \
        build-base \
        cmake \
        git \
        linux-headers \
        pcre-dev \
        zlib-dev \
        openssl-dev \
        brotli-libs \
        brotli-dev \
        zstd-libs \
        zstd-dev \
    # Build brotli and zstd as dynamic modules
    && NGINX_VERSION="$(nginx -v 2>&1 | sed 's|nginx version: nginx/||')" \
    && mkdir -p /usr/src/nginx-modules /etc/nginx/modules \
    && curl -fsSL --proto '=https' --proto-redir '=https' --retry 3 \
        "https://nginx.org/download/nginx-${NGINX_VERSION}.tar.gz" \
        | tar -xz -C /usr/src/nginx-modules \
    && git clone --depth 1 --recurse-submodules https://github.com/google/ngx_brotli.git /usr/src/nginx-modules/ngx_brotli \
    && git clone --depth 1 https://github.com/tokers/zstd-nginx-module.git /usr/src/nginx-modules/zstd-nginx-module \
    && mkdir -p /usr/src/nginx-modules/ngx_brotli/deps/brotli/out \
    && cd /usr/src/nginx-modules/ngx_brotli/deps/brotli/out \
    && cmake \
        -DCMAKE_BUILD_TYPE=Release \
        -DBUILD_SHARED_LIBS=OFF \
        -DCMAKE_C_FLAGS="-fPIC" \
        -DCMAKE_CXX_FLAGS="-fPIC" \
        -DCMAKE_INSTALL_PREFIX=./installed \
        .. \
    && cmake --build . --config Release --target brotlienc \
    && find /usr/lib -name libzstd.a -exec mv {} {}.disabled \; \
    && cd "/usr/src/nginx-modules/nginx-${NGINX_VERSION}" \
    && ./configure --with-compat \
        --add-dynamic-module=/usr/src/nginx-modules/ngx_brotli \
        --add-dynamic-module=/usr/src/nginx-modules/zstd-nginx-module \
    && make modules \
    && cp objs/ngx_http_brotli_filter_module.so /etc/nginx/modules/ \
    && cp objs/ngx_http_brotli_static_module.so /etc/nginx/modules/ \
    && cp objs/ngx_http_zstd_filter_module.so /etc/nginx/modules/ \
    && cp objs/ngx_http_zstd_static_module.so /etc/nginx/modules/ \
    && cd / \
    && rm -rf /usr/src/nginx-modules \
    && apk del -f --purge \
        build-base \
        cmake \
        linux-headers \
        pcre-dev \
        zlib-dev \
        openssl-dev \
        brotli-dev \
        zstd-dev \
    && docker-run-bootstrap

EXPOSE 80 443
