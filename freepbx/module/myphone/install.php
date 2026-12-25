<?php
// Publishes the pages used by the app: http://<pbx>/myphone/
$target = FreePBX::Config()->get('AMPWEBROOT') . '/myphone';
if (!is_dir($target) && !mkdir($target, 0755)) {
	throw new Exception("MyPhone: can't create $target");
}
foreach (glob(__DIR__ . '/web/*.php') as $file) {
	if (!copy($file, $target . '/' . basename($file))) {
		throw new Exception('MyPhone: can\'t copy ' . basename($file));
	}
}

// Pictures of the directory, see photos.php
$photos = FreePBX::Config()->get('ASTVARLIBDIR') . '/myphone-photos';
if (!is_dir($photos) && !mkdir($photos, 0750)) {
	throw new Exception("MyPhone: can't create $photos");
}
@chown($photos, FreePBX::Config()->get('AMPASTERISKWEBUSER')); // Installation may run as root, the job doesn't
FreePBX::Job()->addCommand('myphone', 'photos', 'php ' . escapeshellarg(__DIR__ . '/photos.php'), rand(0, 59) . ' * * * *', 300);
