<?php
/*
 * MyPhone - company directory for FreePBX
 *
 * Installed as /var/www/html/myphone/directory.php by the MyPhone module (see README-TR.md)
 *
 * People come from FreePBX's User Manager module:
 *   Company    -> Otel / Casino
 *   Department -> Resepsiyon, Slot, ...
 *   Cell phone, email, title. All of these may be synchronized from Active Directory.
 * and from Microsoft Entra ID when it is configured, which comes first (see cloud.php).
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
            'email' => '',
            'mobile' => '',
            'photo' => '',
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
        foreach (['company' => 'company', 'department' => 'department', 'title' => 'title', 'email' => 'email', 'mobile' => 'cell'] as $field => $source) {
            $contacts[$number][$field] = trim((string)($user[$source] ?? ''));
        }
    }

    $cloud = $freepbx->Config->get('ASTVARLIBDIR') . '/myphone-cloud.json';
    foreach (is_file($cloud) ? (array)json_decode((string)file_get_contents($cloud), true) : [] as $number => $person) {
        if (!isset($contacts[$number])) {
            continue; // Extension was deleted in the meantime
        }
        if (!$person['enabled']) {
            unset($contacts[$number]); // Has left the company
            continue;
        }
        foreach (['name', 'company', 'department', 'title', 'email', 'mobile'] as $field) {
            if ($person[$field] !== '') {
                $contacts[$number][$field] = $person[$field];
            }
        }
    }

    // The app only downloads a picture again when this changes
    $photos = $freepbx->Config->get('ASTVARLIBDIR') . '/myphone-photos';
    foreach ($contacts as $number => $contact) {
        if (is_file("$photos/$number.jpg")) {
            $contacts[$number]['photo'] = substr((string)md5_file("$photos/$number.jpg"), 0, 12);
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
