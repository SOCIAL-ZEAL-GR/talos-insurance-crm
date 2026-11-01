<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
$checks=[];
function adapterCheck(string $name,bool $value): void {global $checks;if(!$value)throw new RuntimeException($name);$checks[]=$name;}
function adapterReject(callable $f):bool{try{$f();return false;}catch(DomainException|JsonException){return true;}}
$preset=Talos\importPresetDefault();$time='2026-01-01T10:00:00Z';
$csv="customer_id;full_name;email;policy_id;number;expires_on;gross_premium;branch\nC1;Demo;demo@example.test;P1;N1;2026-12-31;240.10;Auto\nC1;Demo;demo@example.test;P1;N1;2026-12-31;240.10;Auto\n";
$convert=fn($raw,$p=null)=>Talos\normalizeImportFiles([['name'=>'input.csv','raw'=>$raw]],$p??$preset,'adapter-test',$time);
$v=$convert($csv);adapterCheck('repeated CSV rows do not duplicate customers or policies',count($v['data']['customers'])===1&&count($v['data']['policies'])===1);
adapterCheck('exact decimal amount survives CSV normalization',$v['data']['policies'][0]['gross_premium']==='240.10');
adapterCheck('absent contact fields are omitted rather than cleared',!array_key_exists('phone',$v['data']['customers'][0]));
adapterCheck('CSV stable customer ID mandatory',adapterReject(fn()=>$convert(str_replace('C1;Demo',';Demo',$csv))));
adapterCheck('CSV conflicting identity is rejected',adapterReject(fn()=>$convert($csv."C1;Other;demo@example.test;P2;N2;2026-12-31;100.00;Auto\n")));
adapterCheck('CSV duplicate header is rejected',adapterReject(fn()=>Talos\importCsvRows("a;a\n1;2\n",$preset)));
adapterCheck('CSV inconsistent width is rejected',adapterReject(fn()=>Talos\importCsvRows("a;b\n1;2;3\n",$preset)));
$quote="customer_id;full_name\nC1;\"Name; with\nnewline\"\n";$v=$convert($quote);adapterCheck('quoted delimiter and newline preserved',$v['data']['customers'][0]['full_name']==="Name; with\nnewline");
$greek=$preset;$greek['date_format']='d/m/Y';$greek['decimal']=',';
$v=$convert(str_replace(['2026-12-31','240.10'],['31/12/2026','240,10'],$csv),$greek);adapterCheck('explicit Greek date and decimal preset',$v['data']['policies'][0]['expires_on']==='2026-12-31'&&$v['data']['policies'][0]['gross_premium']==='240.10');
adapterCheck('ambiguous thousands are rejected',adapterReject(fn()=>Talos\importAmount('1.240,10',',')));
adapterCheck('invalid calendar date rejected',adapterReject(fn()=>$convert(str_replace('2026-12-31','2026-02-30',$csv))));
adapterCheck('invalid UTF8 rejected',adapterReject(fn()=>Talos\importCsvRows("a\n\xff\n",$preset)));
$p=$preset;$p['mapping']['customer_id']='CRM_ID';$p['mapping']['full_name']='Name';$v=$convert("CRM_ID;Name\n001;Name\n",$p);adapterCheck('custom source columns retain leading-zero IDs',$v['data']['customers'][0]['external_id']==='001');
$xml='<records><record><customer_id>C1</customer_id><full_name>Demo</full_name></record></records>';
$v=Talos\normalizeImportFiles([['name'=>'input.xml','raw'=>$xml]],$preset,'adapter-test',$time);adapterCheck('flat XML uses same canonical core',$v['validated']['customers']===1);
adapterCheck('XML DTD and entity expansion rejected',adapterReject(fn()=>Talos\importXml('<!DOCTYPE records [<!ENTITY x SYSTEM "file:///etc/passwd">]><records>&x;</records>')));
adapterCheck('nested flat XML rejected',adapterReject(fn()=>Talos\importFlatXmlRows('<records><record><x><y>z</y></x></record></records>')));
adapterCheck('duplicate XML fields rejected',adapterReject(fn()=>Talos\importFlatXmlRows('<records><record><x>a</x><x>b</x></record></records>')));
$obj=fn($key,$value)=>'<FormattedReportObject FieldName="{'.$key.'}"><Value>'.htmlspecialchars($value,ENT_XML1).'</Value></FormattedReportObject>';
$area=fn($body)=>'<FormattedArea Type="Footer"><FormattedSections><FormattedSection><FormattedReportObjects>'.$body.'</FormattedReportObjects></FormattedSection></FormattedSections></FormattedArea>';
$group=fn($code)=>'<FormattedAreaPair Type="Group">'.$area($obj('fcustomr.Code',$code).$obj('fcustomr.Description','Demo')).'</FormattedAreaPair>';
$report=fn($body)=>'<FormattedReport xmlns="urn:crystal-reports:schemas">'.$body.'</FormattedReport>';
$contact=$report($group('C1'));$v=Talos\normalizeImportFiles([['name'=>'cuslst10.xml','raw'=>$contact]],['format'=>'bluebyte_xml'],'bluebyte',$time);adapterCheck('BlueByte report reads real source IDs',$v['data']['customers'][0]['external_id']==='C1');
$detail='<FormattedAreaPair Type="Details">'.$area($obj('fpolicy.Policy','N1').$obj('fpolicy.PolicyCode','P1').$obj('fpolicy.ExpDate','2026-12-31').$obj('fpolicy.GrossPremium','240.10').$obj('fpolicy.NetPremium','200.00')).'</FormattedAreaPair>';
$pol=$report('<FormattedAreaPair Type="Group">'.$area($obj('fcustomr.Description','Demo')).$detail.'</FormattedAreaPair>');
$v=Talos\normalizeImportFiles([['name'=>'cuslst10.xml','raw'=>$contact],['name'=>'rpolis06.xml','raw'=>$pol]],['format'=>'bluebyte_xml'],'bluebyte',$time);adapterCheck('BlueByte report attaches policy to validated customer ID',$v['data']['policies'][0]['customer_external_id']==='C1');
$dupes=$report($group('C1').$group('C2'));
adapterCheck('same name under two customer IDs is not auto-merged',adapterReject(fn()=>Talos\normalizeImportFiles([['name'=>'cuslst10.xml','raw'=>$dupes],['name'=>'rpolis06.xml','raw'=>$pol]],['format'=>'bluebyte_xml'],'bluebyte',$time)));
$coverage="customer_id;full_name;policy_id;number;expires_on;gross_premium;coverage_name;sum_insured\nC1;Demo;P1;N1;2026-12-31;240.00;Liability;100000.00\nC1;Demo;P1;N1;2026-12-31;240.00;Fire;10000.00\n";
$v=$convert($coverage);adapterCheck('coverage rows share one policy without duplicate premiums',count($v['data']['policies'])===1&&count($v['data']['coverages'])===2);
$tmp=tempnam(sys_get_temp_dir(),'adapter-zip-');$zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);$zip->addFromString('customers.xml',$contact);$zip->addFromString('policies.xml',$pol);$zip->close();
try{$files=Talos\adapterFiles($tmp,'bundle.zip');adapterCheck('ZIP with several report files accepted',count($files)===2);}finally{unlink($tmp);}
$tmp=tempnam(sys_get_temp_dir(),'adapter-zip-');$zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);$zip->addFromString('../customers.xml',$contact);$zip->close();
try{adapterCheck('multi-report ZIP traversal rejected',adapterReject(fn()=>Talos\adapterFiles($tmp,'bundle.zip')));}finally{unlink($tmp);}
if(isset($argv[1])) {
    $files=[];foreach(glob($argv[1].'/*.xml') as $path)$files[]=['name'=>basename($path),'raw'=>file_get_contents($path)];
    $v=Talos\normalizeImportFiles($files,['format'=>'bluebyte_xml'],'bluebyte',$time);
    adapterCheck('provided BlueByte XML sample validated: one customer six policies',count($v['data']['customers'])===1&&count($v['data']['policies'])===6);
}
echo json_encode(['checks'=>$checks,'count'=>count($checks)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
