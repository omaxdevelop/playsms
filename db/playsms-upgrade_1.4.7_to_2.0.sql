-- playSMS 1.4.7 -> 2.0 operator routing, LCR, billing_pro
-- Apply after backup. Replace table prefix if not "playsms".

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- Country: HLR strategy per plan (hybrid prefix + HLR)
-- ---------------------------------------------------------------------------
ALTER TABLE `playsms_tblCountry`
  ADD COLUMN `hlr_strategy` ENUM('off','optional','required') NOT NULL DEFAULT 'off' AFTER `country_prefix`;

-- ---------------------------------------------------------------------------
-- User: password algo, rate limit, display currency
-- ---------------------------------------------------------------------------
ALTER TABLE `playsms_tblUser`
  ADD COLUMN `password_algo` VARCHAR(20) NOT NULL DEFAULT 'md5' AFTER `password`,
  ADD COLUMN `rate_limit_per_minute` INT(11) NOT NULL DEFAULT 0 AFTER `flag_deleted`,
  ADD COLUMN `billing_currency` VARCHAR(3) NOT NULL DEFAULT '' AFTER `adhoc_credit`;

-- ---------------------------------------------------------------------------
-- Outgoing SMS: routing metadata + anti-loop
-- ---------------------------------------------------------------------------
ALTER TABLE `playsms_tblSMSOutgoing`
  ADD COLUMN `route_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `queue_code`,
  ADD COLUMN `p_route_meta` TEXT NULL AFTER `route_attempts`;

-- ---------------------------------------------------------------------------
-- Legacy simplerate: allow duplicate prefixes (per-user legacy); new rates use tblSellRate
-- ---------------------------------------------------------------------------
ALTER TABLE `playsms_featureSimplerate` DROP INDEX `prefix`;
ALTER TABLE `playsms_featureSimplerate` ADD INDEX `idx_prefix` (`prefix`);

-- ---------------------------------------------------------------------------
-- Operators & prefixes
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `playsms_tblOperator` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL DEFAULT 0,
  `country_id` INT(11) NOT NULL,
  `operator_code` VARCHAR(40) NOT NULL,
  `operator_name` VARCHAR(120) NOT NULL,
  `mcc` VARCHAR(4) DEFAULT NULL,
  `mnc` VARCHAR(4) DEFAULT NULL,
  `is_active` TINYINT(4) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `operator_code` (`operator_code`),
  KEY `country_id` (`country_id`),
  KEY `mcc_mnc` (`mcc`,`mnc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblOperatorPrefix` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL DEFAULT 0,
  `operator_id` INT(11) NOT NULL,
  `prefix` VARCHAR(20) NOT NULL,
  `prefix_len` TINYINT UNSIGNED NOT NULL,
  `source` ENUM('manual','import','hlr_cache') NOT NULL DEFAULT 'manual',
  PRIMARY KEY (`id`),
  KEY `idx_prefix_len` (`prefix`,`prefix_len`),
  KEY `operator_id` (`operator_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblHlrCache` (
  `msisdn` VARCHAR(20) NOT NULL,
  `operator_id` INT(11) NOT NULL,
  `ported` TINYINT(4) NOT NULL DEFAULT 0,
  `raw_response` TEXT,
  `expire_ts` BIGINT(20) NOT NULL,
  PRIMARY KEY (`msisdn`),
  KEY `expire_ts` (`expire_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- Rates & routes
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `playsms_tblBuyRate` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL DEFAULT 0,
  `smsc_id` INT(11) NOT NULL,
  `operator_id` INT(11) NOT NULL,
  `rate` DECIMAL(13,5) NOT NULL DEFAULT 0.00000,
  `currency` VARCHAR(3) NOT NULL DEFAULT 'BAM',
  `effective_from` BIGINT(20) NOT NULL DEFAULT 0,
  `is_active` TINYINT(4) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_buy` (`smsc_id`,`operator_id`,`effective_from`),
  KEY `smsc_op` (`smsc_id`,`operator_id`,`is_active`,`effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblSellRate` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL DEFAULT 0,
  `uid` INT(11) NOT NULL DEFAULT 0,
  `operator_id` INT(11) NOT NULL DEFAULT 0,
  `smsc_id` INT(11) NOT NULL DEFAULT 0,
  `rate` DECIMAL(13,5) NOT NULL DEFAULT 0.00000,
  `currency` VARCHAR(3) NOT NULL DEFAULT 'BAM',
  `effective_from` BIGINT(20) NOT NULL DEFAULT 0,
  `is_active` TINYINT(4) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sell` (`uid`,`operator_id`,`smsc_id`,`effective_from`),
  KEY `uid` (`uid`),
  KEY `operator_id` (`operator_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblRoute` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL DEFAULT 0,
  `uid` INT(11) NOT NULL DEFAULT 0,
  `operator_id` INT(11) NOT NULL,
  `smsc_id` INT(11) NOT NULL,
  `priority` INT(11) NOT NULL DEFAULT 100,
  `weight` INT(11) NOT NULL DEFAULT 1,
  `strategy` ENUM('priority','lcr','weighted','quality') NOT NULL DEFAULT 'priority',
  `enable_failover` TINYINT(4) NOT NULL DEFAULT 1,
  `is_active` TINYINT(4) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `uid_operator` (`uid`,`operator_id`),
  KEY `smsc_id` (`smsc_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblBillingPro` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL,
  `smslog_id` INT(11) NOT NULL,
  `uid` INT(11) NOT NULL,
  `parent_uid` INT(11) NOT NULL DEFAULT 0,
  `smsc_id` INT(11) NOT NULL,
  `operator_id` INT(11) NOT NULL,
  `count` INT(11) NOT NULL DEFAULT 1,
  `buy_rate` DECIMAL(13,5) NOT NULL DEFAULT 0.00000,
  `sell_rate` DECIMAL(13,5) NOT NULL DEFAULT 0.00000,
  `buy_charge` DECIMAL(13,5) NOT NULL DEFAULT 0.00000,
  `sell_charge` DECIMAL(13,5) NOT NULL DEFAULT 0.00000,
  `margin` DECIMAL(13,5) NOT NULL DEFAULT 0.00000,
  `status` TINYINT(4) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `smslog_id` (`smslog_id`),
  KEY `uid` (`uid`),
  KEY `smsc_operator` (`smsc_id`,`operator_id`),
  KEY `c_timestamp` (`c_timestamp`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblSmscOperatorStat` (
  `smsc_id` INT(11) NOT NULL,
  `operator_id` INT(11) NOT NULL,
  `window_start` BIGINT(20) NOT NULL,
  `sent` INT(11) NOT NULL DEFAULT 0,
  `delivered` INT(11) NOT NULL DEFAULT 0,
  `failed` INT(11) NOT NULL DEFAULT 0,
  `latency_ms` INT(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`smsc_id`,`operator_id`,`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblFxRate` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL DEFAULT 0,
  `from_ccy` VARCHAR(3) NOT NULL,
  `to_ccy` VARCHAR(3) NOT NULL,
  `rate` DECIMAL(18,8) NOT NULL DEFAULT 1.00000000,
  `valid_from` BIGINT(20) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_fx` (`from_ccy`,`to_ccy`,`valid_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblAuditLog` (
  `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
  `uid` INT(11) NOT NULL DEFAULT 0,
  `ts` BIGINT(20) NOT NULL,
  `action` VARCHAR(64) NOT NULL,
  `target_type` VARCHAR(64) NOT NULL DEFAULT '',
  `target_id` VARCHAR(64) NOT NULL DEFAULT '',
  `before_json` TEXT,
  `after_json` TEXT,
  PRIMARY KEY (`id`),
  KEY `uid_ts` (`uid`,`ts`),
  KEY `target` (`target_type`,`target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblRouteFailoverLog` (
  `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL,
  `smslog_id` INT(11) NOT NULL,
  `uid` INT(11) NOT NULL,
  `from_smsc` VARCHAR(100) NOT NULL DEFAULT '',
  `to_smsc` VARCHAR(100) NOT NULL DEFAULT '',
  `operator_id` INT(11) NOT NULL DEFAULT 0,
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `detail_json` TEXT,
  PRIMARY KEY (`id`),
  KEY `smslog` (`smslog_id`),
  KEY `ts` (`c_timestamp`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `playsms_tblLcrShadowLog` (
  `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
  `c_timestamp` BIGINT(20) NOT NULL,
  `smslog_id` INT(11) NOT NULL,
  `legacy_smsc` VARCHAR(100) NOT NULL DEFAULT '',
  `lcr_smsc` VARCHAR(100) NOT NULL DEFAULT '',
  `detail_json` TEXT,
  PRIMARY KEY (`id`),
  KEY `smslog` (`smslog_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
