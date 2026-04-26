<?php
defined('_SECURE_') or die('Forbidden');

/**
 * @return bool
 */
function operator_tables_ready()
{
	static $ready = null;
	if ($ready !== null) {
		return $ready;
	}
	$ready = false;
	$t = _DB_PREF_ . '_tblOperator';
	$db_result = dba_query("SHOW TABLES LIKE ?", array($t));
	if ($db_result && dba_fetch_array($db_result)) {
		$ready = true;
	}
	return $ready;
}

function operator_hlr_cache_get($msisdn)
{
	if (!operator_tables_ready()) {
		return null;
	}
	$msisdn = core_sanitize_numeric($msisdn);
	if (!$msisdn) {
		return null;
	}
	$q = "SELECT h.*, o.country_id, o.operator_code, o.operator_name FROM " . _DB_PREF_ . "_tblHlrCache h INNER JOIN " . _DB_PREF_ . "_tblOperator o ON o.id=h.operator_id WHERE h.msisdn=? LIMIT 1";
	$db_result = dba_query($q, array($msisdn));
	if ($db_result && ($row = dba_fetch_array($db_result))) {
		return $row;
	}
	return null;
}

function operator_hlr_cache_put($msisdn, $operator_row, $ttl = 86400)
{
	if (!operator_tables_ready()) {
		return;
	}
	$msisdn = core_sanitize_numeric($msisdn);
	$op_id = (int) $operator_row['operator_id'];
	if (!$msisdn || !$op_id) {
		return;
	}
	$ported = (int) (isset($operator_row['ported']) ? $operator_row['ported'] : 0);
	$raw = isset($operator_row['raw_response']) ? $operator_row['raw_response'] : '';
	$exp = time() + (int) $ttl;
	$sql = "INSERT INTO " . _DB_PREF_ . "_tblHlrCache (msisdn,operator_id,ported,raw_response,expire_ts) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE operator_id=VALUES(operator_id),ported=VALUES(ported),raw_response=VALUES(raw_response),expire_ts=VALUES(expire_ts)";
	dba_query($sql, array($msisdn, $op_id, $ported, $raw, $exp));
}

/**
 * Longest-prefix match on tblOperatorPrefix joined with operator+country.
 * @return array|null
 */
function operator_match_by_prefix($msisdn)
{
	if (!operator_tables_ready()) {
		return null;
	}
	$msisdn = core_sanitize_numeric($msisdn);
	if (!$msisdn) {
		return null;
	}
	$cache_key = 'oprefix:' . $msisdn;
	if (($c = playsms_cache_get($cache_key)) !== null) {
		return $c;
	}
	$q = "SELECT p.prefix_len,p.prefix,o.id AS operator_id,o.country_id,o.operator_code,o.operator_name,o.mcc,o.mnc FROM " . _DB_PREF_ . "_tblOperatorPrefix p INNER JOIN " . _DB_PREF_ . "_tblOperator o ON o.id=p.operator_id AND o.is_active=1 WHERE ? LIKE CONCAT(p.prefix, '%') ORDER BY p.prefix_len DESC LIMIT 1";
	$db_result = dba_query($q, array($msisdn));
	$best = ($db_result && ($row = dba_fetch_array($db_result))) ? $row : null;
	playsms_cache_set($cache_key, $best, 30);
	return $best;
}

function operator_country_hlr_strategy($country_id)
{
	$country_id = (int) $country_id;
	if (!$country_id) {
		return 'off';
	}
	$q = "SELECT hlr_strategy FROM " . _DB_PREF_ . "_tblCountry WHERE country_id=? LIMIT 1";
	$db_result = dba_query($q, array($country_id));
	if ($db_result && ($row = dba_fetch_array($db_result))) {
		return $row['hlr_strategy'] ? $row['hlr_strategy'] : 'off';
	}
	return 'off';
}

function operator_country_hlr_enabled($country_id)
{
	$s = operator_country_hlr_strategy($country_id);
	return ($s === 'optional' || $s === 'required');
}

/**
 * @param string $msisdn
 * @param array $opts force_hlr, ttl
 * @return array|null normalized row with operator_id, country_id, operator_code, operator_name, source
 */
function operator_resolve($msisdn, $opts = array())
{
	if (!operator_tables_ready()) {
		return null;
	}
	$msisdn = core_sanitize_numeric($msisdn);
	if (!$msisdn) {
		return null;
	}
	$force_hlr = !empty($opts['force_hlr']);
	$cached = operator_hlr_cache_get($msisdn);
	if ($cached && (int) $cached['expire_ts'] > time()) {
		return operator_normalize_resolve_row($cached, 'hlr_cache');
	}
	$byPrefix = operator_match_by_prefix($msisdn);
	$strategy = $byPrefix ? operator_country_hlr_strategy($byPrefix['country_id']) : 'off';

	if ($force_hlr) {
		if ($hlr = operator_hlr_lookup($msisdn)) {
			operator_hlr_cache_put($msisdn, $hlr, isset($opts['ttl']) ? (int) $opts['ttl'] : 86400);
			return operator_normalize_resolve_row($hlr, 'hlr');
		}
		if ($byPrefix) {
			return operator_normalize_resolve_row($byPrefix, 'prefix');
		}
		return null;
	}

	if ($strategy === 'required') {
		if ($hlr = operator_hlr_lookup($msisdn)) {
			operator_hlr_cache_put($msisdn, $hlr, isset($opts['ttl']) ? (int) $opts['ttl'] : 86400);
			return operator_normalize_resolve_row($hlr, 'hlr');
		}
		if ($byPrefix) {
			return operator_normalize_resolve_row($byPrefix, 'prefix');
		}
		return null;
	}

	if ($strategy === 'optional' && !$byPrefix) {
		if ($hlr = operator_hlr_lookup($msisdn)) {
			operator_hlr_cache_put($msisdn, $hlr, isset($opts['ttl']) ? (int) $opts['ttl'] : 86400);
			return operator_normalize_resolve_row($hlr, 'hlr');
		}
	}

	if ($byPrefix) {
		return operator_normalize_resolve_row($byPrefix, 'prefix');
	}
	return null;
}

function operator_normalize_resolve_row($row, $source)
{
	return array(
		'operator_id' => (int) $row['operator_id'],
		'country_id' => (int) (isset($row['country_id']) ? $row['country_id'] : 0),
		'operator_code' => isset($row['operator_code']) ? $row['operator_code'] : '',
		'operator_name' => isset($row['operator_name']) ? $row['operator_name'] : '',
		'mcc' => isset($row['mcc']) ? $row['mcc'] : '',
		'mnc' => isset($row['mnc']) ? $row['mnc'] : '',
		'source' => $source
	);
}

/**
 * Calls first available provider_* function.
 * @return array|null operator_id keyed row for cache
 */
function operator_hlr_lookup($msisdn)
{
	$msisdn = core_sanitize_numeric($msisdn);
	$providers = array('operator_provider_twilio_lookup', 'operator_provider_hlrlookups_query');
	foreach ($providers as $fn) {
		if (function_exists($fn)) {
			$ret = call_user_func($fn, $msisdn);
			if ($ret && !empty($ret['operator_id'])) {
				return $ret;
			}
		}
	}
	return null;
}
