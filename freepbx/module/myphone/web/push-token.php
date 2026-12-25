<?php
/*
 * MyPhone - remembers which iPhone must be woken up for an extension.
 *
 * POST token=<hexadecimal token, empty when logging out>&environment=<prod|dev>
 * Same headers as directory.php, but the signed message is "push:<extension>:<unix time>:<environment>:<token>"
 */
require __DIR__ . '/common.php';

$token = strtolower((string)($_POST['token'] ?? ''));
$environment = (string)($_POST['environment'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !in_array($environment, ['prod', 'dev'], true)
    || !preg_match('/^([0-9a-f]{64,200})?\z/', $token)) {
    reply(400, ['error' => 'invalid']);
}

[$freepbx, $extension] = authenticate(fn(string $extension, string $time) => "push:$extension:$time:$environment:$token");

try {
    $manager = $freepbx->astman;
    if (!$manager || !$manager->connected()) {
        throw new RuntimeException('Asterisk manager is not connected');
    }
    if ($token === '') {
        $manager->database_del('MYPHONE', $extension);
    } else {
        // A phone only belongs to the last extension which used it
        foreach ((array)$manager->database_show('MYPHONE') as $key => $value) {
            if (substr((string)$value, -strlen(":$token")) === ":$token" && $key !== "/MYPHONE/$extension") {
                $manager->database_del('MYPHONE', basename($key));
            }
        }
        $manager->database_put('MYPHONE', $extension, "$environment:$token");
    }
} catch (\Throwable $e) {
    error_log('MyPhone push token: ' . $e->getMessage());
    reply(500, ['error' => 'internal']);
}
reply(200, ['ok' => true]);
