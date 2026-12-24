#!/usr/bin/env bash
# A throw-away WordPress test site for tests/e2e/browser-pdf.cjs and tests/wp/run_browser.php.
# usage: DB_HOST=127.0.0.1 DB_USER=root DB_PASS=… ADMIN_PASS=… tests/e2e/site.sh <new directory> <port>      (needs wp-cli and MySQL)
set -euo pipefail
dir=$1; port=$2; repo=$(cd "$(dirname "$0")/../.." && pwd)
[ ! -e "$dir" ] || { echo "$dir exists already" >&2; exit 1; }
mkdir -p "$dir/wp-content/mu-plugins"
wp() { command wp --path="$dir" --allow-root "$@"; }
wp core download --version="${WP_VERSION:-latest}" --quiet
wp config create --dbname="tdp_$port" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --skip-check --quiet
wp db create
wp core install --url="http://127.0.0.1:$port" --title=Test --admin_user=admin --admin_password="$ADMIN_PASS" --admin_email=admin@example.test --skip-email
wp rewrite structure '/%postname%/' --quiet
python3 - "$repo" "$dir" <<'PY'
import json, sys
repo, site = sys.argv[1:]
step = json.load(open(repo + '/blueprint.json'))['steps'][0]  # the same stand-in for the Documents post type as in Playground
open(site + '/wp-content/mu-plugins/tdp-test-cpt.php', 'w').write(step['data'])
PY
ln -s "$repo/technical-document-publisher" "$dir/wp-content/plugins/technical-document-publisher"
wp plugin activate technical-document-publisher
wp eval 'update_option( TechDocPublisher\Settings::OPT, array( "pdf_engine" => "browser", "max_upload_mb" => 50 ) );'
