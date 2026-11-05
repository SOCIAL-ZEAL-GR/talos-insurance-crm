<?php
declare(strict_types=1);
namespace Talos;

function wfHidden(string $name,mixed $value): string {return '<input type="hidden" name="'.e($name).'" value="'.e($value).'">';}
function wfUserOptions(?string $cid=null): array
{
    $all=[''=>'Χωρίς ανάθεση'];
    foreach(rows("SELECT u.id,u.name,u.folders_all FROM users u WHERE u.office_id=? AND u.kind='office' AND u.active=1 ORDER BY u.name",[officeId()]) as $u){
        if($u['folders_all']||($cid&&one('SELECT user_id FROM user_customers WHERE user_id=? AND customer_id=?',[$u['id'],$cid])))$all[$u['id']]=$u['name'];
    }
    return $all;
}
function wfPolicyOptions(?string $cid): array
{
    if(!$cid)return [''=>'Χωρίς συμβόλαιο'];
    $result=[''=>'Χωρίς συμβόλαιο'];
    foreach(rows('SELECT id,number,expires_on FROM policies WHERE office_id=? AND customer_id=? ORDER BY expires_on DESC',[officeId(),$cid]) as $p)$result[$p['id']]=$p['number'].' | '.uiDate($p['expires_on']);
    return $result;
}
function wfEntityLinks(array $r): string
{
    $s='';if($r['customer_id']){
        $c=one('SELECT name FROM customers WHERE id=? AND office_id=?',[$r['customer_id'],officeId()]);
        $s.=isPortal()||!can('customers.view')?e($c['name']??''):linkTo($c['name']??'Πελάτης','customer',['id'=>$r['customer_id']]);
    }else $s.=e($r['contact_name']??'Ενδιαφερόμενος');
    if($r['policy_id']){$p=one('SELECT number FROM policies WHERE id=? AND office_id=?',[$r['policy_id'],officeId()]);$s.=' · '.(isPortal()||can('policies.view')?linkTo($p['number']??'Συμβόλαιο','policy',['id'=>$r['policy_id']]):e($p['number']??''));}
    return $s;
}
function wfFileForm(array $r,string $type): string
{
    if(!$r['customer_id']||!enabled('files'))return '';
    $s='';$mayUpload=isPortal()||can('files.upload');
    if($mayUpload)$s.=form('wf-document-add',wfHidden('record_type',$type).field('file','PDF, JPG ή PNG έως 10 MB','','file',true).select('document_category','Τύπος εγγράφου',['document'=>'Έγγραφο','renewal'=>'Ανανεωτήριο','payment'=>'Αποδεικτικό πληρωμής','claim'=>'Δικαιολογητικό ζημιάς']).(!isPortal()&&can('files.share')?check('share_document','Κοινοποίηση στον πελάτη'):''),$r['id'],'Ανέβασμα και σύνδεση',true);
    if(!isPortal()&&can('files.view')){
        $opts=[];foreach(rows('SELECT id,name FROM documents WHERE office_id=? AND customer_id=? ORDER BY created_at DESC',[officeId(),$r['customer_id']]) as $d)$opts[$d['id']]=$d['name'];
        if($opts)$s.=form('wf-document-add',wfHidden('record_type',$type).select('document_id','Υπάρχον έγγραφο φακέλου',$opts),$r['id'],'Σύνδεση υπάρχοντος εγγράφου');
    }
    return $s;
}
function wfFiles(array $r,string $type): string
{
    if(!enabled('files')||(!isPortal()&&!can('files.view')))return '';
    $col=$type==='tasks'?'task_id':'ticket_id';
    $docs=rows('SELECT DISTINCT d.* FROM documents d JOIN wf_documents l ON l.document_id=d.id AND l.office_id=d.office_id WHERE l.office_id=? AND l.'.$col.'=?'.(isPortal()?' AND d.shared=1 AND d.customer_id=?':''),isPortal()?[officeId(),$r['id'],user()['customer_id']]:[officeId(),$r['id']]);
    return box('Συνδεδεμένα έγγραφα',filesTable($docs).wfFileForm($r,$type));
}
function wfHistory(string $type,string $id): string
{
    $data=[];foreach(rows('SELECT e.*,u.name actor_name FROM wf_events e LEFT JOIN users u ON u.id=e.actor_id WHERE e.office_id=? AND e.entity_type=? AND e.entity_id=?'.(isPortal()?' AND e.internal=0':'').' ORDER BY e.created_at DESC,e.id DESC LIMIT 100',[officeId(),$type,$id]) as $r)$data[]=[e(uiDateTime($r['created_at'])),e($r['actor_name']?:'Σύστημα'),e($r['description'])];
    return table(['Χρόνος','Χρήστης','Ενέργεια'],$data);
}
function wfTaskForm(array $r=[]): string
{
    $new=empty($r['id']);$cid=$r['customer_id']??(is_string($_GET['customer_id']??null)?$_GET['customer_id']:null);
    $pid=$r['policy_id']??(is_string($_GET['policy_id']??null)?$_GET['policy_id']:null);
    $tid=$r['ticket_id']??(is_string($_GET['ticket_id']??null)?$_GET['ticket_id']:null);
    if($tid&&$new){$ticket=wfRecord('tickets',$tid);$cid=$ticket['customer_id'];$pid=$ticket['policy_id'];}
    if($cid)customerAccess($cid);
    if($new&&!$cid&&!$tid&&!isset($_GET['context'])){
        return '<form method="get">'.wfHidden('page','tasks').wfHidden('new','1').wfHidden('context','1').select('customer_id','Επιλέξτε φάκελο',[''=>'Χωρίς πελάτη']+customerOptions()).select('kind','Τύπος εργασίας',wfKinds(),$_GET['kind']??'general').'<button class="tl-button tl-primary">Συνέχεια</button></form>';
    }
    $s=wfHidden('version',$r['version']??'');
    if($new){
        if($cid)$s.=wfHidden('customer_id',$cid);else $s.=select('customer_id','Πελάτης',[''=>'Χωρίς πελάτη']+customerOptions());
        $s.=select('policy_id','Συμβόλαιο',wfPolicyOptions($cid),$pid??'').wfHidden('ticket_id',$tid??'').select('kind','Τύπος',wfKinds(),$_GET['kind']??'general');
    }else $s.='<p>'.wfEntityLinks($r).' · '.e(wfKinds()[$r['kind']]??$r['kind']).'</p>';
    $s.=field('title','Τίτλος',$r['title']??'','text',true).field('body','Περιγραφή',$r['body']??'','textarea').'<div class="tl-grid">'.select('status','Κατάσταση',wfTaskStates(),$r['status']??'pending').select('priority','Προτεραιότητα',wfPriority(),$r['priority']??'normal').field('due_on','Προθεσμία',$r['due_on']??today(),'date',true).field('remind_on','Υπενθύμιση',$r['remind_on']??'','date').'</div>';
    if(can('tasks.assign'))$s.=select('assignee_id','Υπεύθυνος',wfUserOptions($cid),$r['assignee_id']??'');
    $s.=field('next_action','Επόμενη ενέργεια',$r['next_action']??'').field('wait_reason','Αιτία αναμονής',$r['wait_reason']??'').field('review_on','Επανέλεγχος αναμονής',$r['review_on']??'','date');
    if(($r['kind']??($_GET['kind']??''))==='renewal'){
        $s.=select('renewal_stage','Πορεία ανανέωσης',wfStages(),$r['renewal_stage']??'contact').select('renewed_policy_id','Επιβεβαιωμένο νέο συμβόλαιο',wfPolicyOptions($cid),$r['renewed_policy_id']??'');
        if(!empty($r['cycle_expires_on']))$s.='<p>Λήξη κύκλου εργασίας: '.e(uiDate($r['cycle_expires_on'])).'. Η ασφαλιστική ισχύς δεν αλλάζει από την εργασία.</p>';
    }
    if(($r['kind']??($_GET['kind']??''))==='payment'||$new){
        $opts=[''=>'Χωρίς σύνδεση'];if($cid)foreach(rows('SELECT id,amount_cents,status,due_on FROM payments WHERE office_id=? AND customer_id=?',[officeId(),$cid]) as $pay)$opts[$pay['id']]=uiDate($pay['due_on']).' · '.money((int)$pay['amount_cents']).' · '.$pay['status'];
        $s.=select('payment_id','Αίτημα πληρωμής (για έλεγχο εξόφλησης)',$opts,$r['payment_id']??'');
    }
    $s.=field('outcome','Αποτέλεσμα / αιτία ολοκλήρωσης',$r['outcome']??'','textarea');
    $s.='<details><summary>Επόμενη εργασία μετά την ολοκλήρωση</summary>'.field('next_title','Τίτλος επόμενης εργασίας',$r['next_title']??'').field('next_due_on','Προθεσμία επόμενης εργασίας',$r['next_due_on']??'','date').'</details>';
    $s.=check('customer_visible','Ορατή ως ζητούμενη ενέργεια στον πελάτη',(bool)($r['customer_visible']??false));
    return form('wf-task-save',$s,$r['id']??'');
}
function wfTaskTable(array $rs,bool $portal=false): string
{
    $data=[];foreach($rs as $r){
        $name=$r['assignee_id']?one('SELECT name FROM users WHERE office_id=? AND id=?',[officeId(),$r['assignee_id']]):null;
        $data[]=[linkTo($r['title'],'tasks',['id'=>$r['id']]),wfEntityLinks($r),badge(wfTaskStates()[$r['status']]??$r['status']),e(uiDate($r['due_on'])),e($portal?'':($name['name']??'Χωρίς ανάθεση'))];
    }
    return table(['Εργασία','Φάκελος','Κατάσταση','Προθεσμία','Υπεύθυνος'],$data);
}
function wfTasksView(): string
{
    wfNeed('tasks.view');$id=is_string($_GET['id']??null)?$_GET['id']:'';
    if($id){
        $r=wfRecord('tasks',$id);$s='<p>'.linkTo('← Όλες οι εργασίες','tasks').'</p>';
        if(!isPortal()&&can('tasks.edit'))$s.=box('Εργασία',wfTaskForm($r));
        else $s.=box($r['title'],'<p>'.wfEntityLinks($r).'</p>'.uiDetails(['Κατάσταση'=>wfTaskStates()[$r['status']],'Προθεσμία'=>uiDate($r['due_on'])]).'<p>'.nl2br(e($r['body'])).'</p><p>'.e($r['next_action']).'</p>');
        if($r['ticket_id'])$s.='<p>'.linkTo('Σχετικό αίτημα','requests',['id'=>$r['ticket_id']]).'</p>';
        $s.=wfFiles($r,'tasks');if(!isPortal())$s.=box('Ιστορικό εργασίας',wfHistory('task',$id));return $s;
    }
    if(($_GET['tab']??'')==='settings'&&!isPortal())return wfSettingsView();
    [$where,$args]=wfScope();if(isPortal())$where.=' AND w.customer_visible=1';
    $bucket=is_string($_GET['bucket']??null)?$_GET['bucket']:'open';$status=is_string($_GET['status']??null)?$_GET['status']:'';
    if(isset(wfTaskStates()[$status])){$where.=' AND w.status=?';$args[]=$status;}
    else switch($bucket){
        case 'today':$where.=" AND w.status NOT IN ('done','cancelled') AND (w.due_on=? OR w.review_on=?)";$args[]=today();$args[]=today();break;
        case 'overdue':$where.=" AND w.status NOT IN ('done','cancelled') AND w.due_on<?";$args[]=today();break;
        case 'upcoming':$where.=" AND w.status NOT IN ('done','cancelled') AND w.due_on>?";$args[]=today();break;
        case 'waiting':$where.=" AND w.status='waiting'";break;
        case 'done':$where.=" AND w.status IN ('done','cancelled')";break;
        case 'all':break;
        default:$where.=" AND w.status NOT IN ('done','cancelled')";
    }
    if(($_GET['mine']??'')==='1'){$where.=' AND w.assignee_id=?';$args[]=user()['id'];}
    foreach(['customer_id','policy_id','ticket_id'] as $col)if(is_string($_GET[$col]??null)&&$_GET[$col]!==''){$where.=' AND w.'.$col.'=?';$args[]=$_GET[$col];}
    $search=mb_substr(trim(is_string($_GET['q']??null)?$_GET['q']:''),0,150);if($search!==''){$where.=' AND (w.title LIKE ? OR w.next_action LIKE ?)';$args[]='%'.$search.'%';$args[]='%'.$search.'%';}
    $size=in_array((int)($_GET['size']??20),[10,20,50,100],true)?(int)($_GET['size']??20):20;
    $total=(int)q('SELECT COUNT(*) FROM wf_tasks w WHERE '.$where,$args)->fetchColumn();$number=uiPageNumber($total,$size,max(1,(int)($_GET['p']??1)));
    $s='<form method="get" class="filters wf-filters">'.wfHidden('page','tasks').field('q','Αναζήτηση',$search).select('bucket','Προβολή',['open'=>'Ανοιχτές','today'=>'Σήμερα','upcoming'=>'Επόμενες','overdue'=>'Καθυστερημένες','waiting'=>'Σε αναμονή','done'=>'Ολοκληρωμένες','all'=>'Όλες'],$bucket).select('status','Κατάσταση',[''=>'Όλες']+wfTaskStates(),$status).select('size','Ανά σελίδα',[10=>10,20=>20,50=>50,100=>100],$size).(!isPortal()?check('mine','Μόνο δικές μου',($_GET['mine']??'')==='1'):'').'<button class="tl-button tl-primary">Εφαρμογή</button></form>';
    if(!isPortal()&&user()['folders_all'])$s.='<div class="workspace-quicklinks">'.(can('tasks.generate')?form('wf-renewals-generate','<p>Δημιουργία εργασιών στο επιλεγμένο χρονικό εύρος, χωρίς διπλές εγγραφές.</p>','','Δημιουργία εργασιών ανανέωσης'):'').(can('settings.view')?linkTo('Κανόνες και πρότυπα','tasks',['tab'=>'settings']):'').'</div>';
    $s.=wfTaskTable(rows('SELECT w.* FROM wf_tasks w WHERE '.$where.' ORDER BY w.due_on,w.created_at,w.id LIMIT '.$size.' OFFSET '.(($number-1)*$size),$args),isPortal());
    $state=['q'=>$search,'bucket'=>$bucket,'status'=>$status,'size'=>$size,'mine'=>$_GET['mine']??''];foreach(['customer_id','policy_id','ticket_id'] as $k)if(isset($_GET[$k])&&is_string($_GET[$k]))$state[$k]=$_GET[$k];
    $s.=uiPagination('tasks',$total,$size,$number,$state);
    if(!isPortal()&&can('tasks.create'))$s.='<details class="record-create"'.(isset($_GET['new'])?' open':'').'><summary>Νέα εργασία</summary>'.box('Νέα εργασία',wfTaskForm()).'</details>';
    return $s;
}
function wfTicketsView(): string
{
    wfNeed('requests.view');$id=is_string($_GET['id']??null)?$_GET['id']:'';
    if($id)return wfTicketDetail(wfRecord('tickets',$id));
    [$where,$args]=wfScope();$status=is_string($_GET['status']??null)?$_GET['status']:'';
    if(isset(wfTicketStates()[$status])){$where.=' AND w.status=?';$args[]=$status;}
    $search=mb_substr(trim(is_string($_GET['q']??null)?$_GET['q']:''),0,150);if($search!==''){$where.=' AND (w.topic LIKE ? OR CAST(w.number AS CHAR) LIKE ?)';$args[]='%'.$search.'%';$args[]='%'.$search.'%';}
    foreach(['customer_id','policy_id'] as $col)if(is_string($_GET[$col]??null)&&$_GET[$col]!==''){$where.=' AND w.'.$col.'=?';$args[]=$_GET[$col];}
    $size=in_array((int)($_GET['size']??20),[10,20,50,100],true)?(int)($_GET['size']??20):20;
    $total=(int)q('SELECT COUNT(*) FROM wf_tickets w WHERE '.$where,$args)->fetchColumn();$number=uiPageNumber($total,$size,max(1,(int)($_GET['p']??1)));
    $s='<p>Στα αιτήματα συγκεντρώνεται η επικοινωνία με το γραφείο.</p>'.(wfConfig(officeId())['email_notifications']?'':'<p>Η απάντηση καταγράφεται εδώ και δεν αποστέλλεται αυτόματα email.</p>').'<form method="get" class="filters wf-filters">'.wfHidden('page','requests').field('q','Θέμα ή αριθμός ticket',$search).select('status','Κατάσταση',[''=>'Όλες']+wfTicketStates(),$status).select('size','Ανά σελίδα',[10=>10,20=>20,50=>50,100=>100],$size).'<button class="tl-button tl-primary">Αναζήτηση</button></form>';$data=[];
    foreach(rows('SELECT w.* FROM wf_tickets w WHERE '.$where.' ORDER BY w.updated_at DESC,w.id DESC LIMIT '.$size.' OFFSET '.(($number-1)*$size),$args) as $r)$data[]=[linkTo('#'.$r['number'].' '.$r['topic'],'requests',['id'=>$r['id']]),wfEntityLinks($r),e(wfCategories()[$r['category']]??$r['category']),badge(wfTicketStates()[$r['status']]??$r['status']),e(uiDateTime($r['updated_at']))];
    $s.=table(['Αίτημα','Φάκελος','Κατηγορία','Κατάσταση','Τελευταία ενημέρωση'],$data).uiPagination('requests',$total,$size,$number,['q'=>$search,'status'=>$status,'size'=>$size]);
    if(isPortal()||can('requests.create'))$s.='<details class="record-create"'.(isset($_GET['new'])?' open':'').'><summary>Νέο αίτημα</summary>'.box('Νέο αίτημα',wfTicketCreateForm()).'</details>';
    return $s;
}
function wfTicketCreateForm(): string
{
    $cid=isPortal()?user()['customer_id']:(is_string($_GET['customer_id']??null)?$_GET['customer_id']:null);
    if($cid)customerAccess($cid);
    $s='';if(!isPortal()){
        $s.=select('customer_id','Πελάτης',[''=>'Νέος ενδιαφερόμενος (χωρίς καρτέλα)']+customerOptions(),$cid??'');
        $s.='<details><summary>Στοιχεία ενδιαφερόμενου χωρίς καρτέλα</summary>'.field('contact_name','Όνομα').field('contact_email','Email','','email').field('contact_phone','Τηλέφωνο').'</details>';
    }
    $s.=select('policy_id','Σχετικό συμβόλαιο',wfPolicyOptions($cid),$_GET['policy_id']??'').field('topic','Θέμα','','text',true).select('category','Κατηγορία',wfCategories(),$_GET['category']??'general').field('body','Μήνυμα','','textarea',true);
    if(!isPortal()){
        $s.=select('priority','Προτεραιότητα',wfPriority(),'normal');if(can('requests.manage'))$s.=select('assignee_id','Υπεύθυνος',wfUserOptions($cid));
        if(can('tasks.create'))$s.=check('create_task','Δημιουργία αρχικής εργασίας από το πρότυπο');
    }
    if($cid&&(isPortal()||can('files.upload'))&&enabled('files'))$s.=field('file','Προαιρετικό συνημμένο PDF/JPG/PNG','','file').select('document_category','Τύπος εγγράφου',['document'=>'Έγγραφο','renewal'=>'Ανανεωτήριο','payment'=>'Αποδεικτικό πληρωμής','claim'=>'Δικαιολογητικό ζημιάς']).(!isPortal()&&can('files.share')?check('share_document','Κοινοποίηση συνημμένου στον πελάτη'):'');
    return form('wf-ticket-create',$s,'','Υποβολή αιτήματος',true);
}
function wfTicketDetail(array $r): string
{
    $s='<p>'.linkTo('← Όλα τα αιτήματα','requests').'</p>'.box('#'.$r['number'].' '.$r['topic'],'<p>'.wfEntityLinks($r).'</p><p>'.badge(wfTicketStates()[$r['status']]).' · '.e(wfCategories()[$r['category']]).'</p>');
    if(!$r['customer_id']&&!isPortal())$s.=box('Στοιχεία ενδιαφερόμενου',uiDetails(['Όνομα'=>$r['contact_name'],'Email'=>$r['contact_email'],'Τηλέφωνο'=>$r['contact_phone']]));
    foreach(rows('SELECT m.*,u.name author_name FROM wf_messages m LEFT JOIN users u ON u.id=m.author_id WHERE m.office_id=? AND m.ticket_id=?'.(isPortal()?' AND m.internal=0':'').' ORDER BY m.created_at,m.id',[officeId(),$r['id']]) as $m){
        $s.=box(($m['internal']?'Εσωτερική σημείωση · ':'').($m['author_name']?:'Ιστορικό επικοινωνίας'),'<small>'.e(uiDateTime($m['created_at'])).'</small><p>'.nl2br(e($m['body'])).'</p>');
    }
    if(!in_array($r['status'],['done','cancelled'],true)&&(isPortal()||can('requests.reply'))){
        $body=field('body','Μήνυμα','','textarea',true).(!isPortal()?check('internal','Εσωτερική σημείωση (δεν εμφανίζεται στον πελάτη)'):'');
        if($r['customer_id']&&(isPortal()||can('files.upload'))&&enabled('files'))$body.=field('file','Προαιρετικό συνημμένο','','file').select('document_category','Τύπος εγγράφου',['document'=>'Έγγραφο','renewal'=>'Ανανεωτήριο','payment'=>'Αποδεικτικό πληρωμής','claim'=>'Δικαιολογητικό ζημιάς']).(!isPortal()&&can('files.share')?check('share_document','Κοινοποίηση συνημμένου'):'');
        $s.=box('Απάντηση',form('wf-ticket-message',$body,$r['id'],'Καταχώριση',true));
    }
    if(!isPortal()&&can('requests.manage')){
        $body=wfHidden('version',$r['version']).select('status','Κατάσταση',wfTicketStates(),$r['status']).select('priority','Προτεραιότητα',wfPriority(),$r['priority']).select('assignee_id','Υπεύθυνος',wfUserOptions($r['customer_id']),$r['assignee_id']??'').field('due_on','Επόμενη ανταπόκριση',$r['due_on']??'','date');
        if(!$r['customer_id'])$body.=select('customer_id','Σύνδεση με επιβεβαιωμένο πελάτη',[''=>'Χωρίς σύνδεση']+customerOptions());
        if($r['customer_id']&&!$r['policy_id'])$body.=select('policy_id','Σύνδεση με συμβόλαιο',wfPolicyOptions($r['customer_id']));
        $s.=box('Χειρισμός αιτήματος',form('wf-ticket-update',$body,$r['id']));
    }
    if(!isPortal()&&can('tasks.view')){
        [$w,$a]=wfScope();$tasks=rows('SELECT w.* FROM wf_tasks w WHERE '.$w.' AND w.ticket_id=? ORDER BY w.due_on',[...$a,$r['id']]);
        $s.=box('Σχετικές εργασίες',wfTaskTable($tasks).(can('tasks.create')?linkTo('Νέα εργασία για το αίτημα','tasks',['new'=>'1','ticket_id'=>$r['id']]):''));
    }
    return $s.wfFiles($r,'tickets').box('Ιστορικό αιτήματος',wfHistory('ticket',$r['id']));
}
function wfSettingsView(): string
{
    need('settings.view');if(!user()['folders_all'])throw new \DomainException('Απαιτείται πλήρης πρόσβαση γραφείου.');
    $c=wfConfig(officeId());$s='<p>'.linkTo('← Εργασίες','tasks').'</p><p>Οι αυτόματες εργασίες δημιουργούνται από τον προγραμματισμένο worker. Η πρώτη ενεργοποίηση γίνεται ρητά από το γραφείο.</p>';
    $fields=check('auto_ticket_tasks','Αυτόματη αρχική εργασία για προσφορά, τροχαίο και πυρκαγιά',(bool)$c['auto_ticket_tasks']).check('auto_renewals','Αυτόματη δημιουργία εργασιών ανανέωσης',(bool)$c['auto_renewals']).field('days_before','Ημέρες πριν από τη λήξη',$c['days_before'],'number',true).field('days_after','Πρόσφατες λήξεις: ημέρες μετά τη λήξη',$c['days_after'],'number',true).select('default_assignee','Προεπιλεγμένος υπεύθυνος',wfUserOptions(),$c['default_assignee']).check('email_notifications','Email ειδοποιήσεων μέσω της υπάρχουσας ουράς SMTP',(bool)$c['email_notifications']);
    $fields.=field('template_accident','Αρχική εργασία τροχαίου',$c['template_accident'],'text',true).field('template_fire','Αρχική εργασία πυρκαγιάς',$c['template_fire'],'text',true).field('template_quote','Αρχική εργασία προσφοράς',$c['template_quote'],'text',true).field('template_days','Προθεσμία αρχικής εργασίας (ημέρες)',$c['template_days'],'number',true);
    if(can('settings.edit'))$s.=box('Κανόνες και πρότυπα',form('wf-settings-save',$fields));
    else $s.=box('Κανόνες',uiDetails(['Αυτόματες ανανεώσεις'=>$c['auto_renewals']?'Ναι':'Όχι','Ημέρες πριν'=>$c['days_before'],'Ημέρες μετά'=>$c['days_after']]));
    $last=setting('workflow_last_generation',officeId(),[]);if($last)$s.=box('Τελευταία δημιουργία',uiDetails(['Χρόνος'=>uiDateTime($last['at']),'Νέες εργασίες'=>$last['created'],'Από'=>uiDate($last['from']),'Έως'=>uiDate($last['to'])]));
    return $s;
}
function wfAdminPanel(string $oid): string
{
    $c=wfCrm($oid);$cfg=wfConfig($oid);
    return box('CRM και λειτουργίες preview 23','<p>Η γέφυρα συνεχίζει να δημιουργεί και να ενημερώνει εγγραφές ακόμη και όταν η χειροκίνητη καταχώριση είναι κλειστή. Η επεξεργασία στοιχείων πηγής μπορεί να αντικατασταθεί από επόμενο συγχρονισμό.</p>'.form('wf-admin-save',check('customer_create','Χειροκίνητη δημιουργία πελάτη',(bool)$c['customer_create']).check('policy_create','Χειροκίνητη δημιουργία συμβολαίου',(bool)$c['policy_create']).check('source_edit','Επεξεργασία βασικών στοιχείων προέλευσης γέφυρας',(bool)$c['source_edit']).check('workflow_enabled','Εργασίες και tickets',(bool)$cfg['enabled']),$oid));
}
function wfNoticeView(): string
{
    if(!wfReady()||isPlatform()||!wfConfig(officeId())['enabled']||!enabled('requests'))return '';
    $s='';foreach(rows('SELECT * FROM wf_notifications WHERE office_id=? AND user_id=? AND read_at IS NULL ORDER BY created_at DESC LIMIT 8',[officeId(),user()['id']]) as $n){
        try{wfRecord($n['target_page']==='tasks'?'tasks':'tickets',$n['target_id']);}catch(\DomainException){continue;}
        if(!isPortal()&&!can($n['target_page']==='tasks'?'tasks.view':'requests.view'))continue;
        $s.='<article class="note"><p>'.linkTo($n['title'],$n['target_page'],['id'=>$n['target_id']]).' · '.e(uiDateTime($n['created_at'])).'</p>'.form('wf-notice-read','',$n['id'],'Διαβάστηκε').'</article>';
    }return $s?box('Ειδοποιήσεις',$s):'';
}
function wfDashboard(): string
{
    if(isPlatform()||!wfReady()||!wfConfig(officeId())['enabled']||!enabled('requests'))return '';
    $s=wfNoticeView();[$w,$a]=wfScope();
    if(isPortal()||can('requests.view')){
        $open=(int)q("SELECT COUNT(*) FROM wf_tickets w WHERE ".$w." AND w.status NOT IN ('done','cancelled')",$a)->fetchColumn();
        $s.='<div class="tl-metrics">'.metric('Ανοιχτά αιτήματα',$open,'requests').'</div>';
    }
    if(isPortal()||can('tasks.view')){
        $visible=isPortal()?' AND w.customer_visible=1':'';
        $ts=rows("SELECT w.* FROM wf_tasks w WHERE ".$w.$visible." AND w.status NOT IN ('done','cancelled') ORDER BY w.due_on,w.id LIMIT 8",$a);
        $s.=box(isPortal()?'Ενέργειες που χρειάζονται από εσάς':'Η ημέρα μου',wfTaskTable($ts,isPortal()).linkTo('Όλες οι εργασίες','tasks'));
    }
    return $s;
}
function wfStats(): string
{
    if(isPortal()||isPlatform()||!wfReady()||!enabled('requests')||!wfConfig(officeId())['enabled'])return '';
    [$w,$a]=wfScope();$s='';
    if(can('tasks.view')){
        $data=[];foreach(rows('SELECT w.kind,w.status,COUNT(*) total FROM wf_tasks w WHERE '.$w.' GROUP BY w.kind,w.status ORDER BY w.kind,w.status',$a) as $r)$data[]=[e(wfKinds()[$r['kind']]??$r['kind']),e(wfTaskStates()[$r['status']]??$r['status']),(int)$r['total']];
        $s.=box('Εργασίες ανά τύπο και κατάσταση',table(['Τύπος','Κατάσταση','Πλήθος'],$data));
        $data=[];foreach(rows("SELECT w.renewal_stage,COUNT(*) total FROM wf_tasks w WHERE ".$w." AND w.kind='renewal' GROUP BY w.renewal_stage",$a) as $r)$data[]=[e(wfStages()[$r['renewal_stage']]??'Προς χειρισμό'),(int)$r['total']];
        $s.=box('Πορεία ανανεώσεων',table(['Στάδιο','Πλήθος εργασιών'],$data));
        $data=[];foreach(rows("SELECT u.name,COUNT(*) total,SUM(w.due_on<CURDATE()) overdue FROM wf_tasks w LEFT JOIN users u ON u.id=w.assignee_id AND u.office_id=w.office_id WHERE ".$w." AND w.status NOT IN ('done','cancelled') GROUP BY w.assignee_id,u.name",$a) as $r)$data[]=[e($r['name']?:'Χωρίς ανάθεση'),(int)$r['total'],(int)$r['overdue']];
        $s.=box('Φόρτος ανά υπεύθυνο',table(['Υπεύθυνος','Ανοιχτές','Καθυστερημένες'],$data));
    }
    if(can('requests.view')){
        $data=[];foreach(rows("SELECT w.status,COUNT(*) total,ROUND(AVG(TIMESTAMPDIFF(HOUR,w.updated_at,UTC_TIMESTAMP())),1) hours FROM wf_tickets w WHERE ".$w.' GROUP BY w.status',$a) as $r)$data[]=[e(wfTicketStates()[$r['status']]??$r['status']),(int)$r['total'],e($r['hours'])];
        $s.=box('Αιτήματα και χρόνος από τελευταία ενημέρωση',table(['Κατάσταση','Πλήθος','Μέσος χρόνος (ώρες)'],$data));
    }
    return $s;
}
function wfRecordSections(array $sections,string $cid,?string $pid=null): array
{
    if(!wfReady()||isPlatform()||!wfConfig(officeId())['enabled']||!enabled('requests'))return $sections;
    $args=['customer_id'=>$cid];if($pid)$args['policy_id']=$pid;
    if(isPortal()||can('tasks.view')){
        [$w,$a]=wfScope();$w.=' AND w.customer_id=?';$a[]=$cid;if($pid){$w.=' AND w.policy_id=?';$a[]=$pid;}if(isPortal())$w.=' AND w.customer_visible=1';
        $rs=rows('SELECT w.* FROM wf_tasks w WHERE '.$w.' ORDER BY w.created_at DESC LIMIT 30',$a);
        $sections['tasks']=['Εργασίες',box('Εργασίες φακέλου',wfTaskTable($rs,isPortal()).linkTo('Όλες οι εργασίες','tasks',$args).(!isPortal()&&can('tasks.create')?' · '.linkTo('Νέα εργασία','tasks',$args+['new'=>'1']):''))];
    }
    if(isPortal()||can('requests.view')){
        [$w,$a]=wfScope();$w.=' AND w.customer_id=?';$a[]=$cid;if($pid){$w.=' AND w.policy_id=?';$a[]=$pid;}$data=[];
        foreach(rows('SELECT w.* FROM wf_tickets w WHERE '.$w.' ORDER BY w.created_at DESC LIMIT 30',$a) as $r)$data[]=[linkTo('#'.$r['number'].' '.$r['topic'],'requests',['id'=>$r['id']]),badge(wfTicketStates()[$r['status']]),e(uiDateTime($r['updated_at']))];
        $sections['tickets']=['Αιτήματα',box('Αιτήματα φακέλου',table(['Αίτημα','Κατάσταση','Ενημέρωση'],$data).linkTo('Όλα τα αιτήματα','requests',$args).' · '.linkTo('Νέο αίτημα','requests',$args+['new'=>'1']))];
    }
    if(!isPortal()&&can('notes.view')){
        $data=[];foreach(rows('SELECT n.created_at,n.body,u.name FROM notes n LEFT JOIN users u ON u.id=n.user_id WHERE n.office_id=? AND n.customer_id=?',[officeId(),$cid]) as $r)$data[]=['date'=>$r['created_at'],'who'=>$r['name']?:'Σύστημα','text'=>$r['body']];
        foreach(rows('SELECT e.created_at,e.description,e.entity_type,u.name FROM wf_events e LEFT JOIN users u ON u.id=e.actor_id WHERE e.office_id=? AND e.customer_id=? ORDER BY e.created_at DESC LIMIT 100',[officeId(),$cid]) as $r){
            if(($r['entity_type']==='task'&&!can('tasks.view'))||($r['entity_type']==='ticket'&&!can('requests.view')))continue;
            $data[]=['date'=>$r['created_at'],'who'=>$r['name']?:'Σύστημα','text'=>$r['description']];
        }
        usort($data,fn($a,$b)=>strcmp($b['date'],$a['date']));
        $sections['activity']=['Ιστορικό επικοινωνίας',box('Ενιαίο ιστορικό',table(['Χρόνος','Χρήστης','Καταχώριση'],array_map(fn($r)=>[e(uiDateTime($r['date'])),e($r['who']),nl2br(e($r['text']))],array_slice($data,0,100))))];
    }
    return $sections;
}
