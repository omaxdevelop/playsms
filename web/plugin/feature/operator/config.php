<?php
defined('_SECURE_') or die('Forbidden');

if (auth_isadmin()) {
	$menutab = $core_config['menutab']['settings'];
	$menu_config[$menutab][] = array(
		"index.php?app=main&inc=feature_operator&op=operator_list",
		_('Operators & prefixes') 
	);
	$menu_config[$menutab][] = array(
		"index.php?app=main&inc=feature_operator&op=hlr_settings",
		_('HLR / country strategy') 
	);
}
