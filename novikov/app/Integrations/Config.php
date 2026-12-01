<?php
declare(strict_types=1);
namespace Novikov\Integrations;

use PDO;
use DomainException;
use Novikov\Blockchain\Rpc;

final class Config
{
    /** Request/PDO-local, short-lived cache of ciphertext only, never plaintext secrets. */
    private static ?\WeakMap $snapshots=null;
    public function __construct(private PDO $db) {}

    public static function forget(PDO $db): void
    {
        if(self::$snapshots!==null)unset(self::$snapshots[$db]);
    }

    private function snapshot(): array
    {
        self::$snapshots??=new \WeakMap();
        $cached=self::$snapshots[$this->db]??null;
        if($cached!==null&&$cached['expires']>microtime(true))return $cached;
        $q=$this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('integration_overrides','finance_assets')");
        $ready=(int)$q->fetchColumn()===2;$overrides=[];
        if($ready) {
            $keys=array_keys(self::definitions());
            $q=$this->db->prepare('SELECT setting_key,ciphertext FROM integration_overrides WHERE setting_key IN ('.implode(',',array_fill(0,count($keys),'?')).')');
            $q->execute($keys);$overrides=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return self::$snapshots[$this->db]=['migrated'=>$ready,'overrides'=>$overrides,'expires'=>microtime(true)+10];
    }

    /** No arbitrary environment discovery: database, session and master keys are absent. */
    public static function definitions(): array
    {
        $field = static fn(string $label, string $group, string $kind, string $fallback = '', string $default = ''): array =>
            ['label'=>$label, 'group'=>$group, 'kind'=>$kind, 'sensitive'=>in_array($kind, ['url','token','webhook_secret','job_token'], true), 'fallback'=>$fallback, 'default'=>$default];
        return [
            'TELEGRAM_BOT_TOKEN'=>$field('Telegram bot token','Telegram','token'),
            'TELEGRAM_BOT_USERNAME'=>$field('Telegram bot username','Telegram','username'),
            'TELEGRAM_WEBHOOK_URL'=>$field('Telegram webhook URL','Telegram','url'),
            'TELEGRAM_WEBHOOK_SECRET'=>$field('Telegram webhook secret','Telegram','webhook_secret'),
            'ACTIVE_BSC_CHAIN'=>$field('Active BSC network','Network','chain','','97'),
            'BSC_MAINNET_RPC_URL'=>$field('Mainnet primary RPC','Mainnet','url'),
            'BSC_MAINNET_RPC_VERIFY_URL'=>$field('Mainnet independent RPC','Mainnet','url'),
            'BSC_MAINNET_TOKEN_CONTRACT'=>$field('Mainnet BEP-20 USDT contract','Mainnet','mainnet_token','',\Novikov\Blockchain\Asset::MAINNET_USDT),
            'BSC_TEST_RPC_URL'=>$field('Testnet primary RPC','Testnet','url','BSC_RPC_URL'),
            'BSC_TEST_RPC_VERIFY_URL'=>$field('Testnet independent RPC','Testnet','url','BSC_RPC_VERIFY_URL'),
            'BSC_TEST_TOKEN_CONTRACT'=>$field('Testnet token contract','Testnet','address'),
            'SIGNING_SERVICE_URL'=>$field('Remote signer URL','Signer (withdrawals remain disabled)','url'),
            'SIGNING_SERVICE_TOKEN'=>$field('Remote signer access token','Signer (withdrawals remain disabled)','token'),
            'SIGNING_SERVICE_PROTOCOL'=>$field('Remote signer protocol','Signer (withdrawals remain disabled)','protocol','','novikov-v1'),
            'BSC_MAINNET_PAYOUT_ADDRESS'=>$field('Mainnet payout address','Signer (withdrawals remain disabled)','address'),
            'BSC_MAINNET_RESERVE_ADDRESS'=>$field('Mainnet reserve address','Signer (withdrawals remain disabled)','address'),
            'DEPOSIT_JOB_TOKEN'=>$field('Deposit scheduler authorization token','Monitoring','job_token'),
        ];
    }

    public function migrated(): bool
    {
        return $this->snapshot()['migrated'];
    }

    public function get(string $name): string
    {
        $definition=self::definitions()[$name]??null;
        if (!$definition) throw new DomainException('Integration setting is not allowed.');
        $snapshot=$this->snapshot();
        if(isset($snapshot['overrides'][$name]))return Vault::open($name,$snapshot['overrides'][$name]);
        $value=getenv($name);
        if (($value===false || $value==='') && $definition['fallback']!=='') $value=getenv($definition['fallback']);
        return $value===false || $value==='' ? $definition['default'] : $value;
    }

    public static function validate(string $name, string $value): string
    {
        $d=self::definitions()[$name]??null;
        if (!$d || strlen($value)>4096 || str_contains($value,"\0") || preg_match('/[\r\n]/', $value)) throw new DomainException('Invalid integration setting.');
        $value=trim($value);
        $valid=match($d['kind']) {
            'chain'=>in_array($value,['56','97'],true),
            'protocol'=>$value==='novikov-v1',
            'username'=>(bool)preg_match('/^[A-Za-z0-9_]{5,32}$/D',$value),
            'webhook_secret'=>(bool)preg_match('/^[A-Za-z0-9_-]{32,256}$/D',$value),
            'job_token'=>(bool)preg_match('/^[A-Za-z0-9_-]{32,256}$/D',$value),
            'token'=>$name==='TELEGRAM_BOT_TOKEN' ? (bool)preg_match('/^[0-9]+:[A-Za-z0-9_-]{20,}$/D',$value) : strlen($value)>=24,
            'address'=>(bool)preg_match('/^0x[a-fA-F0-9]{40}$/D',$value) && strtolower($value)!=='0x'.str_repeat('0',40),
            'mainnet_token'=>strtolower($value)===\Novikov\Blockchain\Asset::MAINNET_USDT,
            'url'=>self::publicHttps($value),
            default=>false,
        };
        if (!$valid) throw new DomainException('Invalid value for '.$d['label'].'. Use the documented format; mainnet accepts only the allowlisted BEP-20 USDT contract.');
        return in_array($d['kind'], ['address','mainnet_token'], true) ? Rpc::address($value) : $value;
    }

    /** Prevent saved endpoints becoming a route into local/metadata services. */
    public static function publicHttps(string $value): bool
    {
        $parts=parse_url($value);
        if (!filter_var($value,FILTER_VALIDATE_URL) || !is_array($parts) || ($parts['scheme']??'')!=='https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port']!==443)) return false;
        $host=strtolower($parts['host']??'');
        if ($host==='' || !str_contains($host,'.') || str_ends_with($host,'.local') || str_ends_with($host,'.internal')
            || str_ends_with($host,'.localhost') || filter_var(trim($host,'[]'),FILTER_VALIDATE_IP)) return false;
        return true;
    }

    public function save(string $name, string $value, int $actor): void
    {
        if (!isset(self::definitions()[$name])) throw new DomainException('Integration setting is not allowed.');
        if ($value==='') return; // Blank password field never destroys a working credential.
        $value=self::validate($name,$value);
        if (!$this->migrated()) throw new DomainException('Apply the reviewed network upgrade before saving integrations.');
        $ciphertext=Vault::seal($name,$value);
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO integration_overrides(setting_key,ciphertext,updated_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE ciphertext=VALUES(ciphertext),updated_by=VALUES(updated_by),updated_at=UTC_TIMESTAMP(6)')
                ->execute([$name,$ciphertext,$actor]);
            $this->invalidate($name);
            $this->audit($actor,'integration_save',$name.' replaced; value withheld.');
            $this->db->commit();
        } catch(\Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); throw $e; }
        finally {self::forget($this->db);}
    }

    public function reset(string $name, int $actor): void
    {
        if (!isset(self::definitions()[$name]) || !$this->migrated()) throw new DomainException('Integration setting is not available.');
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM integration_overrides WHERE setting_key=?')->execute([$name]);
            $this->invalidate($name);
            $this->audit($actor,'integration_reset',$name.' restored to environment fallback; value withheld.');
            $this->db->commit();
        } catch(\Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); throw $e; }
        finally {self::forget($this->db);}
    }

    private function invalidate(string $name): void
    {
        if (str_starts_with($name,'BSC_MAINNET_')) $this->db->exec('UPDATE finance_assets SET deposits_enabled=0,validated_fingerprint=NULL,validated_at=NULL WHERE chain_id=56');
        if (str_starts_with($name,'BSC_TEST_')) $this->db->exec('UPDATE finance_assets SET deposits_enabled=0,validated_fingerprint=NULL,validated_at=NULL WHERE chain_id=97');
        if ($name==='DEPOSIT_JOB_TOKEN') $this->db->exec('UPDATE finance_assets SET scheduler_seen_at=NULL WHERE chain_id=56');
    }

    public function audit(?int $actor, string $action, string $reason): void
    {
        $this->db->prepare('INSERT INTO admin_activity_logs(admin_id,action,reason) VALUES (?,?,?)')->execute([$actor,$action,mb_substr($reason,0,500)]);
    }

    public function fields(): array
    {
        $out=[];$snapshot=$this->snapshot();
        foreach(self::definitions() as $name=>$d) {
            $overridden=isset($snapshot['overrides'][$name]);
            try {$value=$this->get($name);$configured=$value!=='';}catch(DomainException){$value='';$configured=$overridden;}
            $field=['key'=>$name,'label'=>$d['label'],'group'=>$d['group'],'sensitive'=>$d['sensitive'],
                'type'=>$d['sensitive']?'password':'text','value'=>$d['sensitive']?'':$value,'configured'=>$configured,
                'source'=>$overridden?'override':($configured?(($d['default']!==''&&$value===$d['default']&&!getenv($name))?'default':'environment'):'missing'),'editable'=>true,
                'help'=>$d['sensitive']?'Write-only replacement. Leave blank to retain the current value.':'Server-validated configuration.'];
            if($name==='ACTIVE_BSC_CHAIN'){$field['type']='select';$field['options']=['97'=>'BSC testnet — valueless assets','56'=>'BSC mainnet — real BEP-20 USDT'];}
            $out[]=$field;
        }
        return $out;
    }
}
