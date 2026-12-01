<?php
declare(strict_types=1);
namespace Novikov\Blockchain;

use PDO;
use DomainException;
use Novikov\Finance\{Accounts,Ledger};

final class Deposits
{
    private Asset $asset;
    public function __construct(private PDO $db,?Asset $asset=null,private ?\Closure $rpcFactory=null,private ?float $deadline=null)
    { $this->asset=$asset??Asset::active($db); }

    public function assign(int $user): ?string
    {
        $this->asset->enabled($this->db);
        $q=$this->db->prepare('SELECT address FROM deposit_addresses WHERE user_id=? AND chain_id=? AND token_contract=?');
        $q->execute([$user,$this->asset->chainId,$this->asset->contract]);
        if($address=$q->fetchColumn())return $address;
        // Per-user lock avoids assigning two custody addresses in concurrent callbacks.
        $lock='novikov:address:'.$this->asset->chainId.':'.$user;
        $l=$this->db->prepare('SELECT GET_LOCK(?,0)');$l->execute([$lock]);
        if(!$l->fetchColumn())throw new DomainException('Deposit address assignment is busy; retry.');
        try {
            $q->execute([$user,$this->asset->chainId,$this->asset->contract]);
            if($address=$q->fetchColumn())return $address;
            $this->db->prepare('UPDATE deposit_addresses SET user_id=?,assigned_at=UTC_TIMESTAMP(6) WHERE user_id IS NULL AND chain_id=? AND token_contract=? ORDER BY id LIMIT 1')
                ->execute([$user,$this->asset->chainId,$this->asset->contract]);
            $q->execute([$user,$this->asset->chainId,$this->asset->contract]);return $q->fetchColumn()?:null;
        } finally {$this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
    }

    public function verifyAndCredit(string $hash,int $index): string
    {
        $this->asset->enabled($this->db);$state=$this->asset->state($this->db);
        $seen=$this->db->prepare("SELECT status FROM deposits WHERE chain_id=? AND token_contract=? AND tx_hash=? AND log_index=?");
        $seen->execute([$this->asset->chainId,$this->asset->contract,strtolower($hash),$index]);
        if($seen->fetchColumn()==='credited')return 'duplicate'; // no new credit or external effect
        $v=(new Verifier($this->db,$this->asset,$this->rpcFactory,$this->deadline))->verify($hash,$index,(int)$state['required_confirmations']);
        if(!$v)return 'pending';
        $q=$this->db->prepare('SELECT user_id FROM deposit_addresses WHERE address=? AND chain_id=? AND token_contract=? AND user_id IS NOT NULL');
        $q->execute([$v['to'],$this->asset->chainId,$this->asset->contract]);$user=(int)$q->fetchColumn();
        if(!$user)throw new DomainException('Deposit address is not assigned on this network and token asset.');
        $this->db->prepare('INSERT INTO deposits(user_id,tx_hash,log_index,address,amount,confirmations,block_number,chain_id,token_contract) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE confirmations=VALUES(confirmations)')
            ->execute([$user,$v['hash'],$index,$v['to'],$v['amount'],$v['confirmations'],$v['block'],$this->asset->chainId,$this->asset->contract]);
        $q=$this->db->prepare('SELECT * FROM deposits WHERE chain_id=? AND token_contract=? AND tx_hash=? AND log_index=?');
        $q->execute([$this->asset->chainId,$this->asset->contract,$v['hash'],$index]);$deposit=$q->fetch();
        if(!$deposit || $deposit['amount']!==$v['amount'] || $deposit['address']!==$v['to'] || (int)$deposit['user_id']!==$user
            || (int)$deposit['block_number']!==$v['block'])throw new DomainException('Stored deposit identity differs from independent verification; operator review required.');
        if($deposit['status']==='credited')return 'duplicate';
        if(!$v['ready'])return 'confirming';
        $accounts=new Accounts($this->db,$this->asset);$available=$accounts->user($user);
        $this->db->prepare("INSERT IGNORE INTO ledger_accounts(code,normal_side,prevent_negative,chain_id,token_contract) VALUES (?,'debit',1,?,?)")
            ->execute([$this->asset->accountCode('platform:custody'),$this->asset->chainId,$this->asset->legacy?null:$this->asset->contract]);
        $key=$this->asset->key('transfer:'.$v['hash'].':'.$index);
        (new Ledger($this->db))->postEvent($key,$v['hash'],'Independently verified '.$this->asset->label().' deposit',[
            Accounts::entry($accounts->find('platform:custody'),'debit',$v['amount']),Accounts::entry($available,'credit',$v['amount']),
        ],['type'=>'deposit','id'=>(int)$deposit['id'],'amount'=>$v['amount'],'user'=>$user,'chain_id'=>$this->asset->chainId,'token'=>$this->asset->contract],
        function(PDO $db,int $journal)use($deposit,$v,$user,$key):void {
            $this->asset->enabled($db);
            $q=$db->prepare("UPDATE deposits SET status='credited',journal_id=? WHERE id=? AND status='confirming' AND amount=? AND address=? AND user_id=? AND chain_id=? AND token_contract=?");
            $q->execute([$journal,$deposit['id'],$v['amount'],$v['to'],$user,$this->asset->chainId,$this->asset->contract]);
            if($q->rowCount()!==1)throw new DomainException('Deposit state changed or does not match verification.');
            Accounts::notify($db,$key,$user,"Deposit confirmed\nAmount: ".$v['amount'].($this->asset->chainId===56?' BEP-20 USDT':' test tokens')
                ."\nNetwork: ".$this->asset->label()."\nContract: ".$this->asset->contract."\nTransaction: ".$v['hash'],$this->asset);
        });
        return 'credited';
    }

    /** A bounded, canonical scan window; cursor moves only after the entire window succeeds. */
    public function scanWindow(): array
    {
        $this->asset->enabled($this->db);$state=$this->asset->state($this->db);
        $cursor=$state['scan_cursor']===null?0:(int)$state['scan_cursor'];
        if($cursor<1)throw new DomainException('Configure the audited scan starting block for this network asset.');
        [$url]=$this->asset->endpoints($this->db);
        $rpc=$this->rpcFactory?($this->rpcFactory)($url,$this->asset->chainId):new Rpc($url,$this->asset->chainId,null,$this->deadline);
        $rpc->chain();$head=Rpc::integer($rpc->call('eth_blockNumber'));
        // Only finalized blocks enter the scan cursor. Pending manual verifications are retried separately.
        $safeHead=max(0,$head-(int)$state['required_confirmations']+1);$end=min($safeHead,$cursor+499);
        $result=['chain_id'=>$this->asset->chainId,'token_contract'=>$this->asset->contract,'from'=>$cursor,'to'=>null,'head'=>$head,'safe_head'=>$safeHead,
            'next_cursor'=>$cursor,'backlog_blocks'=>max(0,$safeHead-$cursor+1),'logs_returned'=>0,'matching_events'=>0,'credited'=>0,'duplicates'=>0,'confirming'=>0,'pending'=>0];
        if($end<$cursor)return $result;
        $logs=$rpc->call('eth_getLogs',[['address'=>$this->asset->contract,'fromBlock'=>'0x'.dechex($cursor),'toBlock'=>'0x'.dechex($end),'topics'=>[Rpc::TRANSFER]]]);
        if(!is_array($logs)||count($logs)>20000)throw new DomainException('Invalid or oversized deposit scan response; cursor retained.');
        $result['logs_returned']=count($logs);
        // Large provider responses are not silently truncated. Retry a smaller block window.
        $assigned=$this->db->prepare('SELECT address FROM deposit_addresses WHERE chain_id=? AND token_contract=? AND user_id IS NOT NULL');
        $assigned->execute([$this->asset->chainId,$this->asset->contract]);$assigned=array_fill_keys($assigned->fetchAll(PDO::FETCH_COLUMN),true);
        $credited=$this->db->prepare("SELECT tx_hash,log_index FROM deposits WHERE chain_id=? AND token_contract=? AND status='credited' AND block_number BETWEEN ? AND ?");
        $credited->execute([$this->asset->chainId,$this->asset->contract,$cursor,$end]);$known=[];
        foreach($credited->fetchAll() as $row)$known[$row['tx_hash'].':'.$row['log_index']]=true;
        $matched=[];$seen=[];
        foreach($logs as $log) {
            if(!is_array($log)||strtolower($log['address']??'')!==$this->asset->contract || ($log['removed']??false)
                || strtolower($log['topics'][0]??'')!==Rpc::TRANSFER)throw new DomainException('Unexpected transfer scan identity; cursor retained.');
            $number=Rpc::integer($log['blockNumber']??null);
            if($number<$cursor||$number>$end)throw new DomainException('Transfer scan block is outside the requested window.');
            $to='0x'.substr((string)($log['topics'][2]??''),-40);
            if(!isset($assigned[strtolower($to)]))continue;
            $hash=strtolower((string)($log['transactionHash']??''));
            $index=Rpc::integer($log['logIndex']??null);$identity=$hash.':'.$index;
            if(isset($seen[$identity]))throw new DomainException('Duplicate log identity in RPC scan response; cursor retained.');
            $seen[$identity]=true;
            if(isset($known[$identity])){$result['duplicates']++;$result['matching_events']++;continue;}
            $matched[]=$log;
        }
        $partial=count($matched)>25;
        foreach(array_slice($matched,0,25) as $log) {
            $status=$this->verifyAndCredit((string)$log['transactionHash'],Rpc::integer($log['logIndex']??null));
            $result['matching_events']++;$result[$status==='duplicate'?'duplicates':$status]++;
        }
        if($partial) {
            // Credited events are skipped on the next pass. No unseen event is
            // lost even when a single block has more than the per-request budget.
            $result['partial_window']=true;$result['inspected_to']=$end;
            return $result;
        }
        $next=$end+1;
        $q=$this->db->prepare('UPDATE finance_assets SET scan_cursor=? WHERE chain_id=? AND token_contract=? AND scan_cursor=?');
        $q->execute([$next,$this->asset->chainId,$this->asset->contract,$cursor]);
        if($q->rowCount()!==1)throw new DomainException('Deposit cursor changed concurrently; retry from the saved cursor.');
        $result['to']=$end;$result['next_cursor']=$next;$result['backlog_blocks']=max(0,$safeHead-$next+1);
        $q=$this->db->prepare("SELECT tx_hash,log_index FROM deposits WHERE chain_id=? AND token_contract=? AND status='confirming' ORDER BY id LIMIT 5");
        $q->execute([$this->asset->chainId,$this->asset->contract]);
        foreach($q->fetchAll() as $row)$this->verifyAndCredit($row['tx_hash'],(int)$row['log_index']);
        return $result;
    }

    public function scan(): int { return $this->scanWindow()['matching_events']; }
}
