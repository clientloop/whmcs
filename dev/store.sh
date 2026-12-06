#!/usr/bin/env bash
# A local WHMCS for trying the module. See DEVELOPMENT.md.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
store="$root/dev/store"
port="${STORE_PORT:-8443}"
net=clientloop-whmcs
web=clientloop-whmcs-web
db=clientloop-whmcs-db

usage() {
    cat <<'TEXT'
Usage: dev/store.sh <command>

  unpack <whmcs.zip>  Extract a WHMCS release into dev/store/whmcs
  up                  Build and start the store
  install             Install WHMCS into the running store
  down                Stop the store, keeping its data
  reset               Stop the store and delete its database and files
TEXT
}

env_value() {
    grep -E "^$1=" "$root/.env" 2>/dev/null | head -n 1 | cut -d= -f2- || true
}

certs() {
    [ -f "$store/certs/cert.pem" ] && return
    mkdir -p "$store/certs"
    if command -v mkcert >/dev/null; then
        mkcert -cert-file "$store/certs/cert.pem" -key-file "$store/certs/key.pem" localhost 127.0.0.1
    else
        openssl req -x509 -newkey rsa:2048 -nodes -days 365 -subj "/CN=localhost" \
            -addext "subjectAltName=DNS:localhost,IP:127.0.0.1" \
            -keyout "$store/certs/key.pem" -out "$store/certs/cert.pem"
    fi
}

case "${1:-}" in
    unpack)
        zip="${2:?path to the WHMCS zip}"
        [ -e "$store/whmcs/init.php" ] && { echo "dev/store/whmcs already holds WHMCS. Run reset first." >&2; exit 1; }
        tmp="$(mktemp -d)"
        trap 'rm -rf "$tmp"' EXIT
        unzip -q "$zip" -d "$tmp"
        [ -f "$tmp/whmcs/init.php" ] || { echo "No whmcs/init.php in $zip" >&2; exit 1; }
        mkdir -p "$store/whmcs"
        cp -R "$tmp/whmcs/." "$store/whmcs/"
        ;;
    up)
        [ -f "$store/whmcs/init.php" ] || { echo "Run unpack first." >&2; exit 1; }
        certs
        docker build -q -t "$web" "$store" >/dev/null
        docker network inspect "$net" >/dev/null 2>&1 || docker network create "$net" >/dev/null
        docker rm -f "$web" "$db" >/dev/null 2>&1 || true
        docker run -d --name "$db" --network "$net" --network-alias db \
            -e MYSQL_DATABASE=whmcs -e MYSQL_USER=whmcs -e MYSQL_PASSWORD=whmcs \
            -e MYSQL_RANDOM_ROOT_PASSWORD=yes \
            -v "$db:/var/lib/mysql" mysql:8.0 >/dev/null
        # Loopback only: the store has a known database password.
        docker run -d --name "$web" --network "$net" -p "127.0.0.1:$port:443" \
            -v "$store/whmcs:/var/www/html" \
            -v "$store/certs:/etc/apache2/certs:ro" \
            -v "$root/modules/gateways/clientloop:/var/www/html/modules/gateways/clientloop" \
            -v "$root/modules/gateways/clientloop.php:/var/www/html/modules/gateways/clientloop.php" \
            -v "$root/modules/gateways/callback/clientloop.php:/var/www/html/modules/gateways/callback/clientloop.php" \
            "$web" >/dev/null
        echo "Waiting for the database..."
        until docker exec "$db" mysql -uwhmcs -pwhmcs -e 'select 1' whmcs >/dev/null 2>&1; do sleep 2; done
        echo "https://localhost:$port/"
        ;;
    install)
        license="$(env_value WHMCS_LICENSE_KEY)"
        [ -n "$license" ] || { echo "Set WHMCS_LICENSE_KEY in .env" >&2; exit 1; }
        password="$(env_value WHMCS_ADMIN_PASSWORD)"
        if [ -z "$password" ]; then
            password="a1$(openssl rand -hex 12)"
            printf 'WHMCS_ADMIN_PASSWORD=%s\n' "$password" >> "$root/.env"
        fi
        hash="$(openssl rand -hex 32)"
        # The configuration goes in on stdin so the licence key is not in a process list.
        printf '{"admin":{"username":"admin","password":"%s"},"configuration":{"license":"%s","db_host":"db","db_username":"whmcs","db_password":"whmcs","db_name":"whmcs","cc_encryption_hash":"%s","mysql_charset":"utf8"}}\n' \
            "$password" "$license" "$hash" \
            | docker exec -i -w /var/www/html/install "$web" php -f bin/installer.php -- -i -n -c
        docker exec "$web" sh -c 'rm -rf /var/www/html/install && chown -R www-data:www-data /var/www/html'
        echo "Admin: https://localhost:$port/admin/  user admin, password in .env (WHMCS_ADMIN_PASSWORD)"
        ;;
    down)
        docker rm -f "$web" "$db" >/dev/null 2>&1 || true
        ;;
    reset)
        docker rm -f "$web" "$db" >/dev/null 2>&1 || true
        docker volume rm "$db" >/dev/null 2>&1 || true
        docker network rm "$net" >/dev/null 2>&1 || true
        rm -rf "$store/whmcs"
        ;;
    *)
        usage
        exit 1
        ;;
esac
