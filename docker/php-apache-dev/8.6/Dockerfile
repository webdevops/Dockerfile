#+++++++++++++++++++++++++++++++++++++++
# Dockerfile for webdevops/php-apache-dev:8.6
#    -- automatically generated  --
#+++++++++++++++++++++++++++++++++++++++

# The files of Blackfire for the RUN instruction that installs it, see the macro blackfire in images/php.twig. The stage
# is empty: a build without the build context "blackfire" downloads the files itself.
FROM scratch AS blackfire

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
    --mount=type=bind,from=blackfire,target=/tmp/blackfire-downloads \
    --mount=type=secret,id=COMPOSER_AUTH,env=COMPOSER_AUTH \
    set -x \
    # Install development environment
    # Blackfire: the CLI, which also contains the agent, and the PHP probe. The build of the CI downloads these files
    # once per run and gives them to the build in the build context "blackfire" (GithubJobBuilder::BLACKFIRE_JOB), in
    # the paths of https://blackfire.io/api/v1/releases/. Without that build context, download the files from
    # blackfire.io. A failure of blackfire.io can continue for some minutes: wait 1 minute after the first attempt and
    # 2 minutes after the second attempt. --retry-all-errors also repeats a download after a TLS error.
    # Install the probe directly and not with `blackfire php:install`: that command exits with 0 even if it cannot
    # download the probe, and on Alpine arm64 and with ZTS (PHP 8.6) it installs the glibc probe, which musl cannot load.
    && blackfireFile() { \
        if [ -f "/tmp/blackfire-downloads/$1" ]; then cp "/tmp/blackfire-downloads/$1" "$2"; return; fi; \
        for attempt in 1 2 3; do \
            curl -fsSL --proto '=https' --proto-redir '=https' --retry 3 --retry-all-errors -o "$2" "https://blackfire.io/api/v1/releases/$1" && return; \
            [ "$attempt" = 3 ] && return 1; \
            sleep $((attempt * 60)); \
        done; \
    } \
    && blackfireArch="$(uname -m | sed 's/x86_64/amd64/;s/aarch64/arm64/')" \
    && mkdir -p /tmp/blackfire/cli /tmp/blackfire/probe /etc/blackfire /var/run/blackfire \
    && blackfireFile "cli/linux/$blackfireArch" /tmp/blackfire/cli.tar.gz \
    && tar xzf /tmp/blackfire/cli.tar.gz -C /tmp/blackfire/cli \
    && [ "$(sha1sum /tmp/blackfire/cli/blackfire | cut -d ' ' -f 1)" = "$(cat /tmp/blackfire/cli/blackfire.sha1)" ] \
    && install -m 0755 /tmp/blackfire/cli/blackfire /usr/bin/blackfire \
    && blackfireFile "probe/php/linux/$blackfireArch/$(php -r 'echo PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_ZTS ? "-zts" : "";')" /tmp/blackfire/probe.tar.gz \
    && tar xzf /tmp/blackfire/probe.tar.gz -C /tmp/blackfire/probe \
    && [ "$(sha1sum /tmp/blackfire/probe/blackfire-*.so | cut -d ' ' -f 1)" = "$(cat /tmp/blackfire/probe/blackfire-*.sha1)" ] \
    && mv /tmp/blackfire/probe/blackfire-*.so "$(php -r 'echo ini_get("extension_dir");')/blackfire.so" \
    && printf '[blackfire]\nextension=blackfire.so\nblackfire.log_level=1\n' > /usr/local/etc/php/conf.d/99-blackfire.ini \
    && php -r 'exit(extension_loaded("blackfire") ? 0 : 1);' \
    && rm -rf /tmp/blackfire \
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
