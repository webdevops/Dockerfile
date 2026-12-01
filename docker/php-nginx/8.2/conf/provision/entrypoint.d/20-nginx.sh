# Create tmp dir for nginx
mkdir -p /var/tmp/nginx/

# Prevent startup of nginx (ubuntu 16.04 needs it)
ln -f -s /var/lib/nginx/logs /var/log/nginx

register_nginx_module() {
    local module_file="$1"
    local config_file="$2"

    if [[ -f "$module_file" ]]; then
        echo "load_module $module_file;" > "/etc/nginx/modules-enabled/$config_file"
    fi
}

enable_nginx_module() {
    local module="$1"

    module="${module//-/_}"
    module="${module#ngx_http_}"
    module="${module%_module}"

    case "$module" in
        brotli)
            enable_nginx_module brotli_filter
            enable_nginx_module brotli_static
            ;;

        brotli_filter)
            register_nginx_module /etc/nginx/modules/ngx_http_brotli_filter_module.so 10-brotli-filter.conf
            register_nginx_module /usr/lib/nginx/modules/ngx_http_brotli_filter_module.so 10-brotli-filter.conf
            ;;

        brotli_static)
            register_nginx_module /etc/nginx/modules/ngx_http_brotli_static_module.so 11-brotli-static.conf
            register_nginx_module /usr/lib/nginx/modules/ngx_http_brotli_static_module.so 11-brotli-static.conf
            ;;

        zstd)
            enable_nginx_module zstd_filter
            enable_nginx_module zstd_static
            ;;

        zstd_filter)
            register_nginx_module /etc/nginx/modules/ngx_http_zstd_filter_module.so 20-zstd-filter.conf
            register_nginx_module /usr/lib/nginx/modules/ngx_http_zstd_filter_module.so 20-zstd-filter.conf
            ;;

        zstd_static)
            register_nginx_module /etc/nginx/modules/ngx_http_zstd_static_module.so 21-zstd-static.conf
            register_nginx_module /usr/lib/nginx/modules/ngx_http_zstd_static_module.so 21-zstd-static.conf
            ;;

        *)
            echo "[WARNING] Unsupported nginx module \"$module\" in NGINX_MODULES_ENABLE"
            ;;
    esac
}

NGINX_MODULES_ENABLE="${NGINX_MODULES_ENABLE:-}"
NGINX_MODULES_ENABLE="${NGINX_MODULES_ENABLE//,/ }"

if [[ -n "$NGINX_MODULES_ENABLE" ]]; then
    mkdir -p /etc/nginx/modules-enabled
    rm -f /etc/nginx/modules-enabled/*.conf

    for NGINX_MODULE in $NGINX_MODULES_ENABLE; do
        enable_nginx_module "$NGINX_MODULE"
    done

    if ! grep -q '/etc/nginx/modules-enabled/\*.conf' /etc/nginx/nginx.conf; then
        sed -i '1i include /etc/nginx/modules-enabled/*.conf;' /etc/nginx/nginx.conf
    fi
fi

# Replace markers
go-replace \
    -s "<DOCUMENT_INDEX>" -r "$WEB_DOCUMENT_INDEX" \
    -s "<DOCUMENT_ROOT>" -r "$WEB_DOCUMENT_ROOT" \
    -s "<ALIAS_DOMAIN>" -r "$WEB_ALIAS_DOMAIN" \
    -s "<SERVERNAME>" -r "$HOSTNAME" \
    -s "<PHP_SOCKET>" -r "$WEB_PHP_SOCKET" \
    -s "<PHP_TIMEOUT>" -r "$WEB_PHP_TIMEOUT" \
    -s "<SERVICE_NGINX_CLIENT_MAX_BODY_SIZE>" -r "$SERVICE_NGINX_CLIENT_MAX_BODY_SIZE" \
    --path=/opt/docker/etc/nginx/ \
    --path-pattern='*.conf' \
    --ignore-empty

if [[ -z "$WEB_PHP_SOCKET" ]]; then
    ## WEB_PHP_SOCKET is not set, remove PHP files
    rm -f -- /opt/docker/etc/nginx/conf.d/10-php.conf
    rm -f -- /opt/docker/etc/nginx/vhost.common.d/10-php.conf
fi

# Without IPv6 in the container nginx cannot listen on [::]: delete the IPv6 listen
# directives that vhost.conf includes, so nginx listens on IPv4 only
if [[ ! -e /proc/net/if_inet6 ]]; then
    rm -f -- /opt/docker/etc/nginx/vhost.ipv6/*.conf || true
fi
