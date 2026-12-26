#!/bin/bash
# People from a fake Microsoft Entra ID. Usage: cloud.sh <folder>
W=$1; FAILED=0; INI=/etc/asterisk/myphone-cloud.ini; echo "=== Cloud"
ok() { if [ "$1" = 0 ]; then echo "PASS  Cloud: $2"; else echo "FAIL  Cloud: $2"; FAILED=1; fi; }
update() { runuser -u asterisk -- php /var/www/html/admin/modules/myphone/photos.php 2>&1 | tee $W/cloud; }
directory() {
  T=$(date +%s); S=$(printf '%s' "201:$T" | openssl dgst -sha256 -hmac pw201 | sed 's/.* //')
  curl -s -m 20 -H "X-MyPhone-Extension: 201" -H "X-MyPhone-Time: $T" -H "X-MyPhone-Signature: $S" http://127.0.0.1/myphone/directory.php > $W/cdir
}
php -r '$i = imagecreatetruecolor(300, 200); imagejpeg($i, $argv[1]);' $W/cloud.jpg
python3 fake-graph.py $W/cloud.jpg & P=$!; sleep 1
printf 'tenant_id=tenant\nclient_id=app\nclient_secret="se=cr;et~1"\nlogin_server=http://127.0.0.1:5997\ngraph_server=http://127.0.0.1:5997\n' > $INI
chown asterisk:asterisk $INI; chmod 600 $INI
update; grep -q '2 people from the cloud' $W/cloud; ok $? "all pages are read, only people having an extension are kept"
directory; cat $W/cdir; echo
grep -qE '"extension":"202","name":"Ayşe Şahin","company":"Casino","department":"Kasa","title":"Şef","email":"ayse@rocks.test","mobile":"","photo":"[0-9a-f]{12}"' $W/cdir; ok $? "name, department, email & picture"
! grep -q '"extension":"203"' $W/cdir; ok $? "someone who has left isn't listed"
grep -q '"extension":"201","name":"Ayşe Yılmaz"' $W/cdir; ok $? "others come from FreePBX"
sed -i 's/client_secret=.*/client_secret=expired/' $INI; update; grep -q 'AADSTS7000215' $W/cloud; ok $? "reason of a refusal is displayed"
directory; grep -q 'Ayşe Şahin","company":"Casino".*"photo":"[0-9a-f]' $W/cdir; ok $? "people & pictures are kept when Microsoft refuses"
kill $P; rm $INI; update > /dev/null; directory; grep -q 'Mehmet Şahin' $W/cdir; ok $? "FreePBX's own names are back once it is no longer configured"
exit $FAILED
