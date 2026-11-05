<?php
declare(strict_types=1);
namespace Talos;

function commerceReady(): bool { return (bool)one('SELECT version FROM schema_migrations WHERE version=?',['024_commerce.sql']); }
function commerceConfig(): array { return array_replace(['enabled'=>false,'store_url'=>'','secret'=>'','products'=>[]],(array)setting('commerce','platform',[])); }
function commerceSave(): never
{
    need('integrations.edit');if(!isPlatform())throw new \DomainException('Απαιτείται διαχειριστής πλατφόρμας.');
    $c=commerceConfig();$origin=wordpressBaseUrl(required('store_url',240));
    if($origin!==$c['store_url']&&$c['secret'])throw new \DomainException('Η αλλαγή καταστήματος απαιτεί ελεγχόμενη μεταφορά αντιστοιχίσεων.');
    $plain=input('commerce_secret',128);if($plain!==''&&strlen($plain)<48)throw new \DomainException('Το κοινό μυστικό χρειάζεται τουλάχιστον 48 χαρακτήρες.');
    if($plain!=='')$c['secret']=secretSeal($plain,'commerce');
    $m=[];foreach(explode("\n",input('products',10000)) as $line){
        if(trim($line)==='')continue;$v=array_map('trim',explode('|',$line));
        if(count($v)!==3||!ctype_digit($v[0])||(int)$v[0]<1||!preg_match('/^[a-f0-9]{32}$/D',$v[1])||!in_array($v[2],['monthly','annual'],true))throw new \DomainException('Μορφή αντιστοίχισης: product_id|plan_id|monthly ή annual.');
        if(isset($m[$v[0]])||!one('SELECT id FROM plans WHERE id=? AND active=1',[$v[1]]))throw new \DomainException('Διπλό προϊόν ή ανενεργό πακέτο.');
        $m[$v[0]]=['plan_id'=>$v[1],'cycle'=>$v[2]];
    }
    $c['enabled']=isset($_POST['enabled']);if($c['enabled']&&(!$m||!$c['secret']||!commerceReady()))throw new \DomainException('Χρειάζονται εγκατάσταση, μυστικό και προϊόντα πριν την ενεργοποίηση.');
    $c['products']=$m;$c['store_url']=$origin;setSetting('commerce',$c,'platform');audit('commerce.configured',null,['enabled'=>$c['enabled'],'products'=>array_keys($m)]);
    flash('Η εμπορική σύνδεση WordPress αποθηκεύτηκε.');redirect('integrations');
}
function commerceAdminPanel(): string
{
    if(!isPlatform()||!can('integrations.view'))return '';
    $c=commerceConfig();$maps=[];foreach($c['products'] as $pid=>$v)$maps[]=$pid.'|'.$v['plan_id'].'|'.$v['cycle'];
    $body='<p>Κεντρικό κατάστημα Social-Zeal: αγορά συνδρομής γραφείου, χωρίς μεταφορά ασφαλισμένων στο WordPress. Ανεξάρτητο από τη σύνδεση WordPress κάθε ασφαλιστικού γραφείου.</p>';
    if(!commerceReady())return box('Πωλήσεις TALOS μέσω WordPress',$body.'<p>Εκτελέστε bin/release-upgrade.php.</p>');
    $body.='<p>Endpoint: <code>'.e(rtrim(config()['app_url'],'/').'/commerce.php').'</code>. Αρχικά απενεργοποιημένο. Μία πληρωμένη παραγγελία αντιστοιχεί σε μία περίοδο συνδρομής. Αυτόματες επαναλαμβανόμενες χρεώσεις δεν περιλαμβάνονται.</p>';
    $planRows=[];foreach(rows('SELECT id,name,active FROM plans ORDER BY name') as $p)$planRows[]=[e($p['name']),e($p['id']),e($p['active']?'Ενεργό':'Ανενεργό')];$body.=table(['Πακέτο','ID για αντιστοίχιση','Κατάσταση'],$planRows);
    if(can('integrations.edit'))$body.=form('commerce-save',check('enabled','Ενεργή εμπορική σύνδεση',(bool)$c['enabled']).field('store_url','URL κεντρικού WordPress',$c['store_url'],'url',true).field('commerce_secret','Κοινό μυστικό 48+ χαρακτήρων - κενό για διατήρηση','','password').field('products','Αντιστοιχίσεις: product_id|plan_id|monthly ή annual',implode("\n",$maps),'textarea'));
    $rs=[];foreach(rows('SELECT r.external_order,r.created_at,f.name FROM commerce_receipts r JOIN offices f ON f.id=r.office_id ORDER BY r.created_at DESC LIMIT 20') as $r)$rs[]=[e($r['external_order']),e($r['name']),e(uiDateTime($r['created_at']))];
    return box('Πωλήσεις TALOS μέσω WordPress',$body.table(['Παραγγελία WP','Γραφείο','Ενεργοποίηση'],$rs));
}
function commerceVerify(string $body,string $stamp,string $signature,array $c): array
{
    if(!$c['enabled']||!$c['secret'])throw new \DomainException('Η εμπορική σύνδεση είναι ανενεργή.');
    if(!ctype_digit($stamp)||abs(time()-(int)$stamp)>300||!preg_match('/^[a-f0-9]{64}$/D',$signature))throw new \DomainException('Μη έγκυρη υπογραφή ή χρόνος.');
    $expected=hash_hmac('sha256',$stamp."\n".$body,secretOpen($c['secret'],'commerce'));
    if(!hash_equals($expected,$signature))throw new \DomainException('Μη έγκυρη υπογραφή.');
    $v=json_decode($body,true,16,JSON_THROW_ON_ERROR);if(!is_array($v))throw new \DomainException('Μη έγκυρο μήνυμα.');return $v;
}
function commerceProvision(array $v,array $c): array
{
    if(!commerceReady())throw new \DomainException('Η εμπορική σύνδεση δεν έχει εγκατασταθεί.');
    if(($v['store_url']??'')!==$c['store_url']||($v['type']??'')!=='paid'||($v['currency']??'')!=='EUR'||($v['paid']??null)!==true)throw new \DomainException('Μη υποστηριζόμενη πληρωμή.');
    foreach(['user_id','order_id','product_id'] as $key)if(!is_string($v[$key]??null)||!preg_match('/^[1-9][0-9]{0,17}$/D',$v[$key]))throw new \DomainException('Μη έγκυρο αναγνωριστικό.');
    if(($v['quantity']??null)!==1)throw new \DomainException('Επιτρέπεται μία συνδρομή ανά παραγγελία.');
    $mail=mb_strtolower(email((string)($v['email']??'')));$name=trim((string)($v['name']??''));$company=trim((string)($v['company']??''));
    if(!$name||!$company||mb_strlen($name)>180||mb_strlen($company)>180)throw new \DomainException('Απαιτούνται ονοματεπώνυμο και επωνυμία γραφείου.');
    if(!is_string($v['amount']??null))throw new \DomainException('Μη έγκυρο ποσό.');$paid=cents($v['amount']);if($paid<1)throw new \DomainException('Απαιτείται θετικό ποσό.');
    $store=hash('sha256',$c['store_url']);$hash=hash('sha256',json_encode($v,JSON_THROW_ON_ERROR));
    $lock='talos-commerce:'.substr(hash('sha256',$store.'|'.$v['user_id']),0,45);
    if((int)q('SELECT GET_LOCK(?,10)',[$lock])->fetchColumn()!==1)throw new \RuntimeException('Προσωρινά απασχολημένο.');
    try{return transaction(function()use($v,$c,$mail,$name,$company,$paid,$store,$hash){
        $old=one('SELECT * FROM commerce_receipts WHERE store_hash=? AND external_order=?',[$store,$v['order_id']]);
        if($old){if(!hash_equals($old['payload_hash'],$hash))throw new \DomainException('Η παραγγελία έχει διαφορετικό περιεχόμενο. Χρειάζεται έλεγχος.');return ['status'=>'already_applied','login_url'=>rtrim(config()['app_url'],'/').'/index.php?page=login'];}
        $map=$c['products'][$v['product_id']]??null;$plan=$map?one('SELECT * FROM plans WHERE id=? AND active=1 FOR UPDATE',[$map['plan_id']]):null;
        if(!$plan)throw new \DomainException('Το προϊόν δεν αντιστοιχεί σε ενεργό πακέτο.');
        $cycle=$map['cycle'];$expected=(int)$plan[$cycle==='annual'?'annual_cents':'monthly_cents'];
        if($paid!==$expected||$expected<1)throw new \DomainException('Το ποσό προϊόντος δεν συμφωνεί με την τιμή του πακέτου.');
        $account=one('SELECT * FROM commerce_accounts WHERE store_hash=? AND external_user=?',[$store,$v['user_id']]);
        if(!$account){
            if(one('SELECT id FROM users WHERE email=?',[$mail]))throw new \DomainException('Το email υπάρχει ήδη στο TALOS. Χρειάζεται ελεγχόμενη σύνδεση από τον διαχειριστή.');
            $oid=uid();$rid=uid();$uid=uid();
            insert('offices',['id'=>$oid,'name'=>$company,'email'=>$mail,'status'=>'active','created_at'=>now()]);
            insert('roles',['id'=>$rid,'office_id'=>$oid,'name'=>'Πλήρης διαχείριση γραφείου','all_access'=>1,'permissions'=>'[]','created_at'=>now()]);
            $u=['id'=>$uid,'office_id'=>$oid,'role_id'=>$rid,'name'=>$name,'email'=>$mail,'kind'=>'office','active'=>0,'created_at'=>now()];insert('users',$u);
            insert('commerce_accounts',['store_hash'=>$store,'external_user'=>$v['user_id'],'office_id'=>$oid,'user_id'=>$uid,'created_at'=>now()]);
            ensureFolders($oid);queueInvitationRecord($u);
        }else{
            $oid=$account['office_id'];$u=one('SELECT * FROM users WHERE id=? AND office_id=?',[$account['user_id'],$oid]);
            if(!$u||$u['email']!==$mail)throw new \DomainException('Η ταυτότητα λογαριασμού χρειάζεται έλεγχο.');
            $o=one('SELECT * FROM offices WHERE id=? FOR UPDATE',[$oid]);
            if(!$o||$o['status']!=='active'||($o['plan_id']&&$o['plan_id']!==$plan['id']))throw new \DomainException('Αλλαγή πακέτου ή ανενεργό γραφείο απαιτεί έλεγχο διαχειριστή.');
        }
        $o=one('SELECT * FROM offices WHERE id=? FOR UPDATE',[$oid]);$order=uid();$snapshot=['features'=>json_decode($plan['features'],true),'version'=>$plan['version'],'period_amount_cents'=>$paid,'billing_cycle'=>$cycle];
        insert('orders',['id'=>$order,'office_id'=>$oid,'kind'=>'plan','label'=>$plan['name'].' · WordPress #'.$v['order_id'],'amount_cents'=>$paid,'quantity'=>1,'plan_id'=>$plan['id'],'cycle'=>$cycle,'plan_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'status'=>'paid','reference'=>'wordpress:'.$v['order_id'],'paid_at'=>now(),'created_at'=>now()]);
        $end=addPeriod(max(today(),$o['subscription_end']??today()),$cycle==='annual'?12:1);
        update('offices',['plan_id'=>$plan['id'],'subscription_end'=>$end],$oid);setSetting('entitlements',$snapshot,$oid);
        insert('commerce_receipts',['store_hash'=>$store,'external_order'=>$v['order_id'],'payload_hash'=>$hash,'office_id'=>$oid,'order_id'=>$order,'created_at'=>now()]);
        insert('audit_log',['office_id'=>$oid,'actor_id'=>null,'action'=>'commerce.subscription.applied','entity_id'=>$order,'details'=>json_encode(['external_order'=>$v['order_id'],'plan_id'=>$plan['id']],JSON_THROW_ON_ERROR),'created_at'=>now()]);
        return ['status'=>'applied','login_url'=>rtrim(config()['app_url'],'/').'/index.php?page=login'];
    });}finally{q('SELECT RELEASE_LOCK(?)',[$lock]);}
}
function commerceEndpoint(): never
{
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    try{
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);header('Allow: POST');throw new \DomainException('POST only.');}
        if(config()['environment']!=='development'&&($_SERVER['HTTPS']??'')!=='on'&&!(config()['trusted_proxy_https']??false)){http_response_code(400);throw new \DomainException('Απαιτείται HTTPS.');}
        if(is_file(storage('maintenance.lock'))){http_response_code(503);throw new \DomainException('Συντήρηση. Δοκιμάστε ξανά.');}
        if((int)($_SERVER['CONTENT_LENGTH']??0)>16384){http_response_code(413);throw new \DomainException('Πολύ μεγάλο μήνυμα.');}
        $body=file_get_contents('php://input',false,null,0,16385);if(strlen($body)>16384){http_response_code(413);throw new \DomainException('Πολύ μεγάλο μήνυμα.');}
        $c=commerceConfig();$v=commerceVerify($body,(string)($_SERVER['HTTP_X_TALOS_TIMESTAMP']??''),(string)($_SERVER['HTTP_X_TALOS_SIGNATURE']??''),$c);
        echo json_encode(commerceProvision($v,$c),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }catch(\Throwable $e){if(http_response_code()<400)http_response_code($e instanceof \DomainException?409:503);error_log('TALOS commerce: '.get_class($e));echo json_encode(['status'=>'error','message'=>$e instanceof \DomainException?$e->getMessage():'Προσωρινή αποτυχία σύνδεσης.'],JSON_UNESCAPED_UNICODE);}
    exit;
}
