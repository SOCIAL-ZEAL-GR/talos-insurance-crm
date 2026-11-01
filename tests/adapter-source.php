<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('TALOS_ALLOW_TESTS')!=='1')exit(1);
require __DIR__.'/../app/bootstrap.php';
use function Talos\{sourceDirectory,setSetting,setting,runOfficeSource,one,applyImportForOffice};
$oid=$argv[1];$checks=[];
function driveAdapterCheck(string $label,bool $ok):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks[]=$label;}
class AdapterFixtureDrive implements Talos\SourceDriveClient {
    public string $body='';public int $version=1;public int $modified;public int $downloads=0;
    function __construct(){$this->modified=time()-1800;}
    public function files(string $folder):array{return [$this->metadata('csv-fixture-123456')];}
    public function metadata(string $file):array{return ['id'=>'csv-fixture-123456','name'=>'contacts.csv','mimeType'=>'text/csv','parents'=>['adapter-folder-123'],'size'=>(string)strlen($this->body),'modifiedTime'=>gmdate('Y-m-d\TH:i:s\Z',$this->modified),'version'=>(string)$this->version,'md5Checksum'=>md5($this->body),'capabilities'=>['canDownload'=>true]];}
    public function download(string $file,string $destination,int $limit):void{$this->downloads++;file_put_contents($destination,$this->body);}
}
$presets=setting('import_presets',$oid,[])?:[];$presets['drive_csv']=['name'=>'Drive CSV fixture','source_id'=>'drive-csv-test']+Talos\importPresetDefault();setSetting('import_presets',$presets,$oid);
$cfg=['folder_id'=>'adapter-folder-123','pattern'=>'*.csv','enabled'=>false,'interval_minutes'=>60,'auto_apply'=>false,'canonical_source'=>'','import_preset'=>'drive_csv'];setSetting('drive_source',$cfg,$oid);setSetting('drive_source_state',[],$oid);
$client=new AdapterFixtureDrive();$client->body="customer_id;full_name\nDRIVE-C1;Drive adapter synthetic\n";
$r=runOfficeSource($oid,$client);driveAdapterCheck('Drive CSV preset produces first approval preview',$r['status']==='ready');applyImportForOffice($r['last_run_id'],$oid);
$cfg['auto_apply']=true;$cfg['canonical_source']='drive-csv-test';setSetting('drive_source',$cfg,$oid);
$client->version++;$client->modified+=60;$client->body="customer_id;full_name\nDRIVE-C1;Drive adapter updated\n";
$r=runOfficeSource($oid,$client);driveAdapterCheck('newer Drive CSV auto-applies after first approval',$r['status']==='applied' && one('SELECT id FROM customers WHERE office_id=? AND name=?',[$oid,'Drive adapter updated'])!==null);
$n=$client->downloads;$r=runOfficeSource($oid,$client);driveAdapterCheck('identical Drive CSV is not downloaded or re-imported',$r['status']==='unchanged'&&$client->downloads===$n);
$snapshot=setting('drive_source_state',$oid,[]);$client->version++;$client->modified+=60;$client->body="customer_id;full_name\n;Broken\n";
$r=runOfficeSource($oid,$client);driveAdapterCheck('invalid Drive CSV keeps previous verified snapshot',$r['status']==='failed' && $r['sha256']===$snapshot['sha256'] && one('SELECT id FROM customers WHERE office_id=? AND name=?',[$oid,'Drive adapter updated'])!==null);
$cfg['auto_apply']=false;setSetting('drive_source',$cfg,$oid);
echo json_encode(['checks'=>$checks],JSON_THROW_ON_ERROR);
