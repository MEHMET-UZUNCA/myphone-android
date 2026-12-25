<?php
/*
 * MyPhone - company directory for FreePBX
 *
 * Installed as /var/www/html/myphone/directory.php by the MyPhone module (see README-TR.md)
 *
 * People come from FreePBX's User Manager module:
 *   Company    -> Otel / Casino
 *   Department -> Resepsiyon, Slot, ...
 * Extensions without a User Manager entry are listed without company nor department.
 */

require __DIR__ . '/common.php';

[$freepbx] = authenticate(fn(string $extension, string $time) => "$extension:$time");

try {
    $db = $freepbx->Database;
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
