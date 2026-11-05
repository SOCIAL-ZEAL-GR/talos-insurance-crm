<?php
declare(strict_types=1);
namespace Talos;

/** Imports namespace the original customer code as SOURCE_UUID:CODE. */
function uiCustomerCode(?string $external): string
{
    return preg_replace('/^[a-f0-9]{32}:/i', '', $external ?? '', 1);
}
function uiCustomerCodeOrderSql(): string
{
    $code="COALESCE(CASE WHEN c.external_id REGEXP '^[a-fA-F0-9]{32}:' THEN SUBSTRING(c.external_id,34) ELSE c.external_id END,'')";
    $numeric="(".$code." REGEXP '^[0-9]+$')";
    $digits="TRIM(LEADING '0' FROM ".$code.")";
    return "CASE WHEN ".$numeric." THEN 0 WHEN ".$code."='' THEN 2 ELSE 1 END ASC,".
        "CASE WHEN ".$numeric." THEN CHAR_LENGTH(".$digits.") END ASC,".
        "CASE WHEN ".$numeric." THEN ".$digits." ELSE ".$code." END ASC,".$code." ASC,c.id ASC";
}

function uiCustomerMissingOptions(): array
{
    return [''=>'Όλοι οι πελάτες','any'=>'Με ελλείψεις','email'=>'Χωρίς email','phone'=>'Χωρίς τηλέφωνο','contact'=>'Χωρίς email και τηλέφωνο','consent'=>'Χωρίς αποδοχή επικοινωνίας','policies'=>'Χωρίς συμβόλαια'];
}
function uiCustomerMissingFilter(): string
{
    $key=is_string($_GET['missing']??null)?$_GET['missing']:'';
    return isset(uiCustomerMissingOptions()[$key])?$key:'';
}
function uiCustomerMissingSql(string $key): string
{
    $email="TRIM(COALESCE(c.email,''))=''";
    $phone="TRIM(COALESCE(c.mobile,''))='' AND TRIM(COALESCE(c.phone,''))=''";
    $consent='COALESCE(c.communication_consent,0)=0';
    $policies='NOT EXISTS (SELECT 1 FROM policies mp WHERE mp.customer_id=c.id AND mp.office_id=c.office_id)';
    return match($key){
        'email'=>' AND ('.$email.')',
        'phone'=>' AND ('.$phone.')',
        'contact'=>' AND ('.$email.' AND '.$phone.')',
        'consent'=>' AND ('.$consent.')',
        'policies'=>' AND ('.$policies.')',
        'any'=>' AND ('.$email.' OR ('.$phone.') OR '.$consent.' OR '.$policies.')',
        default=>'',
    };
}

/** One query definition keeps CSV membership and ordering identical to the list. */
function uiCustomerQuery(string $search, string $sort, string $missing, string $period = ''): array
{
    [$cl,$args]=customerClause('c.id');
    $where='c.office_id=?'.$cl.uiCustomerMissingSql($missing).customerPeriodSql($period);
    $params=[officeId(),...$args];
    if($search!==''){
        $where.=' AND (c.name LIKE ? OR c.email LIKE ? OR c.mobile LIKE ? OR c.phone LIKE ? OR c.city LIKE ? OR c.external_id LIKE ? OR c.id LIKE ?)';
        $params=[...$params,...array_fill(0,7,'%'.$search.'%')];
    }
    $order=['name'=>'c.name ASC,c.id ASC','name_desc'=>'c.name DESC,c.id ASC','created'=>'c.created_at DESC,c.id ASC','id'=>uiCustomerCodeOrderSql()][$sort]??'c.name ASC,c.id ASC';
    return [$where,$params,$order];
}
function uiCustomerExportMenu(int $total, int $size, int $number, array $state): string
{
    if(!can('customers.export'))return '';
    $visible=min($size,max(0,$total-($number-1)*$size));
    return '<details class="customer-export"><summary>'.uiIcon('download').'Εξαγωγή CSV</summary><div class="customer-export-options">'.
        linkTo('Όλοι οι προσβάσιμοι πελάτες','export',['scope'=>'all']).
        linkTo('Αποτελέσματα αναζήτησης / φίλτρων ('.$total.')','export',['scope'=>'filtered',...$state]).
        linkTo('Τρέχουσα σελίδα ('.$visible.')','export',['scope'=>'page',...$state,'p'=>$number]).
        '</div></details>';
}
function uiCustomerCsvCell(mixed $value): string
{
    $text=(string)($value??'');
    return preg_match('/^[\s\x{FEFF}]*[=+@-]|^[\t\r\n]/u',$text)?"'".$text:$text;
}
function exportCustomersCsv(): never
{
    need('customers.export');
    $scope=$_GET['scope']??'all';
    if(!is_string($scope)||!in_array($scope,['all','filtered','page'],true))throw new \DomainException('Μη έγκυρη επιλογή εξαγωγής.');
    [$size,$number,$search,$sort]=uiListFilter('customers');
    [$where,$params,$order]=uiCustomerQuery($scope==='all'?'':$search,$scope==='all'?'name':$sort,$scope==='all'?'':uiCustomerMissingFilter(),$scope==='all'?'':customerPeriodFilter());
    $limit='';
    if($scope==='page'){
        $total=(int)q('SELECT COUNT(*) FROM customers c WHERE '.$where,$params)->fetchColumn();
        $number=uiPageNumber($total,$size,$number);
        $limit=' LIMIT '.$size.' OFFSET '.(($number-1)*$size);
    }
    $statement=q('SELECT c.*,(SELECT COUNT(*) FROM policies p WHERE p.customer_id=c.id AND p.office_id=c.office_id) policy_count FROM customers c WHERE '.$where.' ORDER BY '.$order.$limit,$params);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="talos-customers-'.$scope.'-'.today().'.csv"');
    header('Cache-Control: private, no-store');
    $out=fopen('php://output','w');
    fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['ID πελάτη','Ονοματεπώνυμο','Email','Τηλέφωνο','Κινητό','Πόλη','Εγγραφή','Συμβόλαια','Τι λείπει'],',','"','');
    $count=0;
    while($r=$statement->fetch(\PDO::FETCH_ASSOC)){
        $missing=[];
        if(trim($r['email']??'')==='')$missing[]='Email';
        if(trim($r['phone']??'')===''&&trim($r['mobile']??'')==='')$missing[]='Τηλέφωνο';
        if(!$r['communication_consent'])$missing[]='Αποδοχή επικοινωνίας';
        if(!(int)$r['policy_count'])$missing[]='Χωρίς συμβόλαια';
        $cells=[uiCustomerCode($r['external_id']),$r['name'],$r['email'],$r['phone'],$r['mobile'],$r['city'],$r['registered_on'],$r['policy_count'],implode(' · ',$missing)];
        fputcsv($out,array_map(__NAMESPACE__.'\\uiCustomerCsvCell',$cells),',','"','');$count++;
    }
    fclose($out);
    audit('customers.exported',null,['count'=>$count,'scope'=>$scope,'missing'=>$scope==='all'?'':uiCustomerMissingFilter(),'page'=>$scope==='page'?$number:null]);
    exit;
}

/** Shared list controls. GET state stays in the URL and every query remains tenant-scoped. */
function uiSortOptions(string $page): array
{
    $options = ['name'=>'Πελάτης Α–Ω','name_desc'=>'Πελάτης Ω–Α','created'=>'Πρόσφατη καταχώριση','id'=>'ID πελάτη'];
    if ($page !== 'customers') {
        $options['id']='Αριθμός συμβολαίου';
        $options = ['expiry'=>'Κοντινότερη λήξη','expiry_desc'=>'Μακρινότερη λήξη','branch'=>'Κλάδος Α–Ω','branch_desc'=>'Κλάδος Ω–Α','insurer'=>'Ασφαλιστική Α–Ω','insurer_desc'=>'Ασφαλιστική Ω–Α','gross_desc'=>'Υψηλότερα ασφάλιστρα'] + $options;
    }
    return $options;
}
function uiListFilter(string $page): array
{
    $size = (int) ($_GET['size'] ?? 20);
    if (!in_array($size,[10,20,50,100],true)) $size=20;
    $number=max(1,(int)($_GET['p']??1));
    $search=mb_substr(trim((string)($_GET['q']??'')),0,150);
    $options=uiSortOptions($page);
    $sort=(string)($_GET['sort']??($page==='customers'?'name':'expiry'));
    if (!isset($options[$sort])) $sort=array_key_first($options);
    $live=in_array($page,['customers','policies','coverage'],true);
    $formId=$page==='customers'?'customer-list-filter':'policy-list-filter';
    $resultId=$page==='customers'?'customer-results':'policy-results';
    $extra='';
    if ($page!=='customers' && in_array($_GET['period']??'', ['current','future','past','due'],true)) {
        $extra='<input type="hidden" name="period" value="'.e($_GET['period']).'">';
    }
    $form='<form method="get" class="filters tl-toolbar workspace-filters"'.($live?' id="'.$formId.'"':'').' data-auto-filter'.($live?' data-live-search data-results="'.$resultId.'"':'').'><input type="hidden" name="page" value="'.e($page).'">'.$extra.
        field('q','Αναζήτηση',$search).select('sort','Ταξινόμηση',$options,$sort).
        ($page==='customers'?select('missing','Τι λείπει',uiCustomerMissingOptions(),uiCustomerMissingFilter()):(in_array($page,['policies','coverage'],true)?'':select('size','Ανά σελίδα',[10=>10,20=>20,50=>50,100=>100],$size))).
        '<button>Αναζήτηση</button><a class="tl-button filter-reset" href="'.e(url($page)).'">Καθαρισμός</a></form>';
    if($page==='customers')$form=str_replace('<button>Αναζήτηση</button>',select('customer_period','Περίοδος συμβολαίων',customerPeriodOptions(),customerPeriodFilter()).'<button>Αναζήτηση</button>',$form);
    if($live) $form.='<p id="customer-search-status" class="live-search-status" role="status" aria-live="polite">Η λίστα ενημερώνεται καθώς γράφεις.</p>';
    return [$size,$number,$search,$sort,$form];
}
function uiPageNumber(int $total,int $size,int $requested): int
{
    return min(max(1,$requested),max(1,(int)ceil($total/$size)));
}
function uiPagination(string $page,int $total,int $size,int $number,array $state): string
{
    $bottom=in_array($page,['customers','policies','coverage','products','needs'],true)||(isPortal()&&in_array($page,['files','payments'],true));
    $formId=isPortal()?$page.'-list-filter':($page==='customers'?'customer-list-filter':(in_array($page,['policies','coverage'],true)?'policy-list-filter':$page.'-list-filter'));
    $pages=max(1,(int)ceil($total/$size));
    $number=uiPageNumber($total,$size,$number);
    $from=$total?($number-1)*$size+1:0;
    $to=min($number*$size,$total);
    unset($state['p'],$state['page']);
    $link=function(string $label,int $target,bool $enabled,string $aria='')use($page,$state):string {
        return $enabled?'<a class="tl-button" href="'.e(url($page,$state+['p'=>$target])).'"'.($aria?' aria-label="'.e($aria).'"':'').'>'.e($label).'</a>':'<span class="tl-button" aria-disabled="true">'.e($label).'</span>';
    };
    $sizeControl=$bottom?'<div class="pagination-size">'.str_replace('<select name="size"','<select form="'.$formId.'" name="size"',select('size','Ανά σελίδα',[10=>10,20=>20,50=>50,100=>100],$size)).'<noscript><button type="submit" form="'.$formId.'">Εφαρμογή</button></noscript></div>':'';
    $out='<nav class="workspace-pagination'.($bottom?' customer-pagination':'').'" aria-label="Σελιδοποίηση"><span role="status">'.e($from.'–'.$to.' από '.$total.' εγγραφές').'</span>'.($bottom?'<div class="customer-pagination-right">'.$sizeControl:'').'<div class="pagination-controls">'.
        $link('Πρώτη',1,$number>1).$link('‹',$number-1,$number>1,'Προηγούμενη σελίδα');
    for($n=max(1,$number-2);$n<=min($pages,$number+2);$n++) {
        $out.=$n===$number?'<span class="tl-button current-page" aria-current="page">'.$n.'</span>':$link((string)$n,$n,true,'Σελίδα '.$n);
    }
    $out.=$link('›',$number+1,$number<$pages,'Επόμενη σελίδα').$link('Τελευταία',$pages,$number<$pages).'</div><span>Σελίδα '.$number.' από '.$pages.'</span>'.($bottom?'</div>':'').'</nav>';
    return $out;
}
function uiPeriodTabs(string $page): string
{
    $state=[];
    foreach(['q','sort','size','branch','insurer','missing','show_past','hide_before','hide_ytd','hide_month','hide_quarter'] as $key) {
        if(isset($_GET[$key]) && is_scalar($_GET[$key])) $state[$key]=(string)$_GET[$key];
    }
    $selected=(string)($_GET['period']??'');
    $s='<nav class="tl-tabs period-tabs" aria-label="Περίοδος συμβολαίων">';
    foreach([''=>'Όλες οι περίοδοι','current'=>'Εντός περιόδου','due'=>'Λήγουν σε 30 ημέρες','future'=>'Μελλοντικές','past'=>'Παλαιότερες περίοδοι'] as $key=>$label) {
        $tabState=$state;
        if($page==='policies'&&$key==='past'){$tabState['hide_before']='0';$tabState['show_past']='1';}
        $s.='<a class="tl-tab" href="'.e(url($page,$tabState+['period'=>$key])).'"'.($selected===$key?' aria-current="page"':'').'>'.e($label).'</a>';
    }
    return $s.'</nav>';
}
function uiRecordSections(array $sections): string
{
    $requested=(string)($_GET['tab']??'summary');
    $active=isset($sections[$requested])?$requested:array_key_first($sections);
    $page=(string)($_GET['page']??'customer');
    $id=(string)($_GET['id']??'');
    $s='<nav class="tl-tabs record-tabs" aria-label="Ενότητες καρτέλας">';
    foreach($sections as $key=>[$title,$content]) {
        $s.='<a class="tl-tab" href="'.e(url($page,['id'=>$id,'tab'=>$key])).'"'.($active===$key?' aria-current="page"':'').'>'.e($title).'</a>';
    }
    return $s.'</nav><section class="record-panel" aria-label="'.e($sections[$active][0]).'">'.$sections[$active][1].'</section>';
}
function uiPolicySummary(array $p): string
{
    $local=setting('policy_presentation_'.$p['id'],officeId(),[]);
    if(array_key_exists('description',$local))$p['description']=$local['description'];
    $c=scoped('customers',$p['customer_id']);
    return '<div class="record-summary-grid">'.box('Ταυτότητα συμβολαίου',uiDetails([
        'Προσαρμοσμένος τίτλος'=>$p['title'],'Αριθμός'=>$p['number'],'Ασφαλιστική'=>uiPolicyInsurerName($p['insurer']),'Κλάδος'=>$p['branch'],
        'Ασφαλισμένος'=>$c['name'],'Έναρξη'=>$p['starts_on'],'Λήξη'=>$p['expires_on'],
    ])).box('Οικονομικά περιόδου',uiDetails([
        'Μικτά ασφάλιστρα'=>money($p['gross_cents']===null?null:(int)$p['gross_cents']),
        'Καθαρά ασφάλιστρα'=>money($p['net_cents']===null?null:(int)$p['net_cents']),
        'Περιγραφή αντικειμένου'=>$p['description'],
    ]).'<p class="muted">Τα ασφάλιστρα δεν αποτελούν επιβεβαίωση είσπραξης.</p>').'</div>';
}
function uiPortfolioOverview(): string
{
    [$cl,$args]=customerClause('p.customer_id');
    $params=[officeId(),...$args];
    $where='p.office_id=?'.$cl;
    $date=today();$limit=date('Y-m-d',strtotime('+30 days'));
    $counts=one('SELECT COUNT(*) total,SUM(p.starts_on<=? AND p.expires_on>=? AND p.management<>?) current_count,SUM(p.expires_on<? AND p.management<>?) historical_count FROM policies p WHERE '.$where,[$date,$date,'cancelled',$date,'cancelled',...$params]);
    $due=one('SELECT COUNT(*) total,SUM(p.gross_cents) gross,SUM(p.gross_cents IS NULL) unknown_gross FROM policies p WHERE '.$where.' AND p.expires_on BETWEEN ? AND ? AND p.management<>?',[...$params,$date,$limit,'cancelled']);
    $customers=q('SELECT COUNT(*) FROM customers WHERE office_id=?'.customerClause('id')[0],[officeId(),...customerClause('id')[1]])->fetchColumn();
    $card=function(string $label,mixed $value,string $hint,string $page,array $state=[]):string {
        return '<a class="tl-metric" href="'.e(url($page,$state)).'"><div class="tl-metriclabel">'.e($label).uiIcon(uiIconFor($page)).'</div><div class="tl-value">'.e($value).'</div><small>'.e($hint).'</small></a>';
    };
    $s='<div class="tl-metrics">'.$card('Πελάτες',$customers,'Καρτέλες γραφείου','customers').
        $card('Εντός περιόδου',(int)$counts['current_count'],'Βάσει έναρξης και λήξης','policies',['period'=>'current']).
        $card('Λήξεις 30 ημερών',(int)$due['total'],'Προσεχείς ημερομηνίες λήξης','renewals').
        $card('Παλαιότερες περίοδοι',(int)$counts['historical_count'],'Ιστορικό · όχι ανεξόφλητες οφειλές','policies',['period'=>'past']).'</div>';
    $s.='<div class="portfolio-context"><span>'.(int)$counts['total'].' συνολικές καταχωρίσεις συμβολαίων</span><span>Ημερομηνία αναφοράς: '.e(uiDate($date)).'</span></div>';
    $s.=uiRenewalForecast().box('Επόμενες κινήσεις','<div class="workspace-quicklinks">'.linkTo('Προσεχείς λήξεις →','renewals').linkTo('Πελατολόγιο →','customers').(can('analytics.view')?linkTo('Αναλυτικά στατιστικά →','analytics'):'').'</div>');
    return $s;
}
function uiAssistant(): string
{
    $role=isPlatform()?'platform':(isPortal()?'insured':'office');
    $suggestions=$role==='platform'
        ? ['offices'=>'Πώς δημιουργώ γραφείο;','email'=>'Πώς ρυθμίζω το SMTP;','users'=>'Χρήστες & ρόλοι']
        : ($role==='insured'?['policies'=>'Τα συμβόλαιά μου','documents'=>'Ο φάκελός μου']:['metric-expiry'=>'Πόσα συμβόλαια λήγουν σε 10 μέρες;','metric-money'=>'Πόσα χρήματα αναμένω να εισπράξω μέσα στον μήνα;','customers'=>'Πού βρίσκω τους πελάτες;']);
    $assistantPage=(string)($_GET['page']??'overview');
    $suggestions=operationsAssistantSuggestions($role,$assistantPage);
    $scope=['platform'=>'admin πλατφόρμας','office'=>'γραφείο','insured'=>'ασφαλισμένος'][$role];
    $s='<div class="talos-assistant" data-assistant-routes="'.e(json_encode(operationsAssistantRoutes(),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)).'" data-portal="'.(isPortal()?'1':'0').'" data-assistant-role="'.e($role).'" data-assistant-page="'.e((string)($_GET['page']??'overview')).'">';
    $s.='<div class="assistant-nudge" id="assistant-nudge" role="status" hidden><button type="button" id="assistant-nudge-open">Μπορώ να βοηθήσω;</button><button type="button" id="assistant-nudge-close" aria-label="Απόκρυψη πρότασης βοήθειας">×</button></div>';
    $s.='<button type="button" class="assistant-launch" id="assistant-launch" aria-expanded="false" aria-controls="assistant-panel"><span class="assistant-character"><img src="'.e(basePath()).'/assets/assistant/talos-paperclip-3d.png" alt="" width="128" height="144"><svg class="assistant-eyelids" viewBox="0 0 1254 1254" aria-hidden="true"><defs><linearGradient id="talos-lid" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f4edf9"/><stop offset=".45" stop-color="#bcb3d0"/><stop offset=".7" stop-color="#77718e"/><stop offset="1" stop-color="#d8cbef"/></linearGradient></defs><g class="assistant-lid"><ellipse cx="600" cy="292" rx="76" ry="88" transform="rotate(25 600 292)" fill="url(#talos-lid)"/><path d="M537 306 Q592 350 665 313" fill="none" stroke="#655b82" stroke-width="8" stroke-linecap="round"/></g><g class="assistant-lid"><ellipse cx="790" cy="384" rx="72" ry="86" transform="rotate(25 790 384)" fill="url(#talos-lid)"/><path d="M731 397 Q784 433 846 405" fill="none" stroke="#655b82" stroke-width="8" stroke-linecap="round"/></g></svg></span><span class="assistant-sr">Βοηθός TALOS</span></button>';
    $s.='<section id="assistant-panel" class="assistant-panel" aria-label="Βοηθός TALOS" hidden><div class="assistant-heading"><div><strong>Πώς μπορώ να βοηθήσω;</strong><small>Οδηγός χρήσης εφαρμογής · στοιχεία βάσης · '.e($scope).'</small></div><button type="button" id="assistant-close" aria-label="Κλείσιμο βοηθού">×</button></div><div id="assistant-messages" class="assistant-messages" role="log" aria-live="polite"><p>Γεια σου! Βρίσκεσαι στον χώρο '.e($scope).'. Μπορώ να βρω στοιχεία από τη βάση που δικαιούσαι να βλέπεις και να σου δώσω έτοιμους συνδέσμους.</p></div><div class="assistant-suggestions">';
    foreach($suggestions as $topic=>$label) $s.='<button type="button" data-help-topic="'.e($topic).'">'.e($label).'</button>';
    return $s.'</div><form id="assistant-form" data-endpoint="'.e(url("overview")).'">'.csrf().'<label for="assistant-question">Η ερώτησή σου</label><div><input id="assistant-question" maxlength="300" autocomplete="off" placeholder="Πώς μπορώ να βοηθήσω σε αυτή τη σελίδα;"><button type="submit">Ρώτησε</button></div></form><small class="assistant-limit">Απαντήσεις από συγκεκριμένους κανόνες και τα προσβάσιμα στοιχεία της βάσης. Δεν αναλύει συμβόλαια ή καλύψεις με AI.</small></section></div>';
}
