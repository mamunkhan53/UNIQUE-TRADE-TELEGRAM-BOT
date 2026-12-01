<?php
declare(strict_types=1);
namespace Novikov\Integrations;

use PDO;
use DomainException;
use Novikov\Blockchain\Rpc;
use Novikov\Blockchain\Asset;

/** Explicit additive upgrade; never called by web requests or post-merge setup. */
final class SchemaUpgrade
{
    public const UNKNOWN='0x0000000000000000000000000000000000000000';
    public function __construct(private PDO $db) {}

    public static function tables(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS integration_overrides (
                setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
                ciphertext TEXT NOT NULL,
                updated_by BIGINT UNSIGNED NULL,
                updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                CONSTRAINT fk_integration_actor FOREIGN KEY(updated_by) REFERENCES admin_users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS finance_assets (
                chain_id SMALLINT UNSIGNED NOT NULL,
                token_contract CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                legacy_marker TINYINT UNSIGNED NULL,
                deposits_enabled TINYINT(1) NOT NULL DEFAULT 0,
                required_confirmations INT UNSIGNED NOT NULL DEFAULT 15,
                scan_cursor BIGINT UNSIGNED NULL,
                validated_fingerprint CHAR(64) CHARACTER SET ascii NULL,
                validated_at DATETIME(6) NULL,
                scheduler_seen_at DATETIME(6) NULL,
                PRIMARY KEY(chain_id,token_contract),
                UNIQUE KEY uq_legacy_test_asset(legacy_marker),
                CONSTRAINT chk_asset_chain CHECK(chain_id IN (56,97)),
                CONSTRAINT chk_asset_mainnet_token CHECK(chain_id=97 OR token_contract='".Asset::MAINNET_USDT."'),
                CONSTRAINT chk_asset_legacy CHECK(legacy_marker IS NULL OR (legacy_marker=1 AND chain_id=97)),
                CONSTRAINT chk_asset_enabled CHECK(deposits_enabled IN (0,1)),
                CONSTRAINT chk_asset_confirmations CHECK(required_confirmations BETWEEN 15 AND 100000),
                CONSTRAINT chk_asset_cursor CHECK(scan_cursor IS NULL OR scan_cursor>0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    private function column(string $table,string $column): bool
    {
        $q=$this->db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $q->execute([$table,$column]);return (bool)$q->fetchColumn();
    }

    public function apply(string $legacyContract): array
    {
        $legacyContract=Rpc::address($legacyContract);
        if($this->db->inTransaction())throw new DomainException('DDL upgrade cannot run inside a transaction. Take a backup first.');
        $locked=(bool)$this->db->query("SELECT GET_LOCK('novikov:network-upgrade',0)")->fetchColumn();
        if(!$locked)throw new DomainException('Another network upgrade is running.');
        try {
            foreach(self::tables() as $sql)$this->db->exec($sql);
            $existing=$this->db->query('SELECT token_contract FROM finance_assets WHERE legacy_marker=1')->fetchColumn();
            if($existing!==false && $existing!==$legacyContract)throw new DomainException('Legacy test asset is already sealed to a different contract; it cannot be reinterpreted.');
            $quoted=$this->db->quote($legacyContract);
            foreach(['ledger_accounts','deposit_addresses','deposits','financial_notifications'] as $table) {
                if(!$this->column($table,'chain_id'))$this->db->exec("ALTER TABLE $table ADD COLUMN chain_id SMALLINT UNSIGNED NOT NULL DEFAULT 97");
                if(!$this->column($table,'token_contract')) {
                    $definition=$table==='ledger_accounts'?'NULL':"NOT NULL DEFAULT $quoted";
                    $this->db->exec("ALTER TABLE $table ADD COLUMN token_contract CHAR(42) CHARACTER SET ascii COLLATE ascii_bin $definition");
                }
                if($table!=='ledger_accounts') {
                    // Non-ledger metadata only. Never update immutable accounts,
                    // journals, entries, amounts, ownership or historical event keys.
                    $this->db->prepare("UPDATE $table SET token_contract=? WHERE chain_id=97 AND token_contract=?")->execute([$legacyContract,self::UNKNOWN]);
                    $this->db->exec("ALTER TABLE $table ALTER COLUMN token_contract SET DEFAULT $quoted");
                }
            }
            $this->index('deposit_addresses','uq_deposit_addresses_address',['chain_id','token_contract','address']);
            $this->index('deposits','uq_deposits_chain_event',['chain_id','token_contract','tx_hash','log_index']);
            $this->index('deposit_addresses','ix_deposit_addresses_asset_user',['chain_id','token_contract','user_id'],false);
            $this->index('deposits','ix_deposits_asset_scan',['chain_id','token_contract','status','block_number'],false);
            $old=$this->db->query("SELECT setting_key,setting_value FROM system_settings WHERE setting_key IN ('deposit_scan_cursor','required_confirmations','testnet_deposits_enabled')")->fetchAll(PDO::FETCH_KEY_PAIR);
            $cursor=isset($old['deposit_scan_cursor'])?json_decode($old['deposit_scan_cursor'],true):null;
            $confirm=isset($old['required_confirmations'])?json_decode($old['required_confirmations'],true):15;
            if(!is_int($confirm)||$confirm<15||$confirm>100000)throw new DomainException('Existing confirmation policy requires review.');
            if($cursor!==null&&(!is_int($cursor)||$cursor<1))throw new DomainException('Existing scan cursor requires review.');
            $enabled=isset($old['testnet_deposits_enabled'])&&json_decode($old['testnet_deposits_enabled'],true)===true;
            $this->db->prepare('INSERT IGNORE INTO finance_assets(chain_id,token_contract,legacy_marker,deposits_enabled,required_confirmations,scan_cursor) VALUES (97,?,1,?,?,?)')
                ->execute([$legacyContract,$enabled?1:0,$confirm,$cursor]);
            $this->db->prepare('INSERT IGNORE INTO finance_assets(chain_id,token_contract) VALUES (56,?)')->execute([Asset::MAINNET_USDT]);
            (new Config($this->db))->audit(null,'network_schema_upgrade','Explicit additive network/asset isolation upgrade; historical test ledger untouched; mainnet disabled by default.');
            return ['legacy_chain'=>97,'mainnet_chain'=>56,'legacy_ledger_rewritten'=>false,'mainnet_enabled_by_upgrade'=>false];
        } finally {Config::forget($this->db);$this->db->query("SELECT RELEASE_LOCK('novikov:network-upgrade')");}
    }

    private function index(string $table,string $name,array $columns,bool $unique=true): void
    {
        $q=$this->db->prepare('SELECT column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? ORDER BY seq_in_index');
        $q->execute([$table,$name]);$current=$q->fetchAll(PDO::FETCH_COLUMN);
        if($current!==$columns) {
            $drop=$current?"DROP INDEX $name, ":'';
            $this->db->exec("ALTER TABLE $table ".$drop.'ADD '.($unique?'UNIQUE ':'')."KEY $name (".implode(',',$columns).')');
        }
    }

    /** Refuses downgrade after any new-asset activity or persisted configuration. */
    public function rollback(): void
    {
        if(!(new Config($this->db))->migrated())return;
        Config::forget($this->db);
        $legacy=$this->db->query('SELECT token_contract FROM finance_assets WHERE legacy_marker=1')->fetchColumn();
        if(!$legacy)throw new DomainException('Missing legacy binding; downgrade refused.');
        if((int)$this->db->query('SELECT COUNT(*) FROM integration_overrides')->fetchColumn()>0)
            throw new DomainException('Export or deliberately reset integration overrides before downgrade; encrypted settings are not discarded automatically.');
        foreach(['ledger_accounts','deposit_addresses','deposits','financial_notifications'] as $table) {
            $q=$this->db->prepare("SELECT COUNT(*) FROM $table WHERE chain_id<>97 OR (token_contract IS NOT NULL AND token_contract<>?)");
            $q->execute([$legacy]);
            if((int)$q->fetchColumn()>0)throw new DomainException('New-asset records exist; financial-history-safe downgrade is not possible. Roll forward instead.');
        }
        $this->db->exec('ALTER TABLE deposit_addresses DROP INDEX uq_deposit_addresses_address, ADD UNIQUE KEY uq_deposit_addresses_address(address)');
        $this->db->exec('ALTER TABLE deposits DROP INDEX uq_deposits_chain_event, ADD UNIQUE KEY uq_deposits_chain_event(tx_hash,log_index)');
        $this->db->exec('ALTER TABLE deposit_addresses DROP INDEX ix_deposit_addresses_asset_user');
        $this->db->exec('ALTER TABLE deposits DROP INDEX ix_deposits_asset_scan');
        foreach(['ledger_accounts','deposit_addresses','deposits','financial_notifications'] as $table)$this->db->exec("ALTER TABLE $table DROP COLUMN chain_id, DROP COLUMN token_contract");
        $this->db->exec('DROP TABLE integration_overrides');
        $this->db->exec('DROP TABLE finance_assets');
    }
}
