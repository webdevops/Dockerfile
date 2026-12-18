#+++++++++++++++++++++++++++++++++++++++
# Dockerfile for webdevops/php-apache-dev:8.6
#    -- automatically generated  --
#+++++++++++++++++++++++++++++++++++++++

FROM webdevops/php-apache:8.6

ENV WEB_DOCUMENT_ROOT=/app \
    WEB_DOCUMENT_INDEX=index.php \
    WEB_ALIAS_DOMAIN=*.vm \
    WEB_PHP_TIMEOUT=600 \
    WEB_PHP_SOCKET=""
ENV WEB_PHP_SOCKET=127.0.0.1:9000
ENV WEB_NO_CACHE_PATTERN="\.(css|js|gif|png|jpg|svg|json|xml)$"

COPY conf/ /opt/docker/

RUN --mount=type=bind,from=ghcr.io/php/pie:bin,source=/pie,target=/usr/local/bin/pie \
    --mount=type=secret,id=COMPOSER_AUTH,env=COMPOSER_AUTH \
    set -x \
    # Install development environment
    # The downloads of Blackfire fail now and then. `blackfire php:install` exits with 0 even if it cannot download
    # the probe, so check that PHP loads the extension, and try again up to 3 times. A failure of blackfire.io can
    # continue for some minutes: wait 1 minute after the first attempt and 2 minutes after the second attempt.
    && for attempt in 1 2 3; do \
        curl -fsSL --proto '=https' --proto-redir '=https' --retry 3 --retry-all-errors -o /tmp/blackfire-installer.sh https://installer.blackfire.io/installer.sh \
        && BLACKFIRE_INSTALL_METHOD=raw bash /tmp/blackfire-installer.sh \
        && blackfire php:install \
        && php -r 'exit(extension_loaded("blackfire") ? 0 : 1);' \
        && break; \
        [ "$attempt" = 3 ] && exit 1; \
        sleep $((attempt * 60)); \
    done \
    && rm -f /tmp/blackfire-installer.sh \
    && install -d -m 0755 /etc/apt/keyrings \
    && curl -fsSL --proto '=https' --proto-redir '=https' --retry 3 https://packages.tideways.com/key.gpg -o /etc/apt/keyrings/tideways.asc \
    && echo 'deb [signed-by=/etc/apt/keyrings/tideways.asc] https://packages.tideways.com/apt-packages-main any-version main' | tee /etc/apt/sources.list.d/tideways.list \
    && apt-install tideways-php tideways-daemon \
    && PIE_WORKING_DIRECTORY=/tmp/pie pie install --no-interaction --no-cache \
        --skip-enable-extension --make-parallel-jobs="$(nproc)" "xdebug/xdebug:^3.6@alpha" \
    && rm -rf /tmp/pie \
    && docker-php-ext-enable xdebug \
    # Enable php development services
    && docker-service enable syslog \
    && docker-service enable postfix \
    && docker-service enable ssh \
    && docker-run-bootstrap \
    && docker-image-cleanup
