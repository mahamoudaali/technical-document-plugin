#!/usr/bin/env bash
# Final RC2 matrix: every combination is a REAL install made from the shipped ZIP (clean-ZIP install), with its OWN database, then:
# smoke (16) + RC1 regression (79) + RC2 (67) + security (33) over the web server, then the browser suite (responsive/a11y/isolation) over HTTP.
# Usage: final_matrix.sh <zip> ; output: one line per step, summary at the end.
SP=${SP:-/tmp/tdp-work}; H=$(cd "$(dirname "$0")" && pwd); ZIP=$1; port=8120
while read -r id db ver theme cpt; do
  [ -z "$id" ] && continue; port=$((port+1)); d=$SP/fm-$id
  if [ -n "$ONLY" ] && ! echo " $ONLY " | grep -q " $id "; then continue; fi   # ONLY="id id" re-runs a subset (port numbers stay stable)
  echo "### $id db=$db wp=$ver theme=$theme cpt=$cpt port=$port"
  if ! $H/make_site.sh $d $port $db $ver $theme $cpt $ZIP > $d.build.log 2>&1; then echo "BUILD-FAILED $id: $(tail -2 $d.build.log | tr '\n' ' ')"; continue; fi
  tail -1 $d.build.log | cut -c1-200
  echo "zip-installed plugin version: $(wp --path=$d --allow-root plugin get technical-document-publisher --field=version 2>/dev/null); symlink? $( [ -L $d/wp-content/plugins/technical-document-publisher ] && echo YES-BAD || echo no)"
  $H/smoke_site.sh $d $port
  $H/run_site.sh $d $port
  wp --path=$d --allow-root user update admin --user_pass=throwaway-e2e-123 >/dev/null 2>&1
  ( cd $d && TDP_CPT=$([ $cpt = post ] && echo post || echo document) TDP_CORPUS=$SP/corpus wp --allow-root eval-file $H/../e2e/seed.php --user=admin 2>/dev/null | tail -1 > $SP/seed-$id.json )
  ( cd $d && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:$port -t . >$d/php-s2.log 2>&1 & echo $! > $d/php-s2.pid ); sleep 2
  ( cd $H/../e2e && BASE=http://127.0.0.1:$port SEED=$SP/seed-$id.json OUT=$SP/screens-fm-$id CSS=$H/../../technical-document-publisher/assets/css/frontend.css timeout 1200 node rc2.js > $SP/rc2-fm-$id.log 2>&1; echo "$id browser: $(grep -E '^RC2-BROWSER' $SP/rc2-fm-$id.log || tail -1 $SP/rc2-fm-$id.log)" )
  ( cd $H/../e2e && BASE=http://127.0.0.1:$port ADMIN_PASS=throwaway-e2e-123 timeout 600 node admin_a11y.js > $SP/a11y-fm-$id.log 2>&1; echo "$id admin-a11y: $(grep -E '^ADMIN-A11Y' $SP/a11y-fm-$id.log || tail -1 $SP/a11y-fm-$id.log)" )
  echo "$id WP version at END of run: $(wp --path=$d --allow-root core version 2>/dev/null) (must equal the version at build)"
  kill $(cat $d/php-s2.pid) 2>/dev/null
done <<LIST
ma-tt25-doc  mariadb latest twentytwentyfive document
my-tt25-doc  mysql   latest twentytwentyfive document
ma-62-govtheme  mariadb 6.2    gov-theme-standin     document
my-65-post   mysql   6.5    classic           post
ma-cls-post  mariadb latest classic           post
sq-tt25-post sqlite  latest twentytwentyfive post
LIST
echo FINAL-MATRIX-DONE
