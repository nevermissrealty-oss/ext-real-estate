CREATE TABLE IF NOT EXISTS eli_automation_event (
    sequence BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_key VARCHAR(64) NULL,
    event VARCHAR(16) NOT NULL,
    reason VARCHAR(255) NOT NULL,
    actor_id VARCHAR(64) NOT NULL,
    recorded_at DATETIME NOT NULL,
    KEY workflow_history (workflow_key, sequence),
    KEY event_lookup (event)
) ENGINE=InnoDB;
