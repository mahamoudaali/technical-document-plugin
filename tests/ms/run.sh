#!/usr/bin/env bash
# Multisite isolation check against a real WordPress multisite (subdirectory). Needs: wp-cli, a multisite at $WPDIR served at $URL,
# the plugin ZIP, and the plugin activated per-site. Usage: WPDIR=... URL=http://127.0.0.1:8082 tests/ms/run.sh
set -u
PDF="$(cd "$(dirname "$0")/../fixtures/pdf" && pwd)/guidelines_en.pdf"; cd "$WPDIR"; pass=0; fail=0
ok(){ if [ "$2" = "1" ]; then pass=$((pass+1)); echo "PASS $1"; else fail=$((fail+1)); echo "FAIL $1"; fi; }
W(){ wp --allow-root "$@"; }
for s in "" /siteb /sitec; do W --url=$URL$s option update tdpub_settings '{"cpt":"post"}' --format=json >/dev/null 2>&1; done
A=$(W --url=$URL tdpub import "$PDF" --user=admin 2>&1 | grep -o 'Draft #[0-9]*' | tr -dc 0-9)
B=$(W --url=$URL/siteb tdpub import "$PDF" --user=admin 2>&1 | grep -o 'Draft #[0-9]*' | tr -dc 0-9)
ok "MS-1 identical PDF can be imported independently on two sites" $([ -n "$A" ] && [ -n "$B" ] && echo 1 || echo 0)
W --url=$URL/siteb tdpub import "$PDF" --user=admin 2>&1 | grep -q tdpub_duplicate; ok "MS-2 duplicate guard still works within a site" $([ $? = 0 ] && echo 1 || echo 0)
W --url=$URL/siteb tdpub publish "$B" --user=admin >/dev/null 2>&1
cnt(){ W --url=$URL$1 post list --post_status=any --post_type=post --meta_key=_tdpub_lifecycle --meta_value=$2 --format=count; }
ok "MS-3 publishing on site B makes B current" $([ "$(cnt /siteb current)" = 1 ] && echo 1 || echo 0)
ok "MS-4 site A unaffected (still draft, none current)" $([ "$(cnt '' current)" = 0 ] && [ "$(cnt '' draft)" = 1 ] && echo 1 || echo 0)
ok "MS-5 site C untouched" $([ "$(cnt /sitec current)" = 0 ] && [ "$(cnt /sitec draft)" = 0 ] && echo 1 || echo 0)
FS=$(W --url=$URL/siteb post meta get "$B" _tdpub_family_slug)
code(){ curl -s -o /dev/null -w "%{http_code}" "$URL$1"; }
ok "MS-6 family URL resolves only on the owning site" $([ "$(code /siteb/document-family/$FS/)" = 200 ] && [ "$(code /document-family/$FS/)" = 404 ] && [ "$(code /sitec/document-family/$FS/)" = 404 ] && echo 1 || echo 0)
ok "MS-7 each site has its own tables" $([ "$(W --url=$URL/siteb db query "SHOW TABLES LIKE '%_2_tdpub_jobs'" --skip-column-names | wc -l)" = 1 ] && echo 1 || echo 0)
echo "RESULT pass=$pass fail=$fail"
