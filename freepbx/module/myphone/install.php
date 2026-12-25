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
