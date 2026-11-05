<?php
declare(strict_types=1);
namespace Talos;

function clientPageBody(string $page): string
{
    $c=scoped('customers',user()['customer_id']);
    return match($page) {
        'overview'=>clientOverview($c),
        'policies'=>clientPolicies(),
        'policy'=>policyView(),
        'payments'=>clientPayments(),
        'files'=>clientFiles(),
        'requests'=>wfTicketsView(),
        'tasks'=>wfTasksView(),
        'profile'=>clientProfile($c),
        'acceptances'=>acceptancesView(),
        'methods'=>paymentMethodsView(),
        default=>throw new \DomainException('Μη διαθέσιμη σελίδα ασφαλισμένου.'),
    };
}
function clientPolicyState(array $p): string
{
    if ($p['management']==='cancelled') return 'Ακυρωμένο';
    if (!$p['expires_on'] || !$p['starts_on']) return 'Χρειάζεται επιβεβαίωση περιόδου';
    if ($p['expires_on']<today()) return 'Παλαιότερη περίοδος';
    if ($p['starts_on']>today()) return 'Μελλοντική έναρξη';
    return 'Εντός περιόδου';
}
function clientOverview(array $c): string
{
    $oid=officeId();$cid=$c['id'];$date=today();$soon=date('Y-m-d',strtotime('+30 days'));
    $counts=one("SELECT COUNT(*) total,SUM(management<>'cancelled' AND starts_on<=? AND expires_on>=?) current_count,SUM(management<>'cancelled' AND expires_on BETWEEN ? AND ?) due_count FROM policies WHERE office_id=? AND customer_id=?",[$date,$date,$date,$soon,$oid,$cid]);
    $pay=one("SELECT COALESCE(SUM(GREATEST(amount_cents-received_cents,0)),0) balance,SUM(status='reported') reported FROM payments WHERE office_id=? AND customer_id=?",[$oid,$cid]);
    $files=(int)q('SELECT COUNT(*) FROM documents WHERE office_id=? AND customer_id=? AND shared=1',[$oid,$cid])->fetchColumn();
    $s='<section class="portal-welcome"><div><span class="tl-eyebrow">Ο ΠΡΟΣΩΠΙΚΟΣ ΣΑΣ ΧΩΡΟΣ</span><h2>Καλώς ήρθατε, '.e($c['name']).'</h2><p>Συμβόλαια, έγγραφα και επικοινωνία με το ασφαλιστικό σας γραφείο, συγκεντρωμένα εδώ.</p></div>'.uiIcon('shield-check').'</section>';
    $s.='<div class="tl-metrics portal-metrics">'.metric('Συμβόλαια εντός περιόδου',(int)$counts['current_count'],'policies').metric('Λήγουν σε 30 μέρες',(int)$counts['due_count'],'policies').metric('Καταγεγραμμένο υπόλοιπο',money((int)$pay['balance']),'payments').metric('Διαθέσιμα έγγραφα',$files,'files').'</div>';
    $s.=wfDashboard();
    $s.='<p class="muted">Το υπόλοιπο προκύπτει από καταχωρισμένα αιτήματα πληρωμής και επιβεβαιωμένες εισπράξεις. Η δήλωση πληρωμής ελέγχεται πρώτα από το γραφείο.</p>';
    if((int)$pay['reported'])$s.='<div class="notice">Υπάρχει δήλωση πληρωμής που περιμένει επιβεβαίωση από το γραφείο. '.linkTo('Δείτε τις πληρωμές','payments').'</div>';
    $v=setting('identity',$oid,[]);
    if(!empty($v['terms'])&&!empty($v['terms_version'])&&!one('SELECT id FROM acceptances WHERE customer_id=? AND document_key=? AND version=?',[$cid,'office_information',$v['terms_version']]))$s.='<div class="notice">Έχετε νέα ενημέρωση από το γραφείο. '.linkTo('Διαβάστε και επιβεβαιώστε παραλαβή','acceptances').'</div>';
    $upcoming=rows("SELECT * FROM policies WHERE office_id=? AND customer_id=? AND expires_on BETWEEN ? AND ? AND management<>'cancelled' ORDER BY expires_on,id LIMIT 4",[$oid,$cid,$date,$soon]);
    $cards='';foreach($upcoming as $p)$cards.=clientPolicyCard($p);
    $s.='<div class="portal-overview-grid"><section><div class="portal-section-heading"><h2>Οι επόμενες λήξεις μου</h2>'.linkTo('Όλα τα συμβόλαια →','policies').'</div><div class="portal-policy-grid">'.($cards?:'<div class="tl-empty">Δεν υπάρχουν καταχωρισμένες λήξεις μέσα στις επόμενες 30 μέρες.</div>').'</div></section>'.box('Τι θέλετε να κάνετε;','<div class="portal-quicklinks">'.linkTo('Δήλωση πληρωμής →','payments').linkTo('Λήψη εγγράφου →','files').linkTo('Στείλτε αίτημα στο γραφείο →','requests').linkTo('Στοιχεία & προτιμήσεις →','profile').'</div>').'</div>';
    $contact=[];foreach(['name'=>'Γραφείο','support_email'=>'Email','phone'=>'Τηλέφωνο','address'=>'Διεύθυνση'] as $key=>$label)if(!empty($v[$key]))$contact[$label]=$v[$key];
    if($contact)$s.=box('Το γραφείο σας',uiDetails($contact));
    return $s;
}
function clientListState(array $sorts): array
{
    $search=mb_substr(is_string($_GET['q']??null)?trim($_GET['q']):'',0,150);
    $sort=is_string($_GET['sort']??null)&&isset($sorts[$_GET['sort']])?$_GET['sort']:array_key_first($sorts);
    $size=in_array((int)($_GET['size']??20),[10,20,50,100],true)?(int)($_GET['size']??20):20;
    return [$search,$sort,$size,max(1,(int)($_GET['p']??1))];
}
function clientListForm(string $page,string $search,string $sort,array $sorts,string $extra=''): string
{
    return '<form method="get" action="'.e(basePath().'/index.php').'" id="'.$page.'-list-filter" class="portal-list-filter" data-live-search data-results="client-results"><input type="hidden" name="page" value="'.e($page).'">'.field('q','Αναζήτηση',$search).select('sort','Ταξινόμηση',$sorts,$sort).$extra.'<div class="portal-filter-actions"><button class="tl-button tl-primary">Αναζήτηση</button>'.linkTo('Καθαρισμός',$page).'</div></form><p id="customer-search-status" class="muted" aria-live="polite">Η λίστα ενημερώνεται καθώς γράφετε.</p>';
}
function clientPolicyCard(array $p): string
{
    return '<article class="portal-policy-card"><div class="portal-policy-heading">'.uiPolicyBranch($p['branch']).'<span class="tl-badge">'.e(clientPolicyState($p)).'</span></div><h3>'.linkTo(uiPolicyDisplayTitle($p),'policy',['id'=>$p['id']]).'</h3><p class="muted">'.e(uiPolicyInsurerName($p['insurer'])).'</p>'.uiDetails(['Αριθμός συμβολαίου'=>$p['number'],'Περίοδος'=>uiDate($p['starts_on']).' – '.uiDate($p['expires_on']),'Μικτά ασφάλιστρα'=>money($p['gross_cents']===null?null:(int)$p['gross_cents'])]).'<a class="tl-button" href="'.e(url('policy',['id'=>$p['id']])).'">Καλύψεις & έγγραφα →</a></article>';
}
function clientPolicies(): string
{
    $sorts=['expiry'=>'Κοντινότερη λήξη','expiry_desc'=>'Μακρινότερη λήξη','branch'=>'Κλάδος','number'=>'Αριθμός συμβολαίου'];
    [$search,$sort,$size,$page]=clientListState($sorts);
    $periods=[''=>'Όλες οι περίοδοι','current'=>'Εντός περιόδου','due'=>'Λήγουν σε 30 μέρες','future'=>'Μελλοντικές','past'=>'Παλαιότερες περίοδοι'];
    $period=is_string($_GET['period']??null)&&isset($periods[$_GET['period']])?$_GET['period']:'';
    $where='office_id=? AND customer_id=?';$args=[officeId(),user()['customer_id']];
    if($search!==''){$where.=' AND (title LIKE ? OR number LIKE ? OR branch LIKE ? OR insurer LIKE ?)';$args=[...$args,...array_fill(0,4,'%'.$search.'%')];}
    if($period==='current'){$where.=" AND management<>'cancelled' AND starts_on<=? AND expires_on>=?";$args=[...$args,today(),today()];}
    elseif($period==='due'){$where.=" AND management<>'cancelled' AND expires_on BETWEEN ? AND ?";$args=[...$args,today(),date('Y-m-d',strtotime('+30 days'))];}
    elseif($period==='future'){$where.=" AND management<>'cancelled' AND starts_on>?";$args[]=today();}
    elseif($period==='past'){$where.=' AND expires_on<?';$args[]=today();}
    $order=['expiry'=>'expires_on ASC,id','expiry_desc'=>'expires_on DESC,id','branch'=>'branch,expires_on,id','number'=>'number,id'][$sort];
    $total=(int)q('SELECT COUNT(*) FROM policies WHERE '.$where,$args)->fetchColumn();$page=uiPageNumber($total,$size,$page);
    $s=clientListForm('policies',$search,$sort,$sorts,select('period','Περίοδος',$periods,$period));
    $s.='<section id="client-results" aria-label="Τα συμβόλαιά μου"><div class="portal-policy-grid">';
    foreach(rows('SELECT * FROM policies WHERE '.$where.' ORDER BY '.$order.' LIMIT '.$size.' OFFSET '.(($page-1)*$size),$args) as $p)$s.=clientPolicyCard($p);
    if(!$total)$s.='<div class="tl-empty">Δεν βρέθηκαν συμβόλαια με αυτά τα φίλτρα.</div>';
    return $s.'</div>'.uiPagination('policies',$total,$size,$page,['q'=>$search,'sort'=>$sort,'period'=>$period,'size'=>$size]).'</section>';
}
function clientFiles(): string
{
    $sorts=['latest'=>'Πιο πρόσφατα','name'=>'Όνομα αρχείου'];[$search,$sort,$size,$page]=clientListState($sorts);
    $where='office_id=? AND customer_id=? AND shared=1';$args=[officeId(),user()['customer_id']];
    if($search!==''){$where.=' AND name LIKE ?';$args[]='%'.$search.'%';}
    $total=(int)q('SELECT COUNT(*) FROM documents WHERE '.$where,$args)->fetchColumn();$page=uiPageNumber($total,$size,$page);
    $docs=rows('SELECT * FROM documents WHERE '.$where.' ORDER BY '.($sort==='name'?'name,id':'created_at DESC,id').' LIMIT '.$size.' OFFSET '.(($page-1)*$size),$args);
    return '<p>Εδώ εμφανίζονται τα έγγραφα που έχει κοινοποιήσει το γραφείο στον προσωπικό σας φάκελο.</p>'.clientListForm('files',$search,$sort,$sorts).'<section id="client-results" aria-label="Τα έγγραφά μου">'.filesTable($docs).uiPagination('files',$total,$size,$page,['q'=>$search,'sort'=>$sort,'size'=>$size]).'</section>';
}
function clientPayments(): string
{
    $sorts=['due'=>'Προθεσμία πληρωμής','latest'=>'Πρόσφατη καταχώριση'];[$search,$sort,$size,$page]=clientListState($sorts);
    $statuses=[''=>'Όλες οι καταστάσεις','pending'=>'Σε εκκρεμότητα','reported'=>'Προς έλεγχο','partial'=>'Μερική είσπραξη','paid'=>'Επιβεβαιωμένο','rejected'=>'Απορρίφθηκε'];
    $status=is_string($_GET['status']??null)&&isset($statuses[$_GET['status']])?$_GET['status']:'';
    $where='py.office_id=? AND py.customer_id=?';$args=[officeId(),user()['customer_id']];
    if($status!==''){$where.=' AND py.status=?';$args[]=$status;}
    if($search!==''){$where.=' AND (p.number LIKE ? OR py.reference LIKE ?)';$args=[...$args,'%'.$search.'%','%'.$search.'%'];}
    if(!empty($_GET['id'])){scoped('payments',(string)$_GET['id']);$where.=' AND py.id=?';$args[]=(string)$_GET['id'];}
    $from=' FROM payments py LEFT JOIN policies p ON p.id=py.policy_id AND p.office_id=py.office_id WHERE '.$where;
    $total=(int)q('SELECT COUNT(*)'.$from,$args)->fetchColumn();$page=uiPageNumber($total,$size,$page);
    $rs=rows('SELECT py.*,p.number policy_number'.$from.' ORDER BY '.($sort==='due'?'py.due_on,py.id':'py.created_at DESC,py.id').' LIMIT '.$size.' OFFSET '.(($page-1)*$size),$args);
    $s='<div class="notice">Η δήλωση και το αποδεικτικό υποβάλλονται προς έλεγχο. Η πληρωμή επιβεβαιώνεται από το γραφείο· δεν εκτελείται τραπεζική συναλλαγή από εδώ. '.linkTo('Τρόποι πληρωμής →','methods').'</div>'.clientListForm('payments',$search,$sort,$sorts,select('status','Κατάσταση',$statuses,$status));
    $s.='<section id="client-results" aria-label="Οι πληρωμές μου"><div class="portal-payment-list">';
    foreach($rs as $r){
        $balance=max(0,(int)$r['amount_cents']-(int)$r['received_cents']);
        $s.='<article class="portal-payment-card"><div class="portal-section-heading"><h2>'.e($r['policy_number']?:'Αίτημα πληρωμής γραφείου').'</h2>'.badge($r['status']).'</div>'.uiDetails(['Ποσό αιτήματος'=>money((int)$r['amount_cents']),'Επιβεβαιωμένο'=>money((int)$r['received_cents']),'Υπόλοιπο'=>money($balance),'Προθεσμία'=>uiDate($r['due_on'])]);
        if($r['status']==='reported')$s.='<p>Η δήλωσή σας για '.e(money((int)$r['reported_cents'])).' υποβλήθηκε και αναμένει έλεγχο.</p>';
        if($r['document_id']){
            $doc=one('SELECT id FROM documents WHERE id=? AND office_id=? AND customer_id=? AND shared=1',[$r['document_id'],officeId(),user()['customer_id']]);
            if($doc)$s.='<p>'.linkTo('Λήψη αποδεικτικού','download',['id'=>$doc['id']]).'</p>';
        }
        if($balance>0&&in_array($r['status'],['pending','rejected','partial'],true))$s.='<details class="portal-report"><summary>Δήλωση πληρωμής & αποδεικτικό</summary>'.clientUniqueFormIds(form('payment-report',field('amount','Ποσό που πληρώσατε €',amount($balance),'text',true).field('reported_on','Ημερομηνία πληρωμής',today(),'date',true).select('method','Τρόπος',['bank'=>'Τραπεζική μεταφορά','iris'=>'IRIS']).field('reference','Αναφορά συναλλαγής').field('file','Αποδεικτικό PDF / JPG / PNG έως 10 MB','','file',true),$r['id'],'Υποβολή προς έλεγχο',true),$r['id']).'</details>';
        $s.='</article>';
    }
    if(!$total)$s.='<div class="tl-empty">Δεν υπάρχουν καταχωρισμένα αιτήματα πληρωμής με αυτά τα φίλτρα.</div>';
    return $s.'</div>'.uiPagination('payments',$total,$size,$page,['q'=>$search,'sort'=>$sort,'status'=>$status,'size'=>$size]).'</section>';
}
function clientProfile(array $c): string
{
    return box('Τα στοιχεία μου',uiDetails(['Ονοματεπώνυμο'=>$c['name'],'Email'=>$c['email']?:'Δεν έχει καταχωριστεί','Τηλέφωνο'=>$c['phone']?:'Δεν έχει καταχωριστεί','Κινητό'=>$c['mobile']?:'Δεν έχει καταχωριστεί','Πόλη'=>$c['city']?:'Δεν έχει καταχωριστεί','Διεύθυνση'=>$c['address']?:'Δεν έχει καταχωριστεί']).'<p>'.linkTo('Ζητήστε διόρθωση στοιχείων από το γραφείο →','requests').'</p>').box('Προτιμήσεις επικοινωνίας',form('profile-save',select('channel','Προτιμώμενο κανάλι',['email'=>'Email','phone'=>'Τηλέφωνο','sms'=>'SMS'],$c['channel']).check('consent','Αποδοχή προωθητικής επικοινωνίας',(bool)$c['communication_consent'])));
}
function clientUniqueFormIds(string $html,string $suffix): string
{
    return preg_replace_callback('/\b(id|for)="([^"]+)"/',fn($m)=>$m[1].'="'.e($m[2].'-'.$suffix).'"',$html);
}
