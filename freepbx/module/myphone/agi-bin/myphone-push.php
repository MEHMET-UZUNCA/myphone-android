#!/usr/bin/env php
<?php
/*
 * AGI(myphone-push.php,<extension>,<call id>): asks Apple to wake up the iPhone of that extension.
 * Sets MYPHONE_PUSH to OK if Apple accepted it.
 *
 * Configuration: /etc/asterisk/myphone.ini (see README-TR.md)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$agi = [];
while (($line = trim((string)fgets(STDIN))) !== '') {
    [$key, $value] = array_pad(explode(':', $line, 2), 2, '');
    $agi[trim($key)] = trim($value);
}

function command(string $command): string
{
    echo $command . "\n";
    flush();
    return trim((string)fgets(STDIN));
}

function finish(string $status, string $message): void
{
    command('VERBOSE "' . strtr("MyPhone push: $status $message", ['"' => "'", "\n" => ' ', '\\' => '/']) . '" 1');
    command("SET VARIABLE MYPHONE_PUSH $status");
    exit(0);
}

function base64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** ES256 needs the raw r|s values, OpenSSL gives them in DER. */
function rawSignature(string $der): string
{
    $offset = 2;
    $raw = '';
    for ($i = 0; $i < 2; $i++) {
        $length = ord($der[$offset + 1]);
        $raw .= str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
        $offset += 2 + $length;
    }
    return $raw;
}

/** Apple refuses tokens older than one hour, and those renewed more than once every 20 minutes. */
function providerToken(array $config): string
{
    $cache = sys_get_temp_dir() . '/myphone-apns-' . posix_geteuid() . '-' . md5($config['team_id'] . $config['key_id'] . $config['key_file']);
    $file = fopen($cache, 'c+');
    if ($file === false) {
        throw new RuntimeException('cannot open token cache');
    }
    chmod($cache, 0600);
    flock($file, LOCK_EX);
    [$created, $token] = array_pad(explode(' ', (string)stream_get_contents($file), 2), 2, '');
    if ($token === '' || time() - (int)$created > 2700) {
        $key = openssl_pkey_get_private((string)@file_get_contents($config['key_file']));
        if ($key === false) {
            throw new RuntimeException('cannot read ' . $config['key_file']);
        }
        $created = time();
        $unsigned = base64url(json_encode(['alg' => 'ES256', 'kid' => $config['key_id']]))
            . '.' . base64url(json_encode(['iss' => $config['team_id'], 'iat' => $created]));
        openssl_sign($unsigned, $der, $key, OPENSSL_ALGO_SHA256);
        $token = $unsigned . '.' . base64url(rawSignature($der));
        ftruncate($file, 0);
        rewind($file);
        fwrite($file, "$created $token");
    }
    fclose($file);
    return $token;
}

try {
    $extension = $argv[1] ?? '';
    $id = $argv[2] ?? '';
    if (!preg_match('/^[0-9]{1,20}\z/', $extension) || !preg_match('/^[0-9]{1,30}\z/', $id)) {
        finish('FAILED', 'wrong arguments');
    }

    $config = @parse_ini_file(getenv('MYPHONE_INI') ?: '/etc/asterisk/myphone.ini') ?: [];
    foreach (['team_id', 'key_id', 'key_file'] as $name) {
        if (empty($config[$name])) {
            finish('FAILED', "$name is missing in myphone.ini");
        }
    }
    $bundle = $config['bundle_id'] ?? 'com.rockshotel.myphone';

    // "prod:<token>" or "dev:<token>"
    if (!preg_match('/\((prod|dev):([0-9a-f]{64,200})\)/', command("DATABASE GET MYPHONE $extension"), $match)) {
        finish('FAILED', "no iPhone for $extension");
    }
    [, $environment, $device] = $match;
    $server = $config['server'] ?? ($environment === 'dev' ? 'https://api.sandbox.push.apple.com' : 'https://api.push.apple.com');

    $number = $agi['agi_callerid'] ?? '';
    $name = $agi['agi_calleridname'] ?? '';
    $clean = fn(string $value): string => in_array($value, ['unknown', ''], true) ? '' : mb_substr(mb_scrub($value), 0, 80);
    $payload = json_encode([
        'aps' => new stdClass(),
        'myphone' => ['id' => $id, 'extension' => $extension, 'number' => $clean($number), 'name' => $clean($name)],
    ], JSON_UNESCAPED_UNICODE);

    $curl = curl_init("$server/3/device/$device");
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTP_VERSION => strpos($server, 'http://') === 0 ? CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE : CURL_HTTP_VERSION_2_0,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => [
            'authorization: bearer ' . providerToken($config),
            "apns-topic: $bundle.voip",
            'apns-push-type: voip',
            'apns-priority: 10',
            'apns-expiration: 0', // Useless once the call is over
            'content-type: application/json',
        ],
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status === 200) {
        finish('OK', "sent to $extension");
    }
    $reason = $body === false ? curl_error($curl) : (json_decode($body, true)['reason'] ?? '');
    if ($status === 410 || $reason === 'BadDeviceToken') {
        // App was removed from that phone
        command("DATABASE DEL MYPHONE $extension");
    }
    finish('FAILED', "for $extension: HTTP $status $reason");
} catch (Throwable $e) {
    finish('FAILED', $e->getMessage());
}
