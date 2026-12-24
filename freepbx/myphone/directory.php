<?php
/*
 * MyPhone - company directory for FreePBX
 *
 * Install as /var/www/html/myphone/directory.php (see README-TR.md)
 *
 * People come from FreePBX's User Manager module:
 *   Company    -> Otel / Casino
 *   Department -> Resepsiyon, Slot, ...
 * Extensions without a User Manager entry are listed without company nor department.
 *
 * The app proves it knows the SIP secret of its extension without ever sending it:
 *   X-MyPhone-Signature = HMAC-SHA256(key = SIP secret, message = "<extension>:<unix time>")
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

$bootstrap_settings = ['freepbx_auth' => false];
require getenv('MYPHONE_FREEPBX_CONF') ?: '/etc/freepbx.conf';

try {
    $freepbx = \FreePBX::Create();
    $db = $freepbx->Database;

    $query = $db->prepare("SELECT data FROM sip WHERE id = ? AND keyword = 'secret'");
    $query->execute([$extension]);
    $secret = (string)$query->fetchColumn();

    // Hash is always computed so an unknown extension can't be told from a wrong password
    $expected = hash_hmac('sha256', "$extension:$time", $secret === '' ? random_bytes(32) : $secret);
    if (!hash_equals($expected, strtolower($signature))) {
        reply(401, ['error' => 'unauthorized']);
    }

    $contacts = [];
    foreach ($db->query('SELECT extension, name FROM users')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $contacts[(string)$row['extension']] = [
            'extension' => (string)$row['extension'],
            'name' => trim((string)$row['name']),
            'company' => '',
            'department' => '',
            'title' => '',
        ];
    }

    foreach ($freepbx->Userman->getAllUsers() as $user) {
        $number = (string)($user['default_extension'] ?? '');
        if (!isset($contacts[$number])) {
            continue; // User without extension ("none"), can't be called
        }
        $name = trim((string)($user['displayname'] ?? ''));
        if ($name === '') {
            $name = trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? ''));
        }
        if ($name !== '') {
            $contacts[$number]['name'] = $name;
        }
        foreach (['company', 'department', 'title'] as $field) {
            $contacts[$number][$field] = trim((string)($user[$field] ?? ''));
        }
    }
} catch (\Throwable $e) {
    error_log('MyPhone directory: ' . $e->getMessage());
    reply(500, ['error' => 'internal']);
}

foreach ($contacts as &$contact) {
    if ($contact['name'] === '') {
        $contact['name'] = $contact['extension'];
    }
}
unset($contact);

reply(200, ['contacts' => array_values($contacts)]);
