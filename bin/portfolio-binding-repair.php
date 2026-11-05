#!/usr/bin/env php
<?php
declare(strict_types=1);
namespace TalosBindingRepair;
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/portfolio-binding-check.php';
use function TalosBindingCheck\{query,connection,snapshot,normal,signature,portfolio,check};

function digest(array $value): string
{
    return hash('sha256',json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}
function dataDigest(array $data): string
{
    $result=[];
    foreach($data as $table=>$rows){
        $result[$table]=array_map(static fn($r)=>normal($r),$rows);
        sort($result[$table],SORT_STRING);
    }
    ksort($result);return digest($result);
}
function targetConnection(string $path,bool $write): array
{
    if(!$write)return connection($path);
    $c=require $path;
    if(!is_array($c)||!isset($c['dsn'],$c['db_user'],$c['installation_id'],$c['environment']))throw new \RuntimeException('Not a supported target configuration.');
    if(!in_array($c['environment'],['staging','development'],true))throw new \RuntimeException('Target must be staging/development.');
    $db=new \PDO($c['dsn'],$c['db_user'],$c['db_password']??'',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC,\PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->exec('SET SESSION innodb_lock_wait_timeout=10');
    $db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    $db->exec('SET TRANSACTION READ WRITE');$db->beginTransaction();
    return [$c,$db];
}
function pausedSettings(\PDO $target,string $office): array
{
    $settings=[];
    foreach(query($target,"SELECT name,value FROM settings WHERE scope_id=? AND name IN ('drive_source','drive_source_state','bridge_access') ORDER BY name",[$office]) as $r){
        $settings[$r['name']]=json_decode($r['value'],true,64,JSON_THROW_ON_ERROR);
        if(!is_array($settings[$r['name']]))throw new \RuntimeException('Source settings require review.');
    }
    if(!empty($settings['drive_source']['enabled'])||!empty($settings['drive_source']['auto_apply'])||!empty($settings['drive_source_state']['pending']))throw new \RuntimeException('Disable periodic checking and automatic application, and finish pending source work before binding.');
    return $settings;
}
function plan(array $v,\PDO $source,\PDO $target,array $sc,array $tc,string $office,string $snapshotHash): array
{
    $settings=pausedSettings($target,$office);
    $report=check($v,$source,$target,$office);
    if($report['status']!=='ready_for_plan')throw new \RuntimeException('Binding preflight needs review: '.implode(',',$report['issues']));
    $sourceRows=[];$targetRows=[];$registrations=[];
    foreach($report['source_namespaces'] as $ns){
        $row=query($source,'SELECT * FROM import_sources WHERE id=? AND office_id=?',[$ns['source_prefix'],$v['source_office']])[0]??null;
        if(!$row||!$row['last_generated_at']||!preg_match('/^[a-f0-9]{64}$/D',$row['last_hash']??''))throw new \RuntimeException('Source checkpoint/hash unavailable.');
        json_decode($row['mapping'],true,64,JSON_THROW_ON_ERROR);
        $sourceRows[$row['id']]=$row;
        $existing=query($target,'SELECT * FROM import_sources WHERE id=? OR (office_id=? AND name=?) ORDER BY id',[$row['id'],$office,$row['name']]);
        $targetRows[$row['id']]=$existing;
        if($ns['target_status']==='registration_needed')$registrations[$row['id']]=$row;
        elseif($ns['target_status']!=='already_registered')throw new \RuntimeException('Conflicting source registration.');
        elseif(count($existing)!==1||normal($existing[0],['office_id','updated_at'])!==normal($row,['office_id','updated_at']))throw new \RuntimeException('Existing source registration metadata differs from verified source.');
    }
    if(!$sourceRows)throw new \RuntimeException('Snapshot has no verified source identities.');
    // Every orphan prefix in this office must be one of the verified snapshot sources.
    $orphans=query($target,"SELECT DISTINCT SUBSTRING(c.external_id,1,32) source_prefix FROM customers c LEFT JOIN import_sources s ON s.id=SUBSTRING(c.external_id,1,32) AND s.office_id=c.office_id WHERE c.office_id=? AND c.external_id REGEXP '^[a-fA-F0-9]{32}:' AND s.id IS NULL",[$office]);
    foreach($orphans as $row)if(!isset($sourceRows[strtolower($row['source_prefix'])]))throw new \RuntimeException('Additional unverified orphan source in target office.');
    $data=portfolio($target,$office);$policies=[];
    foreach($data['policies'] as $p)$policies[$p['external_id']??''][]=$p['id'];
    $policyMap=[];
    foreach($v['tables']['policies'] as $p){
        $matches=$policies[$p['external_id']??'']??[];
        if(count($matches)===1)$policyMap[$p['id']]=$matches[0];
    }
    $old=[];$current=[];
    foreach($v['tables']['coverages'] as $r){
        if(!isset($policyMap[$r['policy_id']]))continue;
        $key=$policyMap[$r['policy_id']].':'.signature($r);$owner=$r['source_id']??'unowned';
        $old[$key][$owner]=($old[$key][$owner]??0)+1;
    }
    foreach($data['coverages'] as $r)$current[$r['policy_id'].':'.signature($r)][]=$r;
    $bindings=[];
    foreach($old as $key=>$owners){
        if(count($owners)!==1||isset($owners['unowned']))continue;
        $owner=array_key_first($owners);$expected=$owners[$owner];$rows=$current[$key]??[];$linked=0;
        foreach($rows as $r)if(($r['source_id']??null)===$owner)$linked++;
        if($linked===$expected)continue; // Identical extra manual coverages remain manual.
        if(count($rows)!==$expected)throw new \RuntimeException('Coverage candidate group changed.');
        foreach($rows as $r){
            if(($r['source_id']??null)!==null&&$r['source_id']!==$owner)throw new \RuntimeException('Coverage belongs to another source.');
            if(($r['source_id']??null)===null)$bindings[$owner][]=$r['id'];
        }
    }
    ksort($bindings);foreach($bindings as &$ids)sort($ids,SORT_STRING);unset($ids);
    $bindCount=array_sum(array_map('count',$bindings));
    if($bindCount!==$report['coverage_ownership']['candidates_for_source_ownership'])throw new \RuntimeException('Coverage plan count does not match verified preflight.');
    // Only hashes and source identity metadata are exposed in the review token.
    $review=[
        'format'=>'talos.binding.plan.v1','snapshot_sha256'=>$snapshotHash,
        'snapshot_id'=>$v['snapshot_id'],'source_installation'=>hash('sha256',$sc['installation_id']),
        'target_installation'=>hash('sha256',$tc['installation_id']),'target_office'=>$office,
        'target_portfolio_sha256'=>dataDigest($data),
        'source_definitions_sha256'=>dataDigest(['sources'=>array_values($sourceRows)]),
        'target_sources_sha256'=>digest($targetRows),'settings_sha256'=>digest($settings),
        'bindings_sha256'=>digest($bindings),'sources'=>array_values($report['source_namespaces']),
        'register_sources'=>count($registrations),'bind_coverages'=>$bindCount,
    ];
    return ['review'=>$review,'approval_token'=>digest($review),'report'=>$report,'data'=>$data,'registrations'=>$registrations,'bindings'=>$bindings];
}
function lockFile(string $path)
{
    if(is_link($path))throw new \RuntimeException('Worker lock path is a symlink.');
    $exists=file_exists($path);$f=fopen($path,'c');
    if(!$f)throw new \RuntimeException('Cannot open worker lock.');
    if(!$exists){
        chmod($path,0600);
        $st=stat(dirname($path));
        if(function_exists('posix_geteuid')&&posix_geteuid()===0){chown($path,$st['uid']);chgrp($path,$st['gid']);}
    }
    if(!flock($f,LOCK_EX|LOCK_NB)){fclose($f);throw new \RuntimeException('Source worker is running; retry after it finishes.');}
    return $f;
}
function journal(array $tc,string $office,array $plan): string
{
    $base=realpath($tc['storage_path']??'');
    if(!$base)throw new \RuntimeException('Private target storage unavailable.');
    $dir=$base.'/binding-journals';
    if(is_link($dir)||(!is_dir($dir)&&!mkdir($dir,0700)))throw new \RuntimeException('Private journal directory unavailable.');
    chmod($dir,0700);
    $path=$dir.'/'.$office.'-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.json';
    $f=fopen($path,'x');if(!$f)throw new \RuntimeException('Cannot create recovery journal.');
    chmod($path,0600);
    $raw=json_encode(['format'=>'talos.binding.journal.v1','created_at'=>gmdate('c'),'review'=>$plan['review'],'approval_token'=>$plan['approval_token'],'original_source_registrations'=>'absent_for_registration_candidates','register_sources'=>array_keys($plan['registrations']),'coverage_previous_source_id'=>null,'coverage_bindings'=>$plan['bindings']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||(function_exists('fsync')&&!fsync($f)))throw new \RuntimeException('Recovery journal could not be persisted.');}finally{fclose($f);}
    return $path;
}
function applyPlan(\PDO $target,string $office,array $plan,string $token): array
{
    if(!preg_match('/^[a-f0-9]{64}$/D',$token)||!hash_equals($plan['approval_token'],$token))throw new \RuntimeException('Review token does not match current data. Run preview again; no changes were applied.');
    $registered=0;$bound=0;
    foreach($plan['registrations'] as $row){
        $s=$target->prepare('INSERT INTO import_sources(id,office_id,name,mapping,last_generated_at,last_hash,updated_at) VALUES(?,?,?,?,?,?,?)');
        $s->execute([$row['id'],$office,$row['name'],$row['mapping'],$row['last_generated_at'],$row['last_hash'],gmdate('Y-m-d H:i:s')]);$registered++;
    }
    foreach($plan['bindings'] as $owner=>$ids){
        foreach(array_chunk($ids,400) as $chunk){
            $s=$target->prepare('UPDATE coverages v JOIN policies p ON p.id=v.policy_id SET v.source_id=? WHERE p.office_id=? AND v.source_id IS NULL AND v.id IN ('.implode(',',array_fill(0,count($chunk),'?')).')');
            $s->execute(array_merge([$owner,$office],$chunk));
            if($s->rowCount()!==count($chunk))throw new \RuntimeException('Coverage ownership changed during application.');$bound+=$s->rowCount();
        }
    }
    $after=portfolio($target,$office);
    if(dataDigest(['customers'=>$after['customers'],'policies'=>$after['policies']])!==dataDigest(['customers'=>$plan['data']['customers'],'policies'=>$plan['data']['policies']]))throw new \RuntimeException('Unexpected customer or policy mutation.');
    $expected=$plan['data'];$owners=[];foreach($plan['bindings'] as $owner=>$ids)foreach($ids as $id)$owners[$id]=$owner;
    foreach($expected['coverages'] as &$r)if(isset($owners[$r['id']]))$r['source_id']=$owners[$r['id']];unset($r);
    if(dataDigest($after)!==dataDigest($expected))throw new \RuntimeException('Unexpected portfolio mutation.');
    return ['sources_registered'=>$registered,'coverages_bound'=>$bound,'customers_changed'=>0,'policies_changed'=>0,'coverage_values_changed'=>0];
}

$source=null;$target=null;$locks=[];$committed=false;
try{
    $command=$argv[1]??'help';$write=$command==='apply';
    if(!in_array($command,['preview','apply'],true)||$argc!==($write?7:6)){
        echo "Usage: php bin/portfolio-binding-repair.php preview SOURCE_CONFIG TARGET_CONFIG TARGET_OFFICE ORIGINAL_PORTFOLIO.zip\n       php bin/portfolio-binding-repair.php apply SOURCE_CONFIG TARGET_CONFIG TARGET_OFFICE ORIGINAL_PORTFOLIO.zip APPROVAL_TOKEN\nPreview is read-only. Apply revalidates everything and changes only staging source registration and verified coverage ownership.\n";exit($argc===1?0:2);
    }
    $v=snapshot($argv[5]);$snapshotHash=hash_file('sha256',$argv[5]);
    [$sc,$source]=connection($argv[2]);
    // Validate the target without starting a writable transaction or creating locks.
    [$tc,$target]=connection($argv[3]);
    $office=$argv[4];
    if(!in_array($tc['environment'],['staging','development'],true))throw new \RuntimeException('Target must be staging/development.');
    $sourceDb=query($source,'SELECT DATABASE() db,@@hostname host,@@port port,@@server_id server_id')[0];
    $targetDb=query($target,'SELECT DATABASE() db,@@hostname host,@@port port,@@server_id server_id')[0];
    if($sc['installation_id']===$tc['installation_id']||$sc['dsn']===$tc['dsn']||normal($sourceDb)===normal($targetDb))throw new \RuntimeException('Source and target databases/installations must differ.');
    if(!empty($sc['storage_path'])&&!empty($tc['storage_path'])&&realpath($sc['storage_path'])!==false&&realpath($sc['storage_path'])===realpath($tc['storage_path']))throw new \RuntimeException('Source and target private storage directories must differ.');
    if(!hash_equals(hash('sha256',$sc['installation_id']),$v['source_installation_hash']??''))throw new \RuntimeException('Snapshot does not belong to the source installation.');
    if(!preg_match('/^[a-f0-9]{32}$/D',$office)||!query($target,'SELECT id FROM offices WHERE id=?',[$office])||!query($source,'SELECT id FROM offices WHERE id=?',[$v['source_office']]))throw new \RuntimeException('Requested office unavailable.');
    if($write){
        $target->rollBack();$target=null;
        $base=realpath($tc['storage_path']??'');
        if(!$base||!is_dir($base.'/offices/'.$office.'/source-cache'))throw new \RuntimeException('Target private source-cache directory unavailable.');
        $locks[]=lockFile($base.'/source-worker.lock');$locks[]=lockFile($base.'/offices/'.$office.'/source-cache/sync.lock');
        $validatedConfig=$tc;
        [$tc,$target]=targetConnection($argv[3],true);
        if($tc!==$validatedConfig)throw new \RuntimeException('Target configuration changed during validation.');
        query($target,'SELECT id FROM offices WHERE id=? FOR UPDATE',[$office]);
        foreach(['customers','policies','coverages','import_sources','settings','audit_log'] as $table){
            $engine=query($target,'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table])[0]['ENGINE']??'';
            if(strcasecmp($engine,'InnoDB')!==0)throw new \RuntimeException('All affected target tables must use InnoDB.');
        }
    }
    $plan=plan($v,$source,$target,$sc,$tc,$office,$snapshotHash);
    $result=['status'=>$plan['review']['register_sources']||$plan['review']['bind_coverages']?'preview_ready':'already_bound','mode'=>'read_only','database_writes'=>0,'approval_token'=>$plan['approval_token'],'snapshot_counts'=>$v['counts'],'planned_changes'=>['source_registrations'=>$plan['review']['register_sources'],'coverage_source_links'=>$plan['review']['bind_coverages'],'customer_rows'=>0,'policy_rows'=>0,'coverage_values'=>0],'sources'=>$plan['review']['sources'],'source_coverage_content'=>$plan['report']['source_coverage_content'],'target_matching'=>$plan['report']['target_matching']];
    if($write){
        if(!preg_match('/^[a-f0-9]{64}$/D',$argv[6])||!hash_equals($plan['approval_token'],$argv[6]))throw new \RuntimeException('Review token does not match current data. Run preview again; no changes were applied.');
        $journal=journal($tc,$office,$plan);
        $stats=applyPlan($target,$office,$plan,$argv[6]);
        $verified=check($v,$source,$target,$office);
        if($verified['status']!=='ready_for_plan'||$verified['coverage_ownership']['candidates_for_source_ownership']!==0)throw new \RuntimeException('Post-application binding verification failed.');
        foreach($verified['source_namespaces'] as $ns)if($ns['target_status']!=='already_registered')throw new \RuntimeException('Source registration verification failed.');
        $s=$target->prepare("INSERT INTO audit_log(office_id,actor_id,action,entity_id,details,created_at) VALUES(?,NULL,'portfolio.binding.restored',?,?,?)");
        $s->execute([$office,$office,json_encode(['approval_token'=>$plan['approval_token'],'snapshot_id'=>$v['snapshot_id'],'stats'=>$stats],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
        $target->commit();$committed=true;
        $result=['status'=>'applied','mode'=>'staging_transaction','database_writes'=>$stats['sources_registered']+$stats['coverages_bound']+1,'changes'=>$stats,'postcheck'=>['status'=>$verified['status'],'already_linked_coverages'=>$verified['coverage_ownership']['already_linked'],'pending_coverage_links'=>0],'recovery_journal'=>$journal,'automatic_sync_enabled'=>false];
    }else{$target->rollBack();}
    $source->rollBack();
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
}catch(\Throwable $e){
    foreach([$target,$source] as $db)if($db instanceof \PDO&&$db->inTransaction())$db->rollBack();
    $message=$e instanceof \PDOException?'Database operation failed; the target transaction was rolled back.':($e instanceof \JsonException?'Invalid JSON in snapshot or source settings.':$e->getMessage());
    fwrite(STDERR,json_encode(['status'=>$committed?'applied_response_error':'stopped','database_writes'=>$committed?'committed':0,'message'=>$message],JSON_UNESCAPED_UNICODE)."\n");exit(1);
}finally{
    foreach(array_reverse($locks) as $f){flock($f,LOCK_UN);fclose($f);}
}
