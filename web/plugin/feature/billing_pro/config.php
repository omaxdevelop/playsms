<?php
defined('_SECURE_') or die('Forbidden');

if (auth_isadmin()) {
	$menutab = $core_config['menutab']['settings'];
	$menu_config[$menutab][] = array(
		"index.php?app=main&inc=feature_billing_pro&op=buyrate_list",
		_('Buy rates') 
	);
	$menu_config[$menutab][] = array(
		"index.php?app=main&inc=feature_billing_pro&op=sellrate_list",
		_('Sell rates') 
	);
	$menu_config[$menutab][] = array(
		"index.php?app=main&inc=feature_billing_pro&op=margin_report",
		_('Margin report') 
	);
}
