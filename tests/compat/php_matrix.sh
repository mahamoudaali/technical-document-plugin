#!/usr/bin/env bash
# One real WordPress per PHP minor version (official wordpress:phpX-apache images, used as PHP+extension runtimes),
# talking to the host MariaDB and the real converter service over the SIGNED HTTP transport.
SP=${SP:-/tmp/tdp-work}; REPO=$(cd "$(dirname "$0")/../.." && pwd); IMGBASE=${IMGBASE:-mirror.gcr.io/library/wordpress}
SECRET=$(python3 -c "import secrets;print(secrets.token_hex(16))")
pkill -f "tdp_convert.server" 2>/dev/null; sleep 1
TDP_CONVERTER_SECRET=$SECRET TDP_PORT=18900 TDP_BIND=127.0.0.1 PYTHONPATH=$REPO/technical-document-publisher/converter nohup python3 -s -B -m tdp_convert.server > $SP/pm-conv.log 2>&1 &
CP=$!; sleep 3
for V in ${VERSIONS:-8.0 8.1 8.2 8.4}; do
  N=tdp-php$V; DB=wp_php${V/./}; PORT=$((8300+${V/./}))
  docker rm -f $N >/dev/null 2>&1
  mariadb -S /var/lib/tdp-test-maria/run/m.sock -uroot -e "drop database if exists $DB; create database $DB character set utf8mb4"
  docker run -d --name $N --network host -v /usr/local/bin/wp:/wp.phar:ro -v $REPO:/repo:ro --entrypoint sleep $IMGBASE:php$V-apache infinity >/dev/null
  X="docker exec -e WP_URL=http://127.0.0.1:$PORT $N"
  $X sh -c "rm -rf /work && mkdir -p /work && cp -r /usr/src/wordpress /work/wp && mkdir -p /work/wp/wp-content/mu-plugins && cp /repo/tests/wp-fixtures/mu-plugins/tdp-test-cpt.php /work/wp/wp-content/mu-plugins/ && cp -r /repo/technical-document-publisher /work/wp/wp-content/plugins/ && chmod -R a+rwX /work" 
  W="$X php -d memory_limit=1G /wp.phar --path=/work/wp --allow-root"
  $W config create --dbname=$DB --dbuser=wp --dbpass=wp-test-local --dbhost=127.0.0.1:33061 --quiet --skip-check 2>&1 | tail -1
  $W config set WP_HOME "getenv('WP_URL')" --raw --quiet; $W config set WP_SITEURL WP_HOME --raw --quiet; $W config set AUTOMATIC_UPDATER_DISABLED true --raw --quiet; $W config set WP_AUTO_UPDATE_CORE false --raw --quiet; $W config set WP_DEBUG true --raw --quiet; $W config set WP_DEBUG_DISPLAY false --raw --quiet; $W config set WP_DEBUG_LOG "'/work/debug.log'" --raw --quiet
  $W core install --url=http://127.0.0.1:$PORT --title=t --admin_user=admin --admin_password=local-$RANDOM$RANDOM --admin_email=t@example.invalid --skip-email --quiet 2>&1 | tail -1
  $W rewrite structure '/%postname%/' --quiet; $W plugin activate technical-document-publisher 2>&1 | tail -1
  docker exec -d -e WP_URL=http://127.0.0.1:$PORT -e PHP_CLI_SERVER_WORKERS=4 $N php -S 127.0.0.1:$PORT -t /work/wp; sleep 3
  $W option update tdpub_service_secret "$SECRET" >/dev/null
  PHPV=$($X php -r 'echo PHP_VERSION;'); WPV=$($W core version)
  out=$(docker exec -e WP_URL=http://127.0.0.1:$PORT -e TDP_TRANSPORT=http -e TDP_SERVICE_URL=http://127.0.0.1:18900/ -e TDP_ENGINE=native -e TDP_FIX=/repo/tests/fixtures/pdf $N php -d memory_limit=1G /wp.phar --path=/work/wp --allow-root eval-file /repo/tests/compat/smoke.php --user=admin 2>&1)
  echo "$out" > $SP/phpmatrix-$V.out
  WPV_END=$($W core version); echo "PHP $PHPV / WP $WPV (at end of run: $WPV_END) / MariaDB / HTTP transport: smoke $(echo "$out" | grep RESULT)  deprecations-in-log: $($X sh -c 'grep -ci "deprecated" /work/debug.log 2>/dev/null || echo 0')"
  echo "$out" | grep "^FAIL" | cut -c1-300
  docker rm -f $N >/dev/null 2>&1
done
kill $CP 2>/dev/null
