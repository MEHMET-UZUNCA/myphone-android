<?php
/*
 * MyPhone - wakes up iPhones when they are called.
 *
 * iOS suspends the app when it isn't displayed, so nothing is registered on the PBX. When an extension having an
 * iPhone (DB(MYPHONE/<extension>), see web/push-token.php) is dialed, its destination becomes
 * Local/<extension>@myphone-wake: Apple is asked to wake the phone up, and the call is sent to it once it has
 * registered again. Other devices of that extension, or of the ring group, start ringing right away.
 *
 * To know which registration is the fresh one, the app adds the id it received from Apple to its contact: ;mp=<id>
 */

const MYPHONE_WAKE_SECONDS = 20;

function myphone_get_config($engine)
{
	global $ext;
	if ($engine === 'asterisk') {
		myphone_dialplan($ext);
	}
}

function myphone_dialplan($ext)
{
	// Single extension: right after its registered devices have been fetched, before giving up if there aren't any
	myphone_splice($ext, 'macro-dial-one', 'dstring', 'docheck', [
		new ext_gosub('1', 's', 'myphone-destination', '${CUT(DEVICES,&,${ITER})},${THISDIAL}'),
		new ext_setvar('THISDIAL', '${GOSUB_RETVAL}'),
	]);
	// Ring groups & follow me. Unchanged as long as there isn't any iPhone. This also replaces DIALPARTIESDIALPLAN
	// of Advanced Settings: groups don't ring at all with it, as it loses the list of extensions (core 17.0)
	if (myphone_has_tag($ext, 'macro-dial', 's', 'dial')) {
		$original = preg_replace('/^AGI\((.*)\)$/', '$1', (new ext_agi('dialparties.agi'))->output());
		$ext->replace('macro-dial', 's', 'dial', new extension(
			'AGI(${IF($[0${DB_KEYCOUNT(MYPHONE)}>0]?myphone-dialparties.php:' . $original . ')})'
		));
	}

	// Groups & follow me asking for a confirmation dial each device there
	myphone_splice($ext, 'ext-local-confirm', '_LC-.', 'dial', [
		new ext_gosub('1', 's', 'myphone-destination', '${EXTEN:3},${THISDIAL}'),
		new ext_setvar('THISDIAL', '${GOSUB_RETVAL}'),
	], 0);

	// ARG1: extension, ARG2: its registered devices. Returns what must be dialed.
	$c = 'myphone-destination';
	$ext->add($c, 's', '', new ext_gotoif('$["${DB(MYPHONE/${ARG1})}"=""]', 'unchanged'));
	$ext->add($c, 's', '', new ext_gosub('1', 's', 'myphone-contacts', '${ARG1},'));
	$ext->add($c, 's', '', new ext_return('${MYPHONE_OTHERS}Local/${ARG1}@myphone-wake'));
	$ext->add($c, 's', 'unchanged', new ext_return('${ARG2}'));

	// Splits devices of extension ARG1: MYPHONE_OTHERS (each followed by &), MYPHONE_IPHONE (last registered one)
	// and MYPHONE_FRESH, the iPhone woken up by call ARG2
	$c = 'myphone-contacts';
	$ext->add($c, 's', '', new ext_setvar('LOCAL(all)', '${PJSIP_DIAL_CONTACTS(${ARG1})}'));
	$ext->add($c, 's', '', new ext_setvar('LOCAL(i)', '0'));
	$ext->add($c, 's', '', new ext_setvar('MYPHONE_OTHERS', ''));
	$ext->add($c, 's', '', new ext_setvar('MYPHONE_IPHONE', ''));
	$ext->add($c, 's', '', new ext_setvar('MYPHONE_FRESH', ''));
	$ext->add($c, 's', 'next', new ext_setvar('i', '$[${i}+1]'));
	$ext->add($c, 's', '', new ext_setvar('LOCAL(one)', '${CUT(all,&,${i})}'));
	$ext->add($c, 's', '', new ext_gotoif('$["${one}"=""]', 'end'));
	$ext->add($c, 's', '', new ext_gotoif('$[${REGEX("\\;mp=" ${one})}]', 'iphone'));
	$ext->add($c, 's', '', new ext_setvar('MYPHONE_OTHERS', '${MYPHONE_OTHERS}${one}&'));
	$ext->add($c, 's', '', new ext_goto('next'));
	$ext->add($c, 's', 'iphone', new ext_setvar('MYPHONE_IPHONE', '${one}'));
	$ext->add($c, 's', '', new ext_gotoif('$["${ARG2}"=""]', 'next'));
	$ext->add($c, 's', '', new ext_execif('$[${REGEX("\\;mp=${ARG2}([^0-9]|$)" ${one})}]', 'Set', 'MYPHONE_FRESH=${one}'));
	$ext->add($c, 's', '', new ext_goto('next'));
	$ext->add($c, 's', 'end', new ext_return(''));

	// One leg per iPhone, so nobody waits for it to wake up
	$c = 'myphone-wake';
	foreach (['_X', '_X.'] as $e) {
		$ext->add($c, $e, '', new ext_setvar('MYPHONE_ID', '${EPOCH}${RAND(100000,999999)}'));
		$ext->add($c, $e, '', new ext_ringing());
		$ext->add($c, $e, '', new ext_setvar('MYPHONE_PUSH', 'FAILED'));
		// Not ext_agi, which may send it to FreePBX's FastAGI server
		$ext->add($c, $e, '', new extension('AGI(myphone-push.php,${EXTEN},${MYPHONE_ID})'));
		$ext->add($c, $e, '', new ext_setvar('MYPHONE_UNTIL', '$[${EPOCH}+' . MYPHONE_WAKE_SECONDS . ']'));
		$ext->add($c, $e, 'wait', new ext_gosub('1', 's', 'myphone-contacts', '${EXTEN},${MYPHONE_ID}'));
		$ext->add($c, $e, '', new ext_gotoif('$["${MYPHONE_FRESH}"!=""]', 'fresh'));
		$ext->add($c, $e, '', new ext_gotoif('$["${MYPHONE_PUSH}"!="OK" | ${EPOCH}>=${MYPHONE_UNTIL}]', 'fallback'));
		$ext->add($c, $e, '', new ext_wait('0.3'));
		$ext->add($c, $e, '', new ext_goto('wait'));
		$ext->add($c, $e, 'fresh', new ext_dial('${MYPHONE_FRESH}', ',b(myphone-header^s^1(${MYPHONE_ID}))'));
		$ext->add($c, $e, '', new ext_hangup('${HANGUPCAUSE}'));
		// Apple can't be reached or the phone didn't answer: the app may still be displayed & registered
		$ext->add($c, $e, 'fallback', new ext_gotoif('$["${MYPHONE_IPHONE}"=""]', 'offline'));
		$ext->add($c, $e, '', new ext_dial('${MYPHONE_IPHONE}', ',b(myphone-header^s^1(${MYPHONE_ID}))'));
		$ext->add($c, $e, '', new ext_hangup('${HANGUPCAUSE}'));
		$ext->add($c, $e, 'offline', new ext_hangup('20')); // Subscriber absent
	}

	$c = 'myphone-header';
	$ext->add($c, 's', '', new ext_setvar('PJSIP_HEADER(add,X-MyPhone-Call)', '${ARG1}'));
	$ext->add($c, 's', '', new ext_return(''));
}

/** Is this part of core's dialplan the expected one? */
function myphone_has_tag($ext, $context, $exten, $tag)
{
	foreach ($ext->_exts[$context][" $exten "] ?? [] as $line) {
		if ($line['tag'] === $tag) {
			return true;
		}
	}
	if (function_exists('freepbx_log')) {
		freepbx_log(FPBX_LOG_ERROR, "MyPhone: [$context] $exten,$tag not found, iPhones won't be woken up by these calls");
	}
	return false;
}

/** Inserts commands before $tag ($offset: -1 is one line earlier). Does nothing if core's dialplan isn't the expected one. */
function myphone_splice($ext, $context, $exten, $tag, array $commands, int $offset = -1)
{
	if (!myphone_has_tag($ext, $context, $exten, $tag)) {
		return;
	}
	foreach ($commands as $command) {
		// $tag moves down each time, so the order is kept
		$ext->splice($context, $exten, $tag, $command, '', $offset);
	}
}
