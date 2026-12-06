-- Routine tasks: optional daily/weekly/monthly reminders with snooze and ignore.
ALTER TABLE tasks
    MODIFY COLUMN task_type ENUM('general','meeting','routine') NOT NULL DEFAULT 'general',
    ADD COLUMN routine_freq ENUM('none','daily','weekly','monthly') NOT NULL DEFAULT 'none' AFTER meeting_auto_from,
    ADD COLUMN routine_time VARCHAR(5) NULL DEFAULT NULL AFTER routine_freq,
    ADD COLUMN routine_weekdays VARCHAR(20) NULL DEFAULT NULL AFTER routine_time,
    ADD COLUMN routine_month_day TINYINT UNSIGNED NULL DEFAULT NULL AFTER routine_weekdays,
    ADD COLUMN routine_next_due_at DATETIME NULL DEFAULT NULL AFTER routine_month_day,
    ADD COLUMN routine_snoozed_until DATETIME NULL DEFAULT NULL AFTER routine_next_due_at,
    ADD COLUMN routine_cleared_log_date DATE NULL DEFAULT NULL AFTER routine_snoozed_until,
    ADD COLUMN routine_cleared_prev_due DATETIME NULL DEFAULT NULL AFTER routine_cleared_log_date,
    ADD KEY idx_tasks_routine_due (user_id, task_type, archived, stage, routine_freq, routine_next_due_at);
