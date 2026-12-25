#!/usr/bin/env php
<?php
/*
 * MyPhone - ring groups & follow me
 *
 * Runs FreePBX's own dialparties.agi, which handles strategies, do not disturb, call forward... Only two
 * answers it gets are changed: an iPhone that has to be woken up is added to the registered devices of an extension,
 * which is then available. If these questions can't be found in dialparties.agi any more, it runs unchanged.
 */
chdir(__DIR__);
set_include_path(__DIR__ . PATH_SEPARATOR . get_include_path());

$myphone_code = preg_replace('/^#!.*\R/', '', file_get_contents(__DIR__ . '/dialparties.agi'));
foreach ([
	'get_var($agi, "PJSIP_DIAL_CONTACTS(".substr($ds, 6).")")' => 'myphone_contacts($agi, substr($ds, 6), $extnum)',
	'get_var( $AGI, "EXTENSION_STATE($extnum@ext-local)" )' => 'myphone_state($AGI, $extnum)',
] as $myphone_search => $myphone_replacement) {
	$myphone_code = str_replace($myphone_search, $myphone_replacement, $myphone_code, $myphone_found);
	if (!$myphone_found) {
		fwrite(STDERR, "MyPhone: dialparties.agi has changed, iPhones may not be woken up by ring groups\n");
	}
}

/** Same as myphone-destination in functions.inc.php */
function myphone_contacts($agi, $endpoint, $extension)
{
	$contacts = get_var($agi, "PJSIP_DIAL_CONTACTS($endpoint)");
	$iphone = $agi->database_get('MYPHONE', $extension);
	if (empty($iphone['data'])) {
		return $contacts;
	}
	$others = array_filter(explode('&', (string)$contacts), fn($c) => $c !== '' && strpos($c, ';mp=') === false);
	return implode('&', array_merge($others, ["Local/$extension@myphone-wake"]));
}

/** A sleeping iPhone can be called. Without this, extensions without call waiting are left out of the group. */
function myphone_state($agi, $extension)
{
	$state = get_var($agi, "EXTENSION_STATE($extension@ext-local)");
	if (!in_array($state, ['UNAVAILABLE', 'UNKNOWN'], true)) {
		return $state;
	}
	$iphone = $agi->database_get('MYPHONE', $extension);
	$forward = $agi->database_get('CFU', $extension); // Forwarded when unavailable, as for a direct call
	return !empty($iphone['data']) && empty($forward['data']) ? 'NOT_INUSE' : $state;
}

eval('?>' . $myphone_code);
