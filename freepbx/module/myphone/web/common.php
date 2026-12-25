<?php
/*
 * MyPhone - authentication shared by directory.php, photo.php & push-token.php
 *
 * The app proves it knows the SIP secret of its extension without ever sending it:
 *   X-MyPhone-Signature = HMAC-SHA256(key = SIP secret, message)
 */

const MAX_CLOCK_DRIFT_SECONDS = 600;

function reply(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** $message gives the signed message from the extension & time. Returns FreePBX and the extension. */
function authenticate(callable $message): array
{
    $extension = $_SERVER['HTTP_X_MYPHONE_EXTENSION'] ?? '';
    $time = $_SERVER['HTTP_X_MYPHONE_TIME'] ?? '';
    $signature = $_SERVER['HTTP_X_MYPHONE_SIGNATURE'] ?? '';

    // \z and not $, as the latter would allow a trailing line feed
    if (!preg_match('/^[0-9]{1,20}\z/', $extension) || !preg_match('/^[0-9]{1,12}\z/', $time) || $signature === '') {
        reply(401, ['error' => 'unauthorized']);
    }
    if (abs(time() - (int)$time) > MAX_CLOCK_DRIFT_SECONDS) {
        reply(401, ['error' => 'clock']);
    }

    global $amp_conf, $db, $astman; // FreePBX's configuration file expects to be included from global scope
    $bootstrap_settings = ['freepbx_auth' => false];
    require getenv('MYPHONE_FREEPBX_CONF') ?: '/etc/freepbx.conf';

    try {
        $freepbx = \FreePBX::Create();
        $query = $freepbx->Database->prepare("SELECT data FROM sip WHERE id = ? AND keyword = 'secret'");
        $query->execute([$extension]);
        $secret = (string)$query->fetchColumn();
    } catch (\Throwable $e) {
        error_log('MyPhone: ' . $e->getMessage());
        reply(500, ['error' => 'internal']);
    }

    // Hash is always computed so an unknown extension can't be told from a wrong password
    $expected = hash_hmac('sha256', $message($extension, $time), $secret === '' ? random_bytes(32) : $secret);
    if (!hash_equals($expected, strtolower($signature))) {
        reply(401, ['error' => 'unauthorized']);
    }
    return [$freepbx, $extension];
}
