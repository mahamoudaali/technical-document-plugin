#!/usr/bin/env bash
# Build a REAL WordPress test install.  make_site.sh <dir> <port> <db: sqlite|mariadb|mysql> <wp_version|latest> <theme> <cpt: document|post> [plugin_zip]
# DB credentials below are throw-away LOCAL test values for disposable servers started by the test harness.
set -euo pipefail
DIR=$1; PORT=$2; DB=$3; VER=$4; THEME=$5; CPT=$6; ZIP=${7:-}
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
SP=${SP:-/tmp/tdp-work}
rm -rf "$DIR"; mkdir -p "$DIR"; W="wp --path=$DIR --allow-root"
if [ "$VER" = latest ]; then $W core download --quiet; else $W core download --version=$VER --quiet; fi
case $DB in
  sqlite)
    mkdir -p $DIR/wp-content/plugins; [ -d "$SP/sqlite-database-integration" ] || { echo "need $SP/sqlite-database-integration"; exit 1; }
    cp -r $SP/sqlite-database-integration $DIR/wp-content/plugins/
    $W config create --dbname=wp --dbuser=x --dbpass=x --skip-check --quiet
    cp $DIR/wp-content/plugins/sqlite-database-integration/db.copy $DIR/wp-content/db.php
    sed -i "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$DIR/wp-content/plugins/sqlite-database-integration#; s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" $DIR/wp-content/db.php ;;
  mariadb) DBN=wp_ma_$(basename $DIR | tr -c 'a-zA-Z0-9\n' _ | cut -c1-40); $W config create --dbname=$DBN --dbuser=wp --dbpass=wp-test-local --dbhost=127.0.0.1:33061 --quiet; mariadb -S /var/lib/tdp-test-maria/run/m.sock -uroot -e "drop database if exists $DBN; create database $DBN character set utf8mb4" ;;
  mysql)   DBN=wp_my_$(basename $DIR | tr -c 'a-zA-Z0-9\n' _ | cut -c1-40); $W config create --dbname=$DBN --dbuser=wp --dbpass=wp-test-local --dbhost=127.0.0.1:33062 --quiet; docker exec tdp-mysql mysql -uroot -proot-test-local -e "drop database if exists $DBN; create database $DBN character set utf8mb4" 2>/dev/null ;;
esac
echo "define('WP_HOME', getenv('WP_URL') ?: 'http://127.0.0.1:$PORT'); define('WP_SITEURL', WP_HOME);" > $DIR/.urlline
$W config set WP_HOME "getenv('WP_URL') ?: 'http://127.0.0.1:$PORT'" --raw --quiet; $W config set WP_SITEURL "WP_HOME" --raw --quiet
# Concept: a compatibility test is only valid if the version under test STAYS the version under test. WordPress core
# auto-updates itself (on wp-admin/cron requests); on a "WP 6.2" site that silently turned the run into a WP 7.2 run.
$W config set AUTOMATIC_UPDATER_DISABLED true --raw --quiet; $W config set WP_AUTO_UPDATE_CORE false --raw --quiet
$W config set WP_DEBUG true --raw --quiet; $W config set WP_DEBUG_DISPLAY false --raw --quiet; $W config set WP_DEBUG_LOG "'$DIR/debug.log'" --raw --quiet
WP_URL=http://127.0.0.1:$PORT $W core install --url=http://127.0.0.1:$PORT --title="client compat" --admin_user=admin --admin_password="local-test-$RANDOM$RANDOM" --admin_email=t@example.invalid --skip-email --quiet
$W rewrite structure '/%postname%/' --quiet 2>/dev/null || true
case $THEME in
  twentytwentyfive) $W theme install twentytwentyfive --activate --quiet ;;
  classic) $W theme install twentytwentyone --activate --quiet ;;     # classic (non-block) theme
  gov-theme-standin) mkdir -p $DIR/wp-content/themes; cp -r $REPO/tests/wp-fixtures/themes/gov-theme-standin $DIR/wp-content/themes/; $W theme activate gov-theme-standin --quiet ;;
esac
if [ "$CPT" = document ]; then mkdir -p $DIR/wp-content/mu-plugins; cp $REPO/tests/wp-fixtures/mu-plugins/tdp-test-cpt.php $DIR/wp-content/mu-plugins/; fi
if [ -n "$ZIP" ]; then $W plugin install "$ZIP" --activate --quiet; else mkdir -p $DIR/wp-content/plugins; ln -s $REPO/technical-document-publisher $DIR/wp-content/plugins/technical-document-publisher; $W plugin activate technical-document-publisher --quiet; fi
[ "$CPT" = post ] && $W eval 'update_option("tdpub_settings", array_merge((array)get_option("tdpub_settings"), array("cpt"=>"post")));' 
echo "site ready: $DIR ($DB, WP $($W core version), theme $THEME, cpt $CPT, PHP $(php -r 'echo PHP_VERSION;'))"
