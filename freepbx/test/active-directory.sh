#!/bin/bash
# Starts a real Active Directory domain (Samba) with a few people, and synchronizes FreePBX with it. Usage: active-directory.sh <folder>
W=$1; echo "=== Active Directory"
export DEBIAN_FRONTEND=noninteractive
apt-get install -y -q samba samba-ad-provision samba-dsdb-modules winbind ldb-tools ldap-utils python3-setproctitle > $W/ad.log 2>&1 || apt-get install -y -q samba winbind ldb-tools ldap-utils > $W/ad.log 2>&1 || { tail -5 $W/ad.log; exit 1; }
systemctl disable --now smbd nmbd winbind samba-ad-dc > /dev/null 2>&1
rm -f /etc/samba/smb.conf; PASS='Test-Only-2026!'
samba-tool domain provision --realm=ROCKS.TEST --domain=ROCKS --server-role=dc --dns-backend=NONE --adminpass="$PASS" >> $W/ad.log 2>&1 || { tail -20 $W/ad.log; exit 1; }
# Certificate from company's own authority, as with Windows Server
cd $W; openssl req -x509 -newkey rsa:2048 -nodes -days 30 -keyout ca.key -out ca.crt -subj '/CN=Rocks Test CA' 2>> $W/ad.log
openssl req -newkey rsa:2048 -nodes -keyout dc.key -out dc.csr -subj '/CN=dc.rocks.test' 2>> $W/ad.log
printf 'subjectAltName=DNS:dc.rocks.test\nextendedKeyUsage=serverAuth\n' > dc.ext; openssl x509 -req -in dc.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 30 -extfile dc.ext -out dc.crt 2>> $W/ad.log
chmod 600 dc.key; cd - > /dev/null; echo '127.0.0.1 dc.rocks.test' >> /etc/hosts
sed -i "/^\[global\]/a tls enabled = yes\ntls certfile = $W/dc.crt\ntls keyfile = $W/dc.key\ntls cafile = $W/ca.crt" /etc/samba/smb.conf
# As written in README-TR.md
cp $W/ca.crt /usr/local/share/ca-certificates/sirket-ca.crt && update-ca-certificates | tail -1
samba -F --option='server services = ldap, cldap, kdc, drepl, winbindd, ntp_signd, kcc' > $W/samba.log 2>&1 &
for _ in $(seq 30); do ldapsearch -x -H ldap://dc.rocks.test -ZZ -D Administrator@rocks.test -w "$PASS" -b DC=rocks,DC=test '(cn=Administrator)' dn 2>/dev/null | grep -q '^dn:' && break; sleep 1; done
ldapsearch -x -H ldap://dc.rocks.test -D Administrator@rocks.test -w "$PASS" -b DC=rocks,DC=test '(cn=Administrator)' dn 2>&1 | grep -i 'encryption required' # So everything below is encrypted
person() { # login, first name, last name, company, department, title, extension, mobile
  samba-tool user create "$1" "$PASS" --given-name="$2" --surname="$3" --company="$4" --department="$5" --job-title="$6" --mail-address="$1@rocks.test" || return 1
  printf 'dn: CN=%s %s,CN=Users,DC=rocks,DC=test\nchangetype: modify\nreplace: displayName\ndisplayName: %s %s\n-\nadd: ipPhone\nipPhone: %s\n-\nadd: mobile\nmobile: %s\n%s' "$2" "$3" "$2" "$3" "$7" "$8" "$9" > $W/person.ldif
  ldapmodify -x -H ldap://dc.rocks.test -ZZ -D Administrator@rocks.test -w "$PASS" -f $W/person.ldif || return 1
}
php -r '$i = imagecreatetruecolor(400, 500); imagefill($i, 0, 0, imagecolorallocate($i, 40, 110, 180)); imagefilledellipse($i, 200, 220, 200, 200, imagecolorallocate($i, 250, 220, 190)); imagejpeg($i, $argv[1]);' $W/zeynep.jpg
person zeynep Zeynep Arslan Otel Resepsiyon Müdür 204 '+90 532 000 00 04' "-
add: thumbnailPhoto
thumbnailPhoto:: $(base64 -w0 $W/zeynep.jpg)
" || exit 1
person deniz Deniz Kurt Casino Slot Krupiye 205 '+90 532 000 00 05' '' || exit 1
person eski Eski Çalışan Casino Slot Personel 203 '+90 532 000 00 06' '' && samba-tool user disable eski
cat > $W/ad.php <<'P'
<?php
$bootstrap_settings = ['freepbx_auth' => false]; require '/etc/freepbx.conf';
$id = FreePBX::Userman()->addDirectory('Msad2', 'Rocks AD', true, [
	'host' => 'dc.rocks.test', 'port' => '389', 'dn' => 'dc=rocks,dc=test', 'username' => 'Administrator', 'domain' => 'rocks.test', 'password' => $argv[1],
	'sync' => '0 * * * *', 'connection' => 'tls', 'localgroups' => 1, 'createextensions' => 'pjsip', 'externalidattr' => 'objectGUID', 'descriptionattr' => 'description', 'commonnameattr' => 'cn',
	'userdn' => '', 'userobjectclass' => 'user', 'usernameattr' => 'sAMAccountName', 'userfirstnameattr' => 'givenName', 'userlastnameattr' => 'sn',
	// As written in README-TR.md: only enabled accounts having an extension
	'userobjectfilter' => '(&(objectCategory=Person)(sAMAccountName=*)(ipPhone=*)(!(userAccountControl:1.2.840.113556.1.4.803:=2)))',
	'userdisplaynameattr' => 'displayName', 'usertitleattr' => 'title', 'usercompanyattr' => 'company', 'userdepartmentattr' => 'department',
	'usercellphoneattr' => 'mobile', 'userworkphoneattr' => 'telephoneNumber', 'userhomephoneattr' => 'homephone', 'userfaxphoneattr' => 'facsimileTelephoneNumber',
	'usermailattr' => 'mail', 'usergroupmemberattr' => 'memberOf', 'la' => 'ipphone',
	'groupdnaddition' => '', 'groupobjectclass' => 'group', 'groupobjectfilter' => '(objectCategory=Group)', 'groupdescriptionattr' => 'description', 'groupmemberattr' => 'member',
]);
echo $id;
P
ID=$(php $W/ad.php "$PASS"); echo "directory $ID"
fwconsole userman --sync "$ID" --force > $W/sync.log 2>&1; tail -15 $W/sync.log
runuser -u asterisk -- php /var/www/html/admin/modules/myphone/photos.php || { tail -5 $W/samba.log; exit 1; }
