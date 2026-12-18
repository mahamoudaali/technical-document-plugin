#!/usr/bin/env bash
# Real-container verification of the converter image (KI-1). Requires a running Docker daemon + the built image.
# usage: tests/docker/docker_smoke.sh [image]   (build first: see converter/Dockerfile header)
set -u
IMG=${1:-tdp-convert:rc2}; HERE=$(cd "$(dirname "$0")" && pwd); PDF=$HERE/../fixtures/pdf/guidelines_en.pdf
SECRET=ts-$(python3 -c "import secrets;print(secrets.token_hex(16))"); PORT=${PORT:-18765}; NAME=tdp-smoke
pass=0; fail=0; ok(){ echo "PASS  $1"; pass=$((pass+1)); }; ko(){ echo "FAIL  $1 -- $2"; fail=$((fail+1)); }
chk(){ if [ "$2" = "$3" ]; then ok "$1"; else ko "$1" "expected [$3] got [$2]"; fi; }
docker rm -f $NAME >/dev/null 2>&1
RUN="docker run -d --name $NAME --read-only --tmpfs /tmp:size=1g --cap-drop ALL --security-opt no-new-privileges --memory 6g --cpus 2 --pids-limit 256"
# D1 fail closed without a secret
out=$(docker run --rm $IMG 2>&1 | tail -1); echo "$out" | grep -q "must be set" && ok "D1 refuses to start without a secret" || ko D1 "$out"
# D2 refuses a short secret
out=$(docker run --rm -e TDP_CONVERTER_SECRET=short $IMG 2>&1 | tail -1); echo "$out" | grep -q "must be set" && ok "D2 refuses a short secret" || ko D2 "$out"
$RUN -p 127.0.0.1:$PORT:8765 -e TDP_CONVERTER_SECRET=$SECRET $IMG >/dev/null
for i in $(seq 1 30); do [ "$(docker inspect -f '{{.State.Health.Status}}' $NAME 2>/dev/null)" = healthy ] && break; sleep 2; done
chk "D3 container becomes healthy (HEALTHCHECK)" "$(docker inspect -f '{{.State.Health.Status}}' $NAME)" healthy
h=$(curl -s http://127.0.0.1:$PORT/v1/health); echo "$h" | grep -q '"docling": "' && ok "D4 /v1/health reports Docling" || ko D4 "$h"
echo "$h" | grep -qiE 'secret|token' && ko "D4b health leaks no secret material" "$h" || ok "D4b health leaks no secret material"
r=$(python3 $HERE/sign_post.py http://127.0.0.1:$PORT $SECRET $PDF /tmp/tdp-smoke.zip); chk "D5 signed conversion returns 200 zip" "$(echo $r | python3 -c 'import json,sys;d=json.load(sys.stdin);print(d["http"],d.get("type"))')" "200 application/zip"
chk "D5b zip contains ir.json" "$(unzip -l /tmp/tdp-smoke.zip | grep -c ir.json)" 1
r=$(python3 $HERE/sign_post.py http://127.0.0.1:$PORT $SECRET $PDF --bad); chk "D6 bad signature -> 401" "$(echo $r | python3 -c 'import json,sys;print(json.load(sys.stdin)["http"])')" 401
r=$(python3 $HERE/sign_post.py http://127.0.0.1:$PORT $SECRET $PDF --ts -4000); chk "D7 expired timestamp -> 401" "$(echo $r | python3 -c 'import json,sys;print(json.load(sys.stdin)["http"])')" 401
AT=$(date +%s); r1=$(python3 $HERE/sign_post.py http://127.0.0.1:$PORT $SECRET $PDF --nonce abcdef0123456789 --at $AT); r2=$(python3 $HERE/sign_post.py http://127.0.0.1:$PORT $SECRET $PDF --nonce abcdef0123456789 --at $AT)
chk "D8 replay: first 200, identical replay 401" "$(echo $r1 | python3 -c 'import json,sys;print(json.load(sys.stdin)["http"])') $(echo $r2 | python3 -c 'import json,sys;print(json.load(sys.stdin)["http"])')" "200 401"
r=$(python3 $HERE/sign_post.py http://127.0.0.1:$PORT $SECRET $PDF --legacy); chk "D9 RC1-style (no nonce) signature still accepted once" "$(echo $r | python3 -c 'import json,sys;print(json.load(sys.stdin)["http"])')" 200
# D10 hardening visible from outside
chk "D10 read-only rootfs" "$(docker inspect -f '{{.HostConfig.ReadonlyRootfs}}' $NAME)" true
chk "D11 non-root user" "$(docker exec $NAME id -u)" 10001
chk "D12 memory limit applied (6g)" "$(docker inspect -f '{{.HostConfig.Memory}}' $NAME)" 6442450944
chk "D13 pids limit applied" "$(docker inspect -f '{{.HostConfig.PidsLimit}}' $NAME)" 256
chk "D14 no capabilities" "$(docker exec $NAME grep CapEff /proc/1/status | awk '{print $2}')" 0000000000000000
docker exec $NAME sh -c 'touch /srv/converter/x 2>/dev/null' && ko "D15 code dir not writable" "wrote" || ok "D15 code dir not writable"
# D16 graceful shutdown with an in-flight conversion: it must complete, and stop must be well under SIGKILL
(python3 $HERE/sign_post.py http://127.0.0.1:$PORT $SECRET $HERE/../fixtures/pdf/guidelines_en_long.pdf /tmp/tdp-smoke-long.zip --engine docling > /tmp/tdp-smoke-inflight.txt) &
BG=$!; sleep 4; s=$(date +%s); docker stop -t 130 $NAME >/dev/null; e=$(date +%s); wait $BG
chk "D16 in-flight conversion completed during SIGTERM drain" "$(python3 -c 'import json;print(json.load(open("/tmp/tdp-smoke-inflight.txt"))["http"])')" 200
chk "D17 clean exit code 0 (not 137)" "$(docker inspect -f '{{.State.ExitCode}}' $NAME)" 0
echo "     (stop took $((e-s))s)"
docker rm -f $NAME >/dev/null
# D18 OFFLINE: no network at all, models must come from the image
docker run -d --name $NAME --network none --read-only --tmpfs /tmp:size=1g --cap-drop ALL --security-opt no-new-privileges --memory 6g -e TDP_CONVERTER_SECRET=$SECRET $IMG >/dev/null
for i in $(seq 1 30); do [ "$(docker inspect -f '{{.State.Health.Status}}' $NAME 2>/dev/null)" = healthy ] && break; sleep 2; done
chk "D18 healthy with --network none" "$(docker inspect -f '{{.State.Health.Status}}' $NAME)" healthy
docker exec -i $NAME sh -c "cat > /tmp/sign_post.py" < $HERE/sign_post.py; docker exec -i $NAME sh -c "cat > /tmp/in.pdf" < $PDF   # docker cp cannot write to a read-only rootfs
r=$(docker exec $NAME python3 /tmp/sign_post.py http://127.0.0.1:8765 $SECRET /tmp/in.pdf /tmp/o.zip --engine docling); chk "D19 Docling conversion offline (--network none)" "$(echo $r | python3 -c 'import json,sys;print(json.load(sys.stdin)["http"])')" 200
docker exec $NAME python3 -c "import urllib.request;urllib.request.urlopen('https://huggingface.co',timeout=4)" >/dev/null 2>&1 && ko "D20 container really has no egress" "reached" || ok "D20 container really has no egress"
docker exec $NAME python3 -c "import zipfile,json;d=json.loads(zipfile.ZipFile('/tmp/o.zip').read('ir.json'));print(d['generator']['engine'],d['verification'].get('coverage'))" | grep -q "^docling 1.0" && ok "D21 offline IR produced by the Docling engine, coverage 1.0" || ko D21 "wrong engine/coverage"
# D22 memory limit actually enforced: a tiny cap makes the worker fail cleanly, container survives
docker rm -f $NAME >/dev/null
docker run -d --name $NAME --read-only --tmpfs /tmp:size=1g --memory 300m --memory-swap 300m --cap-drop ALL -p 127.0.0.1:$PORT:8765 -e TDP_CONVERTER_SECRET=$SECRET $IMG >/dev/null
sleep 8; r=$(python3 $HERE/sign_post.py http://127.0.0.1:$PORT $SECRET $PDF --engine docling); code=$(echo $r | python3 -c 'import json,sys;print(json.load(sys.stdin)["http"])')
[ "$code" != 200 ] && ok "D22 300 MB cap: Docling conversion refused/failed cleanly (http $code), not silently truncated" || ko D22 "converted under 300MB?"
sleep 1; chk "D23 server process survives the worker being killed" "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:$PORT/v1/health)" 200
docker rm -f $NAME >/dev/null
echo "docker smoke: $pass passed, $fail failed"; [ $fail -eq 0 ]
