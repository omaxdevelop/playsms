<?php
defined('_SECURE_') or die('Forbidden');

/**
 * Pending route JSON keyed by smslog_id (set in sendsms_intercept, flushed in sendsms_intercept_after).
 */
$GLOBALS['g_lcr_pending_route'] = isset($GLOBALS['g_lcr_pending_route']) && is_array($GLOBALS['g_lcr_pending_route']) ? $GLOBALS['g_lcr_pending_route'] : array();
$GLOBALS['g_lcr_shadow_compare'] = isset($GLOBALS['g_lcr_shadow_compare']) && is_array($GLOBALS['g_lcr_shadow_compare']) ? $GLOBALS['g_lcr_shadow_compare'] : array();

function lcr_plugin_enabled()
{
	return core_plugin_get_status(1, 'feature', 'lcr') && lcr_tables_ready();
}

function lcr_registry_shadow_enabled()
{
	$r = registry_search(1, 'feature', 'lcr', 'shadow_mode');
	$v = isset($r['feature']['lcr']['shadow_mode']) ? $r['feature']['lcr']['shadow_mode'] : '';
	return ((string) $v === '1' || (string) $v === '2');
}

function lcr_hook_sendsms_intercept($sms_sender, $sms_footer, $sms_to, $sms_msg, $uid, $gpid, $sms_type, $unicode, $queue_code, $smsc, $smslog_id = 0)
{
	$ret = array();
	if (!lcr_plugin_enabled()) {
		return $ret;
	}
	$smslog_id = (int) $smslog_id;
	$uid = (int) $uid;

	if ($smsc && $smsc !== '_smsc_routed_' && $smsc !== '_smsc_supplied_') {
		if ($smslog_id) {
			$gw = gateway_get_smscbyname($smsc);
			$GLOBALS['g_lcr_pending_route'][$smslog_id] = array(
				'candidates' => array($smsc),
				'idx' => 0,
				'operator_id' => 0,
				'smsc_id' => (int) (isset($gw['id']) ? $gw['id'] : 0),
				'enable_failover' => 0,
				'strategy_used' => 'supplied'
			);
		}
		return $ret;
	}

	$op = null;
	if (function_exists('operator_resolve')) {
		$op = operator_resolve($sms_to, array());
	}
	$operator_id = ($op && !empty($op['operator_id'])) ? (int) $op['operator_id'] : 0;

	$pick = lcr_pick_smsc($uid, $operator_id, array());

	if (lcr_registry_shadow_enabled() && $smslog_id) {
		$GLOBALS['g_lcr_shadow_compare'][$smslog_id] = array(
			'lcr_smsc' => isset($pick['smsc']) ? $pick['smsc'] : '',
			'operator_id' => $operator_id,
			'strategy' => isset($pick['strategy_used']) ? $pick['strategy_used'] : ''
		);
		return $ret;
	}

	if (empty($pick['smsc'])) {
		return $ret;
	}

	$ret['modified'] = true;
	$ret['param']['smsc'] = $pick['smsc'];

	if ($smslog_id) {
		$GLOBALS['g_lcr_pending_route'][$smslog_id] = array(
			'candidates' => isset($pick['ordered_candidates']) ? $pick['ordered_candidates'] : array($pick['smsc']),
			'idx' => 0,
			'operator_id' => $operator_id,
			'smsc_id' => (int) $pick['smsc_id'],
			'enable_failover' => isset($pick['enable_failover']) ? (int) $pick['enable_failover'] : 1,
			'strategy_used' => isset($pick['strategy_used']) ? $pick['strategy_used'] : 'priority',
		);
	}

	lcr_route_decision_log(array(
		'ts' => time(),
		'smslog_id' => $smslog_id,
		'uid' => $uid,
		'to' => $sms_to,
		'operator_id' => $operator_id,
		'pick' => $pick
	));

	return $ret;
}

function lcr_hook_sendsms_intercept_after($status, $smslog_id, $p_status, $sms_sender, $sms_footer, $sms_to, $sms_msg, $uid, $gpid = 0, $sms_type = 'text', $unicode = 0, $queue_code = '', $smsc = '')
{
	$ret = array();
	$smslog_id = (int) $smslog_id;
	if (!lcr_plugin_enabled() || !$smslog_id) {
		return $ret;
	}

	if (isset($GLOBALS['g_lcr_pending_route'][$smslog_id])) {
		$meta = $GLOBALS['g_lcr_pending_route'][$smslog_id];
		unset($GLOBALS['g_lcr_pending_route'][$smslog_id]);
		$js = json_encode($meta);
		dba_query("UPDATE " . _DB_PREF_ . "_tblSMSOutgoing SET p_route_meta=? WHERE smslog_id=?", array($js, $smslog_id));
	}

	if (isset($GLOBALS['g_lcr_shadow_compare'][$smslog_id])) {
		$sh = $GLOBALS['g_lcr_shadow_compare'][$smslog_id];
		unset($GLOBALS['g_lcr_shadow_compare'][$smslog_id]);
		$legacy = $smsc ? $smsc : '';
		$sql = "INSERT INTO " . _DB_PREF_ . "_tblLcrShadowLog (c_timestamp,smslog_id,legacy_smsc,lcr_smsc,detail_json) VALUES (?,?,?,?,?)";
		dba_query($sql, array(time(), $smslog_id, $legacy, isset($sh['lcr_smsc']) ? $sh['lcr_smsc'] : '', json_encode($sh)));
	}

	return $ret;
}

function lcr_hook_setsmsdeliverystatus($smslog_id, $uid, $p_status)
{
	if (!lcr_plugin_enabled()) {
		return;
	}
	$smslog_id = (int) $smslog_id;
	$uid = (int) $uid;
	$p_status = (int) $p_status;
	$q = "SELECT p_smsc,p_route_meta FROM " . _DB_PREF_ . "_tblSMSOutgoing WHERE smslog_id=? AND uid=? LIMIT 1";
	$db_result = dba_query($q, array($smslog_id, $uid));
	if (!$db_result || !($row = dba_fetch_array($db_result))) {
		return;
	}
	$meta = array();
	if (!empty($row['p_route_meta'])) {
		$meta = json_decode($row['p_route_meta'], true);
	}
	if (!is_array($meta)) {
		$meta = array();
	}
	$operator_id = isset($meta['operator_id']) ? (int) $meta['operator_id'] : 0;
	$gw = gateway_get_smscbyname($row['p_smsc']);
	$smsc_id = (int) (isset($gw['id']) ? $gw['id'] : 0);
	if (!$smsc_id || !$operator_id) {
		return;
	}
	$win = (int) (floor(time() / 3600) * 3600);
	$t = _DB_PREF_ . '_tblSmscOperatorStat';
	if ($p_status === 3) {
		$sql = "INSERT INTO {$t} (smsc_id,operator_id,window_start,sent,delivered,failed,latency_ms) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE delivered=delivered+1,sent=sent+1";
		dba_query($sql, array($smsc_id, $operator_id, $win, 1, 1, 0, 0));
	} else if ($p_status === 1) {
		$sql = "INSERT INTO {$t} (smsc_id,operator_id,window_start,sent,delivered,failed,latency_ms) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE sent=sent+1";
		dba_query($sql, array($smsc_id, $operator_id, $win, 1, 0, 0, 0));
	} else if ($p_status === 2) {
		$sql = "INSERT INTO {$t} (smsc_id,operator_id,window_start,sent,delivered,failed,latency_ms) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE failed=failed+1,sent=sent+1";
		dba_query($sql, array($smsc_id, $operator_id, $win, 1, 0, 1, 0));
	}
}

