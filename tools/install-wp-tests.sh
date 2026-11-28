#!/usr/bin/env bash
# Keep the legacy password argument for stack-owned callers; prefer MYSQL_PWD.
set +x
set -euo pipefail
umask 077

if [[ $# -lt 3 ]]; then
    echo 'usage: install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version] [skip-database-creation]' >&2
    exit 1
fi

DB_NAME=$1
DB_USER=$2
export MYSQL_PWD=${MYSQL_PWD-${3}}
DB_HOST=${4:-localhost}
WP_VERSION=${5:-latest}
SKIP_DB_CREATE=${6:-false}
test_root=${TMPDIR:-/tmp}
test_root=${test_root%/}
WP_TESTS_DIR=${WP_TESTS_DIR:-$test_root/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR:-$test_root/wordpress}

download() {
    curl --fail --silent --show-error --location --retry 3 "$1" --output "$2"
}

mkdir -p "$test_root"
if [[ $WP_VERSION == latest ]]; then
    download https://api.wordpress.org/core/version-check/1.7/ "$test_root/wp-latest.json"
    WP_VERSION=$(php /dev/stdin "$test_root/wp-latest.json" <<'PHP'
<?php
        $json = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
        $version = $json["offers"][0]["version"] ?? "";
        if (!is_string($version) || !preg_match("/^\d+\.\d+(?:\.\d+)?$/", $version)) {
            fwrite(STDERR, "Cannot resolve latest WordPress version\n");
            exit(1);
        }
        echo $version;
PHP
    )
fi

if [[ $WP_VERSION == nightly || $WP_VERSION == trunk ]]; then
    WP_TESTS_TAG=trunk
elif [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]]; then
    if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+\.0$ ]]; then WP_VERSION=${WP_VERSION%.0}; fi
    WP_TESTS_TAG="tags/$WP_VERSION"
else
    echo 'Unsupported WordPress test version' >&2
    exit 1
fi

if [[ ! -f "$WP_CORE_DIR/wp-includes/version.php" ]]; then
    mkdir -p "$WP_CORE_DIR"
    if [[ $WP_TESTS_TAG == trunk ]]; then
        svn export --force --quiet https://core.svn.wordpress.org/trunk "$WP_CORE_DIR"
    else
        download "https://wordpress.org/wordpress-$WP_VERSION.tar.gz" "$test_root/wordpress.tar.gz"
        tar --strip-components=1 -xzf "$test_root/wordpress.tar.gz" -C "$WP_CORE_DIR"
    fi
fi

mkdir -p "$WP_TESTS_DIR"
for part in includes data; do
    if [[ ! -d "$WP_TESTS_DIR/$part" ]]; then
        svn export --quiet --ignore-externals "https://develop.svn.wordpress.org/$WP_TESTS_TAG/tests/phpunit/$part/" "$WP_TESTS_DIR/$part"
    fi
done

download "https://develop.svn.wordpress.org/$WP_TESTS_TAG/wp-tests-config-sample.php" "$WP_TESTS_DIR/wp-tests-config.php"
export FOLDSNAP_TEST_DB_NAME="$DB_NAME" FOLDSNAP_TEST_DB_USER="$DB_USER" FOLDSNAP_TEST_DB_HOST="$DB_HOST"
php /dev/stdin "$WP_TESTS_DIR/wp-tests-config.php" "$WP_CORE_DIR" <<'PHP'
<?php
    $path = $argv[1];
    $config = file_get_contents($path);
    if ($config === false) { exit(1); }
    foreach (["DB_NAME" => "FOLDSNAP_TEST_DB_NAME", "DB_USER" => "FOLDSNAP_TEST_DB_USER", "DB_PASSWORD" => "MYSQL_PWD", "DB_HOST" => "FOLDSNAP_TEST_DB_HOST"] as $constant => $variable) {
        $replacement = "define( " . var_export($constant, true) . ", " . var_export(getenv($variable), true) . " );";
        $config = preg_replace_callback("/define\\(\\s*\x27" . $constant . "\x27\\s*,[^\\n]*\\);/", static fn () => $replacement, $config);
        if ($config === null) { exit(1); }
    }
    $core = var_export(rtrim($argv[2], "/") . "/", true);
    $config = str_replace(["dirname( __FILE__ ) . \x27/src/\x27", "__DIR__ . \x27/src/\x27"], $core, $config);
    if (file_put_contents($path, $config) === false) { exit(1); }
PHP

if [[ $SKIP_DB_CREATE == true ]]; then exit 0; fi

db_options=(--user="$DB_USER")
db_hostname=${DB_HOST%%:*}
db_port_or_socket=${DB_HOST#*:}
if [[ $DB_HOST == *:* && $db_port_or_socket =~ ^[0-9]+$ ]]; then
    db_options+=(--host="$db_hostname" --port="$db_port_or_socket" --protocol=tcp)
elif [[ $DB_HOST == *:* ]]; then
    db_options+=(--socket="$db_port_or_socket")
else
    db_options+=(--host="$DB_HOST" --protocol=tcp)
fi

databases=$(mysql "${db_options[@]}" --batch --skip-column-names --execute='SHOW DATABASES')
if printf '%s\n' "$databases" | grep --fixed-strings --line-regexp --quiet -- "$DB_NAME"; then
    echo "Reinstalling will delete the existing test database ($DB_NAME)"
    read -r -p 'Proceed? [y/N]: ' delete_existing_db || delete_existing_db=n
    if [[ ${delete_existing_db,,} != y && ${delete_existing_db,,} != yes ]]; then
        echo 'Existing database preserved.'
        exit 0
    fi
    mysqladmin "${db_options[@]}" --force drop "$DB_NAME"
fi
mysqladmin "${db_options[@]}" create "$DB_NAME"
