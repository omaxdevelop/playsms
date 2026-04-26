<?php
defined('_SECURE_') or die('Forbidden');

if (!auth_isadmin()) {
	auth_block();
}

if (!function_exists('lcr_tables_ready') || !lcr_tables_ready()) {
	_p(_dialog() . '<p>' . _('Apply DB upgrade first.') . '</p>');
	return;
}

$smscs = gateway_getall_smsc_names();
$smsc_opts = '';
foreach ($smscs as $n) {
	$smsc_opts .= "<option value='" . htmlspecialchars($n) . "'>" . htmlspecialchars($n) . "</option>";
}

$ops = '';
$res = dba_query("SELECT id,operator_code,operator_name FROM " . _DB_PREF_ . "_tblOperator ORDER BY operator_code");
if ($res) {
	while ($r = dba_fetch_array($res)) {
		$ops .= "<option value='" . (int) $r['id'] . "'>" . htmlspecialchars($r['operator_code'] . ' — ' . $r['operator_name']) . "</option>";
	}
}

switch (_OP_) {
	case 'route_list':
		$c = _dialog() . "<h2>" . _('Routes') . "</h2><p>" . _button('index.php?app=main&inc=feature_lcr&op=route_add', _('Add')) . "</p>";
		$c .= "<table class=playsms-table-list><thead><tr><th>UID</th><th>Op</th><th>SMSC</th><th>Prio</th><th>Strategy</th><th></th></tr></thead><tbody>";
		$rq = dba_query("SELECT r.*,g.name AS smsc_name,o.operator_code FROM " . _DB_PREF_ . "_tblRoute r INNER JOIN " . _DB_PREF_ . "_tblGateway g ON g.id=r.smsc_id INNER JOIN " . _DB_PREF_ . "_tblOperator o ON o.id=r.operator_id ORDER BY r.uid,r.operator_id,r.priority");
		if ($rq) {
			while ($x = dba_fetch_array($rq)) {
				$c .= "<tr><td>" . (int) $x['uid'] . "</td><td>" . htmlspecialchars($x['operator_code']) . "</td><td>" . htmlspecialchars($x['smsc_name']) . "</td><td>" . (int) $x['priority'] . "</td><td>" . htmlspecialchars($x['strategy']) . "</td><td>";
				$c .= "<a href='" . _u('index.php?app=main&inc=feature_lcr&op=route_del&id=' . (int) $x['id']) . "' onclick=\"return confirm('" . _('Delete?') . "')\">" . $icon_config['delete'] . "</a></td></tr>";
			}
		}
		$c .= "</tbody></table>";
		_p($c);
		break;

	case 'route_add_save':
		$gw = gateway_get_smscbyname(trim($_POST['smsc_name']));
		$sid = (int) (isset($gw['id']) ? $gw['id'] : 0);
		$strategy = trim($_POST['strategy']);
		if (!in_array($strategy, array('priority', 'lcr', 'weighted', 'quality'), true)) {
			$strategy = 'priority';
		}
		if ($sid) {
			dba_add(_DB_PREF_ . '_tblRoute', array(
				'c_timestamp' => time(),
				'uid' => (int) $_POST['uid'],
				'operator_id' => (int) $_POST['operator_id'],
				'smsc_id' => $sid,
				'priority' => (int) $_POST['priority'],
				'weight' => (int) $_POST['weight'],
				'strategy' => $strategy,
				'enable_failover' => !empty($_POST['enable_failover']) ? 1 : 0,
				'is_active' => 1,
			));
		}
		header('Location: ' . _u('index.php?app=main&inc=feature_lcr&op=route_list'));
		exit();

	case 'route_add':
		$c = _dialog() . "<h2>" . _('Add route') . "</h2><form method=post action='index.php?app=main&inc=feature_lcr&op=route_add_save'>" . _CSRF_FORM_;
		$c .= "<p>uid (0=global) <input name=uid value=0></p><p>" . _('Operator') . " <select name=operator_id>$ops</select></p>";
		$c .= "<p>SMSC <select name=smsc_name>$smsc_opts</select></p><p>" . _('Priority') . " <input name=priority value=100></p><p>weight <input name=weight value=1></p>";
		$c .= "<p>strategy <select name=strategy><option>priority</option><option>lcr</option><option>weighted</option><option>quality</option></select></p>";
		$c .= "<p><label><input type=checkbox name=enable_failover value=1 checked> " . _('Failover') . "</label></p><button type=submit>" . _('Save') . "</button></form>";
		_p($c);
		break;

	case 'route_del':
		$id = (int) $_REQUEST['id'];
		if ($id) {
			dba_remove(_DB_PREF_ . '_tblRoute', array('id' => $id));
		}
		header('Location: ' . _u('index.php?app=main&inc=feature_lcr&op=route_list'));
		exit();

	case 'quality_dashboard':
		$c = _dialog() . "<h2>" . _('SMSC x operator (24h)') . "</h2><table class=playsms-table-list><thead><tr><th>SMSC</th><th>Op ID</th><th>sent</th><th>deliv</th><th>fail</th></tr></thead><tbody>";
		$since = time() - 86400;
		$q = "SELECT g.name,s.operator_id,SUM(s.sent) AS ts,SUM(s.delivered) AS td,SUM(s.failed) AS tf FROM " . _DB_PREF_ . "_tblSmscOperatorStat s INNER JOIN " . _DB_PREF_ . "_tblGateway g ON g.id=s.smsc_id WHERE s.window_start>=? GROUP BY g.name,s.operator_id ORDER BY g.name";
		$res = dba_query($q, array($since));
		if ($res) {
			while ($r = dba_fetch_array($res)) {
				$c .= "<tr><td>" . htmlspecialchars($r['name']) . "</td><td>" . (int) $r['operator_id'] . "</td><td>" . (int) $r['ts'] . "</td><td>" . (int) $r['td'] . "</td><td>" . (int) $r['tf'] . "</td></tr>";
			}
		}
		$c .= "</tbody></table>";
		_p($c);
		break;

	case 'failover_log':
		$c = _dialog() . "<h2>" . _('Failover log') . "</h2><table class=playsms-table-list><thead><tr><th>ts</th><th>smslog</th><th>from</th><th>to</th><th>reason</th></tr></thead><tbody>";
		$res = dba_query("SELECT * FROM " . _DB_PREF_ . "_tblRouteFailoverLog ORDER BY id DESC LIMIT 200");
		if ($res) {
			while ($r = dba_fetch_array($res)) {
				$c .= "<tr><td>" . (int) $r['c_timestamp'] . "</td><td>" . (int) $r['smslog_id'] . "</td><td>" . htmlspecialchars($r['from_smsc']) . "</td><td>" . htmlspecialchars($r['to_smsc']) . "</td><td>" . htmlspecialchars($r['reason']) . "</td></tr>";
			}
		}
		$c .= "</tbody></table>";
		_p($c);
		break;

	default:
		header('Location: ' . _u('index.php?app=main&inc=feature_lcr&op=route_list'));
		exit();
}
