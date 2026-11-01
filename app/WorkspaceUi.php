<?php
declare(strict_types=1);
namespace Talos;

/** Shared list controls. GET state stays in the URL and every query remains tenant-scoped. */
function uiSortOptions(string $page): array
{
    $options = ['name'=>'Πελάτης Α–Ω','name_desc'=>'Πελάτης Ω–Α','created'=>'Πρόσφατη καταχώριση','id'=>'ID'];
    if ($page !== 'customers') {
        $options = ['expiry'=>'Κοντινότερη λήξη','expiry_desc'=>'Μακρινότερη λήξη','gross_desc'=>'Υψηλότερα ασφάλιστρα'] + $options;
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
    $extra='';
    if ($page!=='customers' && in_array($_GET['period']??'', ['current','future','past','due'],true)) {
        $extra='<input type="hidden" name="period" value="'.e($_GET['period']).'">';
    }
    $form='<form method="get" class="filters tl-toolbar workspace-filters" data-auto-filter><input type="hidden" name="page" value="'.e($page).'">'.$extra.
        field('q','Αναζήτηση',$search).select('sort','Ταξινόμηση',$options,$sort).
        select('size','Ανά σελίδα',[10=>10,20=>20,50=>50,100=>100],$size).
        '<button>Αναζήτηση</button><a class="tl-button filter-reset" href="'.e(url($page)).'">Καθαρισμός</a></form>';
    return [$size,$number,$search,$sort,$form];
}
function uiPageNumber(int $total,int $size,int $requested): int
{
    return min(max(1,$requested),max(1,(int)ceil($total/$size)));
}
function uiPagination(string $page,int $total,int $size,int $number,array $state): string
{
    $pages=max(1,(int)ceil($total/$size));
    $number=uiPageNumber($total,$size,$number);
    $from=$total?($number-1)*$size+1:0;
    $to=min($number*$size,$total);
    unset($state['p'],$state['page']);
    $link=function(string $label,int $target,bool $enabled,string $aria='')use($page,$state):string {
        return $enabled?'<a class="tl-button" href="'.e(url($page,$state+['p'=>$target])).'"'.($aria?' aria-label="'.e($aria).'"':'').'>'.e($label).'</a>':'<span class="tl-button" aria-disabled="true">'.e($label).'</span>';
    };
    $out='<nav class="workspace-pagination" aria-label="Σελιδοποίηση"><span role="status">'.e($from.'–'.$to.' από '.$total.' εγγραφές').'</span><div class="pagination-controls">'.
        $link('Πρώτη',1,$number>1).$link('‹',$number-1,$number>1,'Προηγούμενη σελίδα');
    for($n=max(1,$number-2);$n<=min($pages,$number+2);$n++) {
        $out.=$n===$number?'<span class="tl-button current-page" aria-current="page">'.$n.'</span>':$link((string)$n,$n,true,'Σελίδα '.$n);
    }
    $out.=$link('›',$number+1,$number<$pages,'Επόμενη σελίδα').$link('Τελευταία',$pages,$number<$pages).'</div><span>Σελίδα '.$number.' από '.$pages.'</span></nav>';
    return $out;
}
function uiPeriodTabs(string $page): string
{
    $state=[];
    foreach(['q','sort','size','branch','insurer'] as $key) {
        if(isset($_GET[$key]) && is_scalar($_GET[$key])) $state[$key]=(string)$_GET[$key];
    }
    $selected=(string)($_GET['period']??'');
    $s='<nav class="tl-tabs period-tabs" aria-label="Περίοδος συμβολαίων">';
    foreach([''=>'Όλες οι περίοδοι','current'=>'Εντός περιόδου','due'=>'Λήγουν σε 30 ημέρες','future'=>'Μελλοντικές','past'=>'Παλαιότερες περίοδοι'] as $key=>$label) {
        $s.='<a class="tl-tab" href="'.e(url($page,$state+['period'=>$key])).'"'.($selected===$key?' aria-current="page"':'').'>'.e($label).'</a>';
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
    $c=scoped('customers',$p['customer_id']);
    return '<div class="record-summary-grid">'.box('Ταυτότητα συμβολαίου',uiDetails([
        'Αριθμός'=>$p['number'],'Ασφαλιστική'=>$p['insurer'],'Κλάδος'=>$p['branch'],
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
    $s.='<div class="portfolio-context"><span>'.(int)$counts['total'].' συνολικές καταχωρίσεις συμβολαίων</span><span>Ημερομηνία αναφοράς: '.e($date).'</span></div>';
    $s.='<div class="record-summary-grid">'.box('Ορίζοντας ανανεώσεων',
        '<div class="forecast-value">'.e(money($due['gross']===null?null:(int)$due['gross'])).'</div><p>Γνωστά μικτά ασφάλιστρα συμβολαίων που λήγουν έως '.e($limit).'.</p><p class="muted">'.((int)$due['unknown_gross']?(int)$due['unknown_gross'].' ποσά δεν έχουν καταγραφεί. ':'').'Η λήξη δεν εγγυάται ανανέωση ή είσπραξη.</p>').
        box('Επόμενες κινήσεις','<div class="workspace-quicklinks">'.linkTo('Προσεχείς λήξεις →','renewals').linkTo('Πελατολόγιο →','customers').(can('analytics.view')?linkTo('Αναλυτικά στατιστικά →','analytics'):'').'</div>').'</div>';
    return $s;
}
function uiAssistant(): string
{
    return '<div class="talos-assistant" data-portal="' . (isPortal()?'1':'0') . '"><button type="button" class="assistant-launch" id="assistant-launch" aria-expanded="false" aria-controls="assistant-panel"><img class="assistant-character" src="' . e(basePath()) . '/assets/assistant/talos-paperclip-3d.png" alt="" width="128" height="144"><span class="assistant-sr">Βοηθός TALOS</span></button><section id="assistant-panel" class="assistant-panel" aria-label="Βοηθός TALOS" hidden><div class="assistant-heading"><div><strong>Πώς μπορώ να βοηθήσω;</strong><small>Οδηγός χρήσης εφαρμογής</small></div><button type="button" id="assistant-close" aria-label="Κλείσιμο βοηθού">×</button></div><div id="assistant-messages" class="assistant-messages" role="log" aria-live="polite"><p>Γεια σου! Μπορώ να σε καθοδηγήσω στις οθόνες του TALOS.</p></div><div class="assistant-suggestions"><button type="button" data-help-topic="renewals">Πού βλέπω τις λήξεις;</button><button type="button" data-help-topic="documents">Πού βρίσκω τα έγγραφα;</button><button type="button" data-help-topic="filters">Πώς αλλάζω τη λίστα;</button></div><form id="assistant-form"><label for="assistant-question">Η ερώτησή σου</label><div><input id="assistant-question" maxlength="300" autocomplete="off" placeholder="Ρώτησε για τη χρήση του TALOS"><button type="submit">Ρώτησε</button></div></form><small class="assistant-limit">Το παρόν δείγμα παρέχει οδηγίες πλοήγησης. Δεν αναλύει συμβόλαια ή καλύψεις με AI.</small></section></div>';
}
