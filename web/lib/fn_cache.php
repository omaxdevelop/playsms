<?php
defined('_SECURE_') or die('Forbidden');

/**
 * Tiny TTL cache: APCu if available, else process-local static array.
 */
function playsms_cache_get($key)
{
	$key = 'playsms:' . $key;
	if (function_exists('apcu_fetch')) {
		$ok = false;
		$v = apcu_fetch($key, $ok);
		return $ok ? $v : null;
	}
	global $_playsms_static_cache;
	if (!isset($_playsms_static_cache[$key])) {
		return null;
	}
	$e = $_playsms_static_cache[$key];
	if ($e['exp'] < time()) {
		unset($_playsms_static_cache[$key]);
		return null;
	}
	return $e['val'];
}

function playsms_cache_set($key, $value, $ttl = 60)
{
	$key = 'playsms:' . $key;
	if (function_exists('apcu_store')) {
		apcu_store($key, $value, (int) $ttl);
		return;
	}
	global $_playsms_static_cache;
	if (!is_array($_playsms_static_cache)) {
		$_playsms_static_cache = [];
	}
	$_playsms_static_cache[$key] = array(
		'val' => $value,
		'exp' => time() + (int) $ttl
	);
}

function playsms_cache_delete($key)
{
	$key = 'playsms:' . $key;
	if (function_exists('apcu_delete')) {
		apcu_delete($key);
	}
	global $_playsms_static_cache;
	if (isset($_playsms_static_cache[$key])) {
		unset($_playsms_static_cache[$key]);
	}
}
