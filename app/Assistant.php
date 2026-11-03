<?php
declare(strict_types=1);
namespace Talos;

function assistantClean(string $text): string
{
    return strtr(mb_strtolower($text),['ά'=>'α','έ'=>'ε','ή'=>'η','ί'=>'ι','ό'=>'ο','ύ'=>'υ','ώ'=>'ω','ϊ'=>'ι','ΐ'=>'ι','ϋ'=>'υ','ΰ'=>'υ','ς'=>'σ']);
}
function assistantIntent(string $text): string
{
    $s=assistantClean($text);
    if(preg_match('/^(?:που|πωσ|ανοιξε|πηγαινε)|δειξε.*(?:γραφει|πελατ)/u',$s))return '';
    if(preg_match('/εισεπρα|εισπραξα|εχω εισπρα|εχουμε εισπρα|εισπραχ|πληρωθηκαν/u',$s))return 'received';
    if(preg_match('/χρωστ|ανεξοφλ|υπολοιπ.*πληρω|οφειλ/u',$s))return 'outstanding';
    if(preg_match('/χρημα|ποσ[αο].*(?:εισπρ|ασφαλιστρ)|αναμεν.*εισπρ|εισπραξω|εισπραξουμε/u',$s))return 'expected';
    if(preg_match('/ποσ|πληθοσ|αριθμοσ/u',$s)&&preg_match('/ληγ|ληξ/u',$s))return 'expiries';
    if(preg_match('/ποσ|πληθοσ|αριθμοσ/u',$s)&&str_contains($s,'συμβολ'))return 'policies';
    if(preg_match('/ποσ|πληθοσ|αριθμοσ/u',$s)&&str_contains($s,'πελατ'))return 'customers';
    return '';
}
function assistantRange(string $text, ?string $reference=null): array
{
    $now=new \DateTimeImmutable($reference??today());$s=assistantClean($text);
    $s=strtr($s,['δεκα'=>'10','δεκαπεντε'=>'15','εικοσι'=>'20','τριαντα'=>'30']);
    if(preg_match('/(?:σε|επομενεσ|επομενων|για)\s*(\d+)\s*(?:μερεσ|ημερεσ|ημερων|μερων)/u',$s,$m)){
        $n=(int)$m[1];
        if($n<1||$n>366)throw new \DomainException('Επίλεξε από 1 έως 366 ημέρες.');
        $from=$now;$to=$now->modify('+'.($n-1).' days');
    }elseif(preg_match('/(\d{4}-\d{2}-\d{2})\s*(?:εωσ|μεχρι|ωσ|και)\s*(\d{4}-\d{2}-\d{2})/u',$s,$m)){
        validDate($m[1]);validDate($m[2]);$from=new \DateTimeImmutable($m[1]);$to=new \DateTimeImmutable($m[2]);
        if($from>$to||$from->diff($to)->days>730)throw new \DomainException('Δώσε διάστημα έως δύο έτη, με την αρχική ημερομηνία πρώτη.');
    }elseif(str_contains($s,'σημερα')){$from=$to=$now;
    }elseif(str_contains($s,'τελοσ του ετουσ')){$from=$now;$to=$now->setDate((int)$now->format('Y'),12,31);
    }elseif(str_contains($s,'επομενο μηνα')){$from=$now->modify('first day of next month');$to=$from->modify('last day of this month');
    }elseif(str_contains($s,'προηγουμενο μηνα')){$from=$now->modify('first day of previous month');$to=$from->modify('last day of this month');
    }elseif(str_contains($s,'ετοσ')||str_contains($s,'χρονια')){$from=$now->setDate((int)$now->format('Y'),1,1);$to=$now->setDate((int)$now->format('Y'),12,31);
    }elseif(preg_match('/μερεσ|ημερεσ|ημερων|μερων|εβδομαδ|\d{1,2}\/\d{1,2}|ιανουαρ|φεβρουαρ|μαρτι|απριλ|μαιο|ιουν|ιουλ|αυγουστ|σεπτεμβρ|οκτωβρ|νοεμβρ|δεκεμβρ/u',$s)){throw new \DomainException('Για ακριβές διάστημα γράψε π.χ. «σε 10 μέρες» ή «από 2026-11-01 έως 2026-11-30».');
    }else{$from=$now->modify('first day of this month');$to=$now->modify('last day of this month');}
    return [$from->format('Y-m-d'),$to->format('Y-m-d')];
}
function assistantLink(string $page,string $label,array $args=[]): array
{
    if(!in_array($page,nav(),true)||(!isPortal()&&!can($page.'.view')))return [];
    if(!isPlatform()&&!isPortal()&&isset(officeCatalog()[$page])){
        try{guardFeature($page);}catch(\DomainException){return [];}
    }
    return [['href'=>url($page,$args),'label'=>$label]];
}
function assistantAnswer(string $question,string $previous=''): array
{
    $intent=assistantIntent($question);$clean=assistantClean($question);
    if(!$intent&&preg_match('/^(?:και\s+)?(?:σε\s+\d|τον επομενο|τον προηγουμενο|αυτον τον μηνα|μεχρι|απο\s+\d)/u',$clean))$intent=assistantIntent($previous);
    if(!$intent)return ['handled'=>false];
    if(isPlatform())return ['handled'=>true,'text'=>'Τα οικονομικά και το πελατολόγιο ανήκουν σε κάθε γραφείο. Συνδέσου στον χώρο του γραφείου για στοιχεία από τη δική του βάση.','links'=>assistantLink('offices','Άνοιγμα ασφαλιστικών γραφείων')];
    $source=$intent==='customers'?'customers':(in_array($intent,['received','outstanding'],true)?'payments':'policies');
    if(!isPortal()&&(!can($source.'.view')||!in_array($source,nav(),true)))return ['handled'=>true,'text'=>'Ο λογαριασμός σου δεν έχει πρόσβαση σε αυτά τα στοιχεία.','links'=>[]];
    if(!isPortal()&&isset(officeCatalog()[$source]))guardFeature($source);
    if($intent==='customers'){
        if(isPortal())return ['handled'=>true,'text'=>'Ο χώρος ασφαλισμένου εμφανίζει μόνο τον δικό σου φάκελο.','links'=>[]];
        $missing=str_contains($clean,'χωρισ email')?'email':(preg_match('/χωρισ τηλεφων/u',$clean)?'phone':(str_contains($clean,'χωρισ συμβολαι')?'policies':(str_contains($clean,'ελλειψ')?'any':'')));
        [$where,$args]=uiCustomerQuery('','name',$missing);
        $n=(int)q('SELECT COUNT(*) FROM customers c WHERE '.$where,$args)->fetchColumn();
        return ['handled'=>true,'text'=>$n.' προσβάσιμοι πελάτες'.($missing?' · '.uiCustomerMissingOptions()[$missing]:'').'.','links'=>assistantLink('customers','Δες τους πελάτες',['missing'=>$missing])];
    }
    if($intent==='policies'){
        [$cl,$args]=customerClause('customer_id');
        $n=(int)q('SELECT COUNT(*) FROM policies WHERE office_id=?'.$cl,[officeId(),...$args])->fetchColumn();
        return ['handled'=>true,'text'=>$n.' προσβάσιμες καταχωρίσεις συμβολαίων, σε όλες τις περιόδους.','links'=>assistantLink('policies','Δες τα συμβόλαια',['show_past'=>'1'])];
    }
    if($intent==='expiries'&&!preg_match('/μηνα|ετοσ|χρονια|σημερα|μερεσ|ημερεσ|ημερων|μερων|\d{4}-/u',$clean))$question.=' σε 10 μέρες';
    [$from,$to]=assistantRange($question);$period=uiDate($from).' έως '.uiDate($to).' (συμπεριλαμβάνονται και οι δύο ημέρες)';
    [$cl,$args]=customerClause('p.customer_id');
    $r=one('SELECT COUNT(*) n,SUM(p.gross_cents) amount,SUM(p.gross_cents IS NULL) unknown_amounts FROM policies p WHERE p.office_id=?'.$cl.' AND p.expires_on BETWEEN ? AND ? AND p.management<>?',[officeId(),...$args,$from,$to,'cancelled']);
    $n=(int)$r['n'];$unknown=(int)$r['unknown_amounts'];
    $links=assistantLink('overview','Δες το διάγραμμα της περιόδου',['horizon'=>'custom','from'=>$from,'to'=>$to]);
    if($intent==='expiries')return ['handled'=>true,'text'=>$n.($n===1?' συμβόλαιο λήγει από ':' συμβόλαια λήγουν από ').$period.'. Ακυρωμένα συμβόλαια εξαιρούνται.','links'=>[...$links,...assistantLink('policies','Άνοιγμα συμβολαίων')]];
    $paymentAllowed=assistantLink('payments','Άνοιγμα πληρωμών')!==[];
    if(in_array($intent,['received','outstanding'],true)&&!$paymentAllowed)return ['handled'=>true,'text'=>'Χρειάζεται πρόσβαση στις πληρωμές για να δεις καταγεγραμμένες εισπράξεις ή οφειλές.','links'=>[]];
    $text='';
    if($intent==='expected'){
        $amount=$n>0&&$n===$unknown?money(null):money((int)$r['amount']);
        $text='Για '.$period.':\nΑσφάλιστρα '.$n.' συμβολαίων που λήγουν: '.$amount.'.';
        if($unknown)$text.=' '.$unknown.' συμβόλαια δεν έχουν καταγεγραμμένο ποσό.';
        $text.='\nΠρόκειται για ένδειξη βάσει λήξεων, όχι βεβαιωμένη είσπραξη ή οφειλή.';
    }
    if($paymentAllowed){
        $due=one('SELECT COUNT(*) n,COALESCE(SUM(GREATEST(0,p.amount_cents-p.received_cents)),0) amount FROM payments p WHERE p.office_id=?'.$cl.' AND p.due_on BETWEEN ? AND ?',[officeId(),...$args,$from,$to]);
        $received=(int)q('SELECT COALESCE(SUM(pe.amount_cents),0) FROM payment_entries pe JOIN payments p ON p.id=pe.payment_id AND p.office_id=pe.office_id WHERE pe.office_id=?'.$cl.' AND pe.received_on BETWEEN ? AND ?',[officeId(),...$args,$from,$to])->fetchColumn();
        if($intent==='received')$text='Επιβεβαιωμένες εισπράξεις από '.$period.': '.money($received).'. Βάσει των καταχωρισμένων επιβεβαιώσεων πληρωμής.';
        elseif($intent==='outstanding')$text='Υπόλοιπο καταγεγραμμένων απαιτήσεων με προθεσμία από '.$period.': '.money((int)$due['amount']).'. Δεν περιλαμβάνει απαιτήσεις που δεν έχουν καταχωριστεί.';
        else $text.='\nΥπόλοιπο καταγεγραμμένων απαιτήσεων της περιόδου: '.money((int)$due['amount']).' ('.$due['n'].' εγγραφές).\nΕπιβεβαιωμένες εισπράξεις της περιόδου: '.money($received).'. Τα δύο ποσά μπορεί να αφορούν διαφορετικά συμβόλαια.';
        $links=[...$links,...assistantLink('payments','Άνοιγμα πληρωμών')];
    }elseif($intent==='expected')$text.='\nΟι καταγεγραμμένες πληρωμές δεν είναι διαθέσιμες στον λογαριασμό σου.';
    return ['handled'=>true,'text'=>str_replace('\\n',"\n",$text),'links'=>$links];
}
function assistantEndpoint(): never
{
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: private, no-store');
    try{
        $question=input('question',300);$previous=input('previous',300);
        if($question==='')throw new \DomainException('Γράψε μια ερώτηση.');
        $answer=assistantAnswer($question,$previous);
        if($answer['handled'])$answer['context']=assistantIntent($question)!==''?$question:$previous;
        echo json_encode($answer,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }catch(\DomainException $e){http_response_code(400);echo json_encode(['handled'=>true,'text'=>$e->getMessage(),'links'=>[]],JSON_UNESCAPED_UNICODE);}
    exit;
}
