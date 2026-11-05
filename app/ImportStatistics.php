<?php
declare(strict_types=1);
namespace Talos;

function importStatTotals(string $oid,?string $source=null,bool $active=false): array
{
    $params=[$oid];$cw='office_id=?';$pw='p.office_id=?';
    if($source){$cw.=' AND external_id LIKE ?';$pw.=' AND p.external_id LIKE ?';$params[]=$source.':%';}
    if($active){$pw.=" AND p.management<>'cancelled' AND p.starts_on<=? AND p.expires_on>=?";$params[]=today();$params[]=today();}
    $pol=one('SELECT COUNT(*) policies,COALESCE(SUM(p.gross_cents),0) gross_cents,COALESCE(SUM(p.net_cents),0) net_cents,SUM(p.gross_cents IS NULL) gross_unknown,SUM(p.net_cents IS NULL) net_unknown FROM policies p WHERE '.$pw,$params);
    $cov=one('SELECT COUNT(*) coverages,COALESCE(SUM(c.sum_cents),0) insured_cents,SUM(c.sum_cents IS NULL) insured_unknown FROM coverages c JOIN policies p ON p.id=c.policy_id WHERE '.$pw.($source?' AND c.source_id=?':''),$source?[...$params,$source]:$params);
    $customers=$active?(int)q('SELECT COUNT(DISTINCT p.customer_id) FROM policies p WHERE '.$pw,$params)->fetchColumn():(int)q('SELECT COUNT(*) FROM customers WHERE '.$cw,$source?[$oid,$source.':%']:[$oid])->fetchColumn();
    return ['customers'=>$customers]+array_map(fn($v)=>$v===null?'0':(string)$v,$pol+$cov);
}
function importStatSnapshot(string $oid,string $source): array
{
    return ['office'=>importStatTotals($oid),'source'=>importStatTotals($oid,$source),'active_office'=>importStatTotals($oid,null,true),'reference_date'=>today()];
}
/** Positive decimal strings avoid overflow when summing large insured capitals. */
function importStatAdd(string $a,string $b): string
{
    $a=strrev($a);$b=strrev($b);$out='';$carry=0;
    for($i=0;$i<max(strlen($a),strlen($b));$i++){$n=(int)($a[$i]??0)+(int)($b[$i]??0)+$carry;$out.=(string)($n%10);$carry=intdiv($n,10);}
    if($carry)$out.=$carry;return ltrim(strrev($out),'0')?:'0';
}
function importStatInput(array $data): array
{
    $r=['customers'=>count($data['customers']),'policies'=>count($data['policies']),'coverages'=>array_key_exists('coverages',$data)?count($data['coverages']):null,'gross_cents'=>'0','net_cents'=>'0','insured_cents'=>'0','gross_unknown'=>0,'net_unknown'=>0,'insured_unknown'=>0];
    foreach($data['policies'] as $p)foreach(['gross'=>'gross_premium','net'=>'net_premium'] as $label=>$key){$v=cents((string)($p[$key]??''),true);if($v===null)$r[$label.'_unknown']++;else $r[$label.'_cents']=importStatAdd($r[$label.'_cents'],(string)$v);}
    foreach($data['coverages']??[] as $c){$v=cents((string)($c['sum_insured']??''),true);if($v===null)$r['insured_unknown']++;else $r['insured_cents']=importStatAdd($r['insured_cents'],(string)$v);}
    return $r;
}
function importStatCoverages(array $records): array
{
    $result=[];foreach($records as $c){$key=$c['policy_id'].'|'.$c['label'];$hash=hash('sha256',json_encode([$c['sum_cents']===null?null:(string)$c['sum_cents'],$c['deductible']??null,$c['terms']??null],JSON_THROW_ON_ERROR));$result[$key][$hash]=($result[$key][$hash]??0)+1;}return $result;
}
function importStatCoverageChanges(array $before,array $after): array
{
    $r=['coverages_new'=>0,'coverages_updated'=>0,'coverages_unchanged'=>0,'coverages_removed'=>0];
    foreach(array_unique([...array_keys($before),...array_keys($after)]) as $key){$a=$before[$key]??[];$b=$after[$key]??[];
        foreach($a as $h=>$n){$same=min($n,$b[$h]??0);$r['coverages_unchanged']+=$same;$a[$h]-=$same;if(isset($b[$h]))$b[$h]-=$same;}
        $left=array_sum($a);$right=array_sum($b);$changed=min($left,$right);$r['coverages_updated']+=$changed;$r['coverages_new']+=$right-$changed;$r['coverages_removed']+=$left-$changed;
    }return $r;
}
function importStatMoney(mixed $value): string
{
    $n=ltrim((string)$value,'0')?:'0';$n=str_pad($n,3,'0',STR_PAD_LEFT);$whole=preg_replace('/\B(?=(\d{3})+(?!\d))/','.',substr($n,0,-2));return $whole.','.substr($n,-2).' €';
}
function importStatSave(string $id,string $oid,string $source,array $before,array $after,array $input,array $changes,string $status='applied'): void
{
    insert('wf_import_snapshots',['id'=>$id,'office_id'=>$oid,'source_id'=>$source,'before_json'=>json_encode($before,JSON_THROW_ON_ERROR),'after_json'=>json_encode($after,JSON_THROW_ON_ERROR),'input_json'=>json_encode($input,JSON_THROW_ON_ERROR),'changes_json'=>json_encode($changes,JSON_THROW_ON_ERROR),'status'=>$status,'created_at'=>now()]);
}
function importStatReport(string $oid,string $run): string
{
    if(!wfReady())return '';
    $r=one('SELECT * FROM wf_import_snapshots WHERE office_id=? AND id=?',[$oid,$run]);if(!$r)return '';
    $before=json_decode($r['before_json'],true);$after=json_decode($r['after_json'],true);$input=json_decode($r['input_json'],true);$changes=json_decode($r['changes_json'],true);
    $s='<p><strong>Αποθηκευμένος έλεγχος συμφωνίας</strong> · '.e(uiDateTime($r['created_at'])).'</p>';$data=[];
    foreach(['customers'=>'Πελάτες','policies'=>'Συμβόλαια','coverages'=>'Καλύψεις'] as $k=>$label)$data[]=[e($label),e($changes[$k.'_new']??'—'),e($changes[$k.'_updated']??'—'),e($changes[$k.'_unchanged']??'—'),e($changes[$k.'_removed']??0),e($input[$k]??'Δεν περιλαμβάνονται')];
    $s.=table(['Εγγραφές','Νέες','Ενημερωμένες','Χωρίς αλλαγές','Αφαιρέθηκαν','Στο αρχείο'],$data);
    $checkRows=[];
    foreach(['customers'=>'Πελάτες','policies'=>'Συμβόλαια','coverages'=>'Καλύψεις'] as $key=>$name){
        if(!isset($changes[$key.'_new']))continue;
        $processed=(int)$changes[$key.'_new']+(int)$changes[$key.'_updated']+(int)$changes[$key.'_unchanged'];
        $expected=(int)$before['office'][$key]+(int)$changes[$key.'_new']-(int)($changes[$key.'_removed']??0);
        $ok=$processed===(int)$input[$key]&&$expected===(int)$after['office'][$key];
        $checkRows[]=[e($name),e($ok?'Συμφωνεί':'Χρειάζεται έλεγχος'),e('Αναμενόμενο '.$expected.' / αποθηκευμένο '.$after['office'][$key])];
    }
    $s.=table(['Έλεγχος','Αποτέλεσμα','Συμφωνία νέου συνόλου'],$checkRows);
    $moneyRows=[];
    foreach(['gross'=>'Μικτά ασφάλιστρα','net'=>'Καθαρά ασφάλιστρα','insured'=>'Κεφάλαια καλύψεων'] as $key=>$name)$moneyRows[]=[e($name),e(importStatMoney($input[$key.'_cents'])),e($input[$key.'_unknown'])];
    $s.='<h3>Ποσά του συγκεκριμένου αρχείου</h3>'.table(['Είδος','Γνωστό άθροισμα','Άγνωστες τιμές'],$moneyRows);
    foreach(['source'=>'Σύνολα συγκεκριμένης πηγής','office'=>'Σύνολα γραφείου','active_office'=>'Εντός περιόδου κατά την εισαγωγή'] as $scope=>$label){
        $data=[];foreach(['customers'=>'Πελάτες','policies'=>'Συμβόλαια','coverages'=>'Καλύψεις'] as $key=>$name){$b=(int)$before[$scope][$key];$a=(int)$after[$scope][$key];$data[]=[e($name),$b,$a,($a-$b>=0?'+':'').($a-$b)];}
        $s.='<h3>'.e($label).'</h3>'.table(['Εγγραφές','Πριν','Νέο σύνολο','Μεταβολή'],$data);
        $data=[];foreach(['gross'=>'Μικτά ασφάλιστρα','net'=>'Καθαρά ασφάλιστρα','insured'=>'Ασφαλιζόμενα κεφάλαια καλύψεων'] as $key=>$name)$data[]=[e($name),e(importStatMoney($before[$scope][$key.'_cents'])),e(importStatMoney($after[$scope][$key.'_cents'])),e($after[$scope][$key.'_unknown'])];
        $s.=table(['Ποσά','Πριν','Μετά','Άγνωστα ποσά μετά'],$data);
    }
    $s.='<p class="muted">Τα σύνολα διατηρούνται όπως ήταν κατά την ολοκλήρωση της εισαγωγής. Τα ασφαλιζόμενα κεφάλαια είναι άθροισμα εγγραφών καλύψεων, ενδέχεται να επικαλύπτονται και δεν αποτελούν ασφάλιστρα ή εισπράξεις. Οι καλύψεις συγκρίνονται ανά συμβόλαιο, ετικέτα και περιεχόμενο· οι αφαιρέσεις αφορούν αντικατάσταση καλύψεων πηγής. Εγγραφές που απουσιάζουν από το αρχείο δεν διαγράφονται από το πελατολόγιο ή τα συμβόλαια.</p>';
    return '<details><summary>Στατιστικά εισαγωγής και νέα σύνολα</summary>'.$s.'</details>';
}
