<?php
$target = FreePBX::Config()->get('AMPWEBROOT') . '/myphone';
foreach (['directory.php', 'photo.php', 'push-token.php', 'common.php'] as $file) {
	@unlink("$target/$file");
}
@rmdir($target); // Only if empty

FreePBX::Job()->removeAllByModule('myphone');
$photos = FreePBX::Config()->get('ASTVARLIBDIR') . '/myphone-photos';
array_map('unlink', glob("$photos/*.jpg"));
@rmdir($photos);
@unlink(FreePBX::Config()->get('ASTVARLIBDIR') . '/myphone-cloud.json');
