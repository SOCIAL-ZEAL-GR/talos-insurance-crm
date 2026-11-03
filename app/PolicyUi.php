<?php
declare(strict_types=1);
namespace Talos;
require_once __DIR__.'/PolicyIcons.php';

function uiPolicyQuery(string $page,string $search,string $sort,?array $query=null): array
{
    $query??=$_GET;
    [$cl, $args] = customerClause("p.customer_id");
    $where = "p.office_id=?" . $cl;
    $params = [officeId(), ...$args];
    if ($page === "renewals") {
        $where .= " AND p.expires_on BETWEEN ? AND ? AND p.management<>?";
        $params = [
            ...$params,
            today(),
            date("Y-m-d", strtotime("+30 days")),
            "cancelled",
        ];
    }
    $period = (string) ($query['period'] ?? '');
    if($page==='policies'&&!uiPolicyShowPast($query)){$where.=' AND (p.expires_on>=? OR p.expires_on IS NULL)';$params[]=uiPolicyHistoryCutoff();}
    if($page==='policies'){
        $hidden=uiPolicyHiddenPeriods($query);
        foreach(uiPolicyHiddenRanges() as $key=>[$from,$to])if($hidden[$key]){
            $where.=' AND (p.expires_on IS NULL OR p.expires_on<? OR p.expires_on>?)';$params=[...$params,$from,$to];
        }
    }
    if ($page !== 'renewals') {
        if ($period === 'current') { $where .= " AND p.starts_on<=? AND p.expires_on>=? AND p.management<>?"; $params=[...$params,today(),today(),'cancelled']; }
        elseif ($period === 'future') { $where .= " AND p.starts_on>? AND p.management<>?"; $params=[...$params,today(),'cancelled']; }
        elseif ($period === 'past') { $where .= " AND p.expires_on<? AND p.management<>?"; $params=[...$params,today(),'cancelled']; }
        elseif ($period === 'due') { $where .= " AND p.expires_on BETWEEN ? AND ? AND p.management<>?"; $params=[...$params,today(),date('Y-m-d',strtotime('+30 days')),'cancelled']; }
    }
    if ($search !== "") {
        $where .= " AND (p.title LIKE ? OR p.number LIKE ? OR c.name LIKE ?)";
        $params = [...$params, ...array_fill(0, 3, "%" . $search . "%")];
        if($page==='coverage'){$where=substr($where,0,-1).' OR EXISTS (SELECT 1 FROM coverages cv WHERE cv.policy_id=p.id AND (cv.label LIKE ? OR cv.terms LIKE ?)))';$params=[...$params,'%'.$search.'%','%'.$search.'%'];}
    }
    foreach (
        ["branch" => "Κλάδος", "insurer" => "Ασφαλιστική"]
        as $key => $label
    ) {
        $value = mb_substr((string) ($query[$key] ?? ""), 0, 150);
        if ($value !== "") {
            if($key==='insurer'){
                $variants=[];$wanted=mb_strtolower(uiPolicyInsurerName($value));
                foreach(rows('SELECT DISTINCT p.insurer FROM policies p WHERE p.office_id=?'.$cl,[officeId(),...$args]) as $source){
                    if(mb_strtolower(uiPolicyInsurerName($source['insurer']))===$wanted)$variants[]=$source['insurer'];
                }
                if($variants){$where.=' AND p.insurer IN ('.implode(',',array_fill(0,count($variants),'?')).')';$params=[...$params,...$variants];}
                else{$where.=' AND p.insurer=?';$params[]=$value;}
            }else{$where.=' AND p.branch=?';$params[]=$value;}
        }
    }
    $insurerOrder = "TRIM(REGEXP_REPLACE(REGEXP_REPLACE(COALESCE(p.insurer,''),'^[[:space:]*]+',''),'[[:space:]]+',' '))";
    $order =
        [
            "expiry" => "p.expires_on ASC,p.id ASC",
            "expiry_desc" => "p.expires_on DESC,p.id ASC",
            "branch" => "p.branch ASC,p.expires_on ASC,p.id ASC",
            "branch_desc" => "p.branch DESC,p.expires_on ASC,p.id ASC",
            "insurer" => "(".$insurerOrder."='') ASC,".$insurerOrder." ASC,p.expires_on ASC,p.id ASC",
            "insurer_desc" => "(".$insurerOrder."='') ASC,".$insurerOrder." DESC,p.expires_on ASC,p.id ASC",
            "gross_desc" => "p.gross_cents DESC,p.id ASC",
            "name" => "c.name ASC,p.expires_on ASC,p.id ASC",
            "name_desc" => "c.name DESC,p.expires_on ASC,p.id ASC",
            "created" => "p.created_at DESC,p.id ASC",
            "id" => "p.number ASC,p.id ASC",
        ][$sort] ?? "p.expires_on ASC";
    $missing=is_string($query['missing']??null)?$query['missing']:'';
    $where.=uiPolicyMissingSql($missing);
    return [$where,$params,$order];
}

function uiPolicyBranchKind(?string $branch): string
{
    $name=assistantClean($branch??'');
    foreach([
        'tow-truck'=>'οδικ.*βοηθ|οδ.*βοηθ|roadside',
        'sun'=>'φωτοβολτα|photovolta|solar',
        'shield-check'=>'αστικ.*ευθυν|γεν.*ευθυν',
        'traffic-sign'=>'παντοσ.*κ[ιυ]νδυν|all.?risk',
        'accessibility'=>'προσωπ.*ατυχη|personal.*accident',
        'car'=>'αυτοκιν|aytokin|autokin|motor|οχημ|\bauto\b',
        'flame'=>'πυρο|πυρκα|\bfire\b',
        'house'=>'κατοικ|οικια|σπιτι|περιουσ',
        'heart-pulse'=>'υγει|νοσοκομ|health',
        'heart-handshake'=>'ζωη|ζωσ|life|συνταξ',
        'motorboat'=>'σκαφ|πλοι|boat',
        'truck'=>'μεταφορ|φορτι',
        'plane'=>'ταξιδ|travel',
        'store'=>'επιχειρ|επαγγελ',
    ] as $icon=>$pattern)if(preg_match('/'.$pattern.'/u',$name))return $icon;
    return 'shield';
}
function uiPolicyBranch(?string $branch): string
{
    return '<span class="policy-branch branch-'.uiPolicyBranchKind($branch).'"'.(uiPolicyBranchKind($branch)==='shield'?' title="Προσωρινό εικονίδιο: χρειάζεται επιλογή για αυτόν τον κλάδο."':'').'>'.uiPolicyBranchIcon($branch).'<span>'.e($branch?:'Μη καταγεγραμμένος κλάδος').'</span></span>';
}
function uiPolicyInsurerName(?string $name): string
{
    return trim(preg_replace('/\s+/u',' ',preg_replace('/^[\s*]+/u','',$name??'')));
}
function uiPolicyInsurer(?string $insurer): string
{
    return e(uiPolicyInsurerName($insurer));
}
function uiPolicyInsurerChoices(array $values): array
{
    $groups=[];
    foreach($values as $raw){
        $name=uiPolicyInsurerName($raw);if($name==='')continue;
        $key=mb_strtolower($name);$plain=trim($raw)===$name;
        if(!isset($groups[$key])||$plain)$groups[$key]=$name;
    }
    natcasesort($groups);$result=[''=>'Όλες οι ασφαλιστικές'];
    foreach($groups as $name)$result[$name]=$name;
    return $result;
}
function uiPolicyInsurerSelected(array $choices,string $value): string
{
    $key=mb_strtolower(uiPolicyInsurerName($value));
    foreach($choices as $name=>$label)if(mb_strtolower($name)===$key)return $name;
    return uiPolicyInsurerName($value);
}
function uiPolicyDisplayTitle(array $policy): string
{
    $branch=trim($policy['branch']??'');$number=trim($policy['number']??'');$custom=trim($policy['title']??'');
    $base=implode(' · ',array_filter([$branch,$number],fn($s)=>$s!==''));
    $key=fn($text)=>trim(preg_replace('/[\s·—–-]+/u',' ',assistantClean($text)));
    if($custom!==''&&!in_array($key($custom),[$key($branch),$key($number),$key($base)],true))$base.=($base!==''?' — ':'').$custom;
    return $base!==''?$base:'Συμβόλαιο';
}
function uiPolicyExportMenu(int $total,int $size,int $number,array $state): string
{
    if(isPortal()||!can('policies.export'))return '';
    $n=min($size,max(0,$total-($number-1)*$size));
    return '<details class="customer-export"><summary>'.uiIcon('download').'Εξαγωγή συμβολαίων CSV</summary><div class="customer-export-options">'.
        linkTo('Όλα τα προσβάσιμα συμβόλαια','policy-export',['scope'=>'all']).
        linkTo('Αποτελέσματα αναζήτησης / φίλτρων ('.$total.')','policy-export',['scope'=>'filtered',...$state]).
        linkTo('Τρέχουσα σελίδα ('.$n.')','policy-export',['scope'=>'page',...$state,'p'=>$number]).'</div></details>';
}
function exportPoliciesCsv(): never
{
    if(isPlatform()||isPortal())throw new \DomainException('Η εξαγωγή συμβολαίων διατίθεται στον χώρο γραφείου.');
    need('policies.view');need('policies.export');guardFeature('policies');
    $scope=$_GET['scope']??'all';
    if(!is_string($scope)||!in_array($scope,['all','filtered','page'],true))throw new \DomainException('Μη έγκυρη επιλογή εξαγωγής.');
    [$size,$number,$search,$sort]=uiListFilter('policies');
    // All means all accessible policies regardless of current UI filters.
    [$where,$args,$order]=uiPolicyQuery('policies',$scope==='all'?'':$search,$scope==='all'?'expiry':$sort,$scope==='all'?['show_past'=>'1']:$_GET);
    $limit='';
    if($scope==='page'){
        $total=(int)q('SELECT COUNT(*) FROM policies p JOIN customers c ON c.id=p.customer_id WHERE '.$where,$args)->fetchColumn();
        $number=uiPageNumber($total,$size,$number);$limit=' LIMIT '.$size.' OFFSET '.(($number-1)*$size);
    }
    $rs=q('SELECT p.*,c.name customer_name,c.external_id customer_code FROM policies p JOIN customers c ON c.id=p.customer_id WHERE '.$where.' ORDER BY '.$order.$limit,$args);
    header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="talos-policies-'.$scope.'-'.today().'.csv"');header('Cache-Control: private, no-store');
    $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['Αριθμός συμβολαίου','Τίτλος','ID πελάτη','Πελάτης','Ασφαλιστική','Αρχική ονομασία ασφαλιστικής','Κλάδος','Έναρξη','Λήξη','Μικτά ασφάλιστρα','Καθαρά ασφάλιστρα','Διαχείριση'],',','"','');$count=0;
    while($p=$rs->fetch(\PDO::FETCH_ASSOC)){
        $cells=[$p['number'],$p['title'],uiCustomerCode($p['customer_code']),$p['customer_name'],uiPolicyInsurerName($p['insurer']),$p['insurer'],$p['branch'],$p['starts_on'],$p['expires_on'],$p['gross_cents']===null?'':str_replace(['.',','],['','.'],amount((int)$p['gross_cents'])),$p['net_cents']===null?'':str_replace(['.',','],['','.'],amount((int)$p['net_cents'])),$p['management']];
        fputcsv($out,array_map(__NAMESPACE__.'\\uiCustomerCsvCell',$cells),',','"','');$count++;
    }
    fclose($out);audit('policies.exported',null,['scope'=>$scope,'count'=>$count]);exit;
}

function uiPolicyBranchIcon(?string $branch): string
{
    return POLICY_BRANCH_ICONS[uiPolicyBranchKind($branch)];
}
function uiPolicyBranchOption(?string $branch): string
{
    return $branch?:'Μη καταγεγραμμένος κλάδος';
}
function uiPolicyBranchSelect(array $options,string $selected): string
{
    $selectedLabel=$options[$selected]??$options[''];
    $s='<div class="tl-field branch-filter"><span>Κλάδος</span><input type="hidden" name="branch" value="'.e($selected).'"><details class="branch-picker"><summary aria-label="'.e('Κλάδος: '.$selectedLabel).'"><span class="branch-selection">'.($selected!==''?uiPolicyBranch($selected):POLICY_BRANCH_ICONS['shield'].'<span>'.e($selectedLabel).'</span>').'</span><span aria-hidden="true">⌄</span></summary><div class="branch-options" role="group" aria-label="Επιλογή κλάδου">';
    foreach($options as $value=>$label)$s.='<button type="submit" name="branch" value="'.e($value).'" data-branch-value="'.e($value).'"'.($value===$selected?' aria-current="true"':'').'>'.($value!==''?uiPolicyBranch($value):POLICY_BRANCH_ICONS['shield'].'<span>'.e($label).'</span>').'</button>';
    return $s.'</div></details></div>';
}
function uiPolicyMissingOptions(): array
{
    $options=[''=>'Όλα τα συμβόλαια','any'=>'Με ελλείψεις','gross'=>'Χωρίς μικτά ασφάλιστρα','net'=>'Χωρίς καθαρά ασφάλιστρα'];
    if(isPortal()||can('files.view'))$options['documents']='Χωρίς συνδεδεμένο έγγραφο';
    return $options;
}
function uiPolicyMissingSql(string $key): string
{
    if($key==='gross')return ' AND p.gross_cents IS NULL';
    if($key==='net')return ' AND p.net_cents IS NULL';
    $document="NOT EXISTS (SELECT 1 FROM documents md WHERE md.policy_id=p.id AND md.office_id=p.office_id)";
    if($key==='documents'){
        if(!isPortal()&&!can('files.view'))throw new \DomainException('Δεν έχεις πρόσβαση στα στοιχεία εγγράφων.');
        return ' AND '.$document;
    }
    if($key==='any')return ' AND (p.gross_cents IS NULL OR p.net_cents IS NULL'.((isPortal()||can('files.view'))?' OR '.$document:'').')';
    return '';
}

function uiPolicySortableHeader(string $label,string $ascending,string $descending): string
{
    $page=(string)($_GET['page']??'policies');$selected=(string)($_GET['sort']??'expiry');$state=[];
    foreach(['q','size','period','branch','insurer','missing','show_past','hide_before','hide_ytd','hide_month','hide_quarter'] as $key)if(isset($_GET[$key])&&is_scalar($_GET[$key]))$state[$key]=(string)$_GET[$key];
    $direction=$selected===$ascending?'ascending':($selected===$descending?'descending':'none');
    $toggle=$selected===$ascending?$descending:$ascending;
    $icon=uiPolicySortIcon($direction==='descending'?'descending':'ascending');
    return '<th data-column-label="'.e($label).'" aria-sort="'.$direction.'"><a class="policy-sort-toggle" href="'.e(url($page,$state+['sort'=>$toggle])).'" aria-label="'.e($label.' · '.($toggle===$ascending?'Αύξουσα ταξινόμηση':'Φθίνουσα ταξινόμηση')).'">'.e($label).$icon.'</a></th>';
}
function uiPolicySortIcon(string $direction): string
{
    $paths=$direction==='ascending'?'<path d="M4 20V4m-3 3 3-3 3 3M11 5h3M11 12h6M11 19h10"/>':'<path d="M4 4v16m-3-3 3 3 3-3M11 5h10M11 12h6M11 19h3"/>';
    return '<svg class="policy-sort-icon" data-direction="'.$direction.'" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>';
}
function uiPolicyHistoryCutoff(?string $reference=null): string
{
    return substr($reference??today(),0,4).'-01-01';
}

function uiPolicyShowPast(?array $query=null): bool
{
    $query??=$_GET;
    if(array_key_exists('hide_before',$query))return $query['hide_before']!=='1';
    return ($query['show_past']??'')==='1'||($query['period']??'')==='past';
}
function uiPolicyHiddenPeriods(?array $query=null): array
{
    $query??=$_GET;
    return ['before'=>!uiPolicyShowPast($query),'ytd'=>($query['hide_ytd']??'')==='1','month'=>($query['hide_month']??'')==='1','quarter'=>($query['hide_quarter']??'')==='1'];
}
function uiPolicyMonthsAgo(string $date,int $months): string
{
    $day=new \DateTimeImmutable($date);
    $target=$day->modify('first day of this month')->modify('-'.$months.' months');
    return $target->setDate((int)$target->format('Y'),(int)$target->format('m'),min((int)$day->format('d'),(int)$target->format('t')))->format('Y-m-d');
}
function uiPolicyHiddenRanges(?string $reference=null): array
{
    $date=$reference??today();
    return ['ytd'=>[uiPolicyHistoryCutoff($date),$date],'month'=>[uiPolicyMonthsAgo($date,1),$date],'quarter'=>[uiPolicyMonthsAgo($date,3),$date]];
}
function uiPolicyVisibilityState(): array
{
    $hidden=uiPolicyHiddenPeriods();$state=['show_past'=>$hidden['before']?'':'1'];
    foreach($hidden as $key=>$checked)$state['hide_'.$key]=$checked?'1':'0';
    return $state;
}
function uiPolicyListTools(): string
{
    $hidden=uiPolicyHiddenPeriods();$year=substr(today(),0,4);
    $s='<div class="policy-list-tools"><details class="policy-hide-menu list-tool-menu"><summary>Απόκρυψη περιόδων <span class="hidden-period-count">('.count(array_filter($hidden)).')</span></summary><div class="policy-hide-options">';
    foreach(['before'=>'Πριν το '.$year,'ytd'=>$year.' έως σήμερα','month'=>'Τελευταίος μήνας','quarter'=>'Τελευταίο τρίμηνο'] as $key=>$label){
        $name='hide_'.$key;
        $s.='<input type="hidden" name="'.$name.'" value="0" form="policy-list-filter"><label class="tick"><input type="checkbox" name="'.$name.'" value="1" form="policy-list-filter"'.($hidden[$key]?' checked':'').'>'.e($label).'</label>';
    }
    return $s.'<small>Τα τσεκαρισμένα διαστήματα αποκρύπτονται βάσει λήξης. Οι επιλογές εφαρμόζονται συνδυαστικά.</small><noscript><button type="submit" form="policy-list-filter">Εφαρμογή</button></noscript></div></details></div>';
}
