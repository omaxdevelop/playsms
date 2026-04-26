<?php
/**
 * CLI or browser: load operator + prefix rows from operators_seed.csv
 * php seed_operators.php
 */
$webroot = realpath(__DIR__ . '/../../../../');
if ($webroot && file_exists($webroot . '/init.php')) {
	chdir($webroot);
	include $webroot . '/init.php';
} else {
	die("Cannot locate init.php\n");
}

if (!function_exists('operator_tables_ready') || !operator_tables_ready()) {
	die("Operator tables missing. Apply db/playsms-upgrade_1.4.7_to_2.0.sql first.\n");
}

$csv = __DIR__ . '/operators_seed.csv';
if (!is_readable($csv)) {
	die("Missing CSV: $csv\n");
}

$fh = fopen($csv, 'r');
$hdr = fgetcsv($fh);
while (($row = fgetcsv($fh)) !== false) {
	if (count($row) < 7) {
		continue;
	}
	list($country_id, $code, $name, $mcc, $mnc, $prefix, $prefix_len) = $row;
	$country_id = (int) $country_id;
	$prefix_len = (int) $prefix_len;
	$code = trim($code);
	$name = trim($name);
	$mcc = trim($mcc) !== '' ? trim($mcc) : null;
	$mnc = trim($mnc) !== '' ? trim($mnc) : null;
	$prefix = preg_replace('/\D/', '', $prefix);
	if (!$code || !$prefix) {
		continue;
	}
	$ex = dba_query("SELECT id FROM " . _DB_PREF_ . "_tblOperator WHERE operator_code=? LIMIT 1", array($code));
	$op_id = 0;
	if ($ex && ($r = dba_fetch_array($ex))) {
		$op_id = (int) $r['id'];
	} else {
		$sql = "INSERT INTO " . _DB_PREF_ . "_tblOperator (c_timestamp,country_id,operator_code,operator_name,mcc,mnc,is_active) VALUES (?,?,?,?,?,?,1)";
		$op_id = dba_insert_id($sql, array(time(), $country_id, $code, $name, $mcc, $mnc));
	}
	if ($op_id) {
		$q2 = "INSERT INTO " . _DB_PREF_ . "_tblOperatorPrefix (c_timestamp,operator_id,prefix,prefix_len,source) VALUES (?,?,?,?,'import')";
		dba_query($q2, array(time(), $op_id, $prefix, $prefix_len ? $prefix_len : strlen($prefix)));
	}
}
fclose($fh);
echo "Seed operators done.\n";
