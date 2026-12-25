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

## 4. Merkezi rehber servisi
`directory.php` dosyasını santrale kopyalayın:

    mkdir -p /var/www/html/myphone
    cp directory.php /var/www/html/myphone/
    chown -R asterisk:asterisk /var/www/html/myphone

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
