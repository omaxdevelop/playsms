<?php
defined('_SECURE_') or die('Forbidden');

if (!auth_isadmin()) {
	auth_block();
}

if (!function_exists('billing_pro_tables_ready') || !billing_pro_tables_ready()) {
	_p(_dialog() . '<p>' . _('Apply DB upgrade first.') . '</p>');
	return;
}

$gwopts = '';
foreach (gateway_getall_smsc_names() as $n) {
	$g = gateway_get_smscbyname($n);
	$gwopts .= "<option value='" . (int) $g['id'] . "'>" . htmlspecialchars($n) . "</option>";
}
$opopts = '';
$res = dba_query("SELECT id,operator_code FROM " . _DB_PREF_ . "_tblOperator ORDER BY operator_code");
if ($res) {
	while ($r = dba_fetch_array($res)) {
		$opopts .= "<option value='" . (int) $r['id'] . "'>" . htmlspecialchars($r['operator_code']) . "</option>";
	}
}

switch (_OP_) {
	case 'buyrate_list':
		$c = _dialog() . "<h2>" . _('Buy rates') . "</h2><p>" . _button('index.php?app=main&inc=feature_billing_pro&op=buyrate_add', _('Add')) . "</p><table class=playsms-table-list><thead><tr><th>SMSC</th><th>Op</th><th>rate</th><th>ccy</th><th>from</th></tr></thead><tbody>";
		$q = dba_query("SELECT b.*,g.name AS smsc,o.operator_code FROM " . _DB_PREF_ . "_tblBuyRate b INNER JOIN " . _DB_PREF_ . "_tblGateway g ON g.id=b.smsc_id INNER JOIN " . _DB_PREF_ . "_tblOperator o ON o.id=b.operator_id ORDER BY b.id DESC LIMIT 500");
		if ($q) {
			while ($x = dba_fetch_array($q)) {
				$c .= "<tr><td>" . htmlspecialchars($x['smsc']) . "</td><td>" . htmlspecialchars($x['operator_code']) . "</td><td>" . htmlspecialchars($x['rate']) . "</td><td>" . htmlspecialchars($x['currency']) . "</td><td>" . (int) $x['effective_from'] . "</td></tr>";
			}
		}
		$c .= "</tbody></table>";
		_p($c);
		break;

	case 'buyrate_add_save':
		dba_add(_DB_PREF_ . '_tblBuyRate', array(
			'c_timestamp' => time(),
			'smsc_id' => (int) $_POST['smsc_id'],
			'operator_id' => (int) $_POST['operator_id'],
			'rate' => (float) $_POST['rate'],
			'currency' => trim($_POST['currency']) ? trim($_POST['currency']) : 'BAM',
			'effective_from' => (int) $_POST['effective_from'],
			'is_active' => 1,
		));
		header('Location: ' . _u('index.php?app=main&inc=feature_billing_pro&op=buyrate_list'));
		exit();

	case 'buyrate_add':
		$c = _dialog() . "<h2>" . _('Add buy rate') . "</h2><form method=post action='index.php?app=main&inc=feature_billing_pro&op=buyrate_add_save'>" . _CSRF_FORM_;
		$c .= "<p>SMSC <select name=smsc_id>$gwopts</select></p><p>" . _('Operator') . " <select name=operator_id>$opopts</select></p>";
		$c .= "<p>rate <input name=rate></p><p>currency <input name=currency value=BAM maxlength=3></p><p>effective_from (unix) <input name=effective_from value='" . time() . "'></p><button type=submit>" . _('Save') . "</button></form>";
		_p($c);
		break;

	case 'sellrate_list':
		$c = _dialog() . "<h2>" . _('Sell rates') . "</h2><p>" . _button('index.php?app=main&inc=feature_billing_pro&op=sellrate_add', _('Add')) . "</p><table class=playsms-table-list><thead><tr><th>uid</th><th>op</th><th>smsc</th><th>rate</th><th>from</th></tr></thead><tbody>";
		$q = dba_query("SELECT s.*,o.operator_code,g.name AS smsc FROM " . _DB_PREF_ . "_tblSellRate s LEFT JOIN " . _DB_PREF_ . "_tblOperator o ON o.id=s.operator_id LEFT JOIN " . _DB_PREF_ . "_tblGateway g ON g.id=s.smsc_id ORDER BY s.id DESC LIMIT 500");
		if ($q) {
			while ($x = dba_fetch_array($q)) {
				$c .= "<tr><td>" . (int) $x['uid'] . "</td><td>" . htmlspecialchars($x['operator_code']) . "</td><td>" . htmlspecialchars($x['smsc']) . "</td><td>" . htmlspecialchars($x['rate']) . "</td><td>" . (int) $x['effective_from'] . "</td></tr>";
			}
		}
		$c .= "</tbody></table>";
		_p($c);
		break;

	case 'sellrate_add_save':
		dba_add(_DB_PREF_ . '_tblSellRate', array(
			'c_timestamp' => time(),
			'uid' => (int) $_POST['uid'],
			'operator_id' => (int) $_POST['operator_id'],
			'smsc_id' => (int) $_POST['smsc_id'],
			'rate' => (float) $_POST['rate'],
			'currency' => trim($_POST['currency']) ? trim($_POST['currency']) : 'BAM',
			'effective_from' => (int) $_POST['effective_from'],
			'is_active' => 1,
		));
		header('Location: ' . _u('index.php?app=main&inc=feature_billing_pro&op=sellrate_list'));
		exit();

	case 'sellrate_add':
		$c = _dialog() . "<h2>" . _('Add sell rate') . "</h2><form method=post action='index.php?app=main&inc=feature_billing_pro&op=sellrate_add_save'>" . _CSRF_FORM_;
		$c .= "<p>uid (0=default) <input name=uid value=0></p><p>" . _('Operator') . " <select name=operator_id>$opopts</select></p><p>SMSC id (0=all) <input name=smsc_id value=0></p>";
		$c .= "<p>rate <input name=rate></p><p>currency <input name=currency value=BAM maxlength=3></p><p>effective_from <input name=effective_from value='" . time() . "'></p><button type=submit>" . _('Save') . "</button></form>";
		_p($c);
		break;

	case 'margin_report':
		$fmt = isset($_REQUEST['fmt']) ? $_REQUEST['fmt'] : 'html';
		$from = (int) (isset($_REQUEST['ts_from']) ? $_REQUEST['ts_from'] : (time() - 86400 * 7));
		$to = (int) (isset($_REQUEST['ts_to']) ? $_REQUEST['ts_to'] : time());
		$sql = "SELECT * FROM " . _DB_PREF_ . "_tblBillingPro WHERE c_timestamp>=? AND c_timestamp<=? ORDER BY id DESC LIMIT 5000";
		$res = dba_query($sql, array($from, $to));
		$rows = array();
		if ($res) {
			while ($r = dba_fetch_array($res)) {
				$rows[] = $r;
			}
		}
		if ($fmt === 'json') {
			header('Content-Type: application/json');
			echo json_encode($rows);
			exit();
		}
		if ($fmt === 'csv') {
			header('Content-Type: text/csv');
			header('Content-Disposition: attachment; filename=margin.csv');
			$out = fopen('php://output', 'w');
			if ($rows) {
				fputcsv($out, array_keys($rows[0]));
				foreach ($rows as $rw) {
					fputcsv($out, $rw);
				}
			}
			fclose($out);
			exit();
		}
		$c = _dialog() . "<h2>" . _('Margin report') . "</h2><form method=get><input type=hidden name=app value=main><input type=hidden name=inc value=feature_billing_pro><input type=hidden name=op value=margin_report>";
		$c .= "from unix <input name=ts_from value='$from'> to <input name=ts_to value='$to'> <button type=submit>" . _('Filter') . "</button></form>";
		$c .= "<p><a href='index.php?app=main&inc=feature_billing_pro&op=margin_report&fmt=csv&ts_from=$from&ts_to=$to'>CSV</a> | <a href='index.php?app=main&inc=feature_billing_pro&op=margin_report&fmt=json&ts_from=$from&ts_to=$to'>JSON</a></p>";
		$c .= "<table class=playsms-table-list><thead><tr><th>smslog</th><th>uid</th><th>sell</th><th>buy</th><th>margin</th><th>st</th></tr></thead><tbody>";
		foreach ($rows as $x) {
			$c .= "<tr><td>" . (int) $x['smslog_id'] . "</td><td>" . (int) $x['uid'] . "</td><td>" . htmlspecialchars($x['sell_charge']) . "</td><td>" . htmlspecialchars($x['buy_charge']) . "</td><td>" . htmlspecialchars($x['margin']) . "</td><td>" . (int) $x['status'] . "</td></tr>";
		}
		$c .= "</tbody></table>";
		_p($c);
		break;

	default:
		header('Location: ' . _u('index.php?app=main&inc=feature_billing_pro&op=buyrate_list'));
		exit();
}
