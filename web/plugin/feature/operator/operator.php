<?php
defined('_SECURE_') or die('Forbidden');

if (!auth_isadmin()) {
	auth_block();
}

if (!function_exists('operator_tables_ready') || !operator_tables_ready()) {
	_p(_dialog() . '<h2>' . _('Operators') . '</h2><p>' . _('Apply database upgrade playsms-upgrade_1.4.7_to_2.0.sql first.') . '</p>');
	return;
}

switch (_OP_) {
	case 'operator_list':
		$content = _dialog() . "<h2>" . _('Operators') . "</h2><p>" . _button('index.php?app=main&inc=feature_operator&op=operator_add', _('Add')) . " " . _button('index.php?app=main&inc=feature_operator&op=import_csv', _('Import CSV')) . "</p>";
		$content .= "<div class=table-responsive><table class=playsms-table-list><thead><tr><th>ID</th><th>" . _('Code') . "</th><th>" . _('Name') . "</th><th>" . _('Country') . "</th><th></th></tr></thead><tbody>";
		$res = dba_query("SELECT o.*,c.country_name AS country FROM " . _DB_PREF_ . "_tblOperator o LEFT JOIN " . _DB_PREF_ . "_tblCountry c ON c.country_id=o.country_id ORDER BY o.id");
		if ($res) {
			while ($r = dba_fetch_array($res)) {
				$content .= "<tr><td>" . (int) $r['id'] . "</td><td>" . htmlspecialchars($r['operator_code']) . "</td><td>" . htmlspecialchars($r['operator_name']) . "</td><td>" . htmlspecialchars($r['country']) . "</td><td>";
				$content .= "<a href='" . _u('index.php?app=main&inc=feature_operator&op=operator_edit&id=' . (int) $r['id']) . "'>" . $icon_config['edit'] . "</a> ";
				$content .= "<a href='" . _u('index.php?app=main&inc=feature_operator&op=operator_del&id=' . (int) $r['id']) . "' onclick=\"return confirm('" . _('Delete?') . "')\">" . $icon_config['delete'] . "</a>";
				$content .= "</td></tr>";
			}
		}
		$content .= "</tbody></table></div>";
		_p($content);
		break;

	case 'operator_add':
	case 'operator_edit':
		$id = (int) $_REQUEST['id'];
		$row = array('country_id' => 21, 'operator_code' => '', 'operator_name' => '', 'mcc' => '', 'mnc' => '', 'is_active' => 1);
		if (_OP_ === 'operator_edit' && $id) {
			$rx = dba_query("SELECT * FROM " . _DB_PREF_ . "_tblOperator WHERE id=?", array($id));
			if ($rx && ($row = dba_fetch_array($rx))) {
				// ok
			}
		}
		$countries = '';
		$cq = dba_query("SELECT country_id,country_name FROM " . _DB_PREF_ . "_tblCountry ORDER BY country_name");
		if ($cq) {
			while ($c = dba_fetch_array($cq)) {
				$sel = ((int) $c['country_id'] === (int) $row['country_id']) ? " selected" : "";
				$countries .= "<option value='" . (int) $c['country_id'] . "'$sel>" . htmlspecialchars($c['country_name']) . "</option>";
			}
		}
		$act = (_OP_ === 'operator_edit') ? 'operator_edit_save' : 'operator_add_save';
		$content = _dialog() . "<h2>" . _('Operator') . "</h2><form method=post action='index.php?app=main&inc=feature_operator&op=$act'>" . _CSRF_FORM_;
		if ($id) {
			$content .= "<input type=hidden name=id value='" . (int) $id . "'>";
		}
		$content .= "<p>" . _('Country') . " <select name=country_id>$countries</select></p>";
		$content .= "<p>" . _('Code') . " <input name=operator_code value='" . htmlspecialchars($row['operator_code']) . "' required maxlength=40></p>";
		$content .= "<p>" . _('Name') . " <input name=operator_name value='" . htmlspecialchars($row['operator_name']) . "' required maxlength=120></p>";
		$content .= "<p>MCC <input name=mcc value='" . htmlspecialchars($row['mcc']) . "' maxlength=4> MNC <input name=mnc value='" . htmlspecialchars($row['mnc']) . "' maxlength=4></p>";
		$content .= "<p><button type=submit class=button>" . _('Save') . "</button> " . _back('index.php?app=main&inc=feature_operator&op=operator_list') . "</p></form>";
		_p($content);
		break;

	case 'operator_add_save':
	case 'operator_edit_save':
		$id = (int) $_POST['id'];
		$data = array(
			'c_timestamp' => time(),
			'country_id' => (int) $_POST['country_id'],
			'operator_code' => trim($_POST['operator_code']),
			'operator_name' => trim($_POST['operator_name']),
			'mcc' => trim($_POST['mcc']),
			'mnc' => trim($_POST['mnc']),
			'is_active' => 1,
		);
		if ($id) {
			dba_update(_DB_PREF_ . '_tblOperator', $data, array('id' => $id));
		} else {
			dba_add(_DB_PREF_ . '_tblOperator', $data);
		}
		header('Location: ' . _u('index.php?app=main&inc=feature_operator&op=operator_list'));
		exit();

	case 'operator_del':
		$id = (int) $_REQUEST['id'];
		if ($id) {
			dba_remove(_DB_PREF_ . '_tblOperatorPrefix', array('operator_id' => $id));
			dba_remove(_DB_PREF_ . '_tblOperator', array('id' => $id));
		}
		header('Location: ' . _u('index.php?app=main&inc=feature_operator&op=operator_list'));
		exit();

	case 'import_csv':
		$content = _dialog() . "<h2>" . _('Import prefixes CSV') . "</h2><p>operator_id,prefix,prefix_len</p>";
		$content .= "<form method=post enctype=multipart/form-data action='index.php?app=main&inc=feature_operator&op=import_csv_yes'>" . _CSRF_FORM_;
		$content .= "<input type=file name=csvfile accept=.csv><button type=submit>" . _('Upload') . "</button></form>";
		_p($content);
		break;

	case 'import_csv_yes':
		if (!empty($_FILES['csvfile']['tmp_name']) && is_uploaded_file($_FILES['csvfile']['tmp_name'])) {
			$fh = fopen($_FILES['csvfile']['tmp_name'], 'r');
			$hdr = fgetcsv($fh);
			while (($row = fgetcsv($fh)) !== false) {
				if (count($row) < 2) {
					continue;
				}
				$oid = (int) $row[0];
				$pref = preg_replace('/\D/', '', $row[1]);
				$plen = isset($row[2]) ? (int) $row[2] : strlen($pref);
				if ($oid && $pref) {
					dba_add(_DB_PREF_ . '_tblOperatorPrefix', array(
						'c_timestamp' => time(),
						'operator_id' => $oid,
						'prefix' => $pref,
						'prefix_len' => $plen ? $plen : strlen($pref),
						'source' => 'import',
					));
				}
			}
			fclose($fh);
		}
		header('Location: ' . _u('index.php?app=main&inc=feature_operator&op=operator_list'));
		exit();

	case 'hlr_settings':
		$content = _dialog() . "<h2>" . _('HLR strategy by country') . "</h2><div class=table-responsive><table class=playsms-table-list><thead><tr><th>" . _('Country') . "</th><th>" . _('Strategy') . "</th></tr></thead><tbody>";
		$res = dba_query("SELECT country_id,country_name,hlr_strategy FROM " . _DB_PREF_ . "_tblCountry ORDER BY country_name LIMIT 400");
		if ($res) {
			while ($r = dba_fetch_array($res)) {
				$cid = (int) $r['country_id'];
				$h = $r['hlr_strategy'] ? $r['hlr_strategy'] : 'off';
				$content .= "<tr><form method=post action='index.php?app=main&inc=feature_operator&op=hlr_save'>" . _CSRF_FORM_ . "<input type=hidden name=country_id value='$cid'><td>" . htmlspecialchars($r['country_name']) . "</td><td><select name=hlr_strategy>";
				foreach (array('off', 'optional', 'required') as $opt) {
					$sel = ($h === $opt) ? ' selected' : '';
					$content .= "<option value='$opt'$sel>$opt</option>";
				}
				$content .= "</select> <button type=submit>" . _('Save') . "</button></td></form></tr>";
			}
		}
		$content .= "</tbody></table></div><h3>" . _('HLR API keys (registry)') . "</h3><p>Twilio: registry feature/operator keys twilio_account_sid, twilio_auth_token. HLR Lookups: hlrlookups_api_key.</p>";
		_p($content);
		break;

	case 'hlr_save':
		$cid = (int) $_POST['country_id'];
		$str = $_POST['hlr_strategy'];
		if (in_array($str, array('off', 'optional', 'required'), true)) {
			dba_query("UPDATE " . _DB_PREF_ . "_tblCountry SET hlr_strategy=? WHERE country_id=?", array($str, $cid));
		}
		header('Location: ' . _u('index.php?app=main&inc=feature_operator&op=hlr_settings'));
		exit();

	default:
		header('Location: ' . _u('index.php?app=main&inc=feature_operator&op=operator_list'));
		exit();
}
