-- Add UTC show instants and private per-team calendar subscription tokens.
-- Legacy show_time remains until the data backfill has been verified.
-- Create the independent table first; retry is safe if the ALTER fails.
CREATE TABLE IF NOT EXISTS calendar_subscriptions (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    team_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_calendar_subscription_user_team (user_id, team_id),
    UNIQUE KEY uniq_calendar_subscription_token_hash (token_hash),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE team_shows
    MODIFY COLUMN show_date DATE DEFAULT NULL,
    ADD COLUMN show_start_utc DATETIME DEFAULT NULL AFTER show_time,
    ADD COLUMN show_end_utc DATETIME DEFAULT NULL AFTER show_start_utc;
