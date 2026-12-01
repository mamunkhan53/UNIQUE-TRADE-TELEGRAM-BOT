-- UNIQUE TRADE standalone schema, derived from the current PHP application source.
-- This file contains DDL only: no seed rows, user records, or legacy migrations.
-- Run only against a newly provisioned, empty MySQL 8.0.16+ or MariaDB 11.8.9+ schema.
-- MySQL 8.0.16+ is required for enforced CHECK constraints.
-- It deliberately does not CREATE or SELECT a database.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

CREATE TABLE admin_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(254) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('super_admin','administrator','finance_manager','support_manager','analyst') NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_admin_users_email (email),
    CONSTRAINT chk_admin_users_active CHECK (active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    telegram_id BIGINT UNSIGNED NOT NULL,
    username VARCHAR(64) NULL,
    first_name VARCHAR(128) NOT NULL,
    last_name VARCHAR(128) NULL,
    status ENUM('active','suspended') NOT NULL DEFAULT 'active',
    referral_code VARCHAR(64) NOT NULL,
    referrer_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_telegram_id (telegram_id),
    UNIQUE KEY uq_users_referral_code (referral_code),
    KEY ix_users_referrer_id (referrer_id),
    KEY ix_users_status_created (status, created_at),
    CONSTRAINT fk_users_referrer
        FOREIGN KEY (referrer_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_settings (
    user_id BIGINT UNSIGNED NOT NULL,
    language ENUM('en','ru','bn') NOT NULL DEFAULT 'en',
    terms_accepted TINYINT(1) NOT NULL DEFAULT 0,
    auto_reinvest TINYINT(1) NOT NULL DEFAULT 0,
    auto_withdraw TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (user_id),
    CONSTRAINT fk_user_settings_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_user_settings_flags CHECK (
        terms_accepted IN (0, 1) AND auto_reinvest IN (0, 1) AND auto_withdraw IN (0, 1)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_compliance (
    user_id BIGINT UNSIGNED NOT NULL,
    kyc_status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
    risk_status ENUM('pending','clear','blocked') NOT NULL DEFAULT 'pending',
    country_code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
    review_reason VARCHAR(400) NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (user_id),
    KEY ix_user_compliance_reviewed_by (reviewed_by),
    CONSTRAINT fk_user_compliance_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_user_compliance_reviewer
        FOREIGN KEY (reviewed_by) REFERENCES admin_users (id)
        ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT chk_user_compliance_country CHECK (
        country_code IS NULL OR country_code REGEXP '^[A-Z]{2}$'
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ledger_accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(191) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    normal_side ENUM('debit','credit') NOT NULL,
    prevent_negative TINYINT(1) NOT NULL DEFAULT 1,
    chain_id SMALLINT UNSIGNED NOT NULL DEFAULT 97,
    token_contract CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_ledger_accounts_code (code),
    KEY ix_ledger_accounts_user (user_id),
    CONSTRAINT fk_ledger_accounts_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_ledger_accounts_prevent_negative CHECK (prevent_negative IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ledger_journals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    idempotency_key VARCHAR(191) NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reference VARCHAR(191) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_ledger_journals_idempotency (idempotency_key),
    KEY ix_ledger_journals_reference_created (reference, created_at),
    CONSTRAINT chk_ledger_journals_hash CHECK (payload_hash REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ledger_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    journal_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    side ENUM('debit','credit') NOT NULL,
    amount DECIMAL(38,18) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY ix_ledger_entries_account_id (account_id, id),
    KEY ix_ledger_entries_journal_id (journal_id, id),
    CONSTRAINT fk_ledger_entries_journal
        FOREIGN KEY (journal_id) REFERENCES ledger_journals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_ledger_entries_account
        FOREIGN KEY (account_id) REFERENCES ledger_accounts (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_ledger_entries_positive CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE investment_packages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(64) NOT NULL,
    description TEXT NOT NULL,
    minimum DECIMAL(38,18) NOT NULL,
    maximum DECIMAL(38,18) NOT NULL,
    duration_hours INT UNSIGNED NOT NULL,
    rate DECIMAL(7,4) NOT NULL,
    model ENUM('fixed','performance') NOT NULL DEFAULT 'fixed',
    investment_type ENUM('hourly_return','daily_return','fixed_term_return')
        NOT NULL DEFAULT 'fixed_term_return',
    payout_interval_hours INT UNSIGNED NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 0,
    terms_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_investment_packages_name (name),
    KEY ix_investment_packages_active (active, id),
    CONSTRAINT chk_investment_packages_amounts CHECK (
        minimum > 0 AND maximum >= minimum
    ),
    CONSTRAINT chk_investment_packages_duration CHECK (duration_hours BETWEEN 1 AND 87600),
    CONSTRAINT chk_investment_packages_rate CHECK (rate > 0 AND rate <= 100),
    CONSTRAINT chk_investment_packages_active CHECK (active IN (0, 1)),
    CONSTRAINT chk_investment_packages_payout_schedule CHECK (
        (investment_type = 'hourly_return' AND payout_interval_hours = 1)
        OR (investment_type = 'daily_return' AND payout_interval_hours = 24)
        OR (investment_type = 'fixed_term_return' AND payout_interval_hours = 0)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE withdrawal_addresses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    address CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    verified TINYINT(1) NOT NULL DEFAULT 0,
    eligible_at DATETIME(6) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY ix_withdrawal_addresses_user_id (user_id, id),
    CONSTRAINT fk_withdrawal_addresses_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_withdrawal_addresses_verified CHECK (verified IN (0, 1)),
    CONSTRAINT chk_withdrawal_addresses_format CHECK (
        address REGEXP '^0x[0-9a-f]{40}$'
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE deposit_addresses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    address CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    custody_reference VARCHAR(191) NOT NULL,
    chain_id SMALLINT UNSIGNED NOT NULL DEFAULT 97,
    token_contract CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '0x0000000000000000000000000000000000000000',
    user_id BIGINT UNSIGNED NULL,
    assigned_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_deposit_addresses_address (chain_id, token_contract, address),
    KEY ix_deposit_addresses_asset_user (chain_id, token_contract, user_id),
    UNIQUE KEY uq_deposit_addresses_custody_reference (custody_reference),
    KEY ix_deposit_addresses_user_id (user_id),
    KEY ix_deposit_addresses_unassigned (user_id, id),
    CONSTRAINT fk_deposit_addresses_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_deposit_addresses_format CHECK (
        address REGEXP '^0x[0-9a-f]{40}$'
    ),
    CONSTRAINT chk_deposit_addresses_assignment CHECK (
        (user_id IS NULL AND assigned_at IS NULL)
        OR (user_id IS NOT NULL AND assigned_at IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE deposits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    tx_hash CHAR(66) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    chain_id SMALLINT UNSIGNED NOT NULL DEFAULT 97,
    token_contract CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '0x0000000000000000000000000000000000000000',
    log_index BIGINT UNSIGNED NOT NULL,
    address CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    amount DECIMAL(38,18) NOT NULL,
    confirmations INT UNSIGNED NOT NULL DEFAULT 0,
    block_number BIGINT UNSIGNED NOT NULL,
    status ENUM('confirming','credited') NOT NULL DEFAULT 'confirming',
    journal_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_deposits_chain_event (chain_id, token_contract, tx_hash, log_index),
    KEY ix_deposits_asset_scan (chain_id, token_contract, status, block_number),
    KEY ix_deposits_user_created (user_id, created_at),
    KEY ix_deposits_status_id (status, id),
    KEY ix_deposits_journal (journal_id),
    CONSTRAINT fk_deposits_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_deposits_journal
        FOREIGN KEY (journal_id) REFERENCES ledger_journals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_deposits_amount CHECK (amount > 0),
    CONSTRAINT chk_deposits_hash CHECK (tx_hash REGEXP '^0x[0-9a-f]{64}$'),
    CONSTRAINT chk_deposits_address CHECK (address REGEXP '^0x[0-9a-f]{40}$'),
    CONSTRAINT chk_deposits_credited_journal CHECK (
        status <> 'credited' OR journal_id IS NOT NULL
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE investments (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    package_id BIGINT UNSIGNED NOT NULL,
    principal DECIMAL(38,18) NOT NULL,
    terms JSON NOT NULL,
    status ENUM('active','matured','completed') NOT NULL DEFAULT 'active',
    matures_at DATETIME(6) NOT NULL,
    next_payout_at DATETIME(6) NULL,
    payouts_paid INT UNSIGNED NOT NULL DEFAULT 0,
    journal_id BIGINT UNSIGNED NOT NULL,
    settlement_journal_id BIGINT UNSIGNED NULL,
    settlement_amount DECIMAL(38,18) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    settled_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    KEY ix_investments_user_created (user_id, created_at),
    KEY ix_investments_package_created (package_id, created_at),
    KEY ix_investments_due (status, next_payout_at, matures_at),
    KEY ix_investments_journal (journal_id),
    KEY ix_investments_settlement_journal (settlement_journal_id),
    CONSTRAINT fk_investments_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_investments_package
        FOREIGN KEY (package_id) REFERENCES investment_packages (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_investments_journal
        FOREIGN KEY (journal_id) REFERENCES ledger_journals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_investments_settlement_journal
        FOREIGN KEY (settlement_journal_id) REFERENCES ledger_journals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_investments_id CHECK (id REGEXP '^[a-f0-9]{32}$'),
    CONSTRAINT chk_investments_principal CHECK (principal > 0),
    CONSTRAINT chk_investments_settlement CHECK (
        (status <> 'completed' AND settlement_amount IS NULL AND settled_at IS NULL)
        OR (status = 'completed' AND settlement_amount IS NOT NULL AND settled_at IS NOT NULL
            AND settlement_journal_id IS NOT NULL AND settlement_amount >= 0)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE performance_results (
    investment_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payout DECIMAL(38,18) NOT NULL,
    evidence VARCHAR(500) NOT NULL,
    approved_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (investment_id),
    KEY ix_performance_results_approved_by (approved_by),
    CONSTRAINT fk_performance_results_investment
        FOREIGN KEY (investment_id) REFERENCES investments (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_performance_results_admin
        FOREIGN KEY (approved_by) REFERENCES admin_users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_performance_results_payout CHECK (payout >= 0),
    CONSTRAINT chk_performance_results_evidence CHECK (CHAR_LENGTH(TRIM(evidence)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE withdrawals (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    address_id BIGINT UNSIGNED NOT NULL,
    address CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    net_amount DECIMAL(38,18) NOT NULL,
    fee DECIMAL(38,18) NOT NULL,
    total DECIMAL(38,18) NOT NULL,
    journal_id BIGINT UNSIGNED NOT NULL,
    settlement_journal_id BIGINT UNSIGNED NULL,
    tx_hash CHAR(66) CHARACTER SET ascii COLLATE ascii_bin NULL,
    status ENUM('pending','approved','rejected','processing','uncertain','completed','failed','cancelled')
        NOT NULL DEFAULT 'pending',
    approved_by BIGINT UNSIGNED NULL,
    reason VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY ix_withdrawals_user_created (user_id, created_at),
    KEY ix_withdrawals_status_created (status, created_at),
    KEY ix_withdrawals_address (address_id),
    KEY ix_withdrawals_journal (journal_id),
    KEY ix_withdrawals_settlement_journal (settlement_journal_id),
    KEY ix_withdrawals_approved_by (approved_by),
    CONSTRAINT fk_withdrawals_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_withdrawals_address
        FOREIGN KEY (address_id) REFERENCES withdrawal_addresses (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_withdrawals_journal
        FOREIGN KEY (journal_id) REFERENCES ledger_journals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_withdrawals_settlement_journal
        FOREIGN KEY (settlement_journal_id) REFERENCES ledger_journals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_withdrawals_approver
        FOREIGN KEY (approved_by) REFERENCES admin_users (id)
        ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT chk_withdrawals_id CHECK (id REGEXP '^[a-f0-9]{32}$'),
    CONSTRAINT chk_withdrawals_address CHECK (address REGEXP '^0x[0-9a-f]{40}$'),
    CONSTRAINT chk_withdrawals_amounts CHECK (
        net_amount > 0 AND fee >= 0 AND total = net_amount + fee
    ),
    CONSTRAINT chk_withdrawals_tx_hash CHECK (
        tx_hash IS NULL OR tx_hash REGEXP '^0x[0-9a-f]{64}$'
    ),
    CONSTRAINT chk_withdrawals_completed_settlement CHECK (
        status <> 'completed'
        OR (settlement_journal_id IS NOT NULL AND tx_hash IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE referral_commissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    investment_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    beneficiary_id BIGINT UNSIGNED NOT NULL,
    level TINYINT UNSIGNED NOT NULL,
    amount DECIMAL(38,18) NOT NULL,
    journal_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_referral_commissions_investment_level (investment_id, level),
    KEY ix_referral_commissions_beneficiary (beneficiary_id, created_at),
    KEY ix_referral_commissions_journal (journal_id),
    CONSTRAINT fk_referral_commissions_investment
        FOREIGN KEY (investment_id) REFERENCES investments (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_referral_commissions_beneficiary
        FOREIGN KEY (beneficiary_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_referral_commissions_journal
        FOREIGN KEY (journal_id) REFERENCES ledger_journals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_referral_commissions_level CHECK (level IN (1, 2)),
    CONSTRAINT chk_referral_commissions_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reserve_funding (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tx_hash CHAR(66) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    log_index BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(38,18) NOT NULL,
    journal_id BIGINT UNSIGNED NOT NULL,
    evidence VARCHAR(500) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_reserve_funding_chain_event (tx_hash, log_index),
    UNIQUE KEY uq_reserve_funding_journal (journal_id),
    CONSTRAINT fk_reserve_funding_journal
        FOREIGN KEY (journal_id) REFERENCES ledger_journals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_reserve_funding_hash CHECK (tx_hash REGEXP '^0x[0-9a-f]{64}$'),
    CONSTRAINT chk_reserve_funding_amount CHECK (amount > 0),
    CONSTRAINT chk_reserve_funding_evidence CHECK (CHAR_LENGTH(TRIM(evidence)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_activity_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    admin_id BIGINT UNSIGNED NULL,
    action VARCHAR(64) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY ix_admin_activity_logs_admin_id (admin_id, id),
    KEY ix_admin_activity_logs_created (created_at, id),
    CONSTRAINT fk_admin_activity_logs_admin
        FOREIGN KEY (admin_id) REFERENCES admin_users (id)
        ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_login_limits (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    reset_at BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (bucket),
    CONSTRAINT chk_admin_login_limits_attempts CHECK (attempts <= 30)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_security (
    admin_id BIGINT UNSIGNED NOT NULL,
    mfa_secret VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NULL,
    last_step BIGINT NOT NULL DEFAULT -1,
    recovery_codes JSON NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 0,
    reset_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    reset_expires BIGINT UNSIGNED NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (admin_id),
    CONSTRAINT fk_admin_security_admin
        FOREIGN KEY (admin_id) REFERENCES admin_users (id)
        ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT chk_admin_security_reset CHECK (
        (reset_hash IS NULL AND reset_expires IS NULL)
        OR (reset_hash IS NOT NULL AND reset_expires IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_settings (
    setting_key VARCHAR(100) NOT NULL,
    setting_value JSON NOT NULL,
    PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Server-only authenticated-encryption overrides. Contains no plaintext credentials.
CREATE TABLE integration_overrides (
    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
    ciphertext TEXT NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_integration_actor FOREIGN KEY (updated_by) REFERENCES admin_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Initialized explicitly by the reviewed network upgrade, never by web requests.
CREATE TABLE finance_assets (
    chain_id SMALLINT UNSIGNED NOT NULL,
    token_contract CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    legacy_marker TINYINT UNSIGNED NULL,
    deposits_enabled TINYINT(1) NOT NULL DEFAULT 0,
    required_confirmations INT UNSIGNED NOT NULL DEFAULT 15,
    scan_cursor BIGINT UNSIGNED NULL,
    validated_fingerprint CHAR(64) CHARACTER SET ascii NULL,
    validated_at DATETIME(6) NULL,
    scheduler_seen_at DATETIME(6) NULL,
    PRIMARY KEY (chain_id,token_contract),
    UNIQUE KEY uq_legacy_test_asset (legacy_marker),
    CONSTRAINT chk_asset_chain CHECK (chain_id IN (56,97)),
    CONSTRAINT chk_asset_mainnet_token CHECK (chain_id=97 OR token_contract='0x55d398326f99059ff775485246999027b3197955'),
    CONSTRAINT chk_asset_legacy CHECK (legacy_marker IS NULL OR (legacy_marker=1 AND chain_id=97)),
    CONSTRAINT chk_asset_enabled CHECK (deposits_enabled IN (0,1)),
    CONSTRAINT chk_asset_confirmations CHECK (required_confirmations BETWEEN 15 AND 100000),
    CONSTRAINT chk_asset_cursor CHECK (scan_cursor IS NULL OR scan_cursor>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_runs (
    name VARCHAR(64) NOT NULL,
    last_started_at DATETIME(6) NOT NULL,
    last_succeeded_at DATETIME(6) NULL,
    status ENUM('running','ok','failed') NOT NULL,
    summary VARCHAR(500) NOT NULL,
    PRIMARY KEY (name),
    KEY ix_job_runs_status_started (status, last_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE financial_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_key VARCHAR(191) NOT NULL,
    chain_id SMALLINT UNSIGNED NOT NULL DEFAULT 97,
    token_contract CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '0x0000000000000000000000000000000000000000',
    user_id BIGINT UNSIGNED NOT NULL,
    text TEXT NOT NULL,
    status ENUM('pending','sending','sent','failed','uncertain') NOT NULL DEFAULT 'pending',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_financial_notifications_event_key (event_key),
    KEY ix_financial_notifications_delivery (status, available_at, id),
    KEY ix_financial_notifications_user (user_id, id),
    CONSTRAINT fk_financial_notifications_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_financial_notifications_attempts CHECK (attempts <= 255)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reconciliation_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    findings JSON NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY ix_reconciliation_records_created (created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE telegram_updates (
    update_id BIGINT UNSIGNED NOT NULL,
    payload JSON NOT NULL,
    status ENUM('pending','processed','failed') NOT NULL DEFAULT 'pending',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    processed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (update_id),
    KEY ix_telegram_updates_queue (status, update_id),
    CONSTRAINT chk_telegram_updates_attempts CHECK (attempts <= 255)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE telegram_outbox (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    update_id BIGINT UNSIGNED NOT NULL,
    message_kind ENUM('ack','screen') NOT NULL,
    method VARCHAR(40) NOT NULL,
    payload JSON NOT NULL,
    status ENUM('pending','sending','sent','failed','uncertain') NOT NULL DEFAULT 'pending',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    response_code SMALLINT UNSIGNED NULL,
    available_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY ix_telegram_outbox_queue (status, available_at, id),
    KEY ix_telegram_outbox_update (update_id),
    CONSTRAINT fk_telegram_outbox_update
        FOREIGN KEY (update_id) REFERENCES telegram_updates (update_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_telegram_outbox_attempts CHECK (attempts <= 255)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE telegram_sessions (
    user_id BIGINT UNSIGNED NOT NULL,
    stage VARCHAR(64) NOT NULL,
    nonce CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload JSON NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (user_id),
    KEY ix_telegram_sessions_updated (updated_at),
    CONSTRAINT fk_telegram_sessions_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE telegram_admin_sessions (
    telegram_id BIGINT UNSIGNED NOT NULL,
    nonce CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    intent JSON NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (telegram_id),
    KEY ix_telegram_admin_sessions_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE telegram_broadcasts (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    admin_telegram_id BIGINT UNSIGNED NOT NULL,
    audience VARCHAR(204) NOT NULL,
    message TEXT NOT NULL,
    recipient_count INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY ix_telegram_broadcasts_created (created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Column order is intentional: current source inserts these rows without a column list.
CREATE TABLE telegram_broadcast_recipients (
    broadcast_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    notification_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (broadcast_id, user_id),
    UNIQUE KEY uq_telegram_broadcast_recipients_notification (notification_id),
    CONSTRAINT fk_telegram_broadcast_recipients_broadcast
        FOREIGN KEY (broadcast_id) REFERENCES telegram_broadcasts (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_telegram_broadcast_recipients_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_telegram_broadcast_recipients_notification
        FOREIGN KEY (notification_id) REFERENCES financial_notifications (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Financial history is append-only. These triggers block row edits and deletion;
-- account locking uses SELECT ... FOR UPDATE and does not update account rows.
DELIMITER //

CREATE TRIGGER trg_users_no_self_referral_insert
BEFORE INSERT ON users
FOR EACH ROW
BEGIN
    IF NEW.referrer_id IS NOT NULL AND NEW.id <> 0 AND NEW.referrer_id = NEW.id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A user cannot refer themselves';
    END IF;
END//

CREATE TRIGGER trg_users_no_self_referral_update
BEFORE UPDATE ON users
FOR EACH ROW
BEGIN
    IF NEW.referrer_id IS NOT NULL AND NEW.referrer_id = NEW.id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A user cannot refer themselves';
    END IF;
END//

CREATE TRIGGER trg_ledger_accounts_no_update
BEFORE UPDATE ON ledger_accounts
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger account rows are immutable';
END//

CREATE TRIGGER trg_ledger_accounts_no_delete
BEFORE DELETE ON ledger_accounts
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger account rows cannot be deleted';
END//

CREATE TRIGGER trg_ledger_journals_no_update
BEFORE UPDATE ON ledger_journals
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger journals are immutable';
END//

CREATE TRIGGER trg_ledger_journals_no_delete
BEFORE DELETE ON ledger_journals
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger journals cannot be deleted';
END//

CREATE TRIGGER trg_ledger_entries_no_update
BEFORE UPDATE ON ledger_entries
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger entries are immutable';
END//

CREATE TRIGGER trg_ledger_entries_no_delete
BEFORE DELETE ON ledger_entries
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger entries cannot be deleted';
END//

DELIMITER ;
