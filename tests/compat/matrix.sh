#!/usr/bin/env bash
# Builds each combination as a REAL install and runs the suites. Output: one line per combination.
SP=${SP:-/tmp/tdp-work}; H=$(cd "$(dirname "$0")" && pwd); port=8110
while read -r id db ver theme cpt full; do
  [ -z "$id" ] && continue; port=$((port+1)); d=$SP/mx-$id
  echo "### $id db=$db wp=$ver theme=$theme cpt=$cpt"
  if ! $H/make_site.sh $d $port $db $ver $theme $cpt > $d.build.log 2>&1; then echo "BUILD-FAILED $id: $(tail -2 $d.build.log | tr '\n' ' ')"; continue; fi
  tail -1 $d.build.log
  $H/smoke_site.sh $d $port
  [ "$full" = full ] && $H/run_site.sh $d $port
done <<LIST
my-tt25-doc  mysql   latest twentytwentyfive document full
ma-62-govtheme  mariadb 6.2    gov-theme-standin     document full
my-65-post   mysql   6.5    classic           post     smoke
ma-cls-post  mariadb latest classic           post     smoke
sq-tt25-post sqlite  latest twentytwentyfive post     smoke
LIST
