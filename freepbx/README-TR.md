# MyPhone – FreePBX ayarları

Varsayılan sunucu: `sip.rockshotel.com`, port `1453`, taşıma `UDP`.

## 1. SIP portu
1. **Settings → Asterisk SIP Settings → SIP Settings [chan_pjsip]**
2. `udp - 0.0.0.0 - All` = **Yes**, **Port to Listen On** = `1453`
3. *General* sekmesi: **External Address** = santralin dış IP'si, **Local Networks** = otel ağları
   > Bu ayar yanlışsa arama bağlanır ama **ses gelmez** ya da arama yaklaşık 30 saniyede kapanır.
4. Kaydedin, **Apply Config**, sonra konsolda `fwconsole restart`

> Port değişince mevcut masa telefonları ve diğer SIP cihazları da 1453 portuna ayarlanmalıdır.
> Bu adımı yoğun olmayan bir saatte yapın.

## 2. Dahililer
1. **Applications → Extensions → Add Extension → Add New SIP [chan_pjsip] Extension**
2. **User Extension** = dahili (uygulamadaki *Kullanıcı adı*), **Secret** = uygulamadaki *Şifre*
3. *Advanced*: **Media Encryption** = None, **Direct Media** = No, **Rewrite Contact** = Yes, **RTP Symmetric** = Yes, **Force rport** = Yes
4. Tek cihaz için **Max Contacts** = 1 ve **Remove Existing** = Yes. Aynı kişi birden çok cihaz kullanacaksa Max Contacts değerini artırın

## 3. Otel / Casino ve departmanlar
**Admin → User Management** ekranında her kişinin *User Details* bölümünde:

| Alan | Örnek |
|---|---|
| Linked Extension | 201 |
| Display Name | Ayşe Yılmaz |
| Company | `Otel` veya `Casino` |
| Department | Resepsiyon, Slot, Güvenlik... |

Uygulamadaki sekmeler *Company* alanından, başlıklar *Department* alanından oluşur.
Yazım her kişide aynı olmalıdır ("Otel" ve "OTEL" iki ayrı sekme olur).

### Active Directory ile (isteğe bağlı)
Bilgiler elle girilmek yerine AD'den gelebilir. **Admin → User Management → Directories → Add**, tür: **Microsoft Active Directory**

| AD alanı | Uygulamada |
|---|---|
| Görünen ad (`displayName`) | Arayan adı |
| E-posta (`mail`) | Kişi sayfası |
| Şirket (`company`) | Otel / Casino sekmesi |
| Departman (`department`) | Departman başlığı |
| IP telefonu (`ipPhone`) | Dahili (**kişiyi dahilisine bu alan bağlar**) |
| Cep (`mobile`) | GSM |
| Resim (`thumbnailPhoto`) | Profil resmi |

- AD'yi yalnızca okuyacak ayrı bir kullanıcı açın, yönetici hesabını kullanmayın.
- **Secure Connection Type** = Start TLS (port 389) veya SSL (port 636) seçin. **Host** alanına IP değil, sunucunun
  sertifikasındaki tam adı yazın (örnek: `dc01.sirket.local`). Sertifikayı şirketin kendi sertifika sunucusu verdiyse
  onun kök sertifikasını (Base-64 `.cer`) santrala bir kez tanıtın:
  `cp kok.cer /usr/local/share/ca-certificates/sirket-ca.crt && update-ca-certificates && systemctl restart apache2`
- **Synchronize** = 30 Minutes veya 1 Hour. *None* seçilirse AD'deki değişiklikler gelmez.
  Hemen eşitlemek için: `fwconsole userman --syncall --force`. Çıktısında AD şifresi de görünür, kimseye göndermeyin.
- **User object filter**: yalnızca dahilisi olan ve kapatılmamış hesapları alır:
  `(&(objectCategory=Person)(sAMAccountName=*)(ipPhone=*)(!(userAccountControl:1.2.840.113556.1.4.803:=2)))`
- **Create Missing Extensions** seçilirse AD'de `ipPhone` yazılan kişinin dahilisi kendiliğinden açılır.
  İşten ayrılanın dahilisi silinmez: AD bilgileri gider, dahili ise FreePBX'teki adıyla rehberde kalır.
  Dahiliyi santralden silince rehberden de çıkar.
- AD'de resmi olmayan kişi için User Management ekranında yüklenen resim kullanılır. Resimler saatte bir yenilenir.
  Hemen yenilemek için: `php /var/www/html/admin/modules/myphone/photos.php`
- GSM numaralarını bütün personel görür. İstenmiyorsa **User Cell Phone attribute** alanını boş bırakın.
- Giriş şifresi AD şifresi değildir, dahilinin *Secret* değeridir.

### Buluttaki AD ile: Microsoft Entra ID / Microsoft 365 (isteğe bağlı)
Asıl kayıtlar Microsoft'ta kalır. Santral saatte bir yalnızca okur ve rehber için küçük bir kopya tutar; böylece internet
kesilince rehber çalışmaya devam eder. Santrala dışarıdan port açılmaz, bağlantıyı santral kurar.

1. **entra.microsoft.com → App registrations → New registration**: ad `MyPhone rehber`, *Single tenant*.
2. **API permissions → Add → Microsoft Graph → Application permissions → `User.Read.All`**, sonra **Grant admin consent**.
   Başka izin vermeyin. Bu izin yalnızca kişileri ve resimlerini okur, hiçbir şeyi değiştiremez.
3. **Certificates & secrets → New client secret**. *Value* bir kez gösterilir, kimseye göndermeyin. Süresi dolmadan
   yenilenmelidir; takviminize yazın.
4. Santralde `/etc/asterisk/myphone-cloud.ini` dosyasını oluşturun (ilk iki değer uygulamanın *Overview* sayfasında):

        tenant_id=DIRECTORY_TENANT_ID
        client_id=APPLICATION_CLIENT_ID
        client_secret="SECRET_VALUE"

        chown asterisk:asterisk /etc/asterisk/myphone-cloud.ini && chmod 600 /etc/asterisk/myphone-cloud.ini

5. Deneyin: `runuser -u asterisk -- php /var/www/html/admin/modules/myphone/photos.php`

| Microsoft 365 alanı | Uygulamada |
|---|---|
| Office phone (`businessPhones`) | Dahili (**kişiyi dahilisine bağlar**): `301`, `Dahili 301` veya `+90 392 000 00 00 x301` |
| Display name, Email, Job title | Ad, e-posta, unvan |
| Company name | Otel / Casino sekmesi |
| Department | Departman başlığı |
| Mobile phone | GSM (boşsa gösterilmez) |
| Profil resmi | Profil resmi |

- Kişiler şirket içi AD'den buluta eşitleniyorsa (Entra Connect) alanlar yine **şirket içi AD'de** doldurulur, buluta kendiliğinden gider.
- Office phone başka iş için kullanılıyorsa dahiliyi `extensionAttribute1` ile `extensionAttribute15` arasında bir alana yazın ve
  dosyaya `extension_field=extensionAttribute1` satırını ekleyin.
- Dahili önce FreePBX'te açılmış olmalıdır, bu yöntem dahili açmaz. Hesabı kapatılan (*Block sign in*) kişi rehberden düşer,
  dahilisini siz kapatırsınız.
- Hem bulut hem User Management ayarlıysa bulut bilgisi önceliklidir. Vazgeçmek için dosyayı silin.
- Santral dışarıya `login.microsoftonline.com` ve `graph.microsoft.com` adreslerine (443) çıkabilmelidir.

## 4. MyPhone eklentisi (merkezi rehber + iPhone'da arka planda çalma)
Santralin konsolunda (root) sırayla çalıştırın. İlk komut eklentiyi bu depodan indirir:

    curl -sL https://github.com/MEHMET-UZUNCA/myphone-android/archive/refs/heads/main.tar.gz | tar xz --strip-components=3 -C /var/www/html/admin/modules --wildcards '*/freepbx/module/myphone/*'
    fwconsole chown
    fwconsole ma install myphone
    fwconsole reload

- FreePBX 17 içindir (16 da desteklenir ama denenmedi), Asterisk 22 ve 23 ile çalışır.
- Yeni sürüm çıkınca aynı komutlar yeniden çalıştırılır.
- Sangoma imzası taşımadığı için panelde "unsigned module" uyarısı görünür.
- Rehber sayfaları kurulumda `/var/www/html/myphone` içine kendiliğinden konur.
- Kaldırmak için: `fwconsole ma uninstall myphone && fwconsole reload`
- Önce yoğun olmayan bir saatte bir dahiliyle deneyin.

Kontrol: `http://sip.rockshotel.com/myphone/directory.php` adresi tarayıcıda `{"error":"unauthorized"}` göstermelidir.

- Telefonların santralin web portuna (80) erişebilmesi gerekir.
- Santralin saati doğru olmalıdır (en fazla 10 dakika fark kabul edilir).
- SIP şifresi rehber isteğinde gönderilmez, yalnızca imza üretmek için kullanılır.
- Rehber HTTP ile şifrelenmeden gider. Santralde geçerli bir sertifika varsa `gradle.properties` içindeki
  `MyPhoneDirectoryUrl` alanına `https://...` adresini yazıp uygulamayı yeniden derleyin.

## 5. Güvenlik
- 1453 portu internete açılacaksa FreePBX **Firewall** ve **Intrusion Detection** (fail2ban) açık olmalıdır.
  Port değiştirmek tek başına koruma sağlamaz. En güvenlisi dışarıdan VPN ile bağlanmaktır.
- Web portunu (80/443) internete açmayın. Rehber son hâliyle telefonda saklanır, dışarıda da görünür.
- Dahililerde uzun, rastgele şifre kullanın.

## 6. Dış aramalar
Telefon rehberindeki numaralar `+90 5xx` biçiminde olabilir. **Connectivity → Outbound Routes** içinde
`+90XXXXXXXXXX`, `0XXXXXXXXXX` ve kullandığınız dış hat kodu için arama desenleri bulunmalıdır.

## 7. Telefon ayarları (her telefonda bir kez)
1. İlk açılışta sorulan bütün izinlere ve **pil iznine** "İzin ver" deyin.
2. Üreticinin kendi pil koruması varsa MyPhone'u muaf tutun, yoksa uygulama arka planda kapatılabilir:
   - **Xiaomi / Redmi / Poco:** Otomatik başlatma açık, pil tasarrufu "Kısıtlama yok"
   - **Samsung:** Pil "Kısıtlanmamış", "Hiç uyku moduna geçmeyen uygulamalar" listesine ekleyin
   - **Huawei / Honor:** Uygulama başlatma "Elle yönet", üç seçenek de açık
   - **Oppo / Realme / Vivo:** Otomatik başlatma ve arka planda çalışma açık
3. Telefon ayarlarındaki **Zorla durdur** düğmesine basılırsa uygulama bir daha açılana kadar çalışmaz.

## 8. Ağ seçimi
**Ayarlar → Ağ → Öncelikli ağ:** Otomatik (varsayılan), Wi-Fi öncelikli, Mobil veri öncelikli.
Öncelikli ağ yoksa diğeri kullanılır. Santrale yalnızca iç ağdan ulaşılıyorsa "Mobil veri öncelikli" seçilmemelidir.

## 9. Telefon değiştirme ve işten ayrılma
- Hesap, **şifre dahil**, kullanıcının Android yedeğine (Google hesabı) girer. Yeni telefonda aynı Google hesabıyla
  kurulum yapılıp uygulama kurulunca hesap geri gelebilir. Telefonda yedekleme açık olmalıdır.
- Uygulama Play Store dışından elle kuruluyorsa geri yükleme telefona göre değişebilir. Gelmezse kullanıcı adı ve
  şifreyle giriş yapılır.
- İşten ayrılan kişinin dahilisini santralden silin ya da şifresini değiştirin. Telefondaki uygulama bağlanamaz hâle gelir.

## 10. iPhone'da uygulama kapalıyken çalma
iPhone arka plandaki uygulamayı durdurur. Bu yüzden arama gelince eklenti Apple üzerinden telefonu uyandırır, telefon
santrale bağlanır ve gerçek arama gibi tam ekran çalar. Bu sırada arayan çalma sesi duyar, aynı dahilideki diğer cihazlar hemen çalar.

**Apple anahtarı (bir kez):**
1. developer.apple.com → **Certificates, Identifiers & Profiles → Keys → +** → *Apple Push Notifications service (APNs)*
2. İnen `AuthKey_XXXXXXXXXX.p8` dosyasını santrale koyun. Dosya bir kez indirilebilir, yedeğini güvenli yerde saklayın:

        install -o asterisk -g asterisk -m 600 AuthKey_XXXXXXXXXX.p8 /etc/asterisk/myphone-key.p8

3. `/etc/asterisk/myphone.ini` dosyasını oluşturun:

        team_id=TAKIM_KODU
        key_id=XXXXXXXXXX
        key_file=/etc/asterisk/myphone-key.p8
        bundle_id=com.rockshotel.myphone

        chown asterisk:asterisk /etc/asterisk/myphone.ini && chmod 600 /etc/asterisk/myphone.ini

**Santral ayarları:**
- Santral dışarıya `api.push.apple.com` adresine (443) çıkabilmelidir. İçeriye port açmak gerekmez.
- Dahilinin *Max Contacts* = 1, *Remove Existing* = Yes olmalıdır. Aynı dahilide masa telefonu da varsa *Max Contacts* = 2 yapın.
- **Ring Group ve Follow Me** için ek ayar gerekmez. *Advanced Settings* içindeki deneysel *dialparties dialplan*
  seçeneğini (`DIALPARTIESDIALPLAN`) **açmayın**: FreePBX 17'de bu seçenek açıkken eklenti olmadan hiçbir grup çalmaz.
- **Kuyruklar (Queue):** kapalı uygulama santralde "ulaşılamıyor" göründüğü için kuyruk o kişiyi atlayabilir. Kuyrukta çalışanlar için masa telefonu önerilir.
- Dahilide "ulaşılamıyorsa yönlendir" (Call Forward Unavailable) açıksa arama iPhone uyandırılmadan yönlendirilir.

**Telefon:** Giriş yapıldıktan sonra uygulama, santralin web sayfasına ulaşabildiği ağda (otel Wi-Fi) bir kez açılmalıdır; telefonun
adresi o sırada kaydedilir. Kayıtlı telefonlar: `asterisk -rx "database show MYPHONE"`

**Kontrol:** Arama sırasında `asterisk -rvvv` ekranında `MyPhone push: OK` yazmalıdır.

| Mesaj | Anlamı |
|---|---|
| `no iPhone for 201` | Uygulama otel ağında henüz açılmamış |
| `team_id is missing` | `myphone.ini` eksik veya okunamıyor |
| `HTTP 403` | Anahtar, takım kodu veya anahtar kodu yanlış |
| `HTTP 410` | Uygulama telefondan silinmiş, kayıt kendiliğinden temizlenir |
| `HTTP 0` | Santral Apple'a ulaşamıyor (internet / güvenlik duvarı) |
