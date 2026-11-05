#!/usr/bin/env php
<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/../app/Installer.php';
require __DIR__.'/../app/Backup.php';
try{
    $v=Talos\config();$opts=getopt('',['apply','backup:']);
    if(!isset($opts['apply'])){echo json_encode(['mode'=>'check_only','code_version'=>Talos\VERSION,'environment'=>$v['environment'],'app_url'=>$v['app_url'],'migrations'=>Talos\rows('SELECT version FROM schema_migrations ORDER BY version'),'apply_requires'=>'maintenance, verified backup from this installation and --apply --backup=/private/file.zip'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;exit;}
    if(!is_file(Talos\storage('maintenance.lock')))throw new RuntimeException('Ενεργοποιήστε πρώτα τη συντήρηση και σταματήστε τα cron.');
    $backup=Talos\backupRead((string)($opts['backup']??''));
    if(!hash_equals($v['installation_id'],$backup['dump']['installation_id']))throw new RuntimeException('Το backup αφορά διαφορετική εγκατάσταση.');
    Talos\migrate();
    require __DIR__.'/workflow-install.php';
    echo json_encode(['status'=>'upgraded','version'=>Talos\VERSION,'maintenance'=>'still_enabled','commerce_default'=>'disabled','next'=>'Verify records and documents before enabling workers and leaving maintenance.'],JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Launch upgrade: '.$e->getMessage().PHP_EOL);exit(1);}
