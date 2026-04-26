<?php
defined('_SECURE_') or die('Forbidden');

/**
 * Optional Twilio Lookup — configure via registry uid=1 feature operator twilio_account_sid / twilio_auth_token
 * @return array|null operator_id keyed for operator_hlr_cache_put
 */
function operator_provider_twilio_lookup($msisdn)
{
	$r = registry_search(1, 'feature', 'operator', 'twilio_account_sid');
	$sid = isset($r['feature']['operator']['twilio_account_sid']) ? trim($r['feature']['operator']['twilio_account_sid']) : '';
	$r2 = registry_search(1, 'feature', 'operator', 'twilio_auth_token');
	$token = isset($r2['feature']['operator']['twilio_auth_token']) ? trim($r2['feature']['operator']['twilio_auth_token']) : '';
	if (!$sid || !$token || !function_exists('operator_match_by_prefix')) {
		return null;
	}
	$url = 'https://lookups.twilio.com/v1/PhoneNumbers/' . rawurlencode('+' . $msisdn);
	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_USERPWD, $sid . ':' . $token);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_TIMEOUT, 8);
	$body = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($code < 200 || $code >= 300 || !$body) {
		return null;
	}
	$j = json_decode($body, true);
	if (!is_array($j)) {
		return null;
	}
	$op_id = 0;
	if (!empty($j['carrier']['mobile_country_code']) && !empty($j['carrier']['mobile_network_code'])) {
		$mcc = preg_replace('/\D/', '', $j['carrier']['mobile_country_code']);
		$mnc = preg_replace('/\D/', '', $j['carrier']['mobile_network_code']);
		$q = "SELECT id FROM " . _DB_PREF_ . "_tblOperator WHERE mcc=? AND mnc=? AND is_active=1 LIMIT 1";
		$res = dba_query($q, array($mcc, $mnc));
		if ($res && ($row = dba_fetch_array($res))) {
			$op_id = (int) $row['id'];
		}
	}
	if (!$op_id) {
		return null;
	}
	return array(
		'operator_id' => $op_id,
		'ported' => !empty($j['carrier']['ported']) ? 1 : 0,
		'raw_response' => $body,
	);
}
