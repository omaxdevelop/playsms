<?php
/**
 * Migrate featureSimplerate -> tblSellRate (uid=0, smsc_id=0) and featureOutgoing -> tblRoute
 */
$webroot = realpath(__DIR__ . '/../../../../');
if ($webroot && file_exists($webroot . '/init.php')) {
	chdir($webroot);
	include $webroot . '/init.php';
} else {
	die("Cannot locate init.php\n");
}

if (!function_exists('operator_tables_ready') || !operator_tables_ready()) {
	die("Apply schema upgrade first.\n");
}

// Default operator per country from first prefix row (fallback BA=21)
$default_op = array();
$res = dba_query("SELECT id,country_id FROM " . _DB_PREF_ . "_tblOperator ORDER BY id ASC");
if ($res) {
	while ($row = dba_fetch_array($res)) {
		$cid = (int) $row['country_id'];
		if (!isset($default_op[$cid])) {
			$default_op[$cid] = (int) $row['id'];
		}
	}
}
$fallback_op = 0;
if ($default_op) {
	$fallback_op = (int) reset($default_op);
}

$sr = dba_query("SELECT id,prefix,rate FROM " . _DB_PREF_ . "_featureSimplerate");
if ($sr) {
	while ($r = dba_fetch_array($sr)) {
		$p = preg_replace('/\D/', '', $r['prefix']);
		if (!$p) {
			continue;
		}
		$op_id = $fallback_op;
		$q = "SELECT o.id AS oid FROM " . _DB_PREF_ . "_tblOperatorPrefix p INNER JOIN " . _DB_PREF_ . "_tblOperator o ON o.id=p.operator_id WHERE ? LIKE CONCAT(p.prefix,'%') ORDER BY p.prefix_len DESC LIMIT 1";
		$rx = dba_query($q, array($p));
		if ($rx && ($m = dba_fetch_array($rx))) {
			$op_id = (int) $m['oid'];
		}
		if (!$op_id) {
			continue;
		}
		$ins = "INSERT INTO " . _DB_PREF_ . "_tblSellRate (c_timestamp,uid,operator_id,smsc_id,rate,currency,effective_from,is_active) VALUES (?,?,?,?,?,?,0,1) ON DUPLICATE KEY UPDATE rate=VALUES(rate)";
		dba_query($ins, array(time(), 0, $op_id, 0, (float) $r['rate'], 'BAM'));
	}
}

$og = dba_query("SELECT uid,prefix,smsc FROM " . _DB_PREF_ . "_featureOutgoing");
if ($og) {
	while ($r = dba_fetch_array($og)) {
		$uid = (int) $r['uid'];
		$pref = outgoing_display_prefix($r['prefix']);
		$pref = preg_replace('/\D/', '', $pref);
		if (strlen($pref) > 8) {
			$pref = substr($pref, 0, 8);
		}
		$op_id = $fallback_op;
		$q = "SELECT o.id AS oid FROM " . _DB_PREF_ . "_tblOperatorPrefix p INNER JOIN " . _DB_PREF_ . "_tblOperator o ON o.id=p.operator_id WHERE ? LIKE CONCAT(p.prefix,'%') ORDER BY p.prefix_len DESC LIMIT 1";
		$rx = dba_query($q, array($pref));
		if ($rx && ($m = dba_fetch_array($rx))) {
			$op_id = (int) $m['oid'];
		}
		$gw = gateway_get_smscbyname($r['smsc']);
		$smsc_id = (int) (isset($gw['id']) ? $gw['id'] : 0);
		if (!$smsc_id) {
			continue;
		}
		$sql = "INSERT INTO " . _DB_PREF_ . "_tblRoute (c_timestamp,uid,operator_id,smsc_id,priority,weight,strategy,enable_failover,is_active) VALUES (?,?,?,?,100,1,'priority',1,1)";
		dba_query($sql, array(time(), $uid, $op_id, $smsc_id));
	}
}

echo "Legacy migration done.\n";
