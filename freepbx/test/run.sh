#!/bin/bash
# Installs MyPhone module on a real FreePBX & checks it with test phones and a fake Apple server.
# Only for a temporary PBX (see .github/workflows/freepbx.yml): it creates extensions 201, 202 and a ring group.
cd "$(dirname "$0")" || exit 1
FAILED=0; W=/tmp/myphone-test; rm -rf $W; mkdir -p $W; chmod 755 $W
A() { asterisk -rx "$1"; }
ok() { if [ "$1" = 0 ]; then echo "PASS  $2"; else echo "FAIL  $2"; FAILED=1; fi; }
has() { grep -qE "$1" "$2"; ok $? "$3"; }
echo "=== Versions"; fwconsole -V; A 'core show version'; php -v | head -1

echo "=== Installation, same commands as README-TR.md"
cp -r ../module/myphone /var/www/html/admin/modules/ && fwconsole chown > /dev/null
fwconsole ma install myphone; ok $? "module installed"
fwconsole ma list | grep -i myphone
cat > $W/setup.php <<'P'
<?php
$bootstrap_settings = ['freepbx_auth' => false]; require '/etc/freepbx.conf';
$f = FreePBX::Create();
foreach (['201' => ['Ayşe Yılmaz', 'Otel', 'Resepsiyon'], '202' => ['Mehmet Şahin', 'Casino', 'Kasa']] as $e => $d) {
	$e = (string)$e;
	$r = $f->Core->processQuickCreate('pjsip', $e, ['name' => $d[0], 'secret' => "pw$e", 'max_contacts' => 2, 'remove_existing' => 'yes', 'outboundcid' => '', 'vm' => 'no', 'um' => 'no']);
	echo "$e ", json_encode($r), "\n";
	$u = $f->Userman->addUser("user$e", bin2hex(random_bytes(8)), $e, '', ['displayname' => $d[0], 'company' => $d[1], 'department' => $d[2]]);
	echo 'user ', json_encode($u), "\n";
}
if (function_exists('ringgroups_add') || is_file('/var/www/html/admin/modules/ringgroups/functions.inc.php')) {
	require_once '/var/www/html/admin/modules/ringgroups/functions.inc.php';
	try { var_dump(ringgroups_add('600', 'ringall', '20', '201', 'app-blackhole,hangup,1', 'Test')); } catch (Throwable $e) { echo 'ring group: ', $e->getMessage(), "\n"; }
}
P
php $W/setup.php
fwconsole setting DIALPARTIESDIALPLAN 1
fwconsole reload; ok $? "fwconsole reload"
A 'dialplan show myphone-wake' > $W/dp; has 'myphone-push.php' $W/dp "dialplan has myphone-wake"
A 'dialplan show dstring@macro-dial-one' > $W/dp; has 'myphone-destination' $W/dp "dialplan of extensions is modified"
A 'dialplan show internal@dialparties-getdialstring' > $W/dp; has 'myphone-destination' $W/dp "dialplan of ring groups is modified"
ls -la /var/lib/asterisk/agi-bin/myphone-push.php; ok $? "AGI script is in place"

echo "=== Web pages"
web() { # page, message to sign (T is the time), more
  T=$(date +%s); M=${2//T/$T}; S=$(printf '%s' "$M" | openssl dgst -sha256 -hmac "${KEY:-pw201}" | sed 's/.* //'); shift 2
  curl -s -m 20 -w '\nHTTP %{http_code}\n' -H "X-MyPhone-Extension: 201" -H "X-MyPhone-Time: $T" -H "X-MyPhone-Signature: $S" "$@"
}
web - '201:T' http://127.0.0.1/myphone/directory.php > $W/dir; cat $W/dir
has 'HTTP 200' $W/dir "directory"; has '"company":"Casino","department":"Kasa"' $W/dir "companies & departments"
KEY=wrong web - '201:T' http://127.0.0.1/myphone/directory.php > $W/x; has 'HTTP 401' $W/x "directory refuses a wrong password"
TOK=$(printf 'ab%.0s' $(seq 32))
web - "push:201:T:prod:$TOK" -d "environment=prod&token=$TOK" http://127.0.0.1/myphone/push-token.php > $W/x; cat $W/x; has 'HTTP 200' $W/x "phone is remembered"
A 'database show MYPHONE' | tee $W/x; has "prod:$TOK" $W/x "phone is in the database"

echo "=== Calls"
openssl ecparam -name prime256v1 -genkey -noout | openssl pkcs8 -topk8 -nocrypt > /etc/asterisk/myphone-key.p8
printf 'team_id=TEAM123456\nkey_id=KEY1234567\nkey_file=/etc/asterisk/myphone-key.p8\nserver=http://127.0.0.1:5998\n' > /etc/asterisk/myphone.ini
chown asterisk:asterisk /etc/asterisk/myphone.ini /etc/asterisk/myphone-key.p8; chmod 600 /etc/asterisk/myphone.ini /etc/asterisk/myphone-key.p8
node fake-apple.js /etc/asterisk/myphone-key.p8 > $W/apple 2>&1 & NP=$!
A 'pjsip show transports' | head -12; export PBX_PORT=$(A 'pjsip show transports' | grep -oE '0\.0\.0\.0:[0-9]+' | head -1 | cut -d: -f2); echo "port $PBX_PORT"
phone() { timeout "$1" python3 -u phone.py "${@:2}" >> $W/log 2>&1 & }
scenario() { sleep 3; echo "--- $1"; : > $W/log; A 'channel request hangup all' > /dev/null; A 'database deltree registrar/contact' > /dev/null; A 'module reload res_pjsip.so' > /dev/null; sleep 3; }

scenario "iPhone app is closed"; phone 14 201 7001 asleep; sleep .5; phone 13 202 7002 call201; sleep 14; cat $W/log
has 'asleep PUSH' $W/log "Apple is asked to wake it up"; has 'asleep RINGS id= [0-9]' $W/log "then it rings"; has 'call201 CONNECTED' $W/log "and it is connected"
scenario "Desk phone & iPhone on the same extension"; phone 12 201 7011 desk; phone 12 201 7001 asleep 3; sleep 1; phone 10 202 7002 call201; sleep 12; cat $W/log
has 'desk RINGS' $W/log "desk phone rings"; has 'asleep RINGS id= [0-9]' $W/log "iPhone rings too"
scenario "Ring group"; phone 14 201 7001 asleep; sleep .5; phone 13 202 7002 call600; sleep 14; cat $W/log
has 'asleep RINGS id= [0-9]' $W/log "iPhone of a ring group rings"
if ! grep -q 'asleep RINGS id= [0-9]' $W/log; then # How FreePBX handled that call
  C=$(grep -oE '\[C-[0-9a-f]+\]' /var/log/asterisk/full | tail -1); grep -F "$C" /var/log/asterisk/full | sed -E 's/^\[[^]]*\] [A-Z]+\[[0-9]+\]\[C-[0-9a-f]+\] //; s/ in new stack//' | grep -v 'CLEARHASH' | cut -c1-230 | tail -330
  A 'dialplan show 600@ext-group' | cut -c1-200
fi
A 'database del MYPHONE 201' > /dev/null
scenario "Extension without iPhone isn't changed"; phone 8 201 7011 desk; sleep 1; phone 7 202 7002 call201; sleep 8; cat $W/log
has 'desk RINGS' $W/log "desk phone rings"; ! grep -q PUSH $W/log; ok $? "Apple isn't used"
kill $NP; cat $W/apple; grep -E 'MyPhone|ERROR' /var/log/asterisk/full | tail -15 | cut -c1-220

echo "=== Removal"
fwconsole ma uninstall myphone > /dev/null; fwconsole reload > /dev/null; ok $? "reload without the module"
A 'dialplan show myphone-wake' 2>&1 | grep -q 'no existence\|There is no'; ok $? "dialplan is back to normal"
[ ! -e /var/www/html/myphone/directory.php ]; ok $? "web pages are removed"
exit $FAILED
