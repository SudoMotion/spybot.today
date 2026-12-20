ALTER TABLE `device_data` ADD INDEX `idx_device_data_device_id` (`device_id`);
ALTER TABLE `device_data` ADD INDEX `idx_device_data_archived_created` (`archived`, `created_at`);
ALTER TABLE `device_data` ADD INDEX `idx_device_data_frozen` (`is_frozen`);
ALTER TABLE `device_data` ADD INDEX `idx_device_data_player_id` (`player_id`);

ALTER TABLE `device_status` ADD INDEX `idx_device_status_device_id` (`device_id`);
ALTER TABLE `device_status` ADD INDEX `idx_device_status_uninstalled` (`uninstalled`, `device_id`);

ALTER TABLE `devices` ADD INDEX `idx_devices_device_id` (`device_id`);
ALTER TABLE `devices` ADD INDEX `idx_devices_last_seen` (`last_seen`);

ALTER TABLE `device_fcm` ADD INDEX `idx_device_fcm_device_id` (`device_id`);
ALTER TABLE `device_fcm` ADD INDEX `idx_device_fcm_status` (`status`, `device_id`);

ALTER TABLE `payment_pins` ADD INDEX `idx_payment_pins_device_id` (`device_id`, `created_at`);
ALTER TABLE `sms_data` ADD INDEX `idx_sms_data_device_date` (`device_id`, `date`);
ALTER TABLE `sms_data` ADD INDEX `idx_sms_data_date` (`date`);

ALTER TABLE `notifications` ADD INDEX `idx_notifications_created` (`created_at`);
ALTER TABLE `notifications` ADD INDEX `idx_notifications_device_created` (`device_id`, `created_at`);
ALTER TABLE `notifications` ADD INDEX `idx_notifications_sms_id` (`sms_id`);

ALTER TABLE `command_logs` ADD INDEX `idx_command_logs_device_created` (`device_id`, `created_at`);
ALTER TABLE `device_screenshots` ADD INDEX `idx_device_screenshots_device_id` (`device_id`, `id`);
ALTER TABLE `sms_forwarding` ADD INDEX `idx_sms_forwarding_device_status` (`deviceid`, `status`);
ALTER TABLE `user_logins` ADD INDEX `idx_user_logins_device_id` (`device_id`, `id`);
ALTER TABLE `api_phone_data` ADD INDEX `idx_api_phone_data_phone` (`phone`);
