<?php
declare(strict_types=1);
namespace Talos;

function customerPeriodOptions(): array
{
    return [''=>'Όλες οι περίοδοι','current'=>'Ενεργό συμβόλαιο σήμερα','year'=>'Δραστηριότητα στο '.substr(today(),0,4),'due'=>'Λήξη στις επόμενες 30 μέρες','future'=>'Μελλοντική έναρξη','past'=>'Μόνο παλαιότερες περίοδοι','none'=>'Χωρίς συμβόλαια'];
}
function customerPeriodFilter(): string
{
    $value=$_GET['customer_period']??'';
    return is_string($value)&&isset(customerPeriodOptions()[$value])?$value:'';
}
function customerPeriodSql(string $period): string
{
    $day=today();$year=substr($day,0,4);$base="SELECT 1 FROM policies cp WHERE cp.office_id=c.office_id AND cp.customer_id=c.id";
    $usable=$base." AND cp.management<>'cancelled'";
    return match($period){
        'current'=>" AND EXISTS (".$usable." AND cp.starts_on<='".$day."' AND cp.expires_on>='".$day."')",
        'year'=>" AND EXISTS (".$usable." AND cp.starts_on<='".$year."-12-31' AND cp.expires_on>='".$year."-01-01')",
        'due'=>" AND EXISTS (".$usable." AND cp.expires_on BETWEEN '".$day."' AND '".(new \DateTimeImmutable($day))->modify('+29 days')->format('Y-m-d')."')",
        'future'=>" AND EXISTS (".$usable." AND cp.starts_on>'".$day."')",
        'past'=>" AND EXISTS (".$base.") AND NOT EXISTS (".$base." AND (cp.expires_on>='".$year."-01-01' OR cp.expires_on IS NULL))",
        'none'=>" AND NOT EXISTS (".$base.")",
        default=>'',
    };
}
function opsListState(array $sorts, string $default): array
{
    $q=mb_substr(trim(is_string($_GET['q']??null)?$_GET['q']:''),0,150);
    $sort=is_string($_GET['sort']??null)&&isset($sorts[$_GET['sort']])?$_GET['sort']:$default;
    $size=(int)($_GET['size']??20);if(!in_array($size,[10,20,50,100],true))$size=20;
    return [$q,$sort,$size,max(1,(int)($_GET['p']??1))];
}
function opsSearchForm(string $page,string $q,string $sort,array $sorts,int $size,string $extra=''): string
{
    return '<form method="get" id="'.$page.'-list-filter" class="filters tl-toolbar workspace-filters" data-auto-filter data-live-search data-results="'.$page.'-results"><input type="hidden" name="page" value="'.$page.'">'.field('q','Αναζήτηση',$q).select('sort','Ταξινόμηση',$sorts,$sort).$extra.'<div class="policy-filter-actions"><button class="tl-button tl-primary">Αναζήτηση</button>'.linkTo('Καθαρισμός',$page).'</div></form><p id="customer-search-status" class="live-search-status" role="status" aria-live="polite">Η λίστα ενημερώνεται καθώς γράφεις.</p>';
}
function operationsOrganizeView(string $page): string
{
    $products=$page==='products';
    $sorts=$products?['name'=>'Προϊόν Α–Ω','name_desc'=>'Προϊόν Ω–Α','insurer'=>'Ασφαλιστική Α–Ω','branch'=>'Κλάδος Α–Ω','created'=>'Νεότερα πρώτα']:['due'=>'Κοντινότερη προθεσμία','due_desc'=>'Μακρινότερη προθεσμία','name'=>'Πελάτης Α–Ω','created'=>'Νεότερα πρώτα'];
    $portfolio=$products&&($_GET['tab']??'')==='portfolio';
    if($portfolio)$sorts=['insurer'=>'Ασφαλιστική Α–Ω','branch'=>'Κλάδος Α–Ω'];
    [$search,$sort,$size,$number]=opsListState($sorts,$portfolio?'insurer':($products?'name':'due'));
    $params=[officeId()];$where=($products?'p':'n').'.office_id=?';
    $status=is_string($_GET['status']??null)?$_GET['status']:'';
    $tab=$products&&($_GET['tab']??'')==='portfolio'?'portfolio':'catalog';
    if($products&&$tab==='portfolio'){
        [$cl,$args]=customerClause('p.customer_id');$where.=$cl;$params=[...$params,...$args];
        if($search!==''){$where.=' AND (p.insurer LIKE ? OR p.branch LIKE ? OR p.title LIKE ? OR p.number LIKE ?)';$params=[...$params,...array_fill(0,4,'%'.$search.'%')];}
        $company="TRIM(REGEXP_REPLACE(REGEXP_REPLACE(COALESCE(p.insurer,''),'^[[:space:]*]+',''),'[[:space:]]+',' '))";
        $sql='SELECT '.$company.' insurer,p.branch,COUNT(*) policy_count,SUM(p.expires_on>=? AND p.starts_on<=? AND p.management<>?) active_count FROM policies p WHERE '.$where.' GROUP BY '.$company.',p.branch ORDER BY '.($sort==='branch'?'p.branch ASC,insurer ASC':'insurer ASC,p.branch ASC');
        $all=rows($sql,[today(),today(),'cancelled',...$params]);
        $total=count($all);$number=uiPageNumber($total,$size,$number);$data=[];
        foreach(array_slice($all,($number-1)*$size,$size) as $r)$data[]=[e(uiPolicyInsurerName($r['insurer'])),uiPolicyBranch($r['branch']),(int)$r['policy_count'],(int)$r['active_count'],linkTo('Συμβόλαια','policies',['insurer'=>uiPolicyInsurerName($r['insurer']),'branch'=>$r['branch'],'show_past'=>'1'])];
        $headers=['Ασφαλιστική','Κλάδος','Καταχωρίσεις συμβολαίων','Ενεργά σήμερα','Άνοιγμα'];
    }else{
        if(!$products){[$cl,$args]=customerClause('n.customer_id');$where.=$cl;$params=[...$params,...$args];}
        if($search!==''){$where.=$products?' AND (p.name LIKE ? OR p.insurer LIKE ? OR p.branch LIKE ? OR p.description LIKE ?)':' AND (c.name LIKE ? OR n.finding LIKE ? OR n.next_action LIKE ?)';$params=[...$params,...array_fill(0,$products?4:3,'%'.$search.'%')];}
        if(!$products&&in_array($status,['open','in_progress','closed'],true)){$where.=' AND n.status=?';$params[]=$status;}
        $from=$products?'products p':'needs n JOIN customers c ON c.id=n.customer_id AND c.office_id=n.office_id';
        $order=$products?['name'=>'p.name ASC,p.id ASC','name_desc'=>'p.name DESC,p.id ASC','insurer'=>'p.insurer ASC,p.name ASC,p.id ASC','branch'=>'p.branch ASC,p.name ASC,p.id ASC','created'=>'p.created_at DESC,p.id ASC'][$sort]:['due'=>'n.due_on IS NULL,n.due_on ASC,n.id ASC','due_desc'=>'n.due_on IS NULL,n.due_on DESC,n.id ASC','name'=>'c.name ASC,n.due_on ASC,n.id ASC','created'=>'n.created_at DESC,n.id ASC'][$sort];
        $total=(int)q('SELECT COUNT(*) FROM '.$from.' WHERE '.$where,$params)->fetchColumn();$number=uiPageNumber($total,$size,$number);
        $rs=rows('SELECT '.($products?'p.*':'n.*,c.name customer_name').' FROM '.$from.' WHERE '.$where.' ORDER BY '.$order.' LIMIT '.$size.' OFFSET '.(($number-1)*$size),$params);$data=[];
        foreach($rs as $r)$data[]=$products?[e($r['name']),e(uiPolicyInsurerName($r['insurer'])),uiPolicyBranch($r['branch']),nl2br(e($r['description'])),can('products.edit')?linkTo('Επεξεργασία','products',['id'=>$r['id']]):'']:[linkTo($r['customer_name'],'customer',['id'=>$r['customer_id']]),nl2br(e($r['finding'])),e($r['next_action']),e(uiDate($r['due_on'])),badge(['open'=>'Ανοιχτή','in_progress'=>'Σε εξέλιξη','closed'=>'Ολοκληρωμένη'][$r['status']]??$r['status']),can('needs.edit')?linkTo('Επεξεργασία','needs',['id'=>$r['id']]):''];
        $headers=$products?['Προϊόν','Ασφαλιστική','Κλάδος','Περιγραφή / τεκμηρίωση','Ενέργεια']:['Πελάτης','Διαπιστώσεις','Επόμενη ενέργεια','Προθεσμία','Κατάσταση','Ενέργεια'];
    }
    $extra=$products?'<input type="hidden" name="tab" value="'.$tab.'">':select('status','Κατάσταση',[''=>'Όλες','open'=>'Ανοιχτές','in_progress'=>'Σε εξέλιξη','closed'=>'Ολοκληρωμένες'],$status);
    $intro=$products?'<p>Ο κατάλογος περιλαμβάνει τα προϊόντα που καταχωρίζει το γραφείο. Το χαρτοφυλάκιο προκύπτει από τα εισαγμένα συμβόλαια. Η συγκριτική ανάλυση όρων με AI θα παρέχεται κεντρικά από την πλατφόρμα.</p>'.uiTabs([['Κατάλογος προϊόντων','products',['tab'=>'catalog'],true],['Προϊόντα χαρτοφυλακίου','products',['tab'=>'portfolio'],true]],'products:'.$tab):'<p>Καταγραφή αναγκών, επόμενων ενεργειών και προθεσμιών ανά πελάτη. Οι καταγεγραμμένες καλύψεις βρίσκονται στην καρτέλα του συμβολαίου· δεν εξάγεται αυτόματα συμπέρασμα επάρκειας ασφάλισης.</p>';
    $state=['q'=>$search,'sort'=>$sort,'size'=>$size,'status'=>$status,'tab'=>$tab];
    $s=$intro.opsSearchForm($page,$search,$sort,$sorts,$size,$extra).'<section id="'.$page.'-results" aria-busy="false">'.table($headers,$data).uiPagination($page,$total,$size,$number,$state).'</section>';
    if(can($page.'.edit')&&(!$products||$tab==='catalog')){
        $id=is_string($_GET['id']??null)?$_GET['id']:'';$r=$id?scoped($products?'products':'needs',$id):[];
        $body=$products?field('name','Προϊόν',$r['name']??'','text',true).field('insurer','Ασφαλιστική',$r['insurer']??'').field('branch','Κλάδος',$r['branch']??'').field('description','Περιγραφή / τεκμηρίωση',$r['description']??'','textarea'):select('customer_id','Πελάτης',customerOptions(),$r['customer_id']??'').field('finding','Διαπιστώσεις',$r['finding']??'','textarea',true).field('next_action','Επόμενη ενέργεια',$r['next_action']??'').field('due_on','Προθεσμία',$r['due_on']??'','date').select('status','Κατάσταση',['open'=>'Ανοιχτή','in_progress'=>'Σε εξέλιξη','closed'=>'Ολοκληρωμένη'],$r['status']??'open');
        $s.='<details class="record-create"'.($id?' open':'').'><summary>'.($id?'Επεξεργασία':($products?'Νέο προϊόν':'Καταγραφή ανάγκης')).'</summary>'.box('Στοιχεία',form($products?'product-save':'needs-save',$body,$id)).'</details>';
    }
    return $s;
}
function opsFeature(string $page): bool
{
    if(!can($page.'.view'))return false;
    if(!isPlatform()&&!isPortal()&&isset(officeCatalog()[$page])){try{guardFeature($page);}catch(\DomainException){return false;}}
    return true;
}
function opsSubscription(): string
{
    $o=one('SELECT o.*,p.name plan_name FROM offices o LEFT JOIN plans p ON p.id=o.plan_id WHERE o.id=?',[officeId()]);$ent=entitlements();
    return box('Η συνδρομή του γραφείου',uiDetails(['Πακέτο'=>$o['plan_name']?:'Προσαρμοσμένη συνδρομή πλατφόρμας','Κατάσταση'=>$o['status'],'Ισχύει έως'=>$o['subscription_end']?:'Χωρίς ημερομηνία λήξης','Κύκλος'=>['monthly'=>'Μηνιαίος','annual'=>'Ετήσιος'][$ent['billing_cycle']??'']??'Ειδική συμφωνία','Περιοδική χρέωση'=>isset($ent['period_amount_cents'])?money((int)$ent['period_amount_cents']):'Δεν έχει οριστεί']).'<p>Ενεργές ενότητες: '.e(implode(' · ',array_map(__NAMESPACE__.'\\pageTitle',$ent['features']??[]))).'</p><p class="muted">Τα πακέτα και η ανάθεσή τους στο γραφείο διαχειρίζονται από τον admin πλατφόρμας. Η απουσία λήξης δεν συνεπάγεται δωρεάν SMS ή AI.</p>');
}
function bridgeSourceBindingIssues(string $oid): array
{
    return rows("SELECT SUBSTRING(c.external_id,1,32) source_prefix,COUNT(*) customers FROM customers c LEFT JOIN import_sources s ON s.id=SUBSTRING(c.external_id,1,32) AND s.office_id=c.office_id WHERE c.office_id=? AND c.external_id REGEXP '^[a-fA-F0-9]{32}:' AND s.id IS NULL GROUP BY SUBSTRING(c.external_id,1,32)",[$oid]);
}
function assertBridgeSourceBinding(string $oid,string $sourceName,bool $native): void
{
    $grant=bridgeAccess($oid);
    if(!$native&&!(($grant['active']??'')==='bluebyte_backup'&&($grant['source_id']??'bluebyte')===$sourceName))return;
    if(bridgeSourceBindingIssues($oid))throw new \DomainException('Το μεταφερμένο πελατολόγιο περιέχει κωδικούς πηγής χωρίς αντιστοίχιση. Απαιτείται ελεγχόμενη σύνδεση της πηγής πριν από νέα εισαγωγή BlueByte, ώστε να αποφευχθούν διπλές καρτέλες.');
}
function opsBridgeSummary(string $oid): string
{
    $grant=bridgeAccess($oid);$cfg=setting('drive_source',$oid,[])?:[];
    $f=blueByteFilter($oid);$started=(bool)setting('bluebyte_native_started',$oid,false);
    $rules=table(['Κανόνας','Κατάσταση','Συνθήκη'],[
        ['Αρχική επιλογή περιόδου',$f['mode']==='bootstrap'?'Ενεργή':'Ανενεργή','Έναρξη/έκδοση/καταχώριση μέσα στην περίοδο Ή λήξη από την αρχική ημερομηνία και μετά.'],
        ['Ενεργό NEW/REN σήμερα',$f['mode']==='active_policy'?'Ενεργό':'Ανενεργό','Έγκυρο, χωρίς διαγραφή ή ακύρωση έως την ημερομηνία αναφοράς, με έναρξη ≤ σήμερα ≤ λήξη.'],
        ['Εκδομένα μελλοντικά',$f['mode']==='active_policy'&&$f['include_future']?'Ενεργά':'Ανενεργά','Εφαρμόζεται στον κανόνα ενεργών NEW/REN.'],
        ['Εξαίρεση με σήμανση',$f['value']!==''?'Ενεργή':'Ανενεργή',e($f['field'].' = '.$f['value'])],
        ['Διατήρηση ήδη εισαγμένων','Πάντα ενεργή','Επανεξέταση των κωδικών και διατήρηση ιστορικού χωρίς διαγραφή λόγω απουσίας από την πηγή.'],
    ]);
    $binding=bridgeSourceBindingIssues($oid);
    if($binding){$bindingRows=[];foreach($binding as $row)$bindingRows[]=[e($row['source_prefix']),(int)$row['customers']];$rules.='<div class="tl-warningbox"><strong>Απαιτείται αντιστοίχιση μεταφερμένου χαρτοφυλακίου</strong><p>Υπάρχουν κωδικοί πηγής χωρίς εγγραφή πηγής στη βάση. Πριν από νέα εισαγωγή BlueByte χρειάζεται ελεγχόμενη σύνδεση για αποφυγή διπλοεγγραφών. Δεν αλλάζουν αυτόματα κωδικοί ή καλύψεις.</p>'.table(['Κωδικός πηγής','Πελάτες'],$bindingRows).'</div>';}
    return box('Τρέχων κανόνας γέφυρας BlueByte',uiDetails(['Άδεια BlueByte'=>in_array('bluebyte_backup',$grant['enabled']??[],true)?'Ενεργή':'Ανενεργή','Επιλεγμένη γέφυρα'=>$grant['active']??'Δεν έχει επιλεγεί','Περιοδικός έλεγχος'=>!empty($cfg['enabled'])?'Ενεργός':'Ανενεργός','Αυτόματη εφαρμογή'=>!empty($cfg['auto_apply'])?'Ενεργή':'Ανενεργή','Λειτουργία'=>['bootstrap'=>'Αρχική επιλογή περιόδου','active_policy'=>'Ενεργό NEW/REN στην ημερομηνία αναφοράς','source_tag'=>'Σήμανση πελάτη'][$f['mode']]??$f['mode'],'Αρχική περίοδος από'=>$f['period_from'],'Αρχική περίοδος έως'=>$f['period_to'],'Εκδομένα μελλοντικά'=>$f['include_future']?'Ναι':'Όχι','Προαιρετική σήμανση'=>$f['value']!==''?$f['field'].' = '.$f['value']:'Απενεργοποιημένη','Πρώτη εφαρμογή'=>$started?'Έχει ολοκληρωθεί':'Δεν έχει καταγραφεί σε αυτή την εγκατάσταση']).'<p>Οι ενδείξεις κανόνων παρακάτω περιγράφουν την αποθηκευμένη ρύθμιση. Η εκτέλεση χρειάζεται παραχωρημένη και επιλεγμένη γέφυρα, και χειροκίνητο έλεγχο ή ενεργό προγραμματισμό. Οι ήδη εισαγμένοι πελάτες και το ιστορικό τους διατηρούνται. Η ημερομηνία αναφοράς υπολογίζεται στην Europe/Athens. Η μεταφορά πελατολογίου στο staging δεν μετέφερε το ιστορικό και τις ρυθμίσεις της γέφυρας.</p>'.$rules);
}

function operationsRange(array $query, ?string $reference=null): array
{
    $day=$reference??today();$now=new \DateTimeImmutable($day);$key=is_string($query['range']??null)?$query['range']:(isset($query['from'])?'custom':'mtd');
    $options=['10d'=>'Τελευταίες 10 μέρες','15d'=>'Τελευταίες 15 μέρες','20d'=>'Τελευταίες 20 μέρες','mtd'=>'Αυτός ο μήνας έως σήμερα','1m'=>'Τελευταίος μήνας','3m'=>'Τελευταίο τρίμηνο','6m'=>'Τελευταίο εξάμηνο','ytd'=>'Year to date','year_end'=>'Σήμερα έως τέλος έτους','custom'=>'Προσαρμοσμένο'];
    if(!isset($options[$key]))$key='mtd';$from=$day;$to=$day;
    if(in_array($key,['10d','15d','20d'],true))$from=$now->modify('-'.((int)$key-1).' days')->format('Y-m-d');
    elseif(in_array($key,['1m','3m','6m'],true))$from=uiPolicyMonthsAgo($day,(int)$key);
    elseif($key==='mtd')$from=substr($day,0,7).'-01';
    elseif($key==='ytd')$from=substr($day,0,4).'-01-01';
    elseif($key==='year_end')$to=substr($day,0,4).'-12-31';
    elseif($key==='custom'){$from=validDate(is_string($query['from']??null)?$query['from']:$day);$to=validDate(is_string($query['to']??null)?$query['to']:$day);}
    if($from>$to||(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>730)throw new \DomainException('Επίλεξε σωστή περίοδο έως δύο έτη.');
    return compact('key','from','to','options');
}
function operationsDataSets(string $from,string $to,string $policyDate): array
{
    $tz=new \DateTimeZone(date_default_timezone_get());$utc=new \DateTimeZone('UTC');
    $start=(new \DateTimeImmutable($from.' 00:00:00',$tz))->setTimezone($utc)->format('Y-m-d H:i:s');
    $end=(new \DateTimeImmutable($to.' 00:00:00',$tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    $specs=[
        'policies'=>['Συμβόλαια','policies','policies p JOIN customers c ON c.id=p.customer_id AND c.office_id=p.office_id','p','p.customer_id','p.'.$policyDate,false,'p.id record_id,p.number,c.name,p.branch,p.insurer,p.starts_on,p.expires_on,p.gross_cents __money_gross,p.management',['Συμβόλαιο','Πελάτης','Κλάδος','Ασφαλιστική','Έναρξη','Λήξη','Μικτά','Κατάσταση'],'policy'],
        'payments'=>['Οφειλές / προγραμματισμένες πληρωμές','payments','payments p JOIN customers c ON c.id=p.customer_id AND c.office_id=p.office_id','p','p.customer_id','p.due_on',false,'p.id record_id,c.name,p.due_on,p.amount_cents __money_due,p.received_cents __money_received,p.status',['Πελάτης','Προθεσμία','Ποσό','Εισπραχθέν συνολικά','Κατάσταση'],'payments'],
        'receipts'=>['Επιβεβαιωμένες εισπράξεις','payments','payment_entries e JOIN payments p ON p.id=e.payment_id AND p.office_id=e.office_id JOIN customers c ON c.id=p.customer_id AND c.office_id=p.office_id','e','p.customer_id','e.received_on',false,'p.id record_id,c.name,e.received_on,e.amount_cents __money_received,e.reference',['Πελάτης','Είσπραξη','Ποσό','Αναφορά'],'payments'],
        'customers'=>['Νέες καταχωρίσεις πελατών','customers','customers c','c','c.id','c.created_at',true,'c.id record_id,c.name,c.email,c.phone,c.mobile,c.registered_on',['Πελάτης','Email','Τηλέφωνο','Κινητό','Εγγραφή πηγής'],'customer'],
        'coverages'=>['Καλύψεις των συμβολαίων περιόδου','coverage','coverages v JOIN policies p ON p.id=v.policy_id JOIN customers c ON c.id=p.customer_id AND c.office_id=p.office_id','p','p.customer_id','p.'.$policyDate,false,'p.id record_id,v.label,p.number,c.name,v.sum_cents __money_sum,v.deductible',['Κάλυψη','Συμβόλαιο','Πελάτης','Κεφάλαιο','Απαλλαγή'],'policy'],
        'documents'=>['Νέα έγγραφα','files','documents d JOIN customers c ON c.id=d.customer_id AND c.office_id=d.office_id','d','d.customer_id','d.created_at',true,'d.id record_id,d.name,c.name customer_name,d.created_at',['Έγγραφο','Πελάτης','Καταχώριση'],'download'],
        'needs'=>['Νέες καταγραφές αναγκών','needs','needs n JOIN customers c ON c.id=n.customer_id AND c.office_id=n.office_id','n','n.customer_id','n.created_at',true,'n.id record_id,c.name,n.finding,n.next_action,n.due_on,n.status',['Πελάτης','Διαπίστωση','Επόμενη ενέργεια','Προθεσμία','Κατάσταση'],'needs'],
        'requests'=>['Αιτήματα ασφαλισμένων','requests','wf_tickets r LEFT JOIN customers c ON c.id=r.customer_id AND c.office_id=r.office_id','r','r.customer_id','r.created_at',true,'r.id record_id,r.topic,c.name,r.status,r.created_at',['Θέμα','Πελάτης','Κατάσταση','Υποβολή'],'requests'],
        'notes'=>['Νέες σημειώσεις','notes','notes n JOIN customers c ON c.id=n.customer_id AND c.office_id=n.office_id','n','n.customer_id','n.created_at',true,'n.customer_id record_id,c.name,n.body,n.created_at',['Πελάτης','Σημείωση','Καταχώριση'],'customer'],
        'products'=>['Νέα προϊόντα καταλόγου','products','products p','p','','p.created_at',true,'p.id record_id,p.name,p.insurer,p.branch',['Προϊόν','Ασφαλιστική','Κλάδος'],'products'],
        'imports'=>['Εκτελέσεις εισαγωγών','imports','import_runs i','i','','i.created_at',true,'i.id record_id,i.generated_at,i.status,i.created_at',['Έκδοση πηγής','Κατάσταση','Καταχώριση'],'imports'],
        'audit'=>['Ενέργειες χρηστών','audit','audit_log a LEFT JOIN users u ON u.id=a.actor_id','a','','a.created_at',true,'a.id record_id,a.action,u.name,a.created_at',['Ενέργεια','Χρήστης','Χρόνος'],'audit'],
    ];
    $specs['acceptances']=['Επιβεβαιώσεις παραλαβής ενημερώσεων','portal','acceptances a JOIN customers c ON c.id=a.customer_id','c','c.id','a.accepted_at',true,'c.id record_id,a.document_key,c.name,a.version,a.accepted_at',['Έγγραφο','Πελάτης','Έκδοση','Παραλαβή'],'customer'];
    if(one("SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='source_records'"))$specs['source_history']=['Ιστορικό πηγής που ενημερώθηκε','imports','source_records s','s','s.customer_id','s.updated_at',true,'s.customer_id record_id,s.external_id,s.kind,s.policy_code,s.effective_on,s.expires_on',['Κωδικός πηγής','Τύπος','Συμβόλαιο','Ισχύς','Λήξη'],'customer'];
    $out=[];
    foreach($specs as $key=>[$label,$permission,$tables,$alias,$scope,$date,$stamp,$select,$headers,$page]){
        if(!opsFeature($permission)||(!$scope&&in_array($key,['imports','audit'],true)&&!user()['folders_all']))continue;
        [$cl,$args]=$scope?customerClause($scope):['',[]];
        $where=$alias.'.office_id=?'.$cl.' AND '.$date.($stamp?' >= ? AND '.$date.' < ?':' BETWEEN ? AND ?');
        $params=[officeId(),...$args,$stamp?$start:$from,$stamp?$end:$to];
        $out[$key]=compact('label','tables','where','params','select','headers','page','date');
    }
    return $out;
}
function operationsAnalyticsView(): string
{
    $range=operationsRange($_GET);$from=$range['from'];$to=$range['to'];$policyDate=($_GET['policy_date']??'expires_on')==='starts_on'?'starts_on':'expires_on';
    $sets=operationsDataSets($from,$to,$policyDate);$options=array_map(fn($d)=>$d['label'],$sets);
    $selected=is_string($_GET['dataset']??null)&&isset($sets[$_GET['dataset']])?$_GET['dataset']:array_key_first($sets);$details=($_GET['details']??'')==='1';
    $size=(int)($_GET['size']??20);if(!in_array($size,[10,20,50,100],true))$size=20;
    $form='<form method="get" class="forecast-controls analytics-controls" data-auto-filter><input type="hidden" name="page" value="analytics">'.select('range','Διάστημα',$range['options'],$range['key']).($range['key']==='custom'?field('from','Από',$from,'date',true).field('to','Έως',$to,'date',true):'').select('policy_date','Ημερομηνία συμβολαίου',['expires_on'=>'Λήξη','starts_on'=>'Έναρξη'],$policyDate).select('dataset','Αναλυτικό περιεχόμενο',$options,$selected).select('size','Ανά σελίδα',[10=>10,20=>20,50=>50,100=>100],$size).check('details','Εμφάνιση αναλυτικών εγγραφών',$details).'<button class="tl-button tl-primary">Εφαρμογή</button></form>';
    $counts=[];foreach($sets as $key=>$d)$counts[$key]=(int)q('SELECT COUNT(*) FROM '.$d['tables'].' WHERE '.$d['where'],$d['params'])->fetchColumn();
    $gross=isset($sets['policies'])?q('SELECT SUM(p.gross_cents) FROM '.$sets['policies']['tables'].' WHERE '.$sets['policies']['where']." AND p.management<>'cancelled'",$sets['policies']['params'])->fetchColumn():null;
    // analytics.view already permits scoped financial aggregates; detail rows retain module permissions.
    $aggregate=metricData(false,$from,$to);
    $received=array_sum(array_column($aggregate,'received'));
    $due=isset($sets['payments'])?(int)q("SELECT COALESCE(SUM(CASE WHEN p.status<>'cancelled' THEN GREATEST(0,p.amount_cents-p.received_cents) ELSE 0 END),0) FROM ".$sets['payments']['tables'].' WHERE '.$sets['payments']['where'],$sets['payments']['params'])->fetchColumn():null;
    $s=box('Ανάλυση περιόδου',$form.'<p>'.e(uiDate($from).' έως '.uiDate($to)).' · '.e(date_default_timezone_get()).'</p><p class="muted">Ανάλυση όλου του προσβάσιμου περιεχομένου της περιόδου, χωρίς το φίλτρο απόκρυψης παλαιών συμβολαίων της λίστας. Κάθε κατηγορία χρησιμοποιεί τη δική της ημερομηνία. Οι επιβεβαιωμένες εισπράξεις προέρχονται αποκλειστικά από εγγραφές πληρωμών.</p>');
    $s.='<div class="tl-metrics">';
    if(isset($sets['policies']))$s.=metric('Συμβόλαια περιόδου',$counts['policies']).metric('Γνωστά μικτά ασφάλιστρα',money($gross===null?null:(int)$gross));
    if($received!==null)$s.=metric('Επιβεβαιωμένες εισπράξεις',money($received));if($due!==null)$s.=metric('Υπόλοιπο οφειλών περιόδου',money($due));$s.='</div>';
    $data=[];for($d=new \DateTimeImmutable($from);$d->format('Y-m-d')<=$to;$d=$d->modify('+1 day'))$data[$d->format('Y-m-d')]=['sales'=>0,'received'=>$aggregate[$d->format('Y-m-d')]['received']??0];
    if(isset($sets['policies']))foreach(rows('SELECT '.$sets['policies']['date'].' day,SUM(p.gross_cents) total FROM '.$sets['policies']['tables'].' WHERE '.$sets['policies']['where']." AND p.management<>'cancelled' GROUP BY ".$sets['policies']['date'],$sets['policies']['params']) as $r)$data[$r['day']]['sales']=(int)$r['total'];
    if(isset($sets['receipts']))foreach(rows('SELECT e.received_on day,SUM(e.amount_cents) total FROM '.$sets['receipts']['tables'].' WHERE '.$sets['receipts']['where'].' GROUP BY e.received_on',$sets['receipts']['params']) as $r)$data[$r['day']]['received']=(int)$r['total'];
    $daily=[];foreach($data as $day=>$values)$daily[]=[e(uiDate($day)),money($values['sales']),money($values['received'])];
    $s.=box('Ημερήσια εξέλιξη','<div class="chart" data-chart="'.e(json_encode($data,JSON_THROW_ON_ERROR)).'"></div><div class="legend"><span>Ασφάλιστρα βάσει '.($policyDate==='starts_on'?'έναρξης':'λήξης').'</span><span>Επιβεβαιωμένες εισπράξεις</span></div><details><summary>Αναλυτικά ανά ημέρα</summary>'.table(['Ημερομηνία','Γνωστά ασφάλιστρα','Επιβεβαιωμένες εισπράξεις'],$daily).'</details>');
    $rows=[];foreach($sets as $key=>$d)$rows[]=[e($d['label']),$counts[$key],linkTo('Ανάλυση','analytics',['range'=>$range['key'],'from'=>$from,'to'=>$to,'policy_date'=>$policyDate,'dataset'=>$key,'details'=>'1','size'=>$size])];
    $s.=table(['Περιεχόμενο περιόδου','Σύνολο','Άνοιγμα'],$rows);
    if($details&&$selected){$d=$sets[$selected];$number=uiPageNumber($counts[$selected],$size,max(1,(int)($_GET['p']??1)));$rs=rows('SELECT '.$d['select'].' FROM '.$d['tables'].' WHERE '.$d['where'].' ORDER BY '.$d['date'].' DESC,record_id DESC LIMIT '.$size.' OFFSET '.(($number-1)*$size),$d['params']);$rendered=[];
        foreach($rs as $r){$id=$r['record_id'];unset($r['record_id']);$cells=[];foreach($r as $key=>$value)$cells[]=str_starts_with($key,'__money_')?money($value===null?null:(int)$value):nl2br(e(uiTemporalValue($value)));if($cells&&$id!==null&&$id!==''){$args=['id'=>$id];if(isset(['notes'=>'notes','coverages'=>'coverage','source_history'=>'source_history'][$selected]))$args['tab']=['notes'=>'notes','coverages'=>'coverage','source_history'=>'source_history'][$selected];$cells[0]=linkTo((string)reset($r),$d['page'],$args);}$rendered[]=$cells;}
        $state=['range'=>$range['key'],'from'=>$from,'to'=>$to,'policy_date'=>$policyDate,'dataset'=>$selected,'details'=>'1','size'=>$size];
        $s.=box($d['label'],table($d['headers'],$rendered).uiPagination('analytics',$counts[$selected],$size,$number,$state));
    }
    return $s;
}

function operationsRequestsView(): string
{
    [$scope,$args]=customerClause('r.customer_id');$where='r.office_id=?'.$scope;$params=[officeId(),...$args];$search=mb_substr(is_string($_GET['q']??null)?$_GET['q']:'',0,150);$status=is_string($_GET['status']??null)?$_GET['status']:'';
    if($search!==''){$where.=' AND (r.topic LIKE ? OR r.body LIKE ? OR c.name LIKE ?)';$params=[...$params,...array_fill(0,3,'%'.$search.'%')];}
    if(in_array($status,['open','answered'],true)){$where.=' AND r.status=?';$params[]=$status;}
    $total=(int)q('SELECT COUNT(*) FROM requests r JOIN customers c ON c.id=r.customer_id WHERE '.$where,$params)->fetchColumn();$number=uiPageNumber($total,20,max(1,(int)($_GET['p']??1)));
    $s='<p>Εδώ συγκεντρώνονται τα αιτήματα που υποβάλλουν οι ασφαλισμένοι από την πύλη τους. Το γραφείο απαντά μέσα στο TALOS. Η απάντηση αποθηκεύεται στην καρτέλα του αιτήματος· δεν αποστέλλεται αυτόματα email.</p><form method="get" class="filters workspace-filters"><input type="hidden" name="page" value="requests">'.field('q','Αναζήτηση',$search).select('status','Κατάσταση',[''=>'Όλα','open'=>'Ανοιχτά','answered'=>'Απαντημένα'],$status).'<button class="tl-button tl-primary">Αναζήτηση</button></form>';
    foreach(rows('SELECT r.*,c.name customer_name FROM requests r JOIN customers c ON c.id=r.customer_id WHERE '.$where.' ORDER BY r.created_at DESC,r.id DESC LIMIT 20 OFFSET '.(($number-1)*20),$params) as $r){
        $body='<p>'.(isPortal()?e($r['customer_name']):linkTo($r['customer_name'],'customer',['id'=>$r['customer_id']])).' · '.e(uiDateTime($r['created_at'])).' · '.badge($r['status']==='open'?'Ανοιχτό':'Απαντημένο').'</p><p>'.nl2br(e($r['body'])).'</p>';
        if($r['reply'])$body.='<blockquote>'.nl2br(e($r['reply'])).'</blockquote>';
        if(!isPortal()&&can('requests.reply'))$body.=form('request-reply',field('reply','Απάντηση',$r['reply']??'','textarea',true),$r['id']);$s.=box($r['topic'],$body);
    }
    $s.=uiPagination('requests',$total,20,$number,['q'=>$search,'status'=>$status]);
    if(isPortal())$s.=box('Νέο αίτημα',form('request-create',field('topic','Θέμα','','text',true).field('body','Μήνυμα','','textarea',true),'','Υποβολή'));
    return $s;
}

function operationsAuditView(): string
{
    $tab=is_string($_GET['tab']??null)?$_GET['tab']:'events';$tabs=['events'=>'Ιστορικό ενεργειών','customers'=>'Ελλείψεις πελατών','policies'=>'Ελλείψεις συμβολαίων','renewals'=>'Λήξεις & ανανεώσεις','sync'=>'Ενημερώσεις γέφυρας'];
    if(!isset($tabs[$tab]))$tab='events';$s=uiTabs(array_map(fn($key,$label)=>[$label,'audit',['tab'=>$key],true],array_keys($tabs),array_values($tabs)),'audit:'.$tab);
    if($tab==='sync'){
        if(!opsFeature('imports')||!user()['folders_all'])return $s.'<p>Το ιστορικό γέφυρας απαιτεί πρόσβαση στις εισαγωγές και σε όλους τους φακέλους.</p>';
        $total=(int)q('SELECT COUNT(*) FROM import_runs WHERE office_id=?',[officeId()])->fetchColumn();$number=uiPageNumber($total,20,max(1,(int)($_GET['p']??1)));
        $rows=[];foreach(rows('SELECT generated_at,status,created_at FROM import_runs WHERE office_id=? ORDER BY created_at DESC,id DESC LIMIT 20 OFFSET '.(($number-1)*20),[officeId()]) as $r)$rows[]=[e(uiTemporalValue($r['generated_at'])),badge($r['status']),e(uiDateTime($r['created_at']))];
        return $s.opsBridgeSummary(officeId()).importProgressPanel(officeId()).table(['Έκδοση πηγής','Κατάσταση','Καταχώριση'],$rows).uiPagination('audit',$total,20,$number,['tab'=>'sync']).linkTo('Άνοιγμα εισαγωγών και αναλυτικών αναφορών','imports');
    }
    $search=mb_substr(is_string($_GET['q']??null)?$_GET['q']:'',0,150);$which=is_string($_GET['missing']??null)?$_GET['missing']:'any';$where='';$params=[];$headers=[];$rendered=[];
    if($tab==='customers'){
        if(!opsFeature('customers'))return $s.'<p>Απαιτείται πρόσβαση στο πελατολόγιο.</p>';
        $which=isset(uiCustomerMissingOptions()[$which])?$which:'any';[$where,$params,$order]=uiCustomerQuery($search,'name',$which);$from='customers c';$select='c.*';$headers=['Πελάτης','Email','Τηλέφωνα','Ελλείψεις'];
    }elseif(in_array($tab,['policies','renewals'],true)){
        if(!opsFeature('policies'))return $s.'<p>Απαιτείται πρόσβαση στα συμβόλαια.</p>';
        $review=is_string($_GET['review_period']??null)?$_GET['review_period']:'recent';
        $query=$tab==='policies'?['show_past'=>$review==='all'?'1':'0','missing'=>$which,'period'=>in_array($review,['current','due'],true)?$review:'']:['show_past'=>'0','period'=>'due'];
        [$where,$params,$order]=uiPolicyQuery('policies',$search,'expiry',$query);$from='policies p JOIN customers c ON c.id=p.customer_id';$select='p.*,c.name customer_name';$headers=['Συμβόλαιο','Πελάτης','Λήξη','Μικτά','Προς έλεγχο'];
    }else{
        if(!user()['folders_all'])return $s.'<p>Το πλήρες ιστορικό γραφείου απαιτεί πρόσβαση σε όλους τους φακέλους.</p>';
        $where='a.office_id=?';$params=[officeId()];if($search!==''){$where.=' AND (a.action LIKE ? OR u.name LIKE ? OR a.entity_id LIKE ?)';$params=[...$params,...array_fill(0,3,'%'.$search.'%')];}
        $from='audit_log a LEFT JOIN users u ON u.id=a.actor_id';$select='a.*,u.name actor_name';$order='a.id DESC';$headers=['Χρόνος','Χρήστης','Ενέργεια','Αναγνωριστικό','Λεπτομέρειες'];
    }
    $total=(int)q('SELECT COUNT(*) FROM '.$from.' WHERE '.$where,$params)->fetchColumn();$number=uiPageNumber($total,20,max(1,(int)($_GET['p']??1)));
    foreach(rows('SELECT '.$select.' FROM '.$from.' WHERE '.$where.' ORDER BY '.$order.' LIMIT 20 OFFSET '.(($number-1)*20),$params) as $r){
        if($tab==='customers'){$missing=[];if(!trim($r['email']??''))$missing[]='Email';if(!trim(($r['phone']??'').($r['mobile']??'')))$missing[]='Τηλέφωνο';if(!$r['communication_consent'])$missing[]='Αποδοχή επικοινωνίας';$rendered[]=[linkTo($r['name'],'customer',['id'=>$r['id']]),e($r['email']),e(implode(' · ',array_filter([$r['phone'],$r['mobile']]))),e(implode(' · ',$missing))];}
        elseif(in_array($tab,['policies','renewals'],true)){$missing=[];if($r['gross_cents']===null)$missing[]='Μικτά';if($r['net_cents']===null)$missing[]='Καθαρά';if(opsFeature('files')&&!one('SELECT id FROM documents WHERE office_id=? AND policy_id=?',[officeId(),$r['id']]))$missing[]='Έγγραφο';$rendered[]=[linkTo(uiPolicyDisplayTitle($r),'policy',['id'=>$r['id']]),linkTo($r['customer_name'],'customer',['id'=>$r['customer_id']]),e(uiDate($r['expires_on'])),money($r['gross_cents']===null?null:(int)$r['gross_cents']),e(implode(' · ',$missing))];}
        else $rendered[]=[e(uiDateTime($r['created_at'])),e($r['actor_name']),e($r['action']),e($r['entity_id']),e($r['details'])];
    }
    $s.='<form method="get" class="filters workspace-filters"><input type="hidden" name="page" value="audit"><input type="hidden" name="tab" value="'.e($tab).'">'.field('q','Αναζήτηση',$search);
    if($tab==='customers')$s.=select('missing','Τι λείπει',uiCustomerMissingOptions(),$which);
    if($tab==='policies')$s.=select('missing','Τι λείπει',uiPolicyMissingOptions(),$which).select('review_period','Περίοδος ελέγχου',['recent'=>'Από αρχή '.substr(today(),0,4),'current'=>'Ενεργά σήμερα','due'=>'Λήγουν σε 30 μέρες','all'=>'Όλο το ιστορικό'],$review);
    return $s.'<button class="tl-button tl-primary">Αναζήτηση</button></form>'.table($headers,$rendered).uiPagination('audit',$total,20,$number,['tab'=>$tab,'q'=>$search,'missing'=>$which,'review_period'=>$review??'recent']);
}

function operationsAssistantSuggestions(string $role,string $page): array
{
    if($role==='insured')return match($page){
        'payments','methods'=>['payments'=>'Πώς δηλώνω μια πληρωμή;','banks'=>'Πού βρίσκω τους τρόπους πληρωμής;','requests'=>'Πώς επικοινωνώ με το γραφείο;'],
        'profile'=>['profile'=>'Πώς αλλάζω προτιμήσεις επικοινωνίας;','requests'=>'Πώς διορθώνω τα στοιχεία μου;'],
        'acceptances'=>['acceptances'=>'Πώς επιβεβαιώνω την ενημέρωση;','requests'=>'Πώς ρωτάω το γραφείο;'],
        'files'=>['documents'=>'Πώς κατεβάζω ένα έγγραφο;','requests'=>'Δεν βλέπω το έγγραφό μου, τι κάνω;'],
        default=>['policies'=>'Πού βρίσκω τα συμβόλαιά μου;','requests'=>'Πώς στέλνω αίτημα στο γραφείο;','documents'=>'Πού είναι τα έγγραφά μου;'],
    };
    $contexts=[
        'workspaces'=>['workspaces'=>'Πώς δοκιμάζω το περιβάλλον πελάτη;'],
        'settings'=>['email'=>'Πού ρυθμίζω τον mail server;','timezone'=>'Πώς αλλάζω ζώνη ώρας;','banks'=>'Πού βάζω τράπεζες και IRIS;'],
        'imports'=>['imports'=>'Πώς συνδέω τον τελικό φάκελο;','integrations'=>'Πού αλλάζει η γέφυρα;','audit'=>'Πώς ελέγχω τι ενημερώθηκε;'],
        'integrations'=>['integrations'=>'Πώς συνδέεται το WordPress;','imports'=>'Πού βλέπω τους κανόνες BlueByte;','email'=>'Πού ρυθμίζω SMTP;'],
        'analytics'=>['analytics'=>'Πώς αλλάζω περίοδο και βλέπω αναλυτικά;','metric-expiry'=>'Πόσα συμβόλαια λήγουν σε 10 μέρες;'],
        'audit'=>['audit'=>'Πού βλέπω τις ελλείψεις;','imports'=>'Πώς ελέγχω τη γέφυρα;'],
        'portal'=>['portal'=>'Πώς προσκαλώ ασφαλισμένο;','access'=>'Πώς αναθέτω φακέλους σε συνεργάτη;'],
        'users'=>['access'=>'Πώς αναθέτω φακέλους σε χρήστη;','roles'=>'Πώς ρυθμίζω δικαιώματα;'],
        'roles'=>['roles'=>'Πώς λειτουργούν τα δικαιώματα;','access'=>'Πώς περιορίζω τους φακέλους;'],
        'products'=>['products'=>'Πού βλέπω τα προϊόντα που υπάρχουν ήδη;','needs'=>'Πώς καταγράφω μια ανάγκη;'],
        'coverage'=>['policies'=>'Πού είναι οι καλύψεις συμβολαίου;','products'=>'Πού θα γίνεται η σύγκριση όρων;'],
        'needs'=>['needs'=>'Πώς παρακολουθώ μια ανάγκη;','products'=>'Πού βρίσκω τα προϊόντα;'],
        'requests'=>['requests'=>'Τι είναι τα αιτήματα και πώς απαντώ;'],
        'purchases'=>['subscriptions'=>'Πού βλέπω την ενεργή συνδρομή μου;'],
    ];
    $value=$contexts[$page]??($role==='platform'?['offices'=>'Πώς δημιουργώ γραφείο;','email'=>'Πώς ρυθμίζω το SMTP;','users'=>'Χρήστες & ρόλοι']:['metric-expiry'=>'Πόσα συμβόλαια λήγουν σε 10 μέρες;','metric-money'=>'Πόσα χρήματα αναμένω να εισπράξω μέσα στον μήνα;','customers'=>'Πού βρίσκω τους πελάτες;']);
    if($role==='platform')unset($value['banks']);
    return $value;
}
function operationsAssistantRoutes(): array
{
    $result=[];
    foreach(nav() as $page){if(isPortal()||opsFeature($page))$result[$page]=['href'=>url($page),'label'=>pageTitle($page)];}
    return $result;
}
