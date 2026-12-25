<?php
$target = FreePBX::Config()->get('AMPWEBROOT') . '/myphone';
foreach (['directory.php', 'push-token.php', 'common.php'] as $file) {
	@unlink("$target/$file");
}
@rmdir($target); // Only if empty
