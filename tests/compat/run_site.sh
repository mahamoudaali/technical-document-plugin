#!/usr/bin/env bash
# run_site.sh <wp_dir> <port> [engine native|docling] -> runs the WP integration suites inside that site, over a php -S server
D=$1; PORT=$2; ENG=${3:-native}; SP=${SP:-/tmp/tdp-work}; REPO=$(cd "$(dirname "$0")/../.." && pwd)
export WP_URL=http://127.0.0.1:$PORT; [ "$ENG" = docling ] && export TDP_PY=$SP/venv-docling/bin/python TDP_ENGINE=docling
( cd $D && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:$PORT -t . >$D/php-s.log 2>&1 & echo $! > $D/php-s.pid ); sleep 2
W="wp --path=$D --allow-root"
$W plugin activate technical-document-publisher --quiet 2>/dev/null
# run.php / run_rc2.php assume the Documents CPT is "document" (and overwrite the settings); on a site whose target is the built-in "post" type they do not apply.
CPTSET=$($W option get tdpub_settings --format=json 2>/dev/null | python3 -c 'import sys,json;print(json.load(sys.stdin).get("cpt",""))' 2>/dev/null)
if [ "$CPTSET" = post ]; then
  out3=$(cd $REPO && TDP_CPT=post $W eval-file tests/security/run.php --user=admin 2>&1); echo "$out3" > $D/run3.out; kill $(cat $D/php-s.pid) 2>/dev/null
  echo "$(basename $D) [$ENG] run.php: N/A (suite assumes 'document' CPT; post-type covered by smoke+security+browser)  run_rc2.php: N/A  security: $(echo "$out3" | grep '^SECURITY')"; exit 0
fi
out1=$(cd $REPO && $W eval-file tests/wp/run.php --user=admin 2>&1); echo "$out1" > $D/run1.out
$W plugin activate technical-document-publisher --quiet 2>/dev/null
out2=$(cd $REPO && $W eval-file tests/wp/run_rc2.php --user=admin 2>&1); echo "$out2" > $D/run2.out
out3=$(cd $REPO && $W eval-file tests/security/run.php --user=admin 2>&1); echo "$out3" > $D/run3.out
kill $(cat $D/php-s.pid) 2>/dev/null
echo "$(basename $D) [$ENG] run.php: $(echo "$out1" | grep RESULT)  run_rc2.php: $(echo "$out2" | grep RESULT)  security: $(echo "$out3" | grep '^SECURITY')"

