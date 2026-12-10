CREATE TABLE IF NOT EXISTS sessions (
    session_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    night_start_ts BIGINT NOT NULL,
    night_end_ts BIGINT NOT NULL,
    hold_capacity_per_hour INT NOT NULL,
    gap_timeout_ms INT NOT NULL,
    next_seq BIGINT NOT NULL DEFAULT 1,
    active_ruleset_version VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    default_decision VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    default_reason VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    compiled_rules_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    ended TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS session_inbox (
    session_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    seq BIGINT NOT NULL,
    status ENUM('AWAITING', 'PENDING', 'DONE', 'GIVEN_UP', 'COMPILATION_FAILED') NOT NULL,
    payload_hash CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    first_awaited_at_ms BIGINT NULL,
    http_status SMALLINT NULL,
    response_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    PRIMARY KEY (session_id, seq),
    INDEX idx_inbox_status (session_id, status, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS accounts (
    session_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    account_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    customer_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    available_balance BIGINT NOT NULL,
    held_balance BIGINT NOT NULL DEFAULT 0,
    is_frozen TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (session_id, account_id),
    INDEX idx_acct_customer (session_id, customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS hold_hour_usage (
    session_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    dhaka_hour CHAR(13) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    holds_used INT NOT NULL DEFAULT 0,
    PRIMARY KEY (session_id, dhaka_hour)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS holds (
    session_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    event_seq BIGINT NOT NULL,
    account_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    amount BIGINT NOT NULL,
    is_internal_transfer TINYINT(1) NOT NULL DEFAULT 0,
    target_account_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    status ENUM('OPEN', 'RELEASED_FRAUD', 'CAPTURED_LEGIT') NOT NULL DEFAULT 'OPEN',
    PRIMARY KEY (session_id, event_seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS confirmed_fraud_payees (
    session_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    payee_account_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    PRIMARY KEY (session_id, payee_account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS event_history (
    session_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    seq BIGINT NOT NULL,
    event_type VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    ts_sec BIGINT NOT NULL,
    customer_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    account_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    card_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    new_device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    agent_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    counterparty_account_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    counterparty_first_seen VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    beneficiary_account_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    amount BIGINT NULL,
    login_success TINYINT(1) NULL,
    memo TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    reset_method VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    PRIMARY KEY (session_id, seq),
    INDEX idx_eh_acct (session_id, account_id, event_type, ts_sec, seq),
    INDEX idx_eh_cust (session_id, customer_id, event_type, ts_sec, seq),
    INDEX idx_eh_card (session_id, card_id, event_type, ts_sec, seq),
    INDEX idx_eh_dev (session_id, device_id, event_type, ts_sec, seq),
    INDEX idx_eh_cp (session_id, counterparty_account_id, event_type, ts_sec, seq),
    INDEX idx_eh_ben (session_id, customer_id, beneficiary_account_id, event_type, ts_sec, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS compiled_rule_cache (
    text_hash CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PRIMARY KEY,
    compiled_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
