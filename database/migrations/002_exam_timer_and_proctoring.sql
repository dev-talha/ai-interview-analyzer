ALTER TABLE interview_sessions
  ADD COLUMN duration_minutes INT NOT NULL DEFAULT 40 AFTER total_questions,
  ADD COLUMN started_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP AFTER session_status,
  ADD COLUMN expires_at DATETIME NULL AFTER started_at,
  ADD COLUMN submitted_at DATETIME NULL AFTER expires_at,
  ADD COLUMN timed_out TINYINT(1) NOT NULL DEFAULT 0 AFTER submitted_at,
  ADD COLUMN tab_switch_count INT NOT NULL DEFAULT 0 AFTER timed_out,
  ADD COLUMN window_blur_count INT NOT NULL DEFAULT 0 AFTER tab_switch_count,
  ADD COLUMN paste_count INT NOT NULL DEFAULT 0 AFTER window_blur_count,
  ADD COLUMN proctoring_logs LONGTEXT NULL AFTER paste_count;
