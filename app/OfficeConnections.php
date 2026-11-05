<?php
declare(strict_types=1);
namespace Talos;

function auditOfficeEvent(string $office,string $action,array $details=[]): void
{
    if(!isPlatform()&&officeId()!==$office)throw new \DomainException('Μη διαθέσιμο γραφείο.');
    insert('audit_log',['office_id'=>$office,'actor_id'=>user()['id'],'action'=>$action,'entity_id'=>$office,'details'=>json_encode($details,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'created_at'=>now()]);
}

function wordpressBaseUrl(string $raw): string
{
    $raw=trim($raw);$parts=parse_url($raw);
    if(!filter_var($raw,FILTER_VALIDATE_URL))throw new \DomainException('Μη έγκυρο URL WordPress.');
    if(!$parts||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'],$parts['pass'])||isset($parts['user'])||isset($parts['query'])||isset($parts['fragment'])||isset($parts['port'])&&$parts['port']!==443||!filter_var($parts['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||str_contains($raw,"\r")||str_contains($raw,"\n"))throw new \DomainException('Συμπλήρωσε έγκυρο HTTPS URL WordPress, χωρίς κωδικούς, query ή fragment.');
    return rtrim($raw,'/');
}
function wordpressPublicIp(string $ip): bool
{
    if(str_starts_with(strtolower($ip),'ff')||filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)&&((int)explode('.',$ip)[0]>=224))return false;
    return !str_starts_with(strtolower($ip),'::ffff:')&&filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)!==false;
}
function wordpressProbe(array $connection,string $oid): array
{
    if(!function_exists('curl_init'))throw new \DomainException('Για δοκιμή WordPress απαιτείται ενεργό PHP cURL στο Plesk.');
    $url=wordpressBaseUrl($connection['url']);$host=parse_url($url,PHP_URL_HOST);
    $addresses=[];foreach(@dns_get_record($host,DNS_A|DNS_AAAA)?:[] as $record){$ip=$record['ip']??$record['ipv6']??'';if($ip!=='')$addresses[]=$ip;}
    $addresses=array_values(array_unique([...$addresses,...(@gethostbynamel($host)?:[])]));
    if(!$addresses||array_filter($addresses,fn($ip)=>!wordpressPublicIp($ip)))throw new \DomainException('Το WordPress πρέπει να επιλύεται αποκλειστικά σε δημόσιες IP.');
    $ip=$addresses[0];$body='';$handle=curl_init($url.'/wp-json/wp/v2/users/me?context=edit');
    curl_setopt_array($handle,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_RESOLVE=>[$host.':443:'.(str_contains($ip,':')?'['.$ip.']':$ip)],CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Basic '.base64_encode($connection['username'].':'.secretOpen($connection['password'],'wordpress:'.$oid))],CURLOPT_WRITEFUNCTION=>function($curl,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>65536)return 0;$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);curl_close($handle);
    $data=json_decode($body,true);
    if($ok===false||$status!==200||!is_array($data)||!isset($data['id'])||!is_numeric($data['id']))throw new \DomainException(match($status){401=>'Το WordPress απέρριψε το όνομα χρήστη ή το Application Password.',403=>'Ο χρήστης WordPress δεν έχει την απαραίτητη πρόσβαση API.',404=>'Δεν βρέθηκε το WordPress REST API σε αυτό το URL.',default=>'Η δοκιμή WordPress απέτυχε. Έλεγξε HTTPS, REST API και την πρόσβαση του χρήστη.'});
    return ['status'=>'verified','at'=>now(),'wordpress_user_id'=>(int)$data['id'],'name'=>(string)($data['name']??'')];
}
function operationsAction(string $action): never
{
    if($action==='bluebyte-rule-save'){
        if(!isPlatform())throw new \DomainException('Οι κανόνες γέφυρας διαχειρίζονται από την πλατφόρμα.');need('integrations.edit');
        $oid=required('office_id',32);if(!one('SELECT id FROM offices WHERE id=?',[$oid]))throw new \DomainException('Το γραφείο δεν είναι διαθέσιμο.');
        $before=blueByteFilter($oid);transaction(function()use($oid,$before){blueByteSaveFilter($oid,true);auditOfficeEvent($oid,'bridge.rules.saved',['before'=>$before,'after'=>blueByteFilter($oid)]);});
        flash('Οι κανόνες αποθηκεύτηκαν. Δεν εκτελέστηκε συγχρονισμός.');redirect('integrations',['office'=>$oid]);
    }
    if($action==='wordpress-grant-save'){
        if(!isPlatform())throw new \DomainException('Η έγκριση WordPress ανήκει στην πλατφόρμα.');need('integrations.edit');
        $oid=required('office_id',32);if(!one('SELECT id FROM offices WHERE id=?',[$oid]))throw new \DomainException('Το γραφείο δεν είναι διαθέσιμο.');
        setSetting('wordpress_access',['enabled'=>isset($_POST['enabled'])],$oid);auditOfficeEvent($oid,'wordpress.grant.saved',['enabled'=>isset($_POST['enabled'])]);redirect('integrations',['office'=>$oid]);
    }
    if(isPlatform()||isPortal()||!user()['folders_all'])throw new \DomainException('Η σύνδεση ανήκει στον διαχειριστή του συγκεκριμένου γραφείου.');
    need('integrations.edit');guardFeature('integrations');$oid=officeId();
    if(!(setting('wordpress_access',$oid,[])['enabled']??false))throw new \DomainException('Η πλατφόρμα δεν έχει ενεργοποιήσει τη σύνδεση WordPress για αυτό το γραφείο.');
    $value=setting('wordpress_connection',$oid,[])?:[];
    if($action==='wordpress-save'){
        $url=wordpressBaseUrl(required('wordpress_url',500));$username=required('wordpress_username',100);$password=input('wordpress_password',200);
        if(str_contains($username,':')||preg_match('/[\r\n]/',$username))throw new \DomainException('Μη έγκυρο όνομα χρήστη WordPress.');
        $same=($value['url']??'')===$url&&($value['username']??'')===$username;
        if(!$same&&$password==='')throw new \DomainException('Για νέο site ή χρήστη συμπλήρωσε το αντίστοιχο Application Password.');
        $sealed=$password!==''?secretSeal($password,'wordpress:'.$oid):($value['password']??'');if($sealed==='')throw new \DomainException('Συμπλήρωσε Application Password.');
        setSetting('wordpress_connection',['url'=>$url,'username'=>$username,'password'=>$sealed,'updated_at'=>now()],$oid);
        audit('wordpress.connection.saved',null,['site'=>$url]);flash('Η σύνδεση αποθηκεύτηκε. Πάτησε Έλεγχος API για επαλήθευση.');
    }elseif($action==='wordpress-test'){
        if(empty($value['url'])||empty($value['password']))throw new \DomainException('Πρώτα αποθήκευσε τη σύνδεση WordPress.');
        try{$test=wordpressProbe($value,$oid);}catch(\DomainException $e){$test=['status'=>'failed','at'=>now(),'message'=>$e->getMessage()];}
        $value['test']=$test;setSetting('wordpress_connection',$value,$oid);audit('wordpress.connection.tested',null,['status'=>$test['status']]);flash($test['status']==='verified'?'Το WordPress API επαληθεύτηκε. Δεν μεταφέρθηκαν δεδομένα πελατών.':$test['message']);
    }else throw new \DomainException('Μη διαθέσιμη ενέργεια.');
    redirect('integrations');
}
function wordpressAdminPanel(): string
{
    $rows=[];$options=[];foreach(rows('SELECT id,name FROM offices ORDER BY name') as $office){$options[$office['id']]=$office['name'];$grant=setting('wordpress_access',$office['id'],[]);$value=setting('wordpress_connection',$office['id'],[])?:[];$rows[]=[e($office['name']),badge(!empty($grant['enabled'])?'Ενεργή άδεια':'Ανενεργή'),e($value['url']??'—'),e($value['test']['status']??'Δεν έχει ελεγχθεί'),linkTo('Διαχείριση','integrations',['office'=>$office['id']])];}
    $oid=is_string($_GET['office']??null)&&isset($options[$_GET['office']])?$_GET['office']:array_key_first($options);
    $s=box('WordPress ανά γραφείο','<p>Κάθε γραφείο έχει δικό του site, χρήστη και Application Password. Η πλατφόρμα εγκρίνει ή ανακαλεί τη δυνατότητα σύνδεσης. Οι κωδικοί δεν είναι κοινοί και δεν εμφανίζονται στον admin.</p>'.table(['Γραφείο','Άδεια','Site','Έλεγχος API','Ενέργεια'],$rows));
    if($oid&&can('integrations.edit'))$s.=box('Άδεια WordPress',form('wordpress-grant-save',select('office_id','Γραφείο',$options,$oid).check('enabled','Ενεργή σύνδεση WordPress',(bool)(setting('wordpress_access',$oid,[])['enabled']??false))));
    return $s;
}
function wordpressOfficePanel(): string
{
    $oid=officeId();$allowed=(bool)(setting('wordpress_access',$oid,[])['enabled']??false);$value=setting('wordpress_connection',$oid,[])?:[];
    $s='<p>Άδεια πλατφόρμας: '.badge($allowed?'Ενεργή':'Ανενεργή').'</p><p>Η σύνδεση αφορά αποκλειστικά το WordPress αυτού του γραφείου. Επαληθεύει API πρόσβαση· δεν ενεργοποιεί ακόμη portal/SSO ή συγχρονισμό προσωπικών δεδομένων.</p>';
    if($allowed&&can('integrations.edit')&&user()['folders_all']){
        $s.=form('wordpress-save',field('wordpress_url','URL WordPress',$value['url']??'','url',true).field('wordpress_username','Χρήστης WordPress',$value['username']??'','text',true).field('wordpress_password','Application Password · κενό για διατήρηση','','password').'<p>Δημιουργείται στο WordPress → Χρήστες → Προφίλ → Application Passwords. Δεν είναι ο κωδικός εισόδου του χρήστη.</p>');
        if(!empty($value['password']))$s.=form('wordpress-test','', '', 'Έλεγχος API WordPress');
    }
    if(!empty($value['test']))$s.=uiDetails(['Τελευταίος έλεγχος'=>$value['test']['at'],'Αποτέλεσμα'=>$value['test']['status'],'Χρήστης API'=>$value['test']['name']??'','Μήνυμα'=>$value['test']['message']??'']);
    return box('Σύνδεση WordPress γραφείου',$s);
}
