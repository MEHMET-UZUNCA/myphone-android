#!/usr/bin/env php
<?php
/*
 * MyPhone - pictures of the people in the directory, for photo.php, and people from the cloud. Runs every hour, or by hand:
 *   php /var/www/html/admin/modules/myphone/photos.php
 *
 * User Manager copies everything from Active Directory but pictures, so they are read there with the same settings
 * (thumbnailPhoto, the one displayed by Outlook & Teams). People without any get the one uploaded in User Management.
 * If /etc/asterisk/myphone-cloud.ini exists, people & pictures of Microsoft Entra ID come first, see cloud.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$bootstrap_settings = ['freepbx_auth' => false];
require getenv('MYPHONE_FREEPBX_CONF') ?: '/etc/freepbx.conf';

require __DIR__ . '/cloud.php';

const PICTURE_SIZE = 320;

/** Pictures of a directory, by lower case user name. */
function myphone_ad_pictures(array $config): array
{
    $secure = $config['connection'] ?? '';
    $hosts = preg_split('/[ ,]+/', trim((string)$config['host']));
    $port = $config['port'] ?? 389;
    $uris = array_map(fn($host) => ($secure === 'ssl' ? 'ldaps' : 'ldap') . "://$host:$port", $hosts);
    $ldap = ldap_connect(implode(' ', $uris));
    ldap_set_option($ldap, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($ldap, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($ldap, LDAP_OPT_NETWORK_TIMEOUT, 10);
    if ($secure === 'tls' && !@ldap_start_tls($ldap)) {
        throw new Exception('StartTLS: ' . ldap_error($ldap));
    }
    $user = (string)$config['username'];
    if (!str_contains($user, '=') && !str_contains($user, '@')) {
        $user .= '@' . $config['domain'];
    }
    if (!@ldap_bind($ldap, $user, (string)$config['password'])) {
        throw new Exception('login: ' . ldap_error($ldap));
    }

    $name = strtolower($config['usernameattr'] ?? '') ?: 'samaccountname';
    $filter = '(&' . ($config['userobjectfilter'] ?? '(objectCategory=Person)') . '(|(thumbnailPhoto=*)(jpegPhoto=*)))';
    $base = ($config['userdn'] ?? '') !== '' ? $config['userdn'] . ',' . $config['dn'] : $config['dn'];
    $pictures = [];
    $cookie = '';
    do {
        $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => 50, 'cookie' => $cookie]]];
        $result = @ldap_search($ldap, $base, $filter, [$name, 'thumbnailPhoto', 'jpegPhoto'], 0, 0, 60, LDAP_DEREF_NEVER, $controls);
        if (!$result || !ldap_parse_result($ldap, $result, $code, $dn, $message, $referrals, $answer)) {
            throw new Exception('search: ' . ldap_error($ldap));
        }
        for ($entry = ldap_first_entry($ldap, $result); $entry; $entry = ldap_next_entry($ldap, $entry)) {
            $login = @ldap_get_values($ldap, $entry, $name)[0] ?? '';
            $picture = @ldap_get_values_len($ldap, $entry, 'thumbnailPhoto')[0]
                ?? @ldap_get_values_len($ldap, $entry, 'jpegPhoto')[0] ?? '';
            if ($login !== '' && $picture !== '') {
                $pictures[mb_strtolower($login)] = $picture;
            }
        }
        $cookie = $answer[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
    } while ($cookie !== '');
    return $pictures;
}

/** Square JPEG of a reasonable size, whatever was given. Null if it isn't a picture. */
function myphone_normalize(string $data): ?string
{
    $source = @imagecreatefromstring($data);
    if (!$source) {
        return null;
    }
    $side = min(imagesx($source), imagesy($source));
    $size = min($side, PICTURE_SIZE);
    $target = imagecreatetruecolor($size, $size);
    imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
    imagecopyresampled($target, $source, 0, 0, intdiv(imagesx($source) - $side, 2), intdiv(imagesy($source) - $side, 2), $size, $size, $side, $side);
    ob_start();
    imagejpeg($target, null, 85);
    return ob_get_clean();
}

$freepbx = \FreePBX::Create();
$folder = $freepbx->Config->get('ASTVARLIBDIR') . '/myphone-photos';
if (!is_dir($folder) && !mkdir($folder, 0750)) {
    fwrite(STDERR, "MyPhone: can't create $folder\n");
    exit(1);
}

$found = [];
$complete = true;

$settingsFile = getenv('MYPHONE_CLOUD_INI') ?: '/etc/asterisk/myphone-cloud.ini';
$peopleFile = $freepbx->Config->get('ASTVARLIBDIR') . '/myphone-cloud.json';
if (is_file($settingsFile)) {
    try {
        $settings = parse_ini_file($settingsFile, false, INI_SCANNER_RAW);
        if (!$settings) {
            throw new Exception("can't read $settingsFile");
        }
        $cloud = new MyPhoneCloud($settings);
        $extensions = $freepbx->Database->query('SELECT extension FROM users')->fetchAll(\PDO::FETCH_COLUMN);
        $people = $cloud->people(array_map('strval', $extensions));
        $json = json_encode($people, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);
        if (file_put_contents("$peopleFile.tmp", $json) !== strlen($json) || !chmod("$peopleFile.tmp", 0640) || !rename("$peopleFile.tmp", $peopleFile)) {
            throw new Exception("can't write $peopleFile");
        }
        echo 'MyPhone: ' . count($people) . " people from the cloud\n";
        foreach ($people as $number => $person) {
            $picture = $person['enabled'] ? $cloud->picture($person['id']) : null;
            if ($picture !== null) {
                $found[$number] = $picture;
            }
        }
    } catch (\Throwable $e) {
        $complete = false; // Keeps the people & pictures already there
        fwrite(STDERR, "MyPhone: cloud: {$e->getMessage()}\n");
    }
} elseif (is_file($peopleFile)) {
    unlink($peopleFile);
}

foreach ($freepbx->Userman->getAllDirectories() as $directory) {
    $driver = strtolower($directory['driver']);
    if (!$directory['active'] || !in_array($driver, ['msad', 'msad2'], true)) {
        continue;
    }
    try {
        $config = $freepbx->Userman->getDirectoryByID($directory['id'])['config'] ?? [];
        $pictures = myphone_ad_pictures($config);
        foreach ($freepbx->Userman->getAllUsers($directory['id']) as $user) {
            $number = (string)($user['default_extension'] ?? '');
            $picture = $pictures[mb_strtolower((string)$user['username'])] ?? null;
            if ($picture !== null && ctype_digit($number) && !isset($found[$number])) {
                $found[$number] = $picture;
            }
        }
    } catch (\Throwable $e) {
        $complete = false; // Keeps the pictures already there
        fwrite(STDERR, "MyPhone: directory {$directory['name']}: {$e->getMessage()}\n");
    }
}

try {
    $uploaded = $freepbx->Database->query('SELECT uid, image FROM contactmanager_entry_userman_images WHERE image IS NOT NULL')
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
    foreach ($freepbx->Userman->getAllUsers() as $user) {
        $number = (string)($user['default_extension'] ?? '');
        if (ctype_digit($number) && !isset($found[$number]) && !empty($uploaded[$user['id']])) {
            $found[$number] = $uploaded[$user['id']];
        }
    }
} catch (\Throwable $e) {
    // Contact Manager isn't installed
}

$count = 0;
foreach ($found as $number => $picture) {
    $jpeg = myphone_normalize($picture);
    if ($jpeg === null) {
        fwrite(STDERR, "MyPhone: picture of $number can't be read\n");
        continue;
    }
    $count++;
    $file = "$folder/$number.jpg";
    if (!is_file($file) || file_get_contents($file) !== $jpeg) {
        // Never lets the app download half of a picture
        file_put_contents("$file.tmp", $jpeg);
        rename("$file.tmp", $file);
    }
}
if ($complete) {
    foreach (glob("$folder/*.jpg") as $file) {
        if (!isset($found[basename($file, '.jpg')])) {
            unlink($file);
        }
    }
}
echo "MyPhone: $count pictures\n";
exit($complete ? 0 : 1);
