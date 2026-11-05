#!/usr/bin/env php
<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/../app/bootstrap.php';
try{
    $a=getopt('',['store-user:','office:','owner:','expect-email:','apply']);$c=Talos\commerceConfig();
    if(!Talos\commerceReady())throw new RuntimeException('Εκτελέστε την αναβάθμιση.');
    $external=(string)($a['store-user']??'');if(!preg_match('/^[1-9][0-9]{0,17}$/D',$external))throw new RuntimeException('Μη έγκυρο WordPress user ID.');
    $u=Talos\one("SELECT u.id,u.office_id,u.email FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.office_id=? AND u.kind='office' AND u.active=1 AND u.folders_all=1 AND r.all_access=1",[$a['owner']??'',$a['office']??'']);
    if(!$u||mb_strtolower((string)($a['expect-email']??''))!==$u['email'])throw new RuntimeException('Επιβεβαιώστε υπεύθυνο γραφείου και ίδιο email με τον ιδιοκτήτη λογαριασμού WordPress.');
    $store=hash('sha256',$c['store_url']);
    if(Talos\one('SELECT external_user FROM commerce_accounts WHERE store_hash=? AND (external_user=? OR office_id=?)',[$store,$external,$u['office_id']]))throw new RuntimeException('Υπάρχει ήδη αντιστοίχιση. Δεν αντικαθίσταται.');
    if(isset($a['apply']))Talos\insert('commerce_accounts',['store_hash'=>$store,'external_user'=>$external,'office_id'=>$u['office_id'],'user_id'=>$u['id'],'created_at'=>Talos\now()]);
    if(isset($a['apply']))Talos\insert('audit_log',['office_id'=>$u['office_id'],'actor_id'=>null,'action'=>'commerce.account.linked','entity_id'=>$u['id'],'details'=>json_encode(['external_user'=>$external]),'created_at'=>Talos\now()]);
    echo json_encode(['mode'=>isset($a['apply'])?'linked':'check_only','store_user'=>$external,'office_id'=>$u['office_id'],'owner_id'=>$u['id']],JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Commerce link: '.$e->getMessage().PHP_EOL);exit(1);}
