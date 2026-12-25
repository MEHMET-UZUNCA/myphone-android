<?php
/*
 * MyPhone - picture of someone in the directory: photo.php?number=<extension>, see photos.php
 */

require __DIR__ . '/common.php';

$number = $_GET['number'] ?? '';
if (!is_string($number) || !preg_match('/^[0-9]{1,20}\z/', $number)) {
    reply(400, ['error' => 'number']);
}
[$freepbx] = authenticate(fn(string $extension, string $time) => "photo:$extension:$time:$number");

$file = $freepbx->Config->get('ASTVARLIBDIR') . "/myphone-photos/$number.jpg";
if (!is_file($file)) {
    reply(404, ['error' => 'none']);
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($file));
header('Cache-Control: no-store');
readfile($file);
