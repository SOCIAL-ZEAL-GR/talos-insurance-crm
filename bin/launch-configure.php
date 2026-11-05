#!/usr/bin/env php
<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/../app/bootstrap.php';
try{
    $opts=getopt('',['url:','storage:','apply','expect-database:','confirm-isolated-data']);$c=Talos\config();
    if(empty($opts['url']))throw new RuntimeException('Ορίστε το τελικό HTTPS URL με --url=https://app.YOUR_DOMAIN.');
    $url=Talos\wordpressBaseUrl((string)$opts['url']);
    if(parse_url($url,PHP_URL_PATH))throw new RuntimeException('Η εφαρμογή launch εγκαθίσταται στη ρίζα του subdomain.');
    $storage=realpath((string)($opts['storage']??$c['storage_path']));if(!$storage||!is_dir($storage)||!is_writable($storage))throw new RuntimeException('Ο νέος ιδιωτικός φάκελος δεδομένων πρέπει να υπάρχει και να είναι εγγράψιμος.');
    if(str_starts_with($storage,realpath(__DIR__.'/../public').'/')||$storage===realpath(__DIR__.'/../public'))throw new RuntimeException('Το storage δεν επιτρέπεται μέσα στο public.');
    preg_match('/(?:^|;)dbname=([^;]+)/',$c['dsn'],$dbName);$dbname=$dbName[1]??'';
    $missing=0;$docs=Talos\rows('SELECT office_id,stored_name FROM documents');foreach($docs as $d){if(!preg_match('/^[a-f0-9]{32}$/D',$d['office_id'])||!preg_match('/^[a-f0-9]{32}\.(pdf|png|jpg)$/D',$d['stored_name'])||!is_file($storage.'/offices/'.$d['office_id'].'/documents/'.$d['stored_name']))$missing++;}
    $pending=(int)Talos\q("SELECT COUNT(*) FROM outbox WHERE status NOT IN ('sent','cancelled') AND body LIKE ?",['%'.$c['app_url'].'/%'])->fetchColumn();
    $report=['mode'=>isset($opts['apply'])?'apply':'check_only','from_url'=>$c['app_url'],'to_url'=>$url,'database'=>$dbname,'target_storage'=>$storage,'documents'=>count($docs),'missing_documents'=>$missing,'pending_old_url_messages'=>$pending,'warning'=>'Use an isolated production database/storage. Do not reuse live data from dev. Sessions, test records and mail queues require explicit review.'];
    if(isset($opts['apply'])){
        if(!isset($opts['confirm-isolated-data'])||($opts['expect-database']??'')!==$dbname||$dbname==='')throw new RuntimeException('Απαιτούνται --expect-database=PRODUCTION_DB και --confirm-isolated-data, αφού επιβεβαιωθεί η ανεξαρτησία από το dev.');
        if(!is_file($storage.'/maintenance.lock'))throw new RuntimeException('Δημιουργήστε maintenance.lock στο νέο storage πριν την αλλαγή.');
        if($missing||($url!==$c['app_url']&&$pending))throw new RuntimeException('Υπάρχουν ελλείποντα έγγραφα ή εκκρεμή μηνύματα με παλιό URL. Ελέγξτε τα πριν την εφαρμογή.');
        $path=getenv('TALOS_CONFIG')?:__DIR__.'/../config/local.php';$stat=stat($path);$backup=$path.'.pre-launch-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
        if(!copy($path,$backup))throw new RuntimeException('Αποτυχία αντιγράφου ιδιωτικής ρύθμισης.');chmod($backup,0600);
        $c['app_url']=$url;$c['storage_path']=$storage;$c['environment']='production';$tmp=tempnam(dirname($path),'.launch-');chmod($tmp,0600);file_put_contents($tmp,"<?php\nreturn ".var_export($c,true).";\n",LOCK_EX);
        if(function_exists('posix_geteuid')&&posix_geteuid()===0){chown($tmp,$stat['uid']);chgrp($tmp,$stat['gid']);chown($backup,$stat['uid']);chgrp($backup,$stat['gid']);}
        if(!rename($tmp,$path))throw new RuntimeException('Αποτυχία ενεργοποίησης ρύθμισης.');$report['status']='configured';$report['environment']='production';$report['maintenance']='still_enabled';
    }
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Launch configuration: '.$e->getMessage().PHP_EOL);exit(1);}
