<?php
defined('_SECURE_') or die('Forbidden');

/**
 * HLR Lookups API — registry: hlrlookups_api_key, hlrlookups_api_url (optional base URL)
 */
function operator_provider_hlrlookups_query($msisdn)
{
	$r = registry_search(1, 'feature', 'operator', 'hlrlookups_api_key');
	$key = isset($r['feature']['operator']['hlrlookups_api_key']) ? trim($r['feature']['operator']['hlrlookups_api_key']) : '';
	if (!$key) {
		return null;
	}
	$r2 = registry_search(1, 'feature', 'operator', 'hlrlookups_api_url');
	$base = isset($r2['feature']['operator']['hlrlookups_api_url']) ? rtrim(trim($r2['feature']['operator']['hlrlookups_api_url']), '/') : 'https://api.hlrlookup.com';
	$url = $base . '/hlr/' . rawurlencode($msisdn) . '?apikey=' . rawurlencode($key);
	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_TIMEOUT, 10);
	$body = curl_exec($ch);
	curl_close($ch);
	if (!$body) {
		return null;
	}
	$j = json_decode($body, true);
	if (!is_array($j) || empty($j['operator_id'])) {
		// allow mcc/mnc style response
		if (!empty($j['mcc']) && !empty($j['mnc'])) {
			$q = "SELECT id FROM " . _DB_PREF_ . "_tblOperator WHERE mcc=? AND mnc=? AND is_active=1 LIMIT 1";
			$res = dba_query($q, array(preg_replace('/\D/', '', $j['mcc']), preg_replace('/\D/', '', $j['mnc'])));
			if ($res && ($row = dba_fetch_array($res))) {
				return array(
					'operator_id' => (int) $row['id'],
					'ported' => !empty($j['ported']) ? 1 : 0,
					'raw_response' => $body,
				);
			}
		}
		return null;
	}
	return array(
		'operator_id' => (int) $j['operator_id'],
		'ported' => !empty($j['ported']) ? 1 : 0,
		'raw_response' => $body,
	);
}
