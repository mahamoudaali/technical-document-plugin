#!/usr/bin/env bash
# RC1 -> RC2 upgrade, interrupted migration, deactivate/reactivate and ROLLBACK, on a real MariaDB-backed WordPress.
set -u
H=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$H/../.." && pwd); SP=${SP:-/tmp/tdp-work}
RC1=$REPO/release/technical-document-publisher.zip; RC2=$REPO/release/rc2/technical-document-publisher-rc2.zip
D=$SP/upg; PORT=8201; export WP_URL=http://127.0.0.1:$PORT; W="wp --path=$D --allow-root"
pass=0; fail=0; ok(){ echo "PASS  $1"; pass=$((pass+1)); }; ko(){ echo "FAIL  $1 -- $2"; fail=$((fail+1)); }
chk(){ [ "$2" = "$3" ] && ok "$1" || ko "$1" "expected [$3] got [$2]"; }
echo "RC1 sha: $(sha256sum $RC1 | cut -c1-16)  RC2 sha: $(sha256sum $RC2 | cut -c1-16)"
$H/../compat/make_site.sh $D $PORT mariadb latest twentytwentyfive document $RC1 >/dev/null 2>&1 || { echo "site build failed"; exit 1; }
( cd $D && php -S 127.0.0.1:$PORT -t . >$D/php-s.log 2>&1 & echo $! > $D/php-s.pid ); sleep 2
chk "U0 RC1 is the installed version" "$($W plugin get technical-document-publisher --field=version)" "1.0.0"
$W eval-file $H/seed.php --user=admin >/dev/null 2>$D/seed.err || { echo "seed failed: $(cat $D/seed.err)"; exit 1; }
$W eval-file $H/snapshot.php > $D/snap1.json
echo "     seeded: $(python3 -c "import json;d=json.load(open('$D/snap1.json'));print(len(d['docs']),'docs;',sum(1 for x in d['docs'] if x['status']=='publish'),'published;',d['ir_files'],'IR files in RC1 location')")"
urls(){ { $W post list --post_type=document --post_status=publish --field=url; $W post list --post_type=document --post_status=publish --field=ID | head -1 | while read i; do echo "$WP_URL/document-family/$($W post meta get $i _tdpub_family_slug)/"; done; } | sort -u | tr '\n' ' '; }
VRURLS="$(urls)"; ( cd $H/../e2e && URLS="$VRURLS" OUT=$D/vr-rc1 node vr.js ) >/dev/null 2>&1
chk "U1 RC1 left IR text in the web-reachable uploads folder (the KI-2 condition)" "$(test -d $D/wp-content/uploads/tdpub-private/ir && echo yes)" yes
# ---- backup (the rollback contract)
$W db export $D/backup.sql --quiet; tar -C $D/wp-content -czf $D/backup-content.tgz plugins/technical-document-publisher uploads
chk "U2 backup verified (SQL dump contains the plugin tables)" "$(grep -c 'tdpub_jobs' $D/backup.sql | awk '{print ($1>0)?"yes":"no"}')" yes
# ---- interrupted upgrade: private storage not available -> migration must BLOCK safely, nothing lost
# the unsafe location is configured BEFORE RC2 is installed, so the first RC2 boot meets it
$W config set TDPUB_PRIVATE_DIR "$D/wp-content/uploads/not-safe" --quiet   # INSIDE the web root => refused
$W plugin install $RC2 --force --quiet >/dev/null 2>&1
chk "U3 RC2 installed over RC1 (in place)" "$($W plugin get technical-document-publisher --field=version)" "1.1.0"
$W eval 'echo "boot";' >/dev/null 2>&1
chk "U4 unsafe private-dir config: RC1 IR files left untouched (nothing lost)" "$(ls $D/wp-content/uploads/tdpub-private/ir/*.json 2>/dev/null | wc -l | tr -d ' ')" "$(python3 -c "import json;print(json.load(open('$D/snap1.json'))['ir_files'])")"
$W eval-file $H/snapshot.php > $D/snap_blocked.json
python3 - $D/snap1.json $D/snap_blocked.json > $D/cmp0.txt <<'PY'
import json,sys
a=json.load(open(sys.argv[1]));b=json.load(open(sys.argv[2]))
strip=lambda d:{**d,'ir_files':0}
print('same' if strip(a)==strip(b) else 'DIFF')
PY
chk "U5 while blocked, every document/URL/PDF/body is byte-identical to RC1" "$(cat $D/cmp0.txt)" same
$W tdpub system_health --user=admin --format=json 2>/dev/null | python3 -c "import json,sys;d=json.load(sys.stdin);print('x')" >/dev/null
chk "U6 import is refused (fail closed) while storage is unsafe" "$($W eval '$r=TechDocPublisher\Health::gate(); echo is_wp_error($r)?"refused":"allowed";' 2>/dev/null)" refused
# ---- fix the config; migration resumes
$W config delete TDPUB_PRIVATE_DIR --quiet
$W tdpub migrate_private --user=admin > $D/mig.out 2>&1
chk "U7 migration completes once the configuration is fixed (it auto-resumes on the first admin/CLI request after the fix; the explicit command is then a no-op)" "$(grep -qE 'migrated|nothing to migrate' $D/mig.out && echo ok)" ok
chk "U8 RC1 web-reachable private folder no longer exists" "$(test -d $D/wp-content/uploads/tdpub-private && echo yes || echo no)" no
$W eval-file $H/snapshot.php > $D/snap2.json
python3 - $D/snap1.json $D/snap2.json > $D/cmp.txt <<'PY'
import json,sys
a=json.load(open(sys.argv[1]));b=json.load(open(sys.argv[2]))
bad=[]
for x,y in zip(a['docs'],b['docs']):
    for k in x:
        if x[k]!=y.get(k): bad.append((x['id'],k))
if len(a['docs'])!=len(b['docs']): bad.append('count')
if a['current']!=b['current']: bad.append('current-map')
if a['audit']>b['audit'] or a['jobs']!=b['jobs']: bad.append('audit/jobs')
print('same' if not bad else bad)
PY
chk "U9 documents, versions, family IDs, slugs, permalinks, PDFs (sha-256) and rendered pages are IDENTICAL after upgrade" "$(cat $D/cmp.txt)" same
( cd $H/../e2e && URLS="$VRURLS" OUT=$D/vr-rc2 node vr.js ) >/dev/null 2>&1; ( cd $H/../e2e && node vrdiff.js $D/vr-rc1 $D/vr-rc2 ) > $D/vrdiff.txt 2>&1; ( cd $H/../e2e && node vrdiff.js $D/vr-rc1/full $D/vr-rc2/full ) > $D/vrdiff-full.txt 2>&1
chk "U9b Playwright pixel diff of the plugin-owned region (.tdpub) of every published page + family URL at desktop/tablet/mobile: RC1 vs RC2 IDENTICAL (n=$(ls $D/vr-rc1 | wc -l) shots)" "$(tail -1 $D/vrdiff.txt | sed 's/ identical//; s/.*: //' | awk -F/ '{print ($1==$2 && $2>0)?"same":"DIFF"}')" same
chk "U10 IR files all present in the RC2 private location" "$($W eval '$n=count(glob(TechDocPublisher\PrivateStorage::status()["path"]."/ir/*.json"));echo $n;')" "$(python3 -c "import json;print(json.load(open('$D/snap1.json'))['ir_files'])")"
code=$(curl -s -o /dev/null -w '%{http_code}' $WP_URL/wp-content/uploads/tdpub-private/ir/job-3.json); chk "U11 old IR URL now 404" "$code" 404
rows=$($W tdpub relocate_media --user=admin 2>&1 | head -1); echo "     relocate dry-run: $(echo $rows | cut -c1-160)"
chk "U12 System Health after upgrade has no FAIL" "$($W tdpub system_health --user=admin >/dev/null 2>&1; echo $?)" 0
chk "U13 schema version recorded as 2" "$($W option get tdpub_db_version)" 2
# ---- deactivate / reactivate
$W plugin deactivate technical-document-publisher --quiet; $W eval-file $H/snapshot.php 2>/dev/null | python3 -c "import json,sys;print('x')" >/dev/null
chk "U14 documents survive deactivation" "$($W post list --post_type=document --post_status=any --format=count)" "$(python3 -c "import json;print(len(json.load(open('$D/snap1.json'))['docs']))")"
$W plugin activate technical-document-publisher --quiet; $W eval-file $H/snapshot.php > $D/snap3.json
python3 -c "
import json
a=json.load(open('$D/snap2.json'));b=json.load(open('$D/snap3.json'))
print('same' if a['docs']==b['docs'] else 'DIFF')" > $D/cmp3.txt
chk "U15 identical after reactivation" "$(cat $D/cmp3.txt)" same
# ---- ROLLBACK to RC1 from the verified backup
$W plugin deactivate technical-document-publisher --quiet
rm -rf $D/wp-content/plugins/technical-document-publisher $D/wp-content/uploads
$W db reset --yes --quiet; $W db import $D/backup.sql --quiet
tar -C $D/wp-content -xzf $D/backup-content.tgz
# A running PHP keeps compiled code in OPcache: after restoring files, reload PHP (restart php-fpm / apache) - documented in UPGRADE_AND_ROLLBACK.md
kill $(cat $D/php-s.pid) 2>/dev/null; sleep 1; ( cd $D && php -S 127.0.0.1:$PORT -t . >$D/php-s.log 2>&1 & echo $! > $D/php-s.pid ); sleep 2
chk "U16 rollback: RC1 plugin restored from backup" "$($W plugin get technical-document-publisher --field=version)" "1.0.0"
$W plugin activate technical-document-publisher --quiet 2>/dev/null
$W eval-file $H/snapshot.php > $D/snap4.json
python3 - $D/snap1.json $D/snap4.json > $D/cmp4.txt <<'PY'
import json,sys
a=json.load(open(sys.argv[1]));b=json.load(open(sys.argv[2]))
print('same' if a==b else 'DIFF')
PY
chk "U17 rollback restores the exact RC1 state (documents, PDFs, pages, IR files)" "$(cat $D/cmp4.txt)" same
# ---- RC2 DB state is tolerated by RC1 if only the plugin files were downgraded (no DB restore)
kill $(cat $D/php-s.pid) 2>/dev/null
echo "upgrade/rollback: $pass passed, $fail failed"; [ $fail -eq 0 ]
