<?php
defined('_SECURE_') or die('Forbidden');

if (auth_isadmin()) {
	$menutab = $core_config['menutab']['settings'];
	$menu_config[$menutab][] = array(
		"index.php?app=main&inc=feature_lcr&op=route_list",
		_('LCR routes') 
	);
	$menu_config[$menutab][] = array(
		"index.php?app=main&inc=feature_lcr&op=quality_dashboard",
		_('SMSC quality') 
	);
	$menu_config[$menutab][] = array(
		"index.php?app=main&inc=feature_lcr&op=failover_log",
		_('Failover log') 
	);
}
