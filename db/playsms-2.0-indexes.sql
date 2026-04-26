-- Additional indexes for playSMS 2.0 performance (safe to run after upgrade)
-- Prefix playsms_ -> replace if needed

ALTER TABLE `playsms_tblBilling` ADD INDEX `idx_smslog` (`smslog_id`);
ALTER TABLE `playsms_tblBilling` ADD INDEX `idx_uid_post` (`uid`,`post_datetime`);
ALTER TABLE `playsms_tblSMSOutgoing` ADD INDEX `idx_status_dt` (`p_status`,`p_datetime`);
ALTER TABLE `playsms_tblDLR` ADD INDEX `idx_smslog` (`smslog_id`);
ALTER TABLE `playsms_tblAuditLog` ADD INDEX `idx_action_ts` (`action`,`ts`);
