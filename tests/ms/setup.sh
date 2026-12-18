#!/usr/bin/env bash
# Builds a throw-away multisite from an existing WP source dir ($SRC, e.g. the SQLite test site) into $WPDIR and installs the ZIP per site.
set -eu
: "${SRC:?}" "${WPDIR:?}" "${URL:=http://127.0.0.1:8082}"
rm -rf "$WPDIR"; mkdir -p "$WPDIR"; cp -a "$SRC"/. "$WPDIR"/; cd "$WPDIR"
rm -rf wp-content/database wp-content/uploads wp-content/debug.log wp-content/mu-plugins/tdp-test-cpt.php; find wp-content -type l -delete
export WP_URL=$URL
wp --allow-root core multisite-install --url="$URL" --title=Net --admin_user=admin --admin_password=admin-pass-123 --admin_email=a@example.test --skip-email --skip-config >/dev/null
HOSTPORT=${URL#http://}
python3 - "$HOSTPORT" <<'PY'
import sys; p='wp-config.php'; s=open(p).read()
s=s.replace("define('FS_METHOD','direct');","define('FS_METHOD','direct');\ndefine('WP_ALLOW_MULTISITE',true);define('MULTISITE',true);define('SUBDOMAIN_INSTALL',false);define('DOMAIN_CURRENT_SITE','%s');define('PATH_CURRENT_SITE','/');define('SITE_ID_CURRENT_SITE',1);define('BLOG_ID_CURRENT_SITE',1);"%sys.argv[1]); open(p,'w').write(s)
PY
wp --allow-root site create --slug=siteb --title=B --email=a@example.test >/dev/null; wp --allow-root site create --slug=sitec --title=C --email=a@example.test >/dev/null
wp --allow-root plugin install "${ZIP:?}" >/dev/null
for s in "" /siteb /sitec; do wp --allow-root --url="$URL$s" plugin activate technical-document-publisher >/dev/null; done
echo "multisite ready at $URL"
