#!/usr/bin/env php
<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../app/bootstrap.php';
use function Talos\{db,one,q,insert,now,uid,rows,setting,setSetting};
try{
    $lock=(int)q('SELECT GET_LOCK(?,10)',['talos:workflow-install'])->fetchColumn();
    if($lock!==1)throw new RuntimeException('Άλλη εγκατάσταση εκτελείται.');
    try{
        $path=__DIR__.'/../database/migrations/023_workflow.sql';$sql=file_get_contents($path);$hash=hash('sha256',$sql);
        $old=one('SELECT * FROM schema_migrations WHERE version=?',['023_workflow.sql']);
        if($old&&!hash_equals($old['checksum'],$hash))throw new RuntimeException('Migration checksum mismatch.');
        if(!$old){
            foreach(preg_split('/;\s*(?:\n|$)/',$sql) as $stmt){$stmt=trim($stmt);if($stmt!=='')db()->exec(preg_replace('/CREATE TABLE (?!IF)/','CREATE TABLE IF NOT EXISTS ',$stmt));}
            insert('schema_migrations',['version'=>'023_workflow.sql','checksum'=>$hash,'applied_at'=>now()]);
        }
        $migrated=Talos\transaction(function(){
            $count=0;
            foreach(rows('SELECT * FROM requests ORDER BY created_at,id') as $r){
                if(one('SELECT id FROM wf_tickets WHERE legacy_id=?',[$r['id']]))continue;
                insert('wf_tickets',['id'=>$r['id'],'office_id'=>$r['office_id'],'customer_id'=>$r['customer_id'],'topic'=>$r['topic'],'category'=>'general','status'=>$r['status']==='answered'?'waiting_customer':'new','legacy_id'=>$r['id'],'created_at'=>$r['created_at'],'updated_at'=>$r['updated_at']]);
                foreach([['body',$r['body'],$r['created_at']],['reply',$r['reply'],$r['updated_at']]] as [$kind,$body,$time])if($body!==null&&$body!=='')insert('wf_messages',['id'=>md5('legacy:'.$kind.':'.$r['id']),'office_id'=>$r['office_id'],'ticket_id'=>$r['id'],'body'=>$body,'created_at'=>$time]);
                $count++;
            }
            foreach(rows('SELECT id FROM offices') as $o){
                $ent=setting('entitlements',$o['id'],[]);
                if(in_array('requests',$ent['features']??[],true)&&!in_array('tasks',$ent['features']??[],true)){$ent['features'][]='tasks';setSetting('entitlements',$ent,$o['id']);}
            }
            return $count;
        });
        echo json_encode(['status'=>'installed','version'=>Talos\VERSION,'legacy_tickets_migrated'=>$migrated,'portfolio_rows_changed'=>0,'automatic_renewals_default'=>false,'manual_crm_default'=>false],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
    }finally{q('SELECT RELEASE_LOCK(?)',['talos:workflow-install']);}
}catch(Throwable $e){fwrite(STDERR,'Preview 23: '.$e->getMessage().PHP_EOL);exit(1);}
