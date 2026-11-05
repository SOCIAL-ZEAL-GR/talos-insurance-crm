#!/usr/bin/env php
<?php
declare(strict_types=1);
// Diagnostic only. Both database transactions are explicitly READ ONLY.
namespace TalosBindingCheck;
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function query(\PDO $db,string $sql,array $args=[]): array
{
    $q=$db->prepare($sql);$q->execute($args);return $q->fetchAll();
}
function connection(string $path): array
{
    if(!is_file($path)||!is_readable($path))throw new \RuntimeException('Configuration unavailable.');
    $c=require $path;
    if(!is_array($c)||!isset($c['dsn'],$c['db_user'],$c['installation_id'],$c['environment'])||$c['installation_id']==='')throw new \RuntimeException('Not a supported installation configuration.');
    $db=new \PDO($c['dsn'],$c['db_user'],$c['db_password']??'',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC,\PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
    return [$c,$db];
}
function snapshot(string $path): array
{
    if(!is_file($path))throw new \RuntimeException('Original portfolio ZIP unavailable.');
    $zip=new \ZipArchive();if($zip->open($path)!==true)throw new \RuntimeException('Cannot open original portfolio ZIP.');
    try{
        $stat=$zip->statName('portfolio.json');
        if($zip->numFiles!==2||!$stat||$stat['size']>200*1024*1024)throw new \RuntimeException('Unexpected or oversized portfolio ZIP.');
        $raw=$zip->getFromName('portfolio.json');$hash=$zip->getFromName('sha256.txt');
        if($raw===false||$hash===false||!hash_equals(hash('sha256',$raw),trim($hash)))throw new \RuntimeException('Portfolio checksum mismatch.');
        $v=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    }finally{$zip->close();}
    if(($v['format']??'')!=='talos.portfolio.staging.v1'||!preg_match('/^[a-f0-9]{32}$/D',$v['snapshot_id']??'')||!preg_match('/^[a-f0-9]{32}$/D',$v['source_office']??'')||array_keys($v['tables']??[])!==['customers','policies','coverages'])throw new \RuntimeException('Unsupported portfolio structure.');
    foreach($v['tables'] as $table=>$rows){
        if(!is_array($rows)||count($rows)!==($v['counts'][$table]??-1))throw new \RuntimeException('Portfolio row counts do not match.');
        $seen=[];foreach($rows as $r){if(!is_array($r)||!preg_match('/^[a-f0-9]{32}$/D',$r['id']??'')||isset($seen[$r['id']]))throw new \RuntimeException('Invalid or duplicate snapshot identity.');$seen[$r['id']]=true;if($table!=='coverages'&&($r['office_id']??'')!==$v['source_office'])throw new \RuntimeException('Foreign office in snapshot.');}
    }
    $customers=array_fill_keys(array_column($v['tables']['customers'],'id'),true);
    $policies=array_fill_keys(array_column($v['tables']['policies'],'id'),true);
    foreach($v['tables']['policies'] as $r)if(!isset($customers[$r['customer_id']??'']))throw new \RuntimeException('Snapshot policy/customer relationship is invalid.');
    foreach($v['tables']['coverages'] as $r)if(!isset($policies[$r['policy_id']??'']))throw new \RuntimeException('Snapshot coverage/policy relationship is invalid.');
    return $v;
}
function normal(array $row,array $ignore=[]): string
{
    foreach($ignore as $key)unset($row[$key]);
    foreach($row as &$value)if($value!==null)$value=(string)$value;unset($value);ksort($row);
    return json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
function signature(array $row): string
{
    $v=[];foreach(['label','sum_cents','deductible','terms'] as $key)$v[$key]=$row[$key]??null;
    return hash('sha256',normal($v));
}
function prefix(?string $external): ?string
{
    return preg_match('/^([a-fA-F0-9]{32}):/D',$external??'',$m)?strtolower($m[1]):null;
}
function portfolio(\PDO $db,string $office): array
{
    return ['customers'=>query($db,'SELECT * FROM customers WHERE office_id=? ORDER BY id',[$office]),'policies'=>query($db,'SELECT * FROM policies WHERE office_id=? ORDER BY id',[$office]),'coverages'=>query($db,'SELECT v.* FROM coverages v JOIN policies p ON p.id=v.policy_id WHERE p.office_id=? ORDER BY v.id',[$office])];
}
/** Compare every persisted coverage field and its multiplicity, including policy/source
 * ownership. Regenerated row IDs and timestamps are the only ignored fields. */
function coverageContentComparison(array $snapshotRows,array $liveRows): array
{
    $bag=static function(array $rows): array {
        $counts=[];
        foreach($rows as $row){
            $key=hash('sha256',normal($row,['id','created_at','updated_at']));
            $counts[$key]=($counts[$key]??0)+1;
        }
        return $counts;
    };
    $before=$bag($snapshotRows);$after=$bag($liveRows);$matched=0;
    foreach($before as $key=>$count)$matched+=min($count,$after[$key]??0);
    $oldMissing=count($snapshotRows)-$matched;$newAdded=count($liveRows)-$matched;
    return [
        'comparison'=>'exact_content_multiset_including_policy_and_source',
        'ignored_fields'=>['id','created_at','updated_at'],
        'snapshot_rows'=>count($snapshotRows),'live_rows'=>count($liveRows),
        'exact_content_matches'=>$matched,
        'snapshot_rows_not_found'=>$oldMissing,'live_rows_not_in_snapshot'=>$newAdded,
        'content_equal'=>$oldMissing===0&&$newAdded===0,
    ];
}
function check(array $v,\PDO $source,\PDO $target,string $office): array
{
    $sourceData=portfolio($source,$v['source_office']);$targetData=portfolio($target,$office);$namespaces=[];$issues=[];
    $coverageContent=coverageContentComparison($v['tables']['coverages'],$sourceData['coverages']);
    $drift=[];foreach($v['tables'] as $table=>$oldRows){
        $current=array_column($sourceData[$table],null,'id');$changed=0;$missing=0;
        foreach($oldRows as $r){if(!isset($current[$r['id']])){$missing++;continue;}if(normal($r,['created_at','updated_at'])!==normal($current[$r['id']],['created_at','updated_at']))$changed++;unset($current[$r['id']]);}
        $drift[$table]=['changed'=>$changed,'missing'=>$missing,'added'=>count($current)];
        if(($changed||$missing||$current)&&!($table==='coverages'&&$coverageContent['content_equal']))$issues[]='source_changed_since_snapshot:'.$table;
    }
    $coverageContent['row_identity_changes_only']=$coverageContent['content_equal']&&
        ($drift['coverages']['changed']>0||$drift['coverages']['missing']>0||$drift['coverages']['added']>0);
    $customerMap=[];$policyMap=[];$match=[];
    foreach(['customers','policies'] as $table){
        $byExternal=[];foreach($targetData[$table] as $row)if(($row['external_id']??'')!=='')$byExternal[$row['external_id']][]=$row;
        $stats=['matched'=>0,'missing'=>0,'ambiguous'=>0,'manual_without_source_code'=>0,'locally_changed'=>0,'relationship_conflicts'=>0];
        foreach($v['tables'][$table] as $row){
            $ns=prefix($row['external_id']??null);if($ns===null){$stats['manual_without_source_code']++;continue;}$namespaces[$ns]=true;
            $matches=$byExternal[$row['external_id']]??[];
            if(count($matches)!==1){$stats[$matches?'ambiguous':'missing']++;continue;}
            $mapped=$matches[0];$stats['matched']++;
            if($table==='customers')$customerMap[$row['id']]=$mapped['id'];
            else{
                $policyMap[$row['id']]=$mapped['id'];
                if(($customerMap[$row['customer_id']]??null)!==$mapped['customer_id'])$stats['relationship_conflicts']++;
                $row['customer_id']=$mapped['customer_id'];
            }
            if(normal($row,['id','office_id','created_at','updated_at'])!==normal($mapped,['id','office_id','created_at','updated_at']))$stats['locally_changed']++;
        }
        if($stats['missing']||$stats['ambiguous']||$stats['relationship_conflicts'])$issues[]='target_mapping_needs_review:'.$table;
        $match[$table]=$stats;
    }
    $oldGroups=[];$newGroups=[];$coverage=['candidates_for_source_ownership'=>0,'already_linked'=>0,'originally_unowned'=>0,'unmapped_policy_coverages'=>0,'ambiguous_groups'=>0,'missing_or_changed'=>0,'foreign_ownership_groups'=>0,'additional_target_coverages'=>0,'target_coverages_outside_mapped_policies'=>0];
    $snapshotPolicies=array_column($v['tables']['policies'],null,'id');
    foreach($v['tables']['coverages'] as $row){
        if(($row['source_id']??null)===null){$coverage['originally_unowned']++;if(prefix($snapshotPolicies[$row['policy_id']]['external_id']??null)!==null)$issues[]='unowned_coverage_on_source_policy';}
        if(!isset($policyMap[$row['policy_id']])){$coverage['unmapped_policy_coverages']++;if(!empty($row['source_id']))$issues[]='source_owned_coverage_without_policy_mapping';continue;}
        $owner=$row['source_id']??null;if($owner!==null&&!preg_match('/^[a-f0-9]{32}$/D',$owner))throw new \RuntimeException('Invalid snapshot coverage source.');
        if($owner!==null)$namespaces[$owner]=true;
        $key=$policyMap[$row['policy_id']].':'.signature($row);$oldGroups[$key][$owner??'unowned']=($oldGroups[$key][$owner??'unowned']??0)+1;
    }
    $mappedPolicyIds=array_fill_keys(array_values($policyMap),true);
    foreach($targetData['coverages'] as $row){if(!isset($mappedPolicyIds[$row['policy_id']])){$coverage['target_coverages_outside_mapped_policies']++;continue;}$newGroups[$row['policy_id'].':'.signature($row)][]=$row;}
    foreach($oldGroups as $key=>$owners){
        $rows=$newGroups[$key]??[];unset($newGroups[$key]);
        $sourceOwners=array_diff(array_keys($owners),['unowned']);
        if(!$sourceOwners)continue;
        if(count($owners)!==1){$coverage['ambiguous_groups']++;continue;}
        $owner=$sourceOwners[0];$expected=$owners[$owner];$linked=0;$unowned=0;$foreign=0;
        foreach($rows as $row){if(($row['source_id']??null)===$owner)$linked++;elseif(($row['source_id']??null)===null)$unowned++;else$foreign++;}
        if($foreign){$coverage['foreign_ownership_groups']++;continue;}
        if($linked===$expected){$coverage['already_linked']+=$linked;$coverage['additional_target_coverages']+=$unowned;continue;}
        if($linked>$expected||$linked+$unowned>$expected){$coverage['ambiguous_groups']++;continue;}
        if($linked+$unowned<$expected){$coverage['missing_or_changed']+=$expected-$linked-$unowned;continue;}
        $coverage['already_linked']+=$linked;$coverage['candidates_for_source_ownership']+=$unowned;
    }
    foreach($newGroups as $rows)$coverage['additional_target_coverages']+=count($rows);
    if($coverage['ambiguous_groups']||$coverage['foreign_ownership_groups']||$coverage['missing_or_changed'])$issues[]='coverage_ownership_needs_review';
    $namespaceReport=[];ksort($namespaces);
    foreach(array_keys($namespaces) as $ns){
        $s=query($source,'SELECT id,office_id,name,last_generated_at FROM import_sources WHERE id=?',[$ns])[0]??null;
        if(!$s||$s['office_id']!==$v['source_office']){$namespaceReport[]=['source_prefix'=>$ns,'status'=>'source_identity_unavailable'];$issues[]='source_identity_unavailable';continue;}
        if(!$s['last_generated_at'])$issues[]='source_checkpoint_unavailable';
        $byId=query($target,'SELECT id,office_id,name FROM import_sources WHERE id=?',[$ns])[0]??null;
        $byName=query($target,'SELECT id FROM import_sources WHERE office_id=? AND name=?',[$office,$s['name']])[0]??null;
        $status=$byId?($byId['office_id']===$office&&$byId['name']===$s['name']?'already_registered':'identity_conflict'):($byName?'name_conflict':'registration_needed');
        if(in_array($status,['identity_conflict','name_conflict'],true))$issues[]='target_source_identity_conflict';
        $namespaceReport[]=['source_prefix'=>$ns,'source_name'=>$s['name'],'source_checkpoint'=>$s['last_generated_at'],'target_status'=>$status];
    }
    return ['diagnostic_version'=>2,'status'=>$issues?'needs_review':'ready_for_plan','mode'=>'read_only','database_writes'=>0,'snapshot_counts'=>$v['counts'],'source_changes_since_snapshot'=>$drift,'source_coverage_content'=>$coverageContent,'target_matching'=>$match,'coverage_ownership'=>$coverage,'source_namespaces'=>$namespaceReport,'issues'=>array_values(array_unique($issues)),'next_step'=>'Review these counts before preparing any binding/apply operation. This diagnostic never creates sources, changes coverage ownership or starts synchronization.'];
}
// Allow the separate repair command to reuse these read-only checks.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== realpath(__FILE__)) { return; }
$source=null;$target=null;
try{
    if(($argv[1]??'')!=='check'||$argc!==6){echo "Usage: php bin/portfolio-binding-check.php check SOURCE_CONFIG TARGET_CONFIG TARGET_OFFICE ORIGINAL_PORTFOLIO.zip\nRead-only diagnostic; there is no apply command.\n";exit($argc===1?0:2);}
    $v=snapshot($argv[5]);[$sc,$source]=connection($argv[2]);[$tc,$target]=connection($argv[3]);$office=$argv[4];
    if(!in_array($tc['environment'],['staging','development'],true))throw new \RuntimeException('Target must be staging/development.');
    if($sc['installation_id']===$tc['installation_id'])throw new \RuntimeException('Source and target installation identities must differ.');
    if(!hash_equals(hash('sha256',(string)$sc['installation_id']),(string)($v['source_installation_hash']??'')))throw new \RuntimeException('Snapshot does not belong to the source installation.');
    if(!preg_match('/^[a-f0-9]{32}$/D',$office)||!query($target,'SELECT id FROM offices WHERE id=?',[$office])||!query($source,'SELECT id FROM offices WHERE id=?',[$v['source_office']]))throw new \RuntimeException('Requested office unavailable.');
    $report=check($v,$source,$target,$office);$target->rollBack();$source->rollBack();
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
}catch(\Throwable $e){
    foreach([$target,$source] as $db)if($db instanceof \PDO&&$db->inTransaction())$db->rollBack();
    $message=$e instanceof \PDOException?'Database connection/read failed. Check the local configurations.':($e instanceof \JsonException?'Invalid snapshot JSON.':$e->getMessage());
    fwrite(STDERR,json_encode(['status'=>'stopped','mode'=>'read_only','database_writes'=>0,'message'=>$message],JSON_UNESCAPED_UNICODE)."\n");exit(1);
}
