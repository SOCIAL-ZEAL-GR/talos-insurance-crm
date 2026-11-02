<?php
declare(strict_types=1);
namespace Talos;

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
    if ($page !== 'renewals') {
        if ($period === 'current') { $where .= " AND p.starts_on<=? AND p.expires_on>=? AND p.management<>?"; $params=[...$params,today(),today(),'cancelled']; }
        elseif ($period === 'future') { $where .= " AND p.starts_on>? AND p.management<>?"; $params=[...$params,today(),'cancelled']; }
        elseif ($period === 'past') { $where .= " AND p.expires_on<? AND p.management<>?"; $params=[...$params,today(),'cancelled']; }
        elseif ($period === 'due') { $where .= " AND p.expires_on BETWEEN ? AND ? AND p.management<>?"; $params=[...$params,today(),date('Y-m-d',strtotime('+30 days')),'cancelled']; }
    }
    if ($search !== "") {
        $where .= " AND (p.title LIKE ? OR p.number LIKE ? OR c.name LIKE ?)";
        $params = [...$params, ...array_fill(0, 3, "%" . $search . "%")];
    }
    foreach (
        ["branch" => "Κλάδος", "insurer" => "Ασφαλιστική"]
        as $key => $label
    ) {
        $value = mb_substr((string) ($query[$key] ?? ""), 0, 150);
        if ($value !== "") {
            $where .= " AND p." . $key . "=?";
            $params[] = $value;
        }
    }
    $order =
        [
            "expiry" => "p.expires_on ASC,p.id ASC",
            "expiry_desc" => "p.expires_on DESC,p.id ASC",
            "gross_desc" => "p.gross_cents DESC,p.id ASC",
            "name" => "c.name ASC,p.expires_on ASC,p.id ASC",
            "name_desc" => "c.name DESC,p.expires_on ASC,p.id ASC",
            "created" => "p.created_at DESC,p.id ASC",
            "id" => "p.number ASC,p.id ASC",
        ][$sort] ?? "p.expires_on ASC";
    return [$where,$params,$order];
}

function uiPolicyBranchKind(?string $branch): string
{
    $name=assistantClean($branch??'');
    foreach([
        'car'=>'αυτοκιν|aytokin|autokin|motor|οχημ',
        'flame'=>'πυρο|πυρκα',
        'house'=>'κατοικ|οικια|σπιτι|περιουσ',
        'heart-pulse'=>'υγει|νοσοκομ|health',
        'heart-handshake'=>'ζωη|ζωσ|life|συνταξ',
        'sailboat'=>'σκαφ|πλοι|boat',
        'truck'=>'μεταφορ|φορτι',
        'plane'=>'ταξιδ|travel',
        'store'=>'επιχειρ|επαγγελ',
    ] as $icon=>$pattern)if(preg_match('/'.$pattern.'/u',$name))return $icon;
    return 'shield';
}
function uiPolicyBranch(?string $branch): string
{
    return '<span class="policy-branch branch-'.uiPolicyBranchKind($branch).'">'.uiIcon(uiPolicyBranchKind($branch)).'<span>'.e($branch?:'Μη καταγεγραμμένος κλάδος').'</span></span>';
}
function uiPolicyInsurer(?string $insurer): string
{
    if(preg_match('/^\s*\*/u',$insurer??''))return '<span class="insurer-source-name" title="Ο αστερίσκος υπάρχει στην αποθηκευμένη ονομασία. Η σημασία του στην πηγή δεν έχει επιβεβαιωθεί.">'.e($insurer).'</span>';
    return e($insurer??'');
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
    [$where,$args,$order]=uiPolicyQuery('policies',$scope==='all'?'':$search,$scope==='all'?'expiry':$sort,$scope==='all'?[]:$_GET);
    $limit='';
    if($scope==='page'){
        $total=(int)q('SELECT COUNT(*) FROM policies p JOIN customers c ON c.id=p.customer_id WHERE '.$where,$args)->fetchColumn();
        $number=uiPageNumber($total,$size,$number);$limit=' LIMIT '.$size.' OFFSET '.(($number-1)*$size);
    }
    $rs=q('SELECT p.*,c.name customer_name,c.external_id customer_code FROM policies p JOIN customers c ON c.id=p.customer_id WHERE '.$where.' ORDER BY '.$order.$limit,$args);
    header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="talos-policies-'.$scope.'-'.today().'.csv"');header('Cache-Control: private, no-store');
    $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['Αριθμός συμβολαίου','Τίτλος','ID πελάτη','Πελάτης','Ασφαλιστική','Κλάδος','Έναρξη','Λήξη','Μικτά ασφάλιστρα','Καθαρά ασφάλιστρα','Διαχείριση'],',','"','');$count=0;
    while($p=$rs->fetch(\PDO::FETCH_ASSOC)){
        $cells=[$p['number'],$p['title'],uiCustomerCode($p['customer_code']),$p['customer_name'],$p['insurer'],$p['branch'],$p['starts_on'],$p['expires_on'],$p['gross_cents']===null?'':str_replace(['.',','],['','.'],amount((int)$p['gross_cents'])),$p['net_cents']===null?'':str_replace(['.',','],['','.'],amount((int)$p['net_cents'])),$p['management']];
        fputcsv($out,array_map(__NAMESPACE__.'\\uiCustomerCsvCell',$cells),',','"','');$count++;
    }
    fclose($out);audit('policies.exported',null,['scope'=>$scope,'count'=>$count]);exit;
}
