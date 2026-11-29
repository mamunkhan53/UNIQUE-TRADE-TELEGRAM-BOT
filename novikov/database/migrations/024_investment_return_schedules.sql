ALTER TABLE investment_packages ADD COLUMN IF NOT EXISTS investment_type ENUM('hourly_return','daily_return','fixed_term_return') NOT NULL DEFAULT 'fixed_term_return';
ALTER TABLE investment_packages ADD COLUMN IF NOT EXISTS payout_interval_hours INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE investments ADD COLUMN IF NOT EXISTS next_payout_at DATETIME(6) NULL;
ALTER TABLE investments ADD COLUMN IF NOT EXISTS payouts_paid INT UNSIGNED NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS investment_payout_queue ON investments(status,next_payout_at);
