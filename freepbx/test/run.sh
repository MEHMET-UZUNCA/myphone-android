#!/bin/bash
# Installs MyPhone module on a real FreePBX & checks it with test phones and a fake Apple server.
# Only for a temporary PBX (see .github/workflows/freepbx.yml): it creates extensions 201 to 203 and ring groups.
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
foreach (['201' => ['Ayşe Yılmaz', 'Otel', 'Resepsiyon'], '203' => ['Umut Çelik', 'Casino', 'Güvenlik'], '202' => ['Mehmet Şahin', 'Casino', 'Kasa']] as $e => $d) {
	$e = (string)$e;
	$r = $f->Core->processQuickCreate('pjsip', $e, ['name' => $d[0], 'secret' => "pw$e", 'max_contacts' => 2, 'remove_existing' => 'yes', 'outboundcid' => '', 'vm' => 'no', 'um' => 'no']);
	echo "$e ", json_encode($r), "\n";
	$u = $f->Userman->addUser("user$e", bin2hex(random_bytes(8)), $e, '', ['displayname' => $d[0], 'company' => $d[1], 'department' => $d[2]]);
	echo 'user ', json_encode($u), "\n";
}
if (function_exists('ringgroups_add') || is_file('/var/www/html/admin/modules/ringgroups/functions.inc.php')) {
	require_once '/var/www/html/admin/modules/ringgroups/functions.inc.php';
	try {
		ringgroups_add('600', 'ringall', '20', '201', 'app-blackhole,hangup,1', 'All');
		ringgroups_add('601', 'hunt', '20', '201', 'app-blackhole,hangup,1', 'Hunt');
		ringgroups_add('602', 'ringall', '20', '201', 'app-blackhole,hangup,1', 'Confirmed', '', '0', '', 'CHECKED');
		ringgroups_add('603', 'ringall', '20', '201-203', 'app-blackhole,hangup,1', 'Several');
	} catch (Throwable $e) { echo 'ring group: ', $e->getMessage(), "\n"; }
}
P
php $W/setup.php
fwconsole reload; ok $? "fwconsole reload"
A 'dialplan show myphone-wake' > $W/dp; has 'myphone-push.php' $W/dp "dialplan has myphone-wake"
A 'dialplan show dstring@macro-dial-one' > $W/dp; has 'myphone-destination' $W/dp "dialplan of extensions is modified"
A 'dialplan show s@macro-dial' > $W/dp; has 'myphone-dialparties.php' $W/dp "dialplan of ring groups is modified"
A 'dialplan show _LC-.@ext-local-confirm' > $W/dp; has 'myphone-destination' $W/dp "dialplan of confirmed calls is modified"
ls -la /var/lib/asterisk/agi-bin/myphone-*.php; [ -x /var/lib/asterisk/agi-bin/myphone-push.php ] && [ -x /var/lib/asterisk/agi-bin/myphone-dialparties.php ]; ok $? "AGI scripts are in place"

echo "=== Web pages"
web() { # page, message to sign (T is the time), more
  T=$(date +%s); M=${2//T/$T}; S=$(printf '%s' "$M" | openssl dgst -sha256 -hmac "${KEY:-pw201}" | sed 's/.* //'); shift 2
  curl -s -m 20 -w '\nHTTP %{http_code}\n' -H "X-MyPhone-Extension: 201" -H "X-MyPhone-Time: $T" -H "X-MyPhone-Signature: $S" "$@"
}
web - '201:T' http://127.0.0.1/myphone/directory.php > $W/dir; cat $W/dir
has 'HTTP 200' $W/dir "directory"; has '"company":"Casino","department":"Kasa"' $W/dir "companies & departments"
KEY=wrong web - '201:T' http://127.0.0.1/myphone/directory.php > $W/x; has 'HTTP 401' $W/x "directory refuses a wrong password"
bash active-directory.sh $W; AD=$?
if [ $AD = 0 ]; then
  web - '201:T' http://127.0.0.1/myphone/directory.php > $W/dir; cat $W/dir
  has '"name":"Zeynep Arslan","company":"Otel","department":"Resepsiyon","title":"Müdür","email":"zeynep@rocks.test","mobile":"\+90 532 000 00 04","photo":"[0-9a-f]{12}"' $W/dir "Active Directory: name, department, email, cell phone & picture"
  has '"extension":"205","name":"Deniz Kurt"' $W/dir "Active Directory: extension 205 is created"; has '"extension":"205".*"photo":""' $W/dir "Active Directory: someone without picture"
  ! grep -q 'Eski' $W/dir; ok $? "Active Directory: disabled account isn't listed"
  web - "photo:201:T:204" 'http://127.0.0.1/myphone/photo.php?number=204' -o $W/p.jpg > $W/x; has 'HTTP 200' $W/x "picture is downloaded"
  php -r '$i = getimagesize($argv[1]); echo json_encode($i), "\n"; exit($i[0] === 320 && $i[1] === 320 && $i["mime"] === "image/jpeg" ? 0 : 1);' $W/p.jpg; ok $? "it is a square JPEG"
  web - "photo:201:T:204" 'http://127.0.0.1/myphone/photo.php?number=205' > $W/x; has 'HTTP 401' $W/x "signature is only valid for one picture"
  web - "photo:201:T:205" 'http://127.0.0.1/myphone/photo.php?number=205' > $W/x; has 'HTTP 404' $W/x "no picture"
  pkill -f 'samba -F' ; sleep 2; runuser -u asterisk -- php /var/www/html/admin/modules/myphone/photos.php > $W/x 2>&1; cat $W/x
  [ -s /var/lib/asterisk/myphone-photos/204.jpg ]; ok $? "pictures are kept when Active Directory is unreachable"
else ok 1 "Active Directory"; fi
bash cloud.sh $W || ok 1 "Cloud"
fwconsole job --list 2>&1 | grep -i myphone; ok $? "pictures are updated every hour"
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
trace() { # How FreePBX handled the last call
  C=$(grep -oE '\[C-[0-9a-f]+\]' /var/log/asterisk/full | tail -1); echo "TRACE $1"
  grep -F "$C" /var/log/asterisk/full | sed -E 's/^\[[^]]*\] [A-Z]+\[[0-9]+\]\[C-[0-9a-f]+\] //; s/ in new stack//' | grep -viE 'ClearHash|sub-record|hangupcall' | cut -c1-200 | tail -${2:-160}
}
group() { # number, what
  scenario "$2"; phone 14 201 7001 asleep; sleep .5; phone 13 202 7002 "call$1"; sleep 14; cat $W/log
  has 'asleep RINGS id= [0-9]' $W/log "$2: iPhone rings" ; grep -q 'asleep RINGS id= [0-9]' $W/log || trace "$2"
}
group 600 "Ring group"
has 'call600 CONNECTED' $W/log "and it is connected"
group 601 "Ring group, one after the other"
group 602 "Ring group with confirmation"
scenario "Ring group with iPhone & desk phone of another person"; phone 14 201 7001 asleep; phone 14 203 7021 desk; sleep 1; phone 12 202 7002 call603; sleep 13; cat $W/log
has 'asleep RINGS id= [0-9]' $W/log "iPhone rings"; has '203/desk RINGS' $W/log "desk phone rings"
A 'database put DND 201 YES' > /dev/null
scenario "Ring group, do not disturb"; phone 10 201 7001 asleep; phone 10 203 7021 desk; sleep 1; phone 8 202 7002 call603; sleep 9; cat $W/log
! grep -q PUSH $W/log; ok $? "iPhone isn't woken up"; has '203/desk RINGS' $W/log "desk phone rings"
A 'database del DND 201' > /dev/null
cat > $W/fm.php <<'P'
<?php
$bootstrap_settings = ['freepbx_auth' => false]; require '/etc/freepbx.conf';
FreePBX::Findmefollow()->add('201', ['strategy' => 'ringallv2', 'grptime' => 20, 'grplist' => ['201'], 'pre_ring' => 7, 'postdest' => 'app-blackhole,hangup,1', 'ringing' => 'Ring', 'needsconf' => '', 'ddial' => '']);
P
php $W/fm.php && fwconsole reload > /dev/null; A 'database show AMPUSER 201/followme'
group 201 "Follow me"
grep -q 'findmefollow\|FMPR\|followme' /var/log/asterisk/full; ok $? "follow me was used"
echo '<?php $bootstrap_settings = ["freepbx_auth" => false]; require "/etc/freepbx.conf"; FreePBX::Findmefollow()->del("201");' > $W/fm.php; php $W/fm.php; fwconsole reload > /dev/null
A 'database del MYPHONE 201' > /dev/null
scenario "Extension without iPhone isn't changed"; phone 8 201 7011 desk; sleep 1; phone 7 202 7002 call201; sleep 8; cat $W/log
has 'desk RINGS' $W/log "desk phone rings"; ! grep -q PUSH $W/log; ok $? "Apple isn't used"
scenario "Ring group without iPhone isn't changed"; phone 8 201 7011 desk; sleep 1; phone 7 202 7002 call600; sleep 8; cat $W/log
has 'desk RINGS' $W/log "desk phone rings"; ! grep -q PUSH $W/log; ok $? "Apple isn't used"
kill $NP; cat $W/apple; grep -E 'MyPhone|ERROR' /var/log/asterisk/full | tail -15 | cut -c1-220

echo "=== Removal"
fwconsole ma uninstall myphone > /dev/null; fwconsole reload > /dev/null; ok $? "reload without the module"
A 'dialplan show myphone-wake' 2>&1 | grep -q 'no existence\|There is no'; ok $? "dialplan is back to normal"
[ ! -e /var/www/html/myphone/directory.php ]; ok $? "web pages are removed"
exit $FAILED
