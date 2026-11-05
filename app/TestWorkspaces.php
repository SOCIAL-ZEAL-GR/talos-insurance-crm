<?php
declare(strict_types=1);
namespace Talos;

/** The authenticated administrator stays the actor; the selected account supplies all access checks. */
function workspaceCanTest(array $actor): bool
{
    return $actor['kind']==='platform' && can('workspaces.view',$actor) && can('workspaces.test',$actor);
}
function workspaceIsDemoOffice(string $office): bool
{
    $demo=setting('workspace_demo','platform',[]);
    return ($demo['office_id']??null)===$office;
}
function workspaceDemoMode(): bool
{
    $ctx=$_SESSION['workspace_test']??[];
    return in_array(config()['environment'],['staging','development'],true)
        && !empty($ctx['office_id']) && workspaceIsDemoOffice($ctx['office_id']);
}
function workspaceOfficeAvailable(array $office): bool
{
    $today=(new \DateTimeImmutable('today',new \DateTimeZone(timezoneForScope($office['id']))))->format('Y-m-d');
    return $office['status']==='active' && (!$office['subscription_end'] ||
        addPeriod($office['subscription_end'],0) >= date('Y-m-d',strtotime($today.' -'.(int)platformPolicy('registration')['grace_days'].' days')));
}
function workspaceEffectiveUser(array $actor): array
{
    $ctx=$_SESSION['workspace_test']??null;
    if (!$ctx) return $actor;
    $target=one('SELECT u.*,r.all_access,r.permissions,r.office_id role_office,r.name role_name FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE u.id=?',[$ctx['user_id']??'']);
    $office=$target&&$target['office_id']?one('SELECT * FROM offices WHERE id=?',[$target['office_id']]):null;
    $valid=workspaceCanTest($actor) && ($ctx['actor_id']??null)===$actor['id'] &&
        time()-(int)($ctx['started_at']??0)<3600 && $target && $target['active'] &&
        (int)$target['session_version']===(int)($ctx['session_version']??0) &&
        ($ctx['office_id']??null)===$target['office_id'] && $office && workspaceOfficeAvailable($office);
    if ($valid) {
        $valid=($target['kind']==='office' && $target['role_office']===$target['office_id'] && !$target['customer_id']) ||
            ($target['kind']==='insured' && $target['customer_id'] && one('SELECT id FROM customers WHERE id=? AND office_id=?',[$target['customer_id'],$target['office_id']]));
    }
    if (!$valid) {
        unset($_SESSION['workspace_test']);
        $_SESSION['csrf']=bin2hex(random_bytes(32));
        flash('Η δοκιμή έληξε ή η πρόσβαση άλλαξε. Επιστρέψατε στην πλατφόρμα.');
        return $actor;
    }
    return $target;
}
function workspaceGuardAction(string $action): void
{
    if (empty($_SESSION['workspace_test'])) return;
    $allowed=['profile-save','acceptance-save','request-create','request-reply','payment-report','payment-create','payment-review','customer-save','policy-save','coverage-save','document-upload','document-share','note-save','product-save','needs-save','wf-task-save','wf-ticket-create','wf-ticket-message','wf-ticket-update','wf-document-add','wf-notice-read','wf-renewals-generate','wf-settings-save','wf-policy-presentation'];
    if (!workspaceDemoMode() || !in_array($action,$allowed,true)) {
        throw new \DomainException('Η ενέργεια δεν επιτρέπεται στη δοκιμαστική προβολή. Για αλλαγές χρησιμοποιήστε το demo ή επιστρέψτε στον κανονικό λογαριασμό.');
    }
}
function workspaceEvent(array $actor,string $action,array $ctx): void
{
    insert('audit_log',['office_id'=>$ctx['office_id']??null,'actor_id'=>$actor['id'],'action'=>$action,
        'entity_id'=>$ctx['user_id']??null,'details'=>json_encode(['effective_user_id'=>$ctx['user_id']??null,'kind'=>$ctx['kind']??null,'mode'=>isset($ctx['office_id'])&&workspaceIsDemoOffice($ctx['office_id'])?'demo':'read_only'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'created_at'=>now()]);
}
function workspaceAction(string $action): never
{
    $actor=authenticatedActor();
    if (!$actor || !workspaceCanTest($actor)) throw new \DomainException('Η δοκιμή περιβαλλόντων απαιτεί εξουσιοδοτημένο διαχειριστή πλατφόρμας.');
    if ($action==='workspace-stop') {
        $ctx=$_SESSION['workspace_test']??[];
        if ($ctx) workspaceEvent($actor,'workspace.test.stopped',$ctx);
        unset($_SESSION['workspace_test']);
        session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32));
        flash('Επιστρέψατε στον διαχειριστή πλατφόρμας.'); redirect('workspaces');
    }
    if (!empty($_SESSION['workspace_test'])) throw new \DomainException('Επιστρέψτε πρώτα στην πλατφόρμα για αλλαγή περιβάλλοντος.');
    if ($action==='workspace-demo-create') {
        workspaceCreateDemo($actor);
        flash('Το ανεξάρτητο demo είναι έτοιμο. Επιλέξτε «Demo πελάτης» για να ξεκινήσετε.'); redirect('workspaces');
    }
    $oid=required('office_id',32); $uid=required('user_id',32);
    $target=one('SELECT u.*,r.office_id role_office FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.office_id=?',[$uid,$oid]);
    $office=one('SELECT * FROM offices WHERE id=?',[$oid]);
    if (!$target || !$target['active'] || !$office || !workspaceOfficeAvailable($office) ||
        !in_array($target['kind'],['office','insured'],true) ||
        ($target['kind']==='office' && ($target['role_office']!==$oid || $target['customer_id'])) ||
        ($target['kind']==='insured' && (!$target['customer_id'] || !one('SELECT id FROM customers WHERE id=? AND office_id=?',[$target['customer_id'],$oid])))) {
        throw new \DomainException('Ο λογαριασμός δεν είναι διαθέσιμος σε αυτό το γραφείο.');
    }
    $ctx=['actor_id'=>$actor['id'],'user_id'=>$uid,'office_id'=>$oid,'kind'=>$target['kind'],'session_version'=>(int)$target['session_version'],'started_at'=>time()];
    workspaceEvent($actor,'workspace.test.started',$ctx);
    session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); $_SESSION['workspace_test']=$ctx;
    // Re-read through the ordinary authorization path before choosing an allowed landing page.
    $effective=user();
    foreach (nav() as $page) if ($effective['kind']==='insured' || can($page.'.view')) redirect($page);
    unset($_SESSION['workspace_test']); throw new \DomainException('Ο λογαριασμός δεν έχει διαθέσιμη σελίδα.');
}
function workspaceTestBanner(): string
{
    if (empty($_SESSION['workspace_test'])) {
        return isPlatform()&&workspaceCanTest(user()) ? '<div class="workspace-test-entry">'.linkTo('Δοκιμή πλατφόρμας · γραφείου · πελάτη →','workspaces').'</div>':'';
    }
    $u=user(); $demo=workspaceDemoMode();
    return '<aside class="workspace-test-banner" aria-label="Ενεργή δοκιμή περιβάλλοντος"><div><strong>'.($demo?'DEMO · ':'Προβολή μόνο · ').e($u['kind']==='insured'?'Πελάτης':'Γραφείο').'</strong><span>'.e($u['name']).' · '.($demo?'Οι δοκιμές αποθηκεύονται αποκλειστικά στο demo.':'Οι αλλαγές έχουν αποκλειστεί σε αυτόν τον λογαριασμό.').'</span></div>'.form('workspace-stop','','','Επιστροφή στην πλατφόρμα').'</aside>';
}
function workspaceStartForm(string $office,string $uid,string $label): string
{
    return form('workspace-start','<input type="hidden" name="office_id" value="'.e($office).'"><input type="hidden" name="user_id" value="'.e($uid).'">','',$label);
}
function workspaceTestsView(): string
{
    if (!isPlatform() || !workspaceCanTest(user())) throw new \DomainException('Δεν έχετε δικαίωμα δοκιμής περιβαλλόντων.');
    $demo=setting('workspace_demo','platform',[]);
    $s='<div class="portal-intro"><h2>Ένας λογαριασμός, τρία περιβάλλοντα</h2><p>Επιλέξτε το πραγματικό επίπεδο δικαιωμάτων που θέλετε να ελέγξετε. Η δοκιμή δεν αλλάζει κωδικούς ούτε στέλνει προσκλήσεις. Κάθε είσοδος και ενέργεια καταγράφεται με εσάς ως διαχειριστή.</p></div>';
    if (in_array(config()['environment'],['staging','development'],true)) {
        if (!empty($demo['office_id']) && one('SELECT id FROM offices WHERE id=?',[$demo['office_id']])) {
            $s.=box('Ξεκινήστε από το demo','<p>Συνθετικός πελάτης, τρία συμβόλαια, καλύψεις, κοινοποιημένο PDF, πληρωμές και αίτημα. Δεν περιέχει πραγματικά στοιχεία.</p><div class="workspace-test-actions">'.workspaceStartForm($demo['office_id'],$demo['insured_id'],'Demo πελάτης').workspaceStartForm($demo['office_id'],$demo['office_user_id'],'Demo γραφείο').'</div><p class="muted">Αλλάξτε από πελάτη σε γραφείο μέσω της επιστροφής στην πλατφόρμα, για να απαντήσετε σε αίτημα ή να επιβεβαιώσετε δήλωση πληρωμής. Το demo διατηρεί τις αλλαγές σας· δεν επαναφέρεται σε κάθε είσοδο.</p>');
        } else $s.=box('Δημιουργία ανεξάρτητου demo','<p>Θα δημιουργηθεί ξεχωριστό γραφείο «TALOS DEMO», με πελάτη και ενδεικτικά δεδομένα για δοκιμές. Δεν απαιτείται email ή νέος κωδικός.</p>'.form('workspace-demo-create','','','Δημιουργία demo γραφείου & πελάτη'));
    } else $s.=box('Δοκιμές με αποθήκευση','<p>Το demo με αποθήκευση είναι διαθέσιμο στο staging. Στην παραγωγή οι δοκιμαστικές προβολές είναι μόνο για ανάγνωση.</p>');
    $offices=array_column(rows("SELECT id,name FROM offices WHERE status='active' ORDER BY name LIMIT 500"),'name','id');
    $oid=is_string($_GET['office']??null)?$_GET['office']:'';
    $search=mb_substr(is_string($_GET['q']??null)?$_GET['q']:'',0,100);
    $s.=box('Έλεγχος υπάρχοντος λογαριασμού','<p>Εμφανίζονται μόνο ήδη ενεργοποιημένοι χρήστες. Η προβολή πραγματικού λογαριασμού είναι μόνο για ανάγνωση και χρησιμοποιεί τα δικά του δικαιώματα και φακέλους.</p><form method="get" class="workspace-test-filter"><input type="hidden" name="page" value="workspaces">'.select('office','Γραφείο',[''=>'Επιλέξτε γραφείο']+$offices,$oid).field('q','Όνομα / email',$search).'<button class="tl-button tl-primary">Εμφάνιση χρηστών</button></form>');
    if ($oid && isset($offices[$oid])) {
        $accounts=rows("SELECT u.id,u.name,u.email,u.kind,r.name role_name FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE u.office_id=? AND u.active=1 AND u.kind IN ('office','insured') AND (u.name LIKE ? OR u.email LIKE ?) ORDER BY u.kind,u.name,u.id LIMIT 101",[$oid,'%'.$search.'%','%'.$search.'%']);
        $data=[];
        foreach (array_slice($accounts,0,100) as $u) $data[]=[e($u['name']),e($u['email']),e($u['kind']==='insured'?'Πελάτης':($u['role_name']??'Χωρίς ρόλο')),workspaceStartForm($oid,$u['id'],'Προβολή ως '.($u['kind']==='insured'?'πελάτης':'γραφείο'))];
        $s.=table(['Χρήστης','Email','Επίπεδο','Δοκιμή'],$data);
        if(count($accounts)>100)$s.='<p>Υπάρχουν περισσότεροι χρήστες. Περιορίστε την αναζήτηση με όνομα ή email.</p>';
    }
    return $s;
}

/** Idempotent, staging-only seed; never reused inside a real office. */
function workspaceCreateDemo(array $actor): array
{
    if (!workspaceCanTest($actor) || !in_array(config()['environment'],['staging','development'],true)) throw new \DomainException('Το demo δημιουργείται μόνο από διαχειριστή στο staging.');
    $lock='talos-demo-'.substr(hash('sha256',config()['installation_id']),0,32);
    if ((int)q('SELECT GET_LOCK(?,5)',[$lock])->fetchColumn()!==1) throw new \DomainException('Η δημιουργία demo εκτελείται ήδη. Δοκιμάστε ξανά.');
    $written=[];
    try {
        return transaction(function () use ($actor,&$written) {
            $old=setting('workspace_demo','platform',[]);
            if (!empty($old['office_id'])) {
                if (!one('SELECT id FROM offices WHERE id=?',[$old['office_id']])) throw new \DomainException('Η υπάρχουσα δομή demo χρειάζεται έλεγχο. Δεν δημιουργήθηκε δεύτερο γραφείο.');
                return $old;
            }
            $o=uid();$r=uid();$staff=uid();$c=uid();$insured=uid();$t=now();$suffix=substr($o,0,12);
            insert('offices',['id'=>$o,'name'=>'TALOS DEMO · Δοκιμαστικό γραφείο','email'=>'office-'.$suffix.'@talos.invalid','created_at'=>$t]);
            insert('roles',['id'=>$r,'office_id'=>$o,'name'=>'Διαχειριστής demo','all_access'=>1,'permissions'=>'[]','created_at'=>$t]);
            insert('customers',['id'=>$c,'office_id'=>$o,'external_id'=>'DEMO-001','name'=>'Άλεξ Δοκιμαστικός','email'=>'client-'.$suffix.'@talos.invalid','city'=>'Δοκιμαστική πόλη','address'=>'Διεύθυνση δοκιμής — χωρίς πραγματικά στοιχεία','registered_on'=>today(),'created_at'=>$t,'updated_at'=>$t]);
            foreach ([[$staff,'office',null,$r,'Διαχειριστής demo'],[$insured,'insured',$c,null,'Άλεξ Δοκιμαστικός']] as [$id,$kind,$cid,$rid,$name]) {
                insert('users',['id'=>$id,'office_id'=>$o,'customer_id'=>$cid,'role_id'=>$rid,'name'=>$name,'email'=>$kind.'-'.$suffix.'@talos.invalid','kind'=>$kind,'active'=>1,'created_at'=>$t]);
            }
            setSetting('crm_capabilities',['customer_create'=>true,'policy_create'=>true,'source_edit'=>false],$o);
            $pids=[];
            foreach ([['DEMO-AUTO-001','Αυτοκίνητο',-350,15,24000,'active'],['DEMO-HOME-002','Κατοικία',-200,165,18000,'active'],['DEMO-OLD-003','Αυτοκίνητο',-730,-365,21000,'review']] as [$number,$branch,$start,$end,$gross,$management]) {
                $p=uid();$pids[]=$p;
                insert('policies',['id'=>$p,'office_id'=>$o,'customer_id'=>$c,'number'=>$number,'title'=>$branch.' demo','description'=>'Συνθετικό παράδειγμα. Δεν αποτελεί πραγματικό ασφαλιστήριο.','insurer'=>'Ασφαλιστική DEMO','branch'=>$branch,'starts_on'=>date('Y-m-d',strtotime($start.' days')),'expires_on'=>date('Y-m-d',strtotime($end.' days')),'gross_cents'=>$gross,'management'=>$management,'created_at'=>$t,'updated_at'=>$t]);
                insert('coverages',['id'=>uid(),'policy_id'=>$p,'label'=>$branch==='Κατοικία'?'Πυρκαγιά · demo':'Αστική ευθύνη · demo','sum_cents'=>10000000,'deductible'=>'Μόνο δοκιμαστικά δεδομένα','terms'=>'Ενδεικτική κάλυψη για δοκιμή εμφάνισης. Δεν παρέχει ασφαλιστική κάλυψη.']);
            }
            insert('payments',['id'=>uid(),'office_id'=>$o,'customer_id'=>$c,'policy_id'=>$pids[0],'amount_cents'=>24000,'due_on'=>date('Y-m-d',strtotime('+15 days')),'created_at'=>$t]);
            $paid=uid();insert('payments',['id'=>$paid,'office_id'=>$o,'customer_id'=>$c,'policy_id'=>$pids[1],'amount_cents'=>18000,'received_cents'=>18000,'due_on'=>date('Y-m-d',strtotime('-10 days')),'received_on'=>date('Y-m-d',strtotime('-8 days')),'status'=>'paid','reference'=>'DEMO-PAID','reviewed_by'=>$staff,'created_at'=>$t]);
            insert('payment_entries',['id'=>uid(),'office_id'=>$o,'payment_id'=>$paid,'amount_cents'=>18000,'received_on'=>date('Y-m-d',strtotime('-8 days')),'reference'=>'DEMO-PAID','confirmed_by'=>$staff,'created_at'=>$t]);
            insert('requests',['id'=>uid(),'office_id'=>$o,'customer_id'=>$c,'topic'=>'Καλώς ήρθατε στο demo','body'=>'Πού μπορώ να δω τα έγγραφα του συμβολαίου μου;','reply'=>'Ανοίξτε τον Φάκελό μου ή την καρτέλα του συμβολαίου.','status'=>'answered','created_at'=>$t,'updated_at'=>$t]);
            ensureFolders($o);
            foreach ([['talos-demo-policy.txt',true,'DEMO POLICY - SYNTHETIC DATA ONLY'],['internal-demo-note.txt',false,'INTERNAL - NOT SHARED WITH CLIENT']] as [$name,$shared,$content]) {
                $d=uid();$stored=$d.'.pdf';$pdf=workspaceDemoPdf($content);$path=storage('offices/'.$o.'/documents/'.$stored);
                if (file_put_contents($path,$pdf,LOCK_EX)===false) throw new \RuntimeException('Η δημιουργία demo αρχείου απέτυχε.');
                $written[]=$path;chmod($path,0600);
                insert('documents',['id'=>$d,'office_id'=>$o,'customer_id'=>$c,'policy_id'=>$pids[0],'name'=>str_replace('.txt','.pdf',$name),'stored_name'=>$stored,'mime'=>'application/pdf','bytes'=>strlen($pdf),'shared'=>(int)$shared,'category'=>'document','uploaded_by'=>$staff,'created_at'=>$t]);
            }
            setSetting('identity',['name'=>'TALOS DEMO','support_email'=>'support@talos.invalid','terms_version'=>'demo-1','terms'=>'Αυτή είναι δοκιμαστική ενημέρωση γραφείου. Όλα τα στοιχεία είναι συνθετικά. Η επιβεβαίωση αφορά αποκλειστικά τη δοκιμή της εφαρμογής.'],$o);
            setSetting('mail_config',['transport'=>'disabled','inherit'=>false],$o);
            setSetting('entitlements',['features'=>array_keys(officeCatalog())],$o);
            setSetting('payment_accounts',['banks'=>[],'instructions'=>'Demo: δεν πραγματοποιείται πραγματική πληρωμή. Χρησιμοποιήστε ένα δοκιμαστικό PDF ως αποδεικτικό.'],$o);
            $demo=['office_id'=>$o,'office_user_id'=>$staff,'customer_id'=>$c,'insured_id'=>$insured,'created_at'=>$t];
            setSetting('workspace_demo',$demo,'platform');workspaceEvent($actor,'workspace.demo.created',['office_id'=>$o,'user_id'=>$insured,'kind'=>'insured']);return $demo;
        });
    } catch (\Throwable $e) { foreach($written as $p) if(is_file($p))unlink($p);throw $e;
    } finally { q('SELECT RELEASE_LOCK(?)',[$lock]); }
}
function workspaceDemoPdf(string $text): string
{
    $stream='BT /F1 14 Tf 40 760 Td ('.$text.') Tj ET';
    $objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>','<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>','<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>','<< /Length '.strlen($stream).' >>' . "\nstream\n".$stream."\nendstream"];
    $pdf="%PDF-1.4\n";$offsets=[0];foreach($objects as $i=>$body){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$body."\nendobj\n";}
    $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";foreach(array_slice($offsets,1) as $offset)$pdf.=sprintf('%010d 00000 n ',$offset)."\n";
    return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
}
