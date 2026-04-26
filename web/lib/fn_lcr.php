<?php
defined('_SECURE_') or die('Forbidden');

function lcr_tables_ready()
{
	static $ready = null;
	if ($ready !== null) {
		return $ready;
	}
	$ready = false;
	$t = _DB_PREF_ . '_tblRoute';
	$db_result = dba_query("SHOW TABLES LIKE ?", array($t));
	if ($db_result && dba_fetch_array($db_result)) {
		$ready = true;
	}
	return $ready;
}

/**
 * Load active routes for uid (parent for subuser) then global uid=0.
 * @return array list of rows with smsc_id, smsc_name, priority, weight, strategy
 */
function lcr_load_routes($uid, $operator_id)
{
	$uid = (int) $uid;
	$operator_id = (int) $operator_id;
	$user = user_getdatabyuid($uid);
	$q_uid = $uid;
	if (isset($user['status']) && (int) $user['status'] === 4 && !empty($user['parent_uid'])) {
		$q_uid = (int) $user['parent_uid'];
	}
	$cache_key = 'lcr_r:' . $q_uid . ':' . $operator_id;
	if (($cached = playsms_cache_get($cache_key)) !== null) {
		return $cached;
	}
	$routes = array();
	$sql = "SELECT r.*, g.name AS smsc_name FROM " . _DB_PREF_ . "_tblRoute r INNER JOIN " . _DB_PREF_ . "_tblGateway g ON g.id=r.smsc_id WHERE r.is_active=1 AND r.operator_id=? AND r.uid=? ORDER BY r.priority ASC, r.id ASC";
	$db_result = dba_query($sql, array($operator_id, $q_uid));
	if ($db_result) {
		while ($row = dba_fetch_array($db_result)) {
			$routes[] = $row;
		}
	}
	if (!$routes && $q_uid) {
		$db_result = dba_query($sql, array($operator_id, 0));
		if ($db_result) {
			while ($row = dba_fetch_array($db_result)) {
				$routes[] = $row;
			}
		}
	}
	playsms_cache_set($cache_key, $routes, 45);
	return $routes;
}

function lcr_buy_rate_for($smsc_id, $operator_id, $now_ts = null)
{
	if ($now_ts === null) {
		$now_ts = time();
	}
	$sql = "SELECT rate FROM " . _DB_PREF_ . "_tblBuyRate WHERE smsc_id=? AND operator_id=? AND is_active=1 AND effective_from<=? ORDER BY effective_from DESC LIMIT 1";
	$db_result = dba_query($sql, array($smsc_id, $operator_id, $now_ts));
	if ($db_result && ($r = dba_fetch_array($db_result))) {
		return (float) $r['rate'];
	}
	return null;
}

function lcr_quality_score($smsc_id, $operator_id)
{
	$since = time() - 86400;
	$sql = "SELECT SUM(sent) AS s,SUM(delivered) AS d,SUM(failed) AS f FROM " . _DB_PREF_ . "_tblSmscOperatorStat WHERE smsc_id=? AND operator_id=? AND window_start>=?";
	$db_result = dba_query($sql, array($smsc_id, $operator_id, $since));
	if ($db_result && ($r = dba_fetch_array($db_result))) {
		$d = (int) $r['d'];
		$f = (int) $r['f'];
		$t = $d + $f;
		if ($t < 1) {
			return 0.5;
		}
		return $d / $t;
	}
	return 0.5;
}

/**
 * @param int $uid
 * @param int $operator_id
 * @param array $context optional keys: strategy_override, min_quality
 * @return array smsc_name, smsc_id, ordered_candidates (names), strategy_used
 */
function lcr_pick_smsc($uid, $operator_id, $context = array())
{
	if (!lcr_tables_ready()) {
		return array(
			'smsc' => '',
			'smsc_id' => 0,
			'ordered_candidates' => array(),
			'strategy_used' => 'none',
			'enable_failover' => 0
		);
	}
	$operator_id = (int) $operator_id;
	$routes = lcr_load_routes($uid, $operator_id);
	if (!$routes && $operator_id) {
		$routes = lcr_load_routes($uid, 0);
	}
	if (!$routes) {
		return array(
			'smsc' => '',
			'smsc_id' => 0,
			'ordered_candidates' => array(),
			'strategy_used' => 'empty',
			'enable_failover' => 0
		);
	}
	$enable_failover = (int) $routes[0]['enable_failover'];
	$strategy = isset($context['strategy_override']) ? $context['strategy_override'] : $routes[0]['strategy'];
	$minq = isset($context['min_quality']) ? (float) $context['min_quality'] : 0.01;

	$work = $routes;
	foreach ($work as &$r) {
		$r['buy'] = lcr_buy_rate_for((int) $r['smsc_id'], $operator_id);
		if ($r['buy'] === null) {
			$r['buy'] = 999999.0;
		}
		$r['quality'] = lcr_quality_score((int) $r['smsc_id'], $operator_id);
	}
	unset($r);

	if ($strategy === 'lcr') {
		usort($work, function ($a, $b) {
			if ($a['buy'] == $b['buy']) {
				return (int) $a['priority'] - (int) $b['priority'];
			}
			return $a['buy'] < $b['buy'] ? -1 : 1;
		});
	} else if ($strategy === 'weighted') {
		$tw = 0;
		foreach ($work as $r) {
			$tw += max(1, (int) $r['weight']);
		}
		$pick = lcr_weighted_pick($work, $tw);
		$work = array($pick);
	} else if ($strategy === 'quality') {
		usort($work, function ($a, $b) {
			$qa = (float) $a['quality'];
			$qb = (float) $b['quality'];
			if ($qa == $qb) {
				return (int) $a['priority'] - (int) $b['priority'];
			}
			return $qa > $qb ? -1 : 1;
		});
	} else {
		usort($work, function ($a, $b) {
			return (int) $a['priority'] - (int) $b['priority'];
		});
	}

	$filtered = array();
	foreach ($work as $r) {
		if ((float) $r['quality'] + 1e-9 >= $minq) {
			$filtered[] = $r;
		}
	}
	if (!$filtered) {
		$filtered = $work;
	}

	$candidates = array();
	foreach ($filtered as $r) {
		$candidates[] = $r['smsc_name'];
	}
	$first = $filtered[0];

	return array(
		'smsc' => $first['smsc_name'],
		'smsc_id' => (int) $first['smsc_id'],
		'ordered_candidates' => $candidates,
		'strategy_used' => $strategy,
		'enable_failover' => $enable_failover
	);
}

function lcr_weighted_pick($rows, $total_weight)
{
	$r = (float) (mt_rand() / mt_getrandmax()) * (float) $total_weight;
	$acc = 0.0;
	foreach ($rows as $row) {
		$acc += max(1, (int) $row['weight']);
		if ($r <= $acc) {
			return $row;
		}
	}
	return $rows[0];
}

function lcr_route_decision_log($data)
{
	$line = json_encode($data) . "\n";
	$dir = _APPS_PATH_STORAGE_ . '/log/lcr';
	if (!is_dir($dir)) {
		@mkdir($dir, 0755, true);
	}
	@file_put_contents($dir . '/route_decisions.log', $line, FILE_APPEND | LOCK_EX);
}

/**
 * DLR-time failover: resend via sendsms() without double billing (playsms_skip_billing).
 * @return bool
 */
function lcr_failover_resend($smslog_id)
{
	global $core_config;
	if (!lcr_tables_ready()) {
		return false;
	}
	$smslog_id = (int) $smslog_id;
	$q = "SELECT * FROM " . _DB_PREF_ . "_tblSMSOutgoing WHERE smslog_id=? LIMIT 1";
	$db_result = dba_query($q, array($smslog_id));
	if (!$db_result || !($row = dba_fetch_array($db_result))) {
		return false;
	}
	$meta = array();
	if (!empty($row['p_route_meta'])) {
		$meta = json_decode($row['p_route_meta'], true);
	}
	if (!is_array($meta) || empty($meta['candidates'])) {
		return false;
	}
	$idx = isset($meta['idx']) ? (int) $meta['idx'] : 0;
	$next = $idx + 1;
	if ($next >= count($meta['candidates'])) {
		return false;
	}
	$max = (int) ($core_config['main']['lcr_max_route_attempts'] ? $core_config['main']['lcr_max_route_attempts'] : 5);
	if ((int) $row['route_attempts'] >= $max) {
		return false;
	}
	dba_query("UPDATE " . _DB_PREF_ . "_tblSMSOutgoing SET route_attempts=route_attempts+1 WHERE smslog_id=?", array($smslog_id));
	$from_smsc = $row['p_smsc'];
	$to_smsc = $meta['candidates'][$next];
	$meta['idx'] = $next;
	$log_sql = "INSERT INTO " . _DB_PREF_ . "_tblRouteFailoverLog (c_timestamp,smslog_id,uid,from_smsc,to_smsc,operator_id,reason,detail_json) VALUES (?,?,?,?,?,?,?,?)";
	dba_query($log_sql, array(time(), $smslog_id, (int) $row['uid'], $from_smsc, $to_smsc, (int) (isset($meta['operator_id']) ? $meta['operator_id'] : 0), 'dlr_fail', json_encode($meta)));

	$u = user_getdatabyuid((int) $row['uid']);
	if (!$u['username']) {
		return false;
	}
	$p_msg = isset($row['p_msg']) ? stripslashes($row['p_msg']) : '';
	$p_footer = isset($row['p_footer']) ? stripslashes($row['p_footer']) : '';
	$p_src = isset($row['p_src']) ? stripslashes($row['p_src']) : '';
	$p_dst = isset($row['p_dst']) ? stripslashes($row['p_dst']) : '';
	$unicode = (int) $row['unicode'];
	$sms_type = $row['p_sms_type'] ? $row['p_sms_type'] : 'text';

	if (function_exists('sendsms')) {
		$GLOBALS['playsms_skip_billing'] = (int) $smslog_id;
		try {
			sendsms($u['username'], $p_dst, $p_msg, $sms_type, $unicode, $to_smsc, true, $p_footer, $p_src, '');
		} finally {
			unset($GLOBALS['playsms_skip_billing']);
		}
	}
	return true;
}
