<?php
defined('_SECURE_') or die('Forbidden');

$op_providers = _APPS_PATH_PLUG_ . '/feature/operator/providers/twilio.php';
if (file_exists($op_providers)) {
	include_once $op_providers;
}
$op_providers = _APPS_PATH_PLUG_ . '/feature/operator/providers/hlrlookups.php';
if (file_exists($op_providers)) {
	include_once $op_providers;
}
$op_providers = _APPS_PATH_PLUG_ . '/feature/operator/providers/messagebird.php';
if (file_exists($op_providers)) {
	include_once $op_providers;
}

function operator_plugin_enabled()
{
	return core_plugin_get_status(1, 'feature', 'operator') && function_exists('operator_tables_ready') && operator_tables_ready();
}

function operator_audit_log($admin_uid, $action, $target_type, $target_id, $before, $after)
{
	if (!operator_tables_ready()) {
		return;
	}
	$sql = "INSERT INTO " . _DB_PREF_ . "_tblAuditLog (uid,ts,action,target_type,target_id,before_json,after_json) VALUES (?,?,?,?,?,?,?)";
	dba_query($sql, array((int) $admin_uid, time(), $action, $target_type, (string) $target_id, json_encode($before), json_encode($after)));
}
