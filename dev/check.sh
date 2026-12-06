#!/bin/sh
# Lints every PHP file and runs the tests on each supported PHP version, in
# Docker, so no local PHP is needed.
set -eu
cd "$(dirname "$0")/.."

docker run --rm -v "$PWD:/app" -w /app composer:2 \
    composer install --no-interaction --no-progress --quiet

for version in ${PHP_VERSIONS:-8.2 8.4}; do
    echo "== PHP $version"
    docker run --rm -v "$PWD:/app:ro" -w /app "php:$version-cli" sh -c '
        set -e
        find modules tests -name "*.php" -print0 | xargs -0 -n1 php -l > /dev/null
        php vendor/bin/phpunit --do-not-cache-result
    '
done
