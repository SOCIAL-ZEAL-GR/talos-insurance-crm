#!/usr/bin/env php
<?php
declare(strict_types=1);
// CLI only: a read-only portfolio snapshot, followed by a guarded staging-only copy.
// Never restore a full SQL dump over an already configured TALOS installation.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function connectConfig(string $path): array {
    if (!is_file($path)) throw new RuntimeException('Configuration file unavailable.');
    $config=require $path;
    if (!is_array($config)||!isset($config['dsn'],$config['db_user'],$config['environment'])) throw new RuntimeException('Not a TALOS installation configuration.');
    $db=new PDO($config['dsn'],$config['db_user'],$config['db_password']??'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    return [$config,$db];
}
function records(PDO $db,string $sql,array $args=[]): array { $q=$db->prepare($sql);$q->execute($args);return $q->fetchAll(); }
function requireOffice(PDO $db,string $id): void {
    if(!preg_match('/^[a-f0-9]{32}$/D',$id)||!records($db,'SELECT id FROM offices WHERE id=?',[$id])) throw new RuntimeException('Office ID unavailable. Use list first.');
}
function privateOutput(string $path,array $data): void {
    if(is_file($path))throw new RuntimeException('Output already exists. Choose a new private filename.');
    $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $old=umask(0077);
    try {
        $zip=new ZipArchive();
        if($zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('Cannot create private ZIP.');
        $zip->addFromString('portfolio.json',$json);
        $zip->addFromString('sha256.txt',hash('sha256',$json));
        if(!$zip->close())throw new RuntimeException('ZIP write failed.');
        chmod($path,0600);
    } finally {umask($old);}
}
function loadPortfolio(string $path): array {
    $zip=new ZipArchive();
    if($zip->open($path)!==true)throw new RuntimeException('Cannot open portfolio ZIP.');
    try {
        if($zip->numFiles!==2)throw new RuntimeException('Unexpected archive contents.');
        $stat=$zip->statName('portfolio.json');
        if(!$stat||$stat['size']>200*1024*1024)throw new RuntimeException('Portfolio size exceeds 200 MB.');
        $raw=$zip->getFromName('portfolio.json');$digest=$zip->getFromName('sha256.txt');
        if($raw===false||$digest===false||!hash_equals(hash('sha256',$raw),trim($digest)))throw new RuntimeException('Portfolio checksum mismatch.');
        $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    } finally {$zip->close();}
    if(($data['format']??'')!=='talos.portfolio.staging.v1'||!preg_match('/^[a-f0-9]{32}$/D',$data['snapshot_id']??''))throw new RuntimeException('Not a supported portfolio snapshot.');
    return $data;
}
try {
    $command=$argv[1]??'help';
    if(!in_array($command,['list','export','import'],true)) {
        echo "CLI usage:\n  list CONFIG_PATH\n  export SOURCE_CONFIG SOURCE_OFFICE PRIVATE_OUTPUT.zip\n  import TARGET_CONFIG TARGET_OFFICE PRIVATE_SNAPSHOT.zip [apply]\nImport defaults to a read-only preview. Targets must be staging/development and empty.\n";exit;
    }
    [$config,$db]=connectConfig($argv[2]??'');
    if($command==='list') {echo json_encode(records($db,'SELECT id,name FROM offices ORDER BY name'),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";exit;}
    $office=$argv[3]??'';requireOffice($db,$office);
    $path=$argv[4]??'';
    if($path===''||!str_starts_with($path,'/'))throw new RuntimeException('Use an absolute private snapshot path outside public.');
    if($command==='export') {
        $parent=realpath(dirname($path));
        $public=realpath(dirname($argv[2]).'/../public');
        if(!$parent||($public&&($parent===$public||str_starts_with($parent,$public.'/'))))throw new RuntimeException('Choose an existing private output directory outside public.');
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
        try {
            $tables=[
                'customers'=>records($db,'SELECT * FROM customers WHERE office_id=? ORDER BY id',[$office]),
                'policies'=>records($db,'SELECT p.* FROM policies p JOIN customers c ON c.id=p.customer_id AND c.office_id=p.office_id WHERE p.office_id=? ORDER BY p.id',[$office]),
                'coverages'=>records($db,'SELECT v.* FROM coverages v JOIN policies p ON p.id=v.policy_id JOIN customers c ON c.id=p.customer_id AND c.office_id=p.office_id WHERE p.office_id=? ORDER BY v.id',[$office]),
            ];
            $documents=(int)records($db,'SELECT COUNT(*) n FROM documents WHERE office_id=?',[$office])[0]['n'];
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        $data=['format'=>'talos.portfolio.staging.v1','snapshot_id'=>bin2hex(random_bytes(16)),'created_at'=>gmdate('c'),'source_office'=>$office,'source_installation_hash'=>hash('sha256',(string)($config['installation_id']??'')),'counts'=>array_map('count',$tables),'tables'=>$tables,'excluded'=>['documents'=>$documents,'other'=>'Notes, payments, requests, source/import history, users, settings and document files are not included.']];
        privateOutput($path,$data);
        echo json_encode(['status'=>'exported','counts'=>$data['counts'],'excluded'=>$data['excluded']],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";exit;
    }
    if(!in_array($config['environment'],['staging','development'],true))throw new RuntimeException('Import is permitted only into staging/development.');
    $data=loadPortfolio($path);
    if(($data['source_installation_hash']??'')===hash('sha256',(string)($config['installation_id']??'')))throw new RuntimeException('Source and target installations must differ.');
    $tables=$data['tables']??[];
    if(array_keys($tables)!==['customers','policies','coverages'])throw new RuntimeException('Unexpected portfolio tables.');
    $maps=[];$columns=[];$sourceOffice=$data['source_office']??'';
    foreach($tables as $table=>$rows) {
        if(!is_array($rows)||count($rows)!==($data['counts'][$table]??-1))throw new RuntimeException('Invalid portfolio row count.');
        $schema=records($db,'SHOW COLUMNS FROM `'.$table.'`');
        $columns[$table]=array_column($schema,'Field');
        $nullability=array_column($schema,'Null','Field');
        foreach($rows as $row) {
            $id=$row['id']??'';
            if(!preg_match('/^[a-f0-9]{32}$/D',$id)||isset($maps[$table][$id]))throw new RuntimeException('Invalid or duplicate record ID.');
            if(array_diff(array_keys($row),$columns[$table]))throw new RuntimeException('Source/target schema mismatch for '.$table.'.');
            foreach($row as $field=>$value)if($value===null&&($nullability[$field]??'NO')!=='YES')throw new RuntimeException('Target schema rejects unknown '.$table.'.'.$field.'. Apply staging schema migrations before transfer. No rows were imported.');
            if($table!=='coverages'&&($row['office_id']??null)!==$sourceOffice)throw new RuntimeException('Foreign-office row detected.');
            $maps[$table][$id]=bin2hex(random_bytes(16));
        }
    }
    foreach($tables['policies'] as $row)if(!isset($maps['customers'][$row['customer_id']]))throw new RuntimeException('Missing policy customer.');
    foreach($tables['coverages'] as $row)if(!isset($maps['policies'][$row['policy_id']]))throw new RuntimeException('Missing coverage policy.');
    $apply=($argv[5]??'')==='apply';
    $db->beginTransaction();
    try {
        records($db,'SELECT id FROM offices WHERE id=? FOR UPDATE',[$office]);
        foreach(['customers','policies'] as $table)if((int)records($db,'SELECT COUNT(*) n FROM `'.$table.'` WHERE office_id=?',[$office])[0]['n']!==0)throw new RuntimeException('Target office already has records. No overwrite or merge is performed.');
        if($apply) {
            foreach($tables as $table=>$rows) {
                $statements=[];
                foreach($rows as $row) {
                    $row['id']=$maps[$table][$row['id']];
                    if(isset($row['office_id']))$row['office_id']=$office;
                    if(isset($row['customer_id']))$row['customer_id']=$maps['customers'][$row['customer_id']];
                    if(isset($row['policy_id']))$row['policy_id']=$maps['policies'][$row['policy_id']];
                    // Source links belong to a different installation and are deliberately not fabricated.
                    if($table==='coverages'&&array_key_exists('source_id',$row))$row['source_id']=null;
                    $names=array_keys($row);$key=implode(',',$names);
                    if(!isset($statements[$key]))$statements[$key]=$db->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',$names).'`) VALUES ('.implode(',',array_fill(0,count($names),'?')).')');
                    $statements[$key]->execute(array_values($row));
                }
            }
        }
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    echo json_encode(['status'=>$apply?'applied':'preview_only','counts'=>$data['counts'],'excluded'=>$data['excluded'],'preserved'=>'Target users, office configuration, SMTP and other offices remain unchanged.'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
}catch(Throwable $e){fwrite(STDERR,"Transfer stopped: ".$e->getMessage()."\n");exit(1);}
