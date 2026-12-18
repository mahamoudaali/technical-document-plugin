#!/usr/bin/env bash
# smoke_site.sh <wp_dir> <port> [engine]
D=$1; PORT=$2; ENG=${3:-native}; SP=${SP:-/tmp/tdp-work}; REPO=$(cd "$(dirname "$0")/../.." && pwd)
export WP_URL=http://127.0.0.1:$PORT; [ "$ENG" = docling ] && export TDP_PY=$SP/venv-docling/bin/python TDP_ENGINE=docling
( cd $D && php -S 127.0.0.1:$PORT -t . >$D/php-s.log 2>&1 & echo $! > $D/php-s.pid ); sleep 2
o=$(cd $REPO && wp --path=$D --allow-root eval-file tests/compat/smoke.php --user=admin 2>&1); echo "$o" > $D/smoke.out; kill $(cat $D/php-s.pid) 2>/dev/null
echo "$(basename $D) smoke: $(echo "$o" | grep RESULT)"; echo "$o" | grep "^FAIL"
