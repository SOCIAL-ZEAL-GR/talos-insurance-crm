<?php
declare(strict_types=1);
namespace Talos;

/** Workflow is a sidecar: never changes source IDs, policy dates or import checkpoints. */
function wfReady(): bool
{
    return (bool)one("SELECT version FROM schema_migrations WHERE version='023_workflow.sql'");
}
function wfRequireReady(): void
{
    if (!wfReady()) throw new \DomainException('Απαιτείται η εγκατάσταση του preview 23 μέσω bin/workflow-install.php.');
}
function wfConfig(string $oid): array
{
    return array_replace(['enabled'=>true,'auto_renewals'=>false,'days_before'=>30,'days_after'=>3,
        'email_notifications'=>false,'auto_ticket_tasks'=>true,'default_assignee'=>'','template_accident'=>'Συγκέντρωση δικαιολογητικών τροχαίου',
        'template_fire'=>'Συγκέντρωση δικαιολογητικών πυρκαγιάς','template_quote'=>'Προετοιμασία προσφοράς',
        'template_days'=>2], (array)setting('workflow_config',$oid,[]));
}
function wfCrm(string $oid): array
{
    // Bridge-first by default. Admin explicitly enables standalone entry.
    return array_replace(['customer_create'=>false,'policy_create'=>false,'source_edit'=>false],(array)setting('crm_capabilities',$oid,[]));
}
function wfCrmAllowed(string $kind, ?array $record=null): bool
{
    if (isPlatform()||isPortal()) return false;
    $caps=wfCrm(officeId());
    if (!$record) return (bool)$caps[$kind.'_create'];
    return empty($record['external_id']) || (bool)$caps['source_edit'];
}
function wfCrmGuard(string $kind, ?array $record=null): void
{
    if (!wfCrmAllowed($kind,$record)) throw new \DomainException($record?'Τα στοιχεία πηγής ενημερώνονται μέσω γέφυρας.':'Η χειροκίνητη δημιουργία είναι απενεργοποιημένη για το γραφείο.');
}
function wfNeed(string $permission): void
{
    wfRequireReady();
    if (isPlatform()) throw new \DomainException('Επιλέξτε εγκεκριμένο περιβάλλον γραφείου για πρόσβαση σε καρτέλες.');
    if (!wfConfig(officeId())['enabled']) throw new \DomainException('Οι λειτουργίες εργασιών και αιτημάτων είναι απενεργοποιημένες.');
    guardFeature('requests');
    if(str_starts_with($permission,'tasks.')) guardFeature('tasks');
    if (!isPortal()) need($permission);
}
function wfScope(string $alias='w'): array
{
    $u=user(); $sql=$alias.'.office_id=?'; $args=[officeId()];
    if (isPortal()) return [$sql.' AND '.$alias.'.customer_id=?',[...$args,$u['customer_id']]];
    if (!$u['folders_all']) {
        $sql.=' AND ('.$alias.'.customer_id IN (SELECT customer_id FROM user_customers WHERE user_id=?) OR ('.$alias.'.customer_id IS NULL AND '.$alias.'.assignee_id=?))';
        $args[]=$u['id'];$args[]=$u['id'];
    }
    return [$sql,$args];
}
function wfRecord(string $type,string $id,bool $lock=false): array
{
    if (!in_array($type,['tasks','tickets'],true)) throw new \LogicException('Invalid workflow type');
    [$where,$args]=wfScope();
    $r=one('SELECT w.* FROM wf_'.$type.' w WHERE '.$where.' AND w.id=?'.($lock?' FOR UPDATE':''),[...$args,$id]);
    if (!$r || (isPortal()&&$type==='tasks'&&!$r['customer_visible'])) throw new \DomainException('Μη διαθέσιμη εγγραφή.');
    return $r;
}
function wfAssignee(string $oid,?string $cid,string $id): ?string
{
    if ($id==='') return null;
    $u=one("SELECT u.*,r.all_access,r.permissions FROM users u JOIN roles r ON r.id=u.role_id AND r.office_id=u.office_id WHERE u.office_id=? AND u.id=? AND u.kind='office' AND u.active=1",[$oid,$id]);
    if (!$u || (!$u['folders_all'] && (!$cid || !one('SELECT user_id FROM user_customers WHERE user_id=? AND customer_id=?',[$id,$cid])))) throw new \DomainException('Ο υπεύθυνος δεν έχει πρόσβαση στον φάκελο.');
    if (!$u['all_access']&&!in_array('tasks.view',json_decode($u['permissions'],true)?:[],true)&&!in_array('requests.view',json_decode($u['permissions'],true)?:[],true)) throw new \DomainException('Ο υπεύθυνος δεν έχει πρόσβαση στις εργασίες ή στα αιτήματα.');
    return $id;
}
function wfLinks(?string $cid,?string $pid,?string $tid=null): void
{
    if ($cid) customerAccess($cid);
    elseif (isPortal()||!user()['folders_all']) throw new \DomainException('Απαιτείται πελάτης ή πλήρης πρόσβαση γραφείου.');
    if ($pid) {$p=scoped('policies',$pid); if($p['customer_id']!==$cid) throw new \DomainException('Το συμβόλαιο ανήκει σε διαφορετικό πελάτη.');}
    if ($tid) {$t=wfRecord('tickets',$tid); if($t['customer_id']!==$cid||($t['policy_id']&&$pid!==$t['policy_id'])) throw new \DomainException('Το ticket δεν αντιστοιχεί στον φάκελο ή στο συμβόλαιο.');}
}
function wfEvent(string $oid,string $type,string $id,?string $cid,string $description,bool $internal=true): void
{
    $actor=PHP_SAPI==='cli'?null:authenticatedActor();
    insert('wf_events',['id'=>uid(),'office_id'=>$oid,'entity_type'=>$type,'entity_id'=>$id,'customer_id'=>$cid,
        'actor_id'=>$actor['id']??null,'description'=>$description,'internal'=>(int)$internal,'created_at'=>now()]);
    sourceAudit($oid,'workflow.'.$type,$id,['event'=>$description]);
}
function wfNotify(string $oid,?string $uid,string $title,string $page,string $id,string $key): void
{
    if (!$uid) return;
    $u=one('SELECT * FROM users WHERE id=? AND office_id=? AND active=1',[$uid,$oid]);
    if (!$u) return;
    $nid=uid();
    q('INSERT IGNORE INTO wf_notifications(id,office_id,user_id,title,target_page,target_id,source_key,created_at) VALUES(?,?,?,?,?,?,?,?)',[$nid,$oid,$uid,$title,$page,$id,$key,now()]);
    if(q('SELECT id FROM wf_notifications WHERE id=?',[$nid])->fetchColumn() && wfConfig($oid)['email_notifications']) {
        // Notification emails contain no client names, claim details or document text.
        enqueue($u['email'],'Τάλως: νέα ενημέρωση','Υπάρχει νέα ενημέρωση στον προσωπικό σας χώρο. Συνδεθείτε στην εφαρμογή για να τη δείτε.',$oid);
    }
}
function wfNotifyOffice(array $ticket,string $key): void
{
    $ids=$ticket['assignee_id']?[$ticket['assignee_id']]:array_column(rows("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id AND r.office_id=u.office_id WHERE u.office_id=? AND u.kind='office' AND u.active=1 AND u.folders_all=1 AND r.all_access=1",[$ticket['office_id']]),'id');
    foreach($ids as $id) wfNotify($ticket['office_id'],$id,'Νέα ενημέρωση σε αίτημα','requests',$ticket['id'],$key);
}
function wfPortalNotify(array $ticket,string $key): void
{
    if(!$ticket['customer_id'])return;
    foreach(rows("SELECT id FROM users WHERE office_id=? AND customer_id=? AND kind='insured' AND active=1",[$ticket['office_id'],$ticket['customer_id']]) as $u) wfNotify($ticket['office_id'],$u['id'],'Απάντηση από το γραφείο','requests',$ticket['id'],$key);
}
function wfTaskInsert(array $v): string
{
    $id=uid();$stamp=now();$oid=$v['office_id']??officeId();
    insert('wf_tasks',array_replace(['id'=>$id,'office_id'=>$oid,'customer_id'=>null,'policy_id'=>null,'ticket_id'=>null,
        'title'=>'','kind'=>'general','status'=>'pending','priority'=>'normal','due_on'=>today(),'created_at'=>$stamp,'updated_at'=>$stamp,
        'created_by'=>PHP_SAPI==='cli'?null:user()['id']],$v));
    wfEvent($oid,'task',$id,$v['customer_id']??null,'Δημιουργία εργασίας');
    wfNotify($oid,$v['assignee_id']??null,'Νέα ανάθεση εργασίας','tasks',$id,'assigned:'.$id);
    return $id;
}
function wfRenewals(string $oid,bool $manual=false): int
{
    $cfg=wfConfig($oid);
    if(!wfReady()||!$cfg['enabled']||(!$manual&&!$cfg['auto_renewals']))return 0;
    $lock=q('SELECT GET_LOCK(?,0)',['talos:wf:'.$oid])->fetchColumn();
    if((int)$lock!==1)return 0;
    try {
        return transaction(function()use($oid,$cfg){
            $from=(new \DateTimeImmutable(today()))->modify('-'.(int)$cfg['days_after'].' days')->format('Y-m-d');
            $to=(new \DateTimeImmutable(today()))->modify('+'.(int)$cfg['days_before'].' days')->format('Y-m-d');
            $created=0;
            foreach(rows("SELECT p.* FROM policies p WHERE p.office_id=? AND p.management<>'cancelled' AND p.expires_on BETWEEN ? AND ? ORDER BY p.expires_on,p.id",[$oid,$from,$to]) as $p){
                $key='renewal:'.$p['id'].':'.$p['expires_on'];
                if(one('SELECT id FROM wf_tasks WHERE office_id=? AND source_key=?',[$oid,$key]))continue;
                $assignee=null;
                if($cfg['default_assignee']){
                    // Invalid/inactive assignees must not block all renewals.
                    $u=one("SELECT id,folders_all FROM users WHERE id=? AND office_id=? AND active=1 AND kind='office'",[$cfg['default_assignee'],$oid]);
                    if($u&&($u['folders_all']||one('SELECT user_id FROM user_customers WHERE user_id=? AND customer_id=?',[$u['id'],$p['customer_id']])))$assignee=$u['id'];
                }
                $id=uid();$stamp=now();
                insert('wf_tasks',['id'=>$id,'office_id'=>$oid,'customer_id'=>$p['customer_id'],'policy_id'=>$p['id'],
                    'title'=>'Ανανέωση '.$p['number'],'kind'=>'renewal','due_on'=>$p['expires_on'],'remind_on'=>max($from,today()),
                    'cycle_expires_on'=>$p['expires_on'],'renewal_stage'=>'contact','source_key'=>$key,'assignee_id'=>$assignee,
                    'created_at'=>$stamp,'updated_at'=>$stamp]);
                wfEvent($oid,'task',$id,$p['customer_id'],'Δημιουργία εργασίας ανανέωσης');
                wfNotify($oid,$assignee,'Νέα εργασία ανανέωσης','tasks',$id,'assigned:'.$id);$created++;
            }
            setSetting('workflow_last_generation',['at'=>now(),'created'=>$created,'from'=>$from,'to'=>$to],$oid);
            return $created;
        });
    } finally {q('SELECT RELEASE_LOCK(?)',['talos:wf:'.$oid]);}
}
function wfWorker(?string $only=null): array
{
    wfRequireReady();$result=[];
    foreach(rows("SELECT id FROM offices WHERE status='active'".($only?' AND id=?':''),$only?[$only]:[]) as $o){
        $oid=$o['id'];$cfg=wfConfig($oid);if(!$cfg['enabled'])continue;
        $result[$oid]=['renewals'=>wfRenewals($oid)];
        foreach(rows("SELECT * FROM wf_tasks WHERE office_id=? AND status NOT IN ('done','cancelled') AND (due_on<=? OR remind_on<=? OR review_on<=?)",[$oid,today(),today(),today()]) as $t){
            $label=$t['due_on']<today()?'Καθυστερημένη εργασία':($t['status']==='waiting'?'Επανέλεγχος εργασίας':'Υπενθύμιση εργασίας');
            wfNotify($oid,$t['assignee_id'],$label,'tasks',$t['id'],'due:'.$t['id'].':'.today());
        }
        foreach(rows("SELECT t.* FROM wf_tasks t JOIN payments p ON p.id=t.payment_id AND p.office_id=t.office_id AND p.customer_id=t.customer_id WHERE t.office_id=? AND t.kind='payment' AND t.status NOT IN ('done','cancelled') AND p.status='paid' AND p.received_cents>=p.amount_cents",[$oid]) as $t){
            transaction(function() use($t,$oid){
                q("UPDATE wf_tasks SET status='done',outcome=?,completed_at=?,updated_at=?,version=version+1 WHERE id=? AND office_id=? AND status NOT IN ('done','cancelled')",['Επιβεβαιωμένη εξόφληση',now(),now(),$t['id'],$oid]);
                if(!q('SELECT ROW_COUNT()')->fetchColumn())return;
                wfEvent($oid,'task',$t['id'],$t['customer_id'],'Ολοκλήρωση μετά από επιβεβαιωμένη εξόφληση');
                if($t['next_title']&&$t['next_due_on']){
                    $key='next:'.$t['id'];
                    if(!one('SELECT id FROM wf_tasks WHERE office_id=? AND source_key=?',[$oid,$key]))wfTaskInsert(['office_id'=>$oid,'customer_id'=>$t['customer_id'],'policy_id'=>$t['policy_id'],'ticket_id'=>$t['ticket_id'],'title'=>$t['next_title'],'due_on'=>$t['next_due_on'],'assignee_id'=>$t['assignee_id'],'parent_id'=>$t['id'],'source_key'=>$key]);
                }
            });
        }
    }
    return $result;
}
function wfPriority(): array {return ['low'=>'Χαμηλή','normal'=>'Κανονική','high'=>'Υψηλή','urgent'=>'Επείγουσα'];}
function wfTaskStates(): array {return ['pending'=>'Προς εκτέλεση','in_progress'=>'Σε εξέλιξη','waiting'=>'Σε αναμονή','done'=>'Ολοκληρωμένη','cancelled'=>'Ακυρωμένη'];}
function wfTicketStates(): array {return ['new'=>'Νέο','in_progress'=>'Σε επεξεργασία','waiting_customer'=>'Αναμονή πελάτη','waiting_insurer'=>'Αναμονή ασφαλιστικής','done'=>'Ολοκληρωμένο','cancelled'=>'Ακυρωμένο'];}
function wfCategories(): array {return ['quote'=>'Νέα ασφάλιση / προσφορά','renewal'=>'Ανανέωση','payment'=>'Πληρωμή','change'=>'Αλλαγή στοιχείων','accident'=>'Ζημιά οχήματος','fire'=>'Πυρκαγιά / ζημιά περιουσίας','documents'=>'Δικαιολογητικά','general'=>'Γενικό αίτημα'];}
function wfKinds(): array {return ['general'=>'Γενική εργασία','renewal'=>'Ανανέωση','payment'=>'Έλεγχος πληρωμής','call'=>'Επικοινωνία','documents'=>'Δικαιολογητικά','claim'=>'Παρακολούθηση αποζημίωσης'];}
function wfStages(): array {return ['contact'=>'Προς επικοινωνία','contacted'=>'Έγινε επικοινωνία','quote_sent'=>'Εστάλη προσφορά','decision'=>'Αναμονή απόφασης','renewed'=>'Ανανεώθηκε','lost'=>'Δεν ανανεώθηκε'];}
function wfChoice(string $key,array $options,string $default=''): string
{
    $v=input($key,40);if($v===''&&$default!=='')$v=$default;
    if(!isset($options[$v]))throw new \DomainException('Μη έγκυρη επιλογή: '.$key);
    return $v;
}
function wfVersion(array $r): void
{
    if(input('version',12)!==(string)$r['version'])throw new \DomainException('Η εγγραφή άλλαξε από άλλο χρήστη. Ανανεώστε τη σελίδα πριν αποθηκεύσετε.');
}
function wfAttachment(array $record, string $type,?string $message=null,bool $internal=false): ?string
{
    if(($_FILES['file']['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return null;
    if(!$record['customer_id'])throw new \DomainException('Συνδέστε πρώτα το αίτημα με επιβεβαιωμένο πελάτη για να αποθηκεύσετε έγγραφο στον φάκελό του.');
    if(!isPortal())need('files.upload');
    guardFeature('files');
    $doc=saveUpload($record['customer_id'],$record['policy_id']?:null,wfChoice('document_category',['document'=>'Έγγραφο','renewal'=>'Ανανεωτήριο','payment'=>'Αποδεικτικό πληρωμής','claim'=>'Δικαιολογητικό ζημιάς'],'document'));
    $shared=isPortal()||(!$internal&&can('files.share')&&isset($_POST['share_document']));
    update('documents',['shared'=>(int)$shared],$doc);
    insert('wf_documents',['id'=>uid(),'office_id'=>officeId(),'document_id'=>$doc,'ticket_id'=>$type==='tickets'?$record['id']:($record['ticket_id']??null),'task_id'=>$type==='tasks'?$record['id']:null,'message_id'=>$message,'created_at'=>now()]);
    wfEvent(officeId(),$type==='tasks'?'task':'ticket',$record['id'],$record['customer_id'],'Παραλαβή εγγράφου για έλεγχο',!$shared);
    return $doc;
}
function wfAction(string $action): never
{
    $id=input('id',32);
    if($action==='wf-policy-presentation'){
        if(isPortal()||isPlatform())throw new \DomainException('Απαιτείται γραφείο.');need('policies.edit');guardFeature('policies');$p=scoped('policies',$id);
        transaction(function()use($id){
            update('policies',['title'=>required('title',180)],$id);
            setSetting('policy_presentation_'.$id,['description'=>input('description',5000)],officeId());
            audit('policy.presentation',$id);
        });flash('Ο τίτλος και η τοπική περιγραφή αποθηκεύτηκαν.');redirect('policy',['id'=>$id]);
    }
    if($action==='wf-admin-save'){
        if(!isPlatform())throw new \DomainException('Απαιτείται διαχειριστής πλατφόρμας.');need('offices.edit');
        if(!one('SELECT id FROM offices WHERE id=?',[$id]))throw new \DomainException('Μη διαθέσιμο γραφείο.');
        transaction(function()use($id){
            $crm=[];foreach(['customer_create','policy_create','source_edit'] as $key)$crm[$key]=isset($_POST[$key]);
            setSetting('crm_capabilities',$crm,$id);
            $cfg=wfConfig($id);$cfg['enabled']=isset($_POST['workflow_enabled']);setSetting('workflow_config',$cfg,$id);
            audit('office.crm_capabilities',$id,$crm);
        });flash('Οι δυνατότητες του γραφείου αποθηκεύτηκαν.');redirect('offices',['id'=>$id]);
    }
    wfNeed((str_starts_with($action,'wf-ticket')||str_starts_with($action,'request-')||in_array($action,['wf-document-add','wf-notice-read'],true))?'requests.view':'tasks.view');
    if($action==='wf-notice-read'){
        q('UPDATE wf_notifications SET read_at=? WHERE id=? AND office_id=? AND user_id=?',[now(),$id,officeId(),user()['id']]);redirect('overview');
    }
    if($action==='wf-settings-save'){
        if(isPortal()||!user()['folders_all'])throw new \DomainException('Απαιτείται πλήρης πρόσβαση γραφείου.');need('settings.edit');
        $cfg=wfConfig(officeId());$cfg['auto_renewals']=isset($_POST['auto_renewals']);$cfg['days_before']=boundedInt('days_before',1,180);$cfg['days_after']=boundedInt('days_after',0,30);$cfg['template_days']=boundedInt('template_days',0,30);
        $cfg['email_notifications']=isset($_POST['email_notifications']);$cfg['auto_ticket_tasks']=isset($_POST['auto_ticket_tasks']);$cfg['default_assignee']=wfAssignee(officeId(),null,input('default_assignee',32))??'';
        foreach(['template_accident','template_fire','template_quote'] as $k)$cfg[$k]=required($k,180);
        setSetting('workflow_config',$cfg,officeId());audit('workflow.settings');flash('Οι κανόνες αποθηκεύτηκαν.');redirect('tasks',['tab'=>'settings']);
    }
    if($action==='wf-renewals-generate'){
        if(isPortal()||!user()['folders_all'])throw new \DomainException('Απαιτείται πλήρης πρόσβαση γραφείου.');need('tasks.generate');
        $count=wfRenewals(officeId(),true);flash('Δημιουργήθηκαν '.$count.' νέες εργασίες ανανέωσης.');redirect('tasks');
    }
    if($action==='wf-task-save'){
        if(isPortal())throw new \DomainException('Οι εργασίες διαχειρίζονται από το γραφείο.');need($id?'tasks.edit':'tasks.create');
        $taskId=transaction(function()use($id){
            $old=$id?wfRecord('tasks',$id,true):null;if($old)wfVersion($old);
            $cid=$old?$old['customer_id']:(input('customer_id',32)?:null);
            $pid=$old?$old['policy_id']:(input('policy_id',32)?:null);
            $tid=$old?$old['ticket_id']:(input('ticket_id',32)?:null);wfLinks($cid,$pid,$tid);
            $assignee=$old['assignee_id']??null;
            if(can('tasks.assign'))$assignee=wfAssignee(officeId(),$cid,input('assignee_id',32));
            elseif(!$old)$assignee=user()['id'];
            $kind=$old['kind']??wfChoice('kind',wfKinds(),'general');
            $status=wfChoice('status',wfTaskStates(),'pending');$due=validDate(required('due_on'));
            $outcome=input('outcome',5000);$wait=input('wait_reason',500);$review=validDate(input('review_on'),true);
            if($status==='waiting'&&(!$wait||!$review))throw new \DomainException('Η αναμονή απαιτεί αιτία και ημερομηνία επανελέγχου.');
            if($old&&in_array($old['status'],['done','cancelled'],true)&&!in_array($status,['done','cancelled'],true)) throw new \DomainException('Η ολοκληρωμένη εργασία διατηρείται ως ιστορικό. Δημιουργήστε νέα εργασία επανελέγχου.');
            if(in_array($status,['done','cancelled'],true)&&$outcome==='')throw new \DomainException('Καταγράψτε αποτέλεσμα ή αιτία ολοκλήρωσης.');
            $stage=$kind==='renewal'?wfChoice('renewal_stage',wfStages(),'contact'):null;
            $renewed=$kind==='renewal'?(input('renewed_policy_id',32)?:null):null;
            $payment=$old['payment_id']??(input('payment_id',32)?:null);
            if($payment){$pay=scoped('payments',$payment);if($pay['customer_id']!==$cid||($pid&&$pay['policy_id']!==$pid))throw new \DomainException('Η πληρωμή δεν αντιστοιχεί στην εργασία.');}
            if($kind==='payment'&&$status==='done'){
                need('payments.approve');if(!$payment||$pay['status']!=='paid'||(int)$pay['received_cents']<(int)$pay['amount_cents'])throw new \DomainException('Απαιτείται συνδεδεμένη, επιβεβαιωμένη εξόφληση.');
            }
            if($kind==='renewal'&&$status==='done'){
                if(!in_array($stage,['renewed','lost'],true))throw new \DomainException('Επιλέξτε Ανανεώθηκε ή Δεν ανανεώθηκε.');
                if($stage==='renewed'){
                    if(!$renewed)throw new \DomainException('Συνδέστε το επιβεβαιωμένο νέο συμβόλαιο.');
                    $rp=scoped('policies',$renewed);$cycle=$old['cycle_expires_on']??($pid?scoped('policies',$pid)['expires_on']:null);
                    if(!$cycle||$rp['customer_id']!==$cid||$rp['management']==='cancelled'||$rp['expires_on']<=$cycle)throw new \DomainException('Το νέο συμβόλαιο δεν τεκμηριώνει επόμενη περίοδο του πελάτη.');
                }
            }elseif($kind==='renewal'&&in_array($stage,['renewed','lost'],true))throw new \DomainException('Το τελικό αποτέλεσμα ανανέωσης απαιτεί ολοκλήρωση εργασίας.');
            $nextTitle=input('next_title',180);$nextDue=validDate(input('next_due_on'),true);
            if((bool)$nextTitle!==(bool)$nextDue)throw new \DomainException('Συμπληρώστε τίτλο και προθεσμία επόμενης εργασίας.');
            $v=['customer_id'=>$cid,'policy_id'=>$pid,'ticket_id'=>$tid,'payment_id'=>$payment,'title'=>required('title',180),'body'=>input('body',5000),'kind'=>$kind,'status'=>$status,'priority'=>wfChoice('priority',wfPriority(),'normal'),'assignee_id'=>$assignee,'due_on'=>$due,'remind_on'=>validDate(input('remind_on'),true),'next_action'=>input('next_action',500),'wait_reason'=>$wait?:null,'review_on'=>$review,'outcome'=>$outcome?:null,'renewal_stage'=>$stage,'renewed_policy_id'=>$renewed,'customer_visible'=>(int)isset($_POST['customer_visible']),'next_title'=>$nextTitle?:null,'next_due_on'=>$nextDue,'completed_at'=>in_array($status,['done','cancelled'],true)?($old['completed_at']??now()):null,'updated_at'=>now()];
            if(!$old){
                $v['cycle_expires_on']=$kind==='renewal'&&$pid?scoped('policies',$pid)['expires_on']:null;
                if($kind==='renewal'){
                    if(!$pid)throw new \DomainException('Η εργασία ανανέωσης απαιτεί συγκεκριμένο συμβόλαιο.');
                    $v['source_key']='renewal:'.$pid.':'.$v['cycle_expires_on'];
                    if(one('SELECT id FROM wf_tasks WHERE office_id=? AND source_key=?',[officeId(),$v['source_key']]))throw new \DomainException('Υπάρχει ήδη εργασία για αυτόν τον κύκλο ανανέωσης.');
                }
                $task=wfTaskInsert($v);
            }
            else{$v['version']=$old['version']+1;update('wf_tasks',$v,$id);$task=$id;wfEvent(officeId(),'task',$id,$cid,'Ενημέρωση εργασίας: '.wfTaskStates()[$status]);if($assignee!==$old['assignee_id'])wfNotify(officeId(),$assignee,'Νέα ανάθεση εργασίας','tasks',$id,'assigned:'.$id.':'.$v['version']);}
            if($status==='done'&&$nextTitle){
                $key='next:'.$task;
                if(!one('SELECT id FROM wf_tasks WHERE office_id=? AND source_key=?',[officeId(),$key]))wfTaskInsert(['customer_id'=>$cid,'policy_id'=>$pid,'ticket_id'=>$tid,'title'=>$nextTitle,'due_on'=>$nextDue,'assignee_id'=>$assignee,'parent_id'=>$task,'source_key'=>$key]);
            }
            if(isset($_POST['customer_visible'])&&$cid){foreach(rows("SELECT id FROM users WHERE office_id=? AND customer_id=? AND kind='insured' AND active=1",[officeId(),$cid]) as $u)wfNotify(officeId(),$u['id'],'Νέα ενέργεια από το γραφείο','tasks',$task,'task:'.$task.':'.($v['version']??1));}
            return $task;
        });flash('Η εργασία αποθηκεύτηκε.');redirect('tasks',['id'=>$taskId]);
    }
    if($action==='wf-ticket-create'||$action==='request-create'){
        if(!isPortal())need('requests.create');
        $ticket=transaction(function(){
            $cid=isPortal()?user()['customer_id']:(input('customer_id',32)?:null);$pid=input('policy_id',32)?:null;wfLinks($cid,$pid);
            $id=uid();$category=wfChoice('category',wfCategories(),'general');$body=required('body',5000);
            $mail=input('contact_email',190);if($mail)$mail=email($mail);
            if(!$cid&&!input('contact_name',180))throw new \DomainException('Συμπληρώστε όνομα ενδιαφερόμενου.');
            $assignee=!isPortal()&&can('requests.manage')?wfAssignee(officeId(),$cid,input('assignee_id',32)):null;
            $r=['id'=>$id,'office_id'=>officeId(),'customer_id'=>$cid,'policy_id'=>$pid,'topic'=>required('topic',180),'category'=>$category,'status'=>'new','priority'=>isPortal()?'normal':wfChoice('priority',wfPriority(),'normal'),'assignee_id'=>$assignee,'contact_name'=>input('contact_name',180)?:null,'contact_email'=>$mail?:null,'contact_phone'=>input('contact_phone',80)?:null,'created_by'=>user()['id'],'created_at'=>now(),'updated_at'=>now()];insert('wf_tickets',$r);
            $mid=uid();insert('wf_messages',['id'=>$mid,'office_id'=>officeId(),'ticket_id'=>$id,'author_id'=>user()['id'],'body'=>$body,'internal'=>0,'created_at'=>now()]);
            wfAttachment($r,'tickets',$mid);wfEvent(officeId(),'ticket',$id,$cid,'Δημιουργία αιτήματος',false);
            if((wfConfig(officeId())['auto_ticket_tasks']&&in_array($category,['accident','fire','quote'],true)) || (isset($_POST['create_task'])&&!isPortal())){
                if(isset($_POST['create_task'])&&!isPortal())need('tasks.create');$cfg=wfConfig(officeId());$title=$cfg['template_'.$category]??('Χειρισμός αιτήματος: '.$r['topic']);
                wfTaskInsert(['customer_id'=>$cid,'policy_id'=>$pid,'ticket_id'=>$id,'title'=>$title,'kind'=>in_array($category,['accident','fire'],true)?'documents':'general','assignee_id'=>$assignee,'due_on'=>date('Y-m-d',strtotime('+'.(int)$cfg['template_days'].' days')),'source_key'=>'ticket:'.$id.':initial','next_title'=>in_array($category,['accident','fire'],true)?'Παρακολούθηση αποζημίωσης':null,'next_due_on'=>in_array($category,['accident','fire'],true)?date('Y-m-d',strtotime('+7 days')):null]);
            }
            wfNotifyOffice($r,'ticket:'.$id);return $id;
        });flash('Το αίτημα καταχωρίστηκε.');redirect('requests',['id'=>$ticket]);
    }
    if(in_array($action,['wf-ticket-message','request-reply'],true)){
        if(!isPortal())need('requests.reply');
        transaction(function()use($id){
            $r=wfRecord('tickets',$id,true);$internal=!isPortal()&&isset($_POST['internal']);
            if(in_array($r['status'],['done','cancelled'],true))throw new \DomainException('Το αίτημα είναι κλειστό. Το γραφείο μπορεί να το ανοίξει ξανά.');
            $mid=uid();insert('wf_messages',['id'=>$mid,'office_id'=>officeId(),'ticket_id'=>$id,'author_id'=>user()['id'],'body'=>required(isset($_POST['reply'])?'reply':'body',5000),'internal'=>(int)$internal,'created_at'=>now()]);
            wfAttachment($r,'tickets',$mid,$internal);
            q('UPDATE wf_tickets SET updated_at=?,version=version+1 WHERE id=? AND office_id=?',[now(),$id,officeId()]);
            wfEvent(officeId(),'ticket',$id,$r['customer_id'],$internal?'Εσωτερική σημείωση':'Νέο μήνυμα', $internal);
            if(isPortal())wfNotifyOffice($r,'message:'.$mid);elseif(!$internal)wfPortalNotify($r,'message:'.$mid);
        });flash('Το μήνυμα καταχωρίστηκε.');redirect('requests',['id'=>$id]);
    }
    if($action==='wf-ticket-update'){
        if(isPortal())throw new \DomainException('Απαιτείται χειριστής γραφείου.');need('requests.manage');
        transaction(function()use($id){
            $r=wfRecord('tickets',$id,true);wfVersion($r);
            $cid=$r['customer_id']?: (input('customer_id',32)?:null);$pid=$r['policy_id']?: (input('policy_id',32)?:null);wfLinks($cid,$pid);
            if($cid!==$r['customer_id']||$pid!==$r['policy_id']){
                foreach(rows('SELECT * FROM wf_tasks WHERE office_id=? AND ticket_id=?',[officeId(),$id]) as $task){
                    update('wf_tasks',['customer_id'=>$cid,'policy_id'=>$task['policy_id']?:$pid,'version'=>$task['version']+1,'updated_at'=>now()],$task['id']);
                }
                q('UPDATE wf_events SET customer_id=? WHERE office_id=? AND entity_type=? AND entity_id=?',[$cid,officeId(),'ticket',$id]);
            }
            $assignee=wfAssignee(officeId(),$cid,input('assignee_id',32));$status=wfChoice('status',wfTicketStates());
            update('wf_tickets',['customer_id'=>$cid,'policy_id'=>$pid,'status'=>$status,'priority'=>wfChoice('priority',wfPriority()),'due_on'=>validDate(input('due_on'),true),'assignee_id'=>$assignee,'version'=>$r['version']+1,'updated_at'=>now()],$id);
            wfEvent(officeId(),'ticket',$id,$cid,'Κατάσταση: '.wfTicketStates()[$status],false);
            if($assignee!==$r['assignee_id'])wfNotify(officeId(),$assignee,'Νέα ανάθεση αιτήματος','requests',$id,'assigned:'.$id.':'.($r['version']+1));
            wfPortalNotify($r,'state:'.$id.':'.($r['version']+1));
        });flash('Το αίτημα ενημερώθηκε.');redirect('requests',['id'=>$id]);
    }
    if($action==='wf-document-add'){
        $type=wfChoice('record_type',['tasks'=>'Εργασία','tickets'=>'Αίτημα']);
        if(!isPortal())need($type==='tasks'?'tasks.edit':'requests.reply');
        $r=wfRecord($type,$id);if(isPortal()&&$type==='tasks'&&!$r['customer_visible'])throw new \DomainException('Μη διαθέσιμη εργασία.');
        transaction(function()use($r,$type){
            if(input('document_id',32)){
                if(isPortal())throw new \DomainException('Απαιτείται γραφείο.');need('files.view');$d=scoped('documents',input('document_id',32));
                if($d['customer_id']!==$r['customer_id']||($d['policy_id']&&$r['policy_id']&&$d['policy_id']!==$r['policy_id']))throw new \DomainException('Το έγγραφο δεν αντιστοιχεί στον φάκελο.');
                if(!$d['policy_id']&&$r['policy_id'])update('documents',['policy_id'=>$r['policy_id']],$d['id']);
                insert('wf_documents',['id'=>uid(),'office_id'=>officeId(),'document_id'=>$d['id'],'ticket_id'=>$type==='tickets'?$r['id']:($r['ticket_id']??null),'task_id'=>$type==='tasks'?$r['id']:null,'created_at'=>now()]);
            }else wfAttachment($r,$type);
        });flash('Το έγγραφο συνδέθηκε με τον φάκελο.');redirect($type==='tasks'?'tasks':'requests',['id'=>$id]);
    }
    throw new \DomainException('Άγνωστη ενέργεια εργασιών.');
}
