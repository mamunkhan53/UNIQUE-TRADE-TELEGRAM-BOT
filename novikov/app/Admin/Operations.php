<?php
declare(strict_types=1);
namespace Novikov\Admin;
use PDO;
use DomainException;

final class Operations
{
    private bool $assetResolved=false;
    private ?\Novikov\Blockchain\Asset $assetContext=null;
    public const ROUTES=['users','packages','investments','deposits','withdrawals','transactions','referrals','reports','settings','integrations','staff','health'];
    public function __construct(private PDO $db,private array $admin) {}
    public function data(string $route,string $search,int $page,?int $editId=null):array
    {
        if($route==='integrations')return (new Integrations($this->db,$this->admin))->data();
        if(in_array($route,['staff','settings'],true) && $this->admin['role']!=='super_admin')throw new DomainException('Only Super Admin may access this section.');
        $definitions=[
            'users'=>["u.id,u.telegram_id,u.username,u.status,c.kyc_status,c.risk_status,c.country_code,(SELECT wa.id FROM withdrawal_addresses wa WHERE wa.user_id=u.id ORDER BY wa.id DESC LIMIT 1) AS wallet_id,(SELECT wa.address FROM withdrawal_addresses wa WHERE wa.user_id=u.id ORDER BY wa.id DESC LIMIT 1) AS withdrawal_wallet,(SELECT wa.verified FROM withdrawal_addresses wa WHERE wa.user_id=u.id ORDER BY wa.id DESC LIMIT 1) AS wallet_verified,(SELECT COALESCE(SUM(CASE WHEN e.side='credit' THEN e.amount ELSE -e.amount END),0) FROM ledger_accounts a LEFT JOIN ledger_entries e ON e.account_id=a.id WHERE a.code=CONCAT('user:',u.id,':available')) AS balance,u.created_at",'users u LEFT JOIN user_compliance c ON c.user_id=u.id','u.id','u.username','u.telegram_id'],
            'packages'=>["id,name,investment_type,minimum,maximum,CASE WHEN investment_type='hourly_return' OR MOD(duration_hours,24)<>0 THEN CONCAT(duration_hours,' hours') ELSE CONCAT(duration_hours DIV 24,' days') END AS duration,rate,active,terms_version",'investment_packages','id','name','id'],
            'investments'=>['i.id,i.user_id,p.name AS package,i.principal,i.status,i.created_at,i.matures_at,i.settlement_amount','investments i JOIN investment_packages p ON p.id=i.package_id','i.id','i.id','i.user_id'],
            'deposits'=>['id,user_id,amount,address,tx_hash,log_index,confirmations,status,created_at','deposits','id','tx_hash','user_id'],
            'withdrawals'=>['id,user_id,address,net_amount,fee,total,status,tx_hash,created_at','withdrawals','id','id','user_id'],
            'transactions'=>['e.id,a.user_id,j.reference,e.side,e.amount,j.reason,j.created_at','ledger_entries e JOIN ledger_accounts a ON a.id=e.account_id JOIN ledger_journals j ON j.id=e.journal_id','e.id','j.reference','a.user_id'],
            'referrals'=>['u.id,u.telegram_id,u.referrer_id,p.referrer_id AS second_level_referrer,(SELECT COALESCE(SUM(r.amount),0) FROM referral_commissions r WHERE r.beneficiary_id=u.id) AS commission_amount,u.created_at','users u LEFT JOIN users p ON p.id=u.referrer_id','u.id','u.username','u.telegram_id'],
            'reports'=>["a.id,a.code,a.user_id,a.normal_side,COALESCE(SUM(CASE WHEN e.side=a.normal_side THEN e.amount ELSE -e.amount END),0) AS balance",'ledger_accounts a LEFT JOIN ledger_entries e ON e.account_id=a.id','a.id','a.code','a.user_id'],
            'settings'=>['setting_key,setting_value','system_settings','setting_key','setting_key','setting_key'],
            'staff'=>['id,email,role,active,created_at','admin_users','id','email','id'],
            'health'=>['name,last_started_at,last_succeeded_at,status,summary','job_runs','name','name','name'],
        ];
        $asset=$this->asset();
        $prefix=$this->db->quote(($asset?->prefix()??'unconfigured:').'user:');
        $definitions['users'][0]=str_replace("CONCAT('user:',u.id,':available')","CONCAT($prefix,u.id,':available')",$definitions['users'][0]);
        if((new \Novikov\Integrations\Config($this->db))->migrated()) {
            $definitions['deposits'][0].=",chain_id,token_contract,CASE chain_id WHEN 56 THEN 'Mainnet — real BEP-20 USDT' ELSE 'Testnet — valueless test token' END AS network";
            $definitions['transactions'][0].=",a.chain_id,COALESCE(a.token_contract,'Historical testnet asset') AS token_contract";
            $definitions['reports'][0].=",a.chain_id,COALESCE(a.token_contract,'Historical testnet asset') AS token_contract";
        }
        [$columns,$from,$order,$matchA,$matchB]=$definitions[$route];
        $sql="SELECT $columns FROM $from";
        $params=[];
        if($search!=='') { $sql.=" WHERE (CAST($matchA AS CHAR) LIKE ? OR CAST($matchB AS CHAR) LIKE ? OR CAST($order AS CHAR) LIKE ?)"; $params=['%'.$search.'%','%'.$search.'%','%'.$search.'%']; }
        if($route==='reports') {
            $sql.=' GROUP BY a.id,a.code,a.user_id,a.normal_side';
            if((new \Novikov\Integrations\Config($this->db))->migrated())$sql.=',a.chain_id,a.token_contract';
        }
        $sql.=" ORDER BY $order DESC LIMIT 26 OFFSET ".(($page-1)*25);
        $q=$this->db->prepare($sql);$q->execute($params);$rows=$q->fetchAll();
        $editPackage=null;
        if($route==='packages' && $editId!==null) {
            $edit=$this->db->prepare('SELECT * FROM investment_packages WHERE id=?');
            $edit->execute([$editId]);
            $editPackage=$edit->fetch();
            if(!$editPackage)throw new DomainException('Package not found.');
        }
        $columnLabels=[];
        for($i=0;$i<$q->columnCount();$i++) { $key=$q->getColumnMeta($i)['name']; $columnLabels[$key]=ucwords(str_replace('_',' ',$key)); }
        $metrics=$this->metrics();
        return ['title'=>ucfirst($route),'description'=>'Selected balance asset: '.($asset?->label()??'unconfigured').'. Historical testnet records remain separate and are not spendable mainnet USDT. Investments, withdrawals and referrals shown here are historical testnet operations.',
            'columns'=>$columnLabels,'rows'=>array_slice($rows,0,25),'metrics'=>$metrics,'forms'=>$this->forms($route,$editPackage),'search'=>$search,'page'=>$page,'has_next'=>count($rows)>25,'edit_package'=>$editPackage];
    }
    private function metrics():array
    {
        $asset=$this->asset();$scope=$this->scope('');$unit=$asset?->chainId===56?' BEP-20 USDT':' test tokens';
        return [
            'Registered users'=>(string)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn(),
            'Active investments (historical testnet)'=>(string)$this->db->query("SELECT COUNT(*) FROM investments WHERE status='active'")->fetchColumn(),
            'Pending withdrawals (historical testnet)'=>(string)$this->db->query("SELECT COUNT(*) FROM withdrawals WHERE status='pending'")->fetchColumn(),
            'Verified deposits — '.($asset?->label()??'unconfigured')=>(string)$this->db->query("SELECT COALESCE(SUM(amount),0) FROM deposits WHERE status='credited' AND $scope")->fetchColumn().$unit,
        ];
    }
    public function overview():array
    {
        $metrics=$this->metrics();
        $asset=$this->asset();$scope=$this->scope('a.');$unit=$asset?->chainId===56?' BEP-20 USDT':' test tokens';
        $metrics['Credited referral commissions (testnet)']=(string)$this->db->query('SELECT COALESCE(SUM(amount),0) FROM referral_commissions')->fetchColumn().' test tokens';
        $metrics['Completed payouts (testnet)']=(string)$this->db->query("SELECT COALESCE(SUM(net_amount),0) FROM withdrawals WHERE status='completed'")->fetchColumn().' test tokens';
        $metrics['User liabilities — selected asset']=(string)$this->db->query("SELECT COALESCE(SUM(CASE WHEN e.side='credit' THEN e.amount ELSE -e.amount END),0) FROM ledger_accounts a JOIN ledger_entries e ON e.account_id=a.id WHERE a.user_id IS NOT NULL AND $scope")->fetchColumn().$unit;
        $fees=$this->db->quote(($asset?->prefix()??'unconfigured:').'platform:fees');
        $metrics['Realized fee revenue — selected asset']=(string)$this->db->query("SELECT COALESCE(SUM(CASE WHEN e.side='credit' THEN e.amount ELSE -e.amount END),0) FROM ledger_accounts a JOIN ledger_entries e ON e.account_id=a.id WHERE a.code=$fees AND $scope")->fetchColumn().$unit;
        $integrations=['Database'=>'Connected'];
        $config=new \Novikov\Integrations\Config($this->db);$network=$asset?->chainId===56?'BSC_MAINNET_':'BSC_TEST_';
        foreach(['Telegram bot'=>'TELEGRAM_BOT_TOKEN','Telegram webhook secret'=>'TELEGRAM_WEBHOOK_SECRET','Primary RPC — selected network'=>$network.'RPC_URL','Independent RPC — selected network'=>$network.'RPC_VERIFY_URL','Authorized signer'=>'SIGNING_SERVICE_TOKEN','Token — selected network'=>$asset?->chainId===56?'BSC_MAINNET_TOKEN_CONTRACT':'BSC_TEST_TOKEN_CONTRACT'] as $label=>$variable) {
            try{$integrations[$label]=$config->get($variable)!==''?'Configured; live operation not established by this status':'Missing configuration';}
            catch(\Throwable){$integrations[$label]='Unavailable; check the server encryption key and integration readiness';}
        }
        $integrations['Selected balance asset']=$asset?->label()??'Unconfigured';
        return ['metrics'=>$metrics,'jobs'=>$this->db->query('SELECT * FROM job_runs ORDER BY name')->fetchAll(),'integrations'=>$integrations];
    }
    private function asset(): ?\Novikov\Blockchain\Asset
    {
        if($this->assetResolved)return $this->assetContext;
        $this->assetResolved=true;
        try{return $this->assetContext=\Novikov\Blockchain\Asset::active($this->db);}catch(\Throwable){return null;}
    }
    private function scope(string $alias): string
    {
        $asset=$this->asset();if(!$asset)return '1=0';
        if(!(new \Novikov\Integrations\Config($this->db))->migrated())return $asset->legacy?'1=1':'1=0';
        $token=$this->db->quote($asset->contract);$null=$asset->legacy?" OR {$alias}token_contract IS NULL":'';
        return "{$alias}chain_id={$asset->chainId} AND ({$alias}token_contract=$token$null)";
    }
    private function forms(string $route,?array $editPackage=null):array
    {
        if(!Mutations::can($this->admin['role'],$route))return [];
        $field=static fn(string $name,string $label,string $type='text',array $extra=[])=>['name'=>$name,'label'=>$label,'type'=>$type,'required'=>true]+$extra;
        $reason=$field('reason','Documented reason / evidence reference');
        $id=$field('id','Record ID');
        $form=static fn(string $title,string $action,array $fields,string $warning='')=>['title'=>$title,'action'=>$action,'fields'=>$fields,'submit'=>'Save','warning'=>$warning];
        $durationUnit=$editPackage && ($editPackage['investment_type']==='hourly_return' || (int)$editPackage['duration_hours']%24!==0)?'hours':'days';
        $durationValue=$editPackage?($durationUnit==='hours'?(int)$editPackage['duration_hours']:(int)$editPackage['duration_hours']/24):'30';
        $roles=['super_admin'=>'Super Admin','administrator'=>'Administrator','finance_manager'=>'Finance Manager','support_manager'=>'Support Manager','analyst'=>'Read-only Analyst'];
        return match($route) {
            'investments'=>[$form('Approve realized performance result','performance_result',[$id,$field('payout','Actual total payout including returned principal (USDT)'),$reason],
                'For mature performance-based products only. Record independently verified trading/custody evidence. Losses reduce both returned principal and custody assets. Positive earnings must be funded from reserves. This is not a manual profit generator.')],
            'packages'=>[$form($editPackage?'Edit investment package':'Create investment package','package_save',[
                ['name'=>'id','label'=>'','type'=>'hidden','required'=>false,'value'=>$editPackage['id']??''],
                $field('name','Package name','text',['value'=>$editPackage['name']??'']),
                $field('investment_type','Investment type','select',['options'=>[
                    'hourly_return'=>'Hourly Return — payout every hour',
                    'daily_return'=>'Daily Return — payout every day',
                    'fixed_term_return'=>'Fixed-Term Return — payout at maturity',
                ],'value'=>$editPackage['investment_type']??'fixed_term_return']),
                $field('minimum','Minimum USDT','text',['value'=>$editPackage['minimum']??'']),
                $field('maximum','Maximum USDT','text',['value'=>$editPackage['maximum']??'']),
                $field('duration_unit','Duration unit','select',['options'=>['hours'=>'Hours','days'=>'Days'],'value'=>$durationUnit]),
                $field('duration','Investment duration','number',['min'=>'1','value'=>$durationValue,'hint'=>'Use hours for Hourly Return and days for Daily Return. Fixed-Term Return accepts either.']),
                $field('rate','Return rate (%)','number',['min'=>'0.0001','max'=>'100','step'=>'0.0001','value'=>$editPackage['rate']??'','hint'=>'Rate is per hour, per day, or for the full term according to the selected type.']),
                $field('active','Enable package','checkbox',['required'=>false,'value'=>isset($editPackage['active'])?(int)$editPackage['active']:0]),
            ],'Accepted package terms are snapshotted for each investment. Scheduled earnings are paid only from available reserve funds; all investment operations remain subject to the existing testnet and policy controls.')],
            'users'=>[$form('Review account and compliance','user_review',[
                $id,$field('status','Account status','select',['options'=>['active'=>'Active','suspended'=>'Suspended']]),
                $field('kyc_status','Identity review','select',['options'=>['pending'=>'Pending','verified'=>'Verified','rejected'=>'Rejected']]),
                $field('risk_status','AML / sanctions review','select',['options'=>['pending'=>'Pending','clear'=>'Clear','blocked'=>'Blocked']]),
                $field('country_code','Country code (two letters)'),$reason,
            ],'Record the independent review evidence. This form does not perform identity or sanctions verification for you.'),
            $form('Review withdrawal wallet','wallet_review',[$field('id','Wallet record ID'),$field('verified','Ownership verified','checkbox',['required'=>false]),$reason])],
            'withdrawals'=>[$form('Approve pending withdrawal','withdrawal_approve',[$id,$reason],'Approval is not a completed payout. All security checks and blockchain verification still apply.'),
                $form('Reject unsubmitted withdrawal and refund reservation','withdrawal_reject',[$id,$reason],'Only pending or approved, unsubmitted requests can be refunded.')],
            'deposits'=>[$form('Independently verify deposit','deposit_verify',[$id,$reason],'No manual approval: both configured RPC providers must agree on the real token transfer.')],
            'settings'=>[$form('Update operational policy','setting_save',[
                $field('key','Setting key','select',['options'=>array_combine(
                    ['testnet_deposits_enabled','testnet_investments_enabled','testnet_withdrawals_enabled','referral_enabled','maintenance_mode','minimum_withdrawal','withdrawal_fee_percent','daily_withdrawal_limit','referral_level_1','referral_level_2','required_confirmations','withdrawal_delay_hours','deposit_scan_cursor','blocked_countries'],
                    ['Testnet deposits','Testnet investments','Testnet withdrawals','Referral commissions','Maintenance mode','Minimum withdrawal','Withdrawal fee %','Daily withdrawal limit','Level 1 %','Level 2 %','Confirmations','Wallet delay (hours)','Deposit scan start/cursor','Blocked countries'])]),
                $field('value','Value (booleans: true/false; countries: JSON array)'),$reason,
            ],'Real-money switches, signing keys and external credentials cannot be changed here.')],
            'staff'=>[$form('Create staff account','staff_create',[$field('email','Email'),$field('password','Initial password (16+ characters)','password'),$field('role','Role','select',['options'=>$roles]),$reason],'New staff must enroll an authenticator before access. Never share passwords through Telegram.'),
                $form('Change staff access','staff_access',[$id,$field('role','Role','select',['options'=>$roles]),$field('active','Active','checkbox',['required'=>false]),$reason])],
            default=>[],
        };
    }
}
