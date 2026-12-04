IMAGE_FAMILY=$(docker-image-info family)

enable_apache_module() {
    local module="$1"

    module="${module//-/_}"
    module="${module%_module}"

    if [[ -z "$module" ]]; then
        return
    fi

    if [[ "$IMAGE_FAMILY" == "Debian" ]]; then
        a2enmod "$module"
        return
    fi

    if [[ "$IMAGE_FAMILY" == "Alpine" ]]; then
        go-replace --mode=line --regex --regex-backrefs \
            -s "^[\\s#]*(LoadModule ${module}_module.*)" -r '$1' \
            --  /etc/apache2/httpd.conf \
                /etc/apache2/conf.d/*.conf
    fi
}

APACHE_MODULES_ENABLE="${APACHE_MODULES_ENABLE:-}"
APACHE_MODULES_ENABLE="${APACHE_MODULES_ENABLE//,/ }"

for APACHE_MODULE in $APACHE_MODULES_ENABLE; do
    enable_apache_module "$APACHE_MODULE"
done

# Replace markers
go-replace \
    -s "<DOCUMENT_INDEX>" -r "$WEB_DOCUMENT_INDEX" \
    -s "<DOCUMENT_ROOT>" -r "$WEB_DOCUMENT_ROOT" \
    -s "<ALIAS_DOMAIN>" -r "$WEB_ALIAS_DOMAIN" \
    -s "<SERVERNAME>" -r "$HOSTNAME" \
    -s "<PHP_SOCKET>" -r "$WEB_PHP_SOCKET" \
    -s "<PHP_TIMEOUT>" -r "$WEB_PHP_TIMEOUT" \
    --path=/opt/docker/etc/httpd/ \
    --path-pattern='*.conf' \
    --ignore-empty

if [[ -z "$WEB_PHP_SOCKET" ]]; then
    ## WEB_PHP_SOCKET is not set, remove PHP files
    rm -f -- /opt/docker/etc/httpd/conf.d/10-php.conf
fi
