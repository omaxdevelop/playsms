<?php
defined('_SECURE_') or die('Forbidden');

function billing_pro_plugin_enabled()
{
	return core_plugin_get_status(1, 'feature', 'billing_pro');
}

function billing_pro_tables_ready()
{
	static $ready = null;
	if ($ready !== null) {
		return $ready;
	}
	$ready = false;
	$t = _DB_PREF_ . '_tblBillingPro';
	$db_result = dba_query("SHOW TABLES LIKE ?", array($t));
	if ($db_result && dba_fetch_array($db_result)) {
		$ready = true;
	}
	return $ready;
}

function billing_pro_active()
{
	return billing_pro_plugin_enabled() && billing_pro_tables_ready();
}

function billing_pro_adhoc_get($uid)
{
	$uid = (int) $uid;
	if (!$uid) {
		return 0.0;
	}
	$db_result = dba_query("SELECT adhoc_credit FROM " . _DB_PREF_ . "_tblUser WHERE flag_deleted='0' AND uid=?", array($uid));
	if ($db_result && ($row = dba_fetch_array($db_result))) {
		return (float) $row['adhoc_credit'];
	}
	return 0.0;
}

function billing_pro_adhoc_set($uid, $balance)
{
	$uid = (int) $uid;
	$balance = (float) $balance;
	if (!$uid) {
		return false;
	}
	return (bool) dba_affected_rows(
		"UPDATE " . _DB_PREF_ . "_tblUser SET c_timestamp=?, adhoc_credit=? WHERE uid=? AND flag_deleted='0'",
		array(time(), $balance, $uid)
	);
}

function billing_pro_sms_count($uid, $sms_len, $unicode)
{
	global $core_config;
	$user = user_getdatabyuid($uid);
	$length = ($unicode ? 70 : 160);
	$minus = ($unicode ? 3 : 7);
	if ($unicode && !empty($user['opt']['enable_credit_unicode'])) {
		$length = 140;
	}
	$count = 1;
	if ($sms_len > $length) {
		$count = (int) ceil($sms_len / ($length - $minus));
	}
	return max(1, $count);
}

/**
 * Sell rate precedence: (uid,op,smsc) -> (uid,op,0) -> (0,op,smsc) -> (0,op,0) -> (0,0,0) -> main default_rate
 * @return array rate, currency
 */
function rate_pro_resolve($uid, $operator_id, $smsc_id, $now_ts = null)
{
	global $core_config;
	if ($now_ts === null) {
		$now_ts = time();
	}
	$uid = (int) $uid;
	$operator_id = (int) $operator_id;
	$smsc_id = (int) $smsc_id;
	$bucket = (int) floor($now_ts / 60);
	$ck = 'ratepro:' . $uid . ':' . $operator_id . ':' . $smsc_id . ':' . $bucket;
	if (($cached = playsms_cache_get($ck)) !== null) {
		return $cached;
	}
	$pairs = array(
		array($uid, $operator_id, $smsc_id),
		array($uid, $operator_id, 0),
		array(0, $operator_id, $smsc_id),
		array(0, $operator_id, 0),
		array(0, 0, 0),
	);
	$default_rate = (float) (isset($core_config['main']['default_rate']) ? $core_config['main']['default_rate'] : 0);
	$out = array('rate' => $default_rate, 'currency' => 'BAM');
	$sql = "SELECT rate,currency FROM " . _DB_PREF_ . "_tblSellRate WHERE uid=? AND operator_id=? AND smsc_id=? AND is_active=1 AND effective_from<=? ORDER BY effective_from DESC LIMIT 1";
	foreach ($pairs as $p) {
		$db_result = dba_query($sql, array($p[0], $p[1], $p[2], $now_ts));
		if ($db_result && ($row = dba_fetch_array($db_result))) {
			$out = array('rate' => (float) $row['rate'], 'currency' => $row['currency'] ? $row['currency'] : 'BAM');
			break;
		}
	}
	playsms_cache_set($ck, $out, 55);
	return $out;
}

function billing_pro_buy_rate($smsc_id, $operator_id, $now_ts = null)
{
	if ($now_ts === null) {
		$now_ts = time();
	}
	$smsc_id = (int) $smsc_id;
	$operator_id = (int) $operator_id;
	if (!$smsc_id || !$operator_id) {
		return array('rate' => 0.0, 'currency' => 'BAM');
	}
	$sql = "SELECT rate,currency FROM " . _DB_PREF_ . "_tblBuyRate WHERE smsc_id=? AND operator_id=? AND is_active=1 AND effective_from<=? ORDER BY effective_from DESC LIMIT 1";
	$db_result = dba_query($sql, array($smsc_id, $operator_id, $now_ts));
	if ($db_result && ($row = dba_fetch_array($db_result))) {
		return array('rate' => (float) $row['rate'], 'currency' => $row['currency'] ? $row['currency'] : 'BAM');
	}
	return array('rate' => 0.0, 'currency' => 'BAM');
}

function billing_pro_fx_to_user($uid, $amount, $from_ccy)
{
	$user = user_getdatabyuid($uid);
	$to = isset($user['billing_currency']) ? trim($user['billing_currency']) : '';
	if (!$to || !$from_ccy || strtoupper($from_ccy) === strtoupper($to)) {
		return (float) $amount;
	}
	$now = time();
	$sql = "SELECT rate FROM " . _DB_PREF_ . "_tblFxRate WHERE from_ccy=? AND to_ccy=? AND valid_from<=? ORDER BY valid_from DESC LIMIT 1";
	$db_result = dba_query($sql, array(strtoupper($from_ccy), strtoupper($to), $now));
	if ($db_result && ($row = dba_fetch_array($db_result))) {
		return (float) $amount * (float) $row['rate'];
	}
	return (float) $amount;
}

function billing_pro_compute_charges($uid, $sms_len, $unicode, $sms_to, $smsc_id = 0)
{
	$op = null;
	if (function_exists('operator_resolve')) {
		$op = operator_resolve($sms_to, array());
	}
	$operator_id = ($op && !empty($op['operator_id'])) ? (int) $op['operator_id'] : 0;
	$count = billing_pro_sms_count($uid, $sms_len, $unicode);
	$sell = rate_pro_resolve($uid, $operator_id, (int) $smsc_id);
	$rate = (float) $sell['rate'];
	$charge = $count * $rate;
	$charge = billing_pro_fx_to_user($uid, $charge, $sell['currency']);
	return array($count, $rate, $charge, $operator_id, $sell['currency']);
}

function billing_pro_hook_rate_getbyprefix($sms_to)
{
	if (!billing_pro_active()) {
		return;
	}
	$op = function_exists('operator_resolve') ? operator_resolve($sms_to, array()) : null;
	$operator_id = ($op && !empty($op['operator_id'])) ? (int) $op['operator_id'] : 0;
	$sell = rate_pro_resolve(0, $operator_id, 0);
	return (float) $sell['rate'];
}

function billing_pro_hook_rate_getcharges($uid, $sms_len, $unicode, $sms_to)
{
	if (!billing_pro_active()) {
		return;
	}
	list($count, $rate, $charge, , ) = billing_pro_compute_charges((int) $uid, $sms_len, $unicode, $sms_to, 0);
	return array($count, $rate, $charge);
}

function billing_pro_hook_rate_cansend($username, $sms_len, $unicode, $sms_to)
{
	if (!billing_pro_active()) {
		return;
	}
	if (!empty($GLOBALS['playsms_skip_billing'])) {
		return true;
	}
	global $DBA_PDO;
	$uid = user_username2uid($username);
	if (!$uid) {
		return false;
	}
	list($count, $rate, $charge, , ) = billing_pro_compute_charges($uid, $sms_len, $unicode, $sms_to, 0);
	$parent_uid = (int) user_getparentbyuid($uid);

	try {
		$DBA_PDO->beginTransaction();
		$targets = array($uid);
		if ($parent_uid) {
			$targets[] = $parent_uid;
		}
		$credits = array();
		foreach ($targets as $tuid) {
			$res = dba_query("SELECT uid, adhoc_credit FROM " . _DB_PREF_ . "_tblUser WHERE flag_deleted='0' AND uid=? FOR UPDATE", array($tuid));
			if (!$res || !($row = dba_fetch_array($res))) {
				throw new Exception('user');
			}
			$credits[$tuid] = (float) $row['adhoc_credit'];
		}
		if ($parent_uid) {
			if (($credits[$uid] - $charge) < 0 || ($credits[$parent_uid] - $charge) < 0) {
				$DBA_PDO->rollBack();
				return false;
			}
			billing_pro_adhoc_set($uid, $credits[$uid] - $charge);
			billing_pro_adhoc_set($parent_uid, $credits[$parent_uid] - $charge);
		} else {
			if (($credits[$uid] - $charge) < 0) {
				$DBA_PDO->rollBack();
				return false;
			}
			billing_pro_adhoc_set($uid, $credits[$uid] - $charge);
		}
		$DBA_PDO->commit();
		return true;
	} catch (\Exception $e) {
		if ($DBA_PDO->inTransaction()) {
			$DBA_PDO->rollBack();
		}
		return false;
	}
}

function billing_pro_hook_rate_getusercredit($username)
{
	if (!billing_pro_active()) {
		return;
	}
	$uid = user_username2uid($username);
	if (!$uid) {
		return 0.0;
	}
	return billing_pro_adhoc_get($uid);
}

function billing_pro_hook_rate_addusercredit($uid, $amount = 0)
{
	if (!billing_pro_active()) {
		return;
	}
	$uid = (int) $uid;
	$amount = (float) $amount;
	$cur = billing_pro_adhoc_get($uid);
	return billing_pro_adhoc_set($uid, $cur + $amount) ? true : false;
}

function billing_pro_hook_rate_deductusercredit($uid, $amount = 0)
{
	if (!billing_pro_active()) {
		return;
	}
	$amount = -1 * abs((float) $amount);
	return billing_pro_hook_rate_addusercredit($uid, $amount);
}

function billing_pro_hook_billing_post($smslog_id, $rate, $count, $charge, $uid, $parent_uid)
{
	if (!billing_pro_active()) {
		return;
	}
	// Extended billing row is created in billing_pro_hook_billing_deduct
	return true;
}

function billing_pro_hook_billing_deduct($smslog_id)
{
	if (!billing_pro_active()) {
		return;
	}
	$smslog_id = (int) $smslog_id;
	$db_result = dba_query("SELECT p_dst,p_footer,p_msg,uid,parent_uid,unicode,p_smsc,p_route_meta FROM " . _DB_PREF_ . "_tblSMSOutgoing WHERE smslog_id=?", array($smslog_id));
	if (!$db_result || !($row = dba_fetch_array($db_result))) {
		return false;
	}
	$p_dst = stripslashes($row['p_dst']);
	$p_msg = stripslashes($row['p_msg']);
	$p_footer = stripslashes($row['p_footer']);
	$uid = (int) $row['uid'];
	$parent_uid = (int) $row['parent_uid'];
	$unicode = (int) $row['unicode'];
	if (!$p_dst || !$p_msg || !$uid) {
		return false;
	}
	$gw = gateway_get_smscbyname($row['p_smsc']);
	$smsc_id = (int) (isset($gw['id']) ? $gw['id'] : 0);
	$meta = array();
	if (!empty($row['p_route_meta'])) {
		$meta = json_decode($row['p_route_meta'], true);
	}
	$operator_id = (is_array($meta) && !empty($meta['operator_id'])) ? (int) $meta['operator_id'] : 0;
	if (!$operator_id && function_exists('operator_resolve')) {
		$op = operator_resolve($p_dst, array());
		if ($op && !empty($op['operator_id'])) {
			$operator_id = (int) $op['operator_id'];
		}
	}
	list($count, $sell_rate, $sell_charge, , ) = billing_pro_compute_charges($uid, core_smslen($p_msg . $p_footer), $unicode, $p_dst, $smsc_id);
	$buy = billing_pro_buy_rate($smsc_id, $operator_id);
	$buy_rate = (float) $buy['rate'];
	$buy_charge = $count * $buy_rate;
	$buy_charge = billing_pro_fx_to_user($uid, $buy_charge, $buy['currency']);
	$margin = $sell_charge - $buy_charge;
	$ts = time();
	$sql = "INSERT INTO " . _DB_PREF_ . "_tblBillingPro (c_timestamp,smslog_id,uid,parent_uid,smsc_id,operator_id,count,buy_rate,sell_rate,buy_charge,sell_charge,margin,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)";
	$id = dba_insert_id($sql, array($ts, $smslog_id, $uid, $parent_uid, $smsc_id, $operator_id, $count, $buy_rate, $sell_rate, $buy_charge, $sell_charge, $margin));
	return (bool) $id;
}

function billing_pro_hook_billing_rollback($smslog_id)
{
	return billing_pro_hook_billing_refund($smslog_id);
}

function billing_pro_hook_billing_finalize($smslog_id)
{
	if (!billing_pro_active()) {
		return;
	}
	$n = dba_affected_rows("UPDATE " . _DB_PREF_ . "_tblBillingPro SET status=1 WHERE smslog_id=? AND status=0", array((int) $smslog_id));
	return $n > 0;
}

function billing_pro_hook_billing_refund($smslog_id)
{
	if (!billing_pro_active()) {
		return;
	}
	$smslog_id = (int) $smslog_id;
	$res = dba_query("SELECT status FROM " . _DB_PREF_ . "_tblBillingPro WHERE smslog_id=? LIMIT 1", array($smslog_id));
	if (!$res || !($row = dba_fetch_array($res))) {
		return false;
	}
	if ((int) $row['status'] === 2) {
		return false;
	}
	// Bill-on-submit: mark row voided (status=2) without restoring adhoc_credit.
	dba_affected_rows("UPDATE " . _DB_PREF_ . "_tblBillingPro SET status=2 WHERE smslog_id=?", array($smslog_id));
	return true;
}

function billing_pro_hook_billing_getdata($smslog_id)
{
	if (!billing_pro_active()) {
		return;
	}
	$res = dba_query("SELECT * FROM " . _DB_PREF_ . "_tblBillingPro WHERE smslog_id=? LIMIT 1", array((int) $smslog_id));
	if ($res && ($row = dba_fetch_array($res))) {
		return array(
			'id' => (int) $row['id'],
			'smslog_id' => (int) $smslog_id,
			'post_datetime' => (string) $row['c_timestamp'],
			'status' => (int) $row['status'],
			'rate' => (float) $row['sell_rate'],
			'credit' => 0,
			'count' => (int) $row['count'],
			'charge' => (float) $row['sell_charge']
		);
	}
	return array();
}

function billing_pro_hook_billing_getdata_by_uid($uid)
{
	if (!billing_pro_active()) {
		return;
	}
	$ret = array();
	$res = dba_query("SELECT * FROM " . _DB_PREF_ . "_tblBillingPro WHERE uid=?", array((int) $uid));
	if ($res) {
		while ($row = dba_fetch_array($res)) {
			$ret[] = array(
				'id' => (int) $row['id'],
				'smslog_id' => (int) $row['smslog_id'],
				'post_datetime' => (string) $row['c_timestamp'],
				'rate' => (float) $row['sell_rate'],
				'credit' => 0,
				'count' => (int) $row['count'],
				'charge' => (float) $row['sell_charge']
			);
		}
	}
	return $ret;
}

function billing_pro_hook_setsmsdeliverystatus($smslog_id, $uid, $p_status)
{
	if (!billing_pro_active()) {
		return;
	}
	$smslog_id = (int) $smslog_id;
	$p_status = (int) $p_status;
	$res = dba_query("SELECT id FROM " . _DB_PREF_ . "_tblBillingPro WHERE smslog_id=? LIMIT 1", array($smslog_id));
	if (!$res || !dba_fetch_array($res)) {
		return;
	}
	if ($p_status === 2) {
		$r2 = dba_query("SELECT p_route_meta FROM " . _DB_PREF_ . "_tblSMSOutgoing WHERE smslog_id=?", array($smslog_id));
		$meta = array();
		if ($r2 && ($rw = dba_fetch_array($r2)) && !empty($rw['p_route_meta'])) {
			$meta = json_decode($rw['p_route_meta'], true);
		}
		$en = (is_array($meta) && !empty($meta['enable_failover'])) ? (int) $meta['enable_failover'] : 0;
		if ($en && function_exists('lcr_failover_resend')) {
			lcr_failover_resend($smslog_id);
		}
	}
}

