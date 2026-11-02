'use strict';
// Local role-aware navigation fallback. Metric questions use the same-origin PHP endpoint.
(function (scope) {
  function topicFor(question) {
    const clean=question.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase('el-GR');
    if(/demo|δοκιμ.*περιβαλλον|περιβαλλον.*πελατ/.test(clean))return 'workspaces';
    return /ζωνη|ωρασ|timezone/.test(clean)?'timezone':/τραπεζ|iris/.test(clean)?'banks':/στατισ|αναλυτικ|αναλυση/.test(clean)?'analytics':/προιον|συγκρισ|ορουσ|οροι/.test(clean)?'products':/αναγκ/.test(clean)?'needs':/συνδρομ|αγορεσ|πακετο/.test(clean)?'subscriptions':/αιτημ|απαντω/.test(clean)?'requests':/ελλειψ|καταγραφ|ελεγχοι/.test(clean)?'audit':/wordpress|api|γεφυρ/.test(clean)?'integrations':/δικαιωμ|ρολο/.test(clean)?'roles':/αναθε|προσβασ.*φακελ/.test(clean)?'access':/ρυθμισ/.test(clean)&&!/smtp|mail|email/.test(clean)?'settings':/smtp|mail|email|προσκλ|αποστολ/.test(clean)?'email':/γραφει/.test(clean)?'offices':/χρηστ|ρολο|δικαιωμ/.test(clean)?'users':/εισαγωγ|import|συγχρον/.test(clean)?'imports':/ληξ|ανανεω/.test(clean)?'renewals':/εγγραφ|αρχει|φακελ|pdf/.test(clean)?'documents':/φιλτρ|ταξι|σελιδ|λιστ/.test(clean)?'filters':/πελατ/.test(clean)?'customers':/συμβολ/.test(clean)?'policies':'other';
  }
  function advice(context, question, topic='') {
    topic=topic||topicFor(question);
    if(topic==='other')topic={workspaces:'workspaces',settings:'settings',imports:'imports',analytics:'analytics',audit:'audit',products:'products',needs:'needs',integrations:'integrations',portal:'portal',users:'access',roles:'roles',requests:'requests',purchases:'subscriptions',payments:'payments',methods:'banks',profile:'profile',acceptances:'acceptances'}[context.page]||topic;
    const role=context.role, available=context.available||{};
    let route='', text='';
    const common={
      settings:['settings',role==='platform'?'Στις Ρυθμίσεις πλατφόρμας διαχειρίζεσαι γενικά στοιχεία, ασφάλεια, SMTP, εγγραφές και χρεώσεις.':'Στις Ρυθμίσεις γραφείου έχεις Στοιχεία γραφείου, Τράπεζες & IRIS, Επικοινωνία & email και Πύλη. Άνοιξε την αντίστοιχη καρτέλα.'],
      timezone:['settings','Στα γενικά στοιχεία των Ρυθμίσεων υπάρχει Ημερομηνίες και ζώνη ώρας. Επίλεξε π.χ. Europe/Athens και αποθήκευσε.','general'],
      banks:['settings','Στις Ρυθμίσεις γραφείου → Τράπεζες & IRIS συμπληρώνεις έως πέντε λογαριασμούς, δικαιούχο, IBAN και στοιχεία IRIS. Αποθήκευσε τη φόρμα.','payments'],
      analytics:['analytics','Επίλεξε διάστημα ή Προσαρμοσμένο και Από/Έως. Διάλεξε Αναλυτικό περιεχόμενο και ενεργοποίησε Εμφάνιση αναλυτικών εγγραφών. Ο πίνακας περιεχομένου μετρά όλες τις προσβάσιμες εγγραφές της περιόδου.'],
      audit:['audit','Στις Καταγραφές & έλεγχοι υπάρχουν καρτέλες για ιστορικό, ελλείψεις πελατών, ελλείψεις συμβολαίων, λήξεις και ενημερώσεις γέφυρας. Εμφανίζονται μόνο τα δεδομένα που δικαιούσαι να βλέπεις.'],
      products:['products','Ο Κατάλογος προϊόντων είναι οι καταχωρίσεις του γραφείου. Τα Προϊόντα χαρτοφυλακίου προκύπτουν από τις ασφαλιστικές και τους κλάδους των συμβολαίων. Η σύγκριση πλήρων όρων με AI θα λειτουργεί κεντρικά στην πλατφόρμα.','portfolio'],
      needs:['needs','Καταχώρισε πελάτη, διαπίστωση, επόμενη ενέργεια και προθεσμία. Από Επεξεργασία αλλάζεις κατάσταση σε Σε εξέλιξη ή Ολοκληρωμένη. Δεν βγαίνει αυτόματο συμπέρασμα ασφαλιστικής επάρκειας.'],
      integrations:['integrations',role==='platform'?'Επίλεξε γραφείο στις Συνδέσεις & API. Βλέπεις άδειες ενεργών γεφυρών, φάκελο Drive, κανόνες BlueByte και ξεχωριστή έγκριση WordPress. Η αποθήκευση κανόνα δεν εκτελεί συγχρονισμό.':'Η πλατφόρμα εγκρίνει τη γέφυρα και τη σύνδεση WordPress. Κάθε γραφείο αποθηκεύει το δικό του HTTPS site, χρήστη και Application Password και πατά Έλεγχος API. Για Drive άνοιξε Εισαγωγές & συγχρονισμοί.'],
      portal:['portal','Διάλεξε ασφαλισμένο και πάτησε Πρόσκληση. Θα ορίσει δικό του κωδικό στην υπάρχουσα καρτέλα. Η πρόσκληση χρειάζεται ρυθμισμένο SMTP πλατφόρμας. Τα έγγραφα εμφανίζονται μόνο όταν κοινοποιηθούν.'],
      access:['users','Στους Χρήστες άνοιξε Επεξεργασία του συνεργάτη. Στην Πρόσβαση σε φακέλους επίλεξε Όλοι οι πελάτες ή συγκεκριμένες καρτέλες. Η διαχείριση απαιτεί πλήρη πρόσβαση και τα αντίστοιχα δικαιώματα. Δεν περιορίζεις τον δικό σου λογαριασμό.'],
      roles:['roles','Δημιούργησε ή επεξεργάσου ρόλο, επέλεξε ενότητες και ενέργειες, αποθήκευσε και ανάθεσέ τον στον χρήστη. Τα δικαιώματα ρόλου και οι φάκελοι πελατών ελέγχονται μαζί.'],
      requests:['requests','Τα αιτήματα είναι μηνύματα ασφαλισμένων από την πύλη τους. Το γραφείο βλέπει τον πελάτη, απαντά και η κατάσταση γίνεται Απαντημένο. Η απάντηση μένει στο TALOS και δεν στέλνει αυτόματα email.'],
      subscriptions:[role==='platform'?'plans':'purchases',role==='platform'?'Στα Πακέτα δημιουργείς συνδρομές και ενεργές ενότητες. Από τα Ασφαλιστικά γραφεία αναθέτεις το πακέτο και τη διάρκεια.':'Η Συνδρομή & αγορές δείχνει το τρέχον πακέτο, διάρκεια, ενότητες και περιοδική χρέωση. Η δημιουργία και ανάθεση πακέτων γίνεται από την πλατφόρμα. Χωρίς λήξη δεν σημαίνει απεριόριστα SMS ή AI.']
    };
    if(role!=='insured'&&common[topic]){
      const [target,message,tab]=common[topic];
      if(!available[target])return {text:'Η ενότητα δεν είναι διαθέσιμη με τα δικαιώματα του λογαριασμού σου.',link:null};
      const link={...available[target]};if(tab)link.href+=(link.href.includes('?')?'&':'?')+'tab='+tab;
      return {text:message,link};
    }

    if(role==='platform') {
      const recipes={
        workspaces:['workspaces','Άνοιξε «Δοκιμή περιβαλλόντων», δημιούργησε το ανεξάρτητο demo και διάλεξε Demo πελάτης ή Demo γραφείο. Με «Επιστροφή στην πλατφόρμα» αλλάζεις επίπεδο. Η προβολή πραγματικών λογαριασμών είναι μόνο για ανάγνωση.'],
        offices:['offices','Στα «Ασφαλιστικά γραφεία» δημιούργησε γραφείο με επωνυμία, υπεύθυνο και ξεχωριστό email. Η ενεργοποίηση του υπευθύνου γίνεται με πρόσκληση.'],
        email:['settings','Στις «Ρυθμίσεις πλατφόρμας», καρτέλα Email, ρύθμισε το SMTP και αποθήκευσε. Στο staging πρόσθεσε το email δοκιμής στη λίστα επιτρεπόμενων παραληπτών πριν στείλεις δοκιμαστικό ή πρόσκληση.'],
        users:['users','Στους «Χρήστες & ρόλοι» διαχειρίζεσαι χρήστες της πλατφόρμας. Ο υπεύθυνος γραφείου δημιουργείται από τα «Ασφαλιστικά γραφεία».'],
        imports:['integrations','Στις «Συνδέσεις & API» διαχειρίζεσαι τις συνδέσεις των γραφείων. Για εισαγωγή πελατολογίου, συνδέσου με τον λογαριασμό του αντίστοιχου γραφείου.'],
        customers:['offices','Είσαι στον χώρο διαχείρισης της πλατφόρμας. Το πελατολόγιο ανήκει σε κάθε γραφείο. Αν χρειάζεται, δημιούργησε και ενεργοποίησε πρώτα το γραφείο και μετά συνδέσου ως υπεύθυνός του.'],
        policies:['offices','Τα συμβόλαια εμφανίζονται στον χώρο του αντίστοιχου γραφείου. Ο admin πλατφόρμας διαχειρίζεται τα γραφεία και τις προσβάσεις τους.'],
        renewals:['offices','Οι λήξεις και οι ανανεώσεις βρίσκονται στον χώρο κάθε γραφείου. Συνδέσου με τον λογαριασμό του γραφείου για να τις δεις.'],
        documents:['offices','Οι φάκελοι ασφαλισμένων ανήκουν στον χώρο του γραφείου. Ως admin πλατφόρμας ξεκινάς από τα «Ασφαλιστικά γραφεία» και τις προσβάσεις τους.'],
        filters:['', 'Οι επιλογές φίλτρων διαφέρουν ανά οθόνη. Στις λίστες με ταξινόμηση ή επιλογή πλήθους, οι αλλαγές εφαρμόζονται αμέσως. Το αναλυτικό πελατολόγιο βρίσκεται στον λογαριασμό γραφείου.'],
        other:['', 'Είσαι στον χώρο admin πλατφόρμας. Μπορώ να σε καθοδηγήσω στη δημιουργία γραφείου, στο SMTP και στους χρήστες/ρόλους.']
      };
      [route,text]=recipes[topic]||recipes.other;
    } else if(role==='insured') {
      const recipes={
        renewals:['policies','Στα «Τα συμβόλαιά μου» βλέπεις τις ημερομηνίες λήξης. Για ανανέωση επικοινώνησε με το γραφείο σου.'],
        payments:['payments','Στις πληρωμές άνοιξε «Δήλωση πληρωμής & αποδεικτικό», συμπλήρωσε ποσό και ημερομηνία και ανέβασε PDF, JPG ή PNG. Η δήλωση περιμένει επιβεβαίωση από το γραφείο.'],
        banks:['methods','Στους «Τρόπους πληρωμής» θα βρεις τις τράπεζες, το IRIS και τις οδηγίες που έχει δημοσιεύσει το γραφείο.'],
        profile:['profile','Στα «Στοιχεία & προτιμήσεις» αλλάζεις κανάλι και συγκατάθεση επικοινωνίας. Για διόρθωση email ή τηλεφώνου στείλε αίτημα στο γραφείο.'],
        acceptances:['acceptances','Άνοιξε «Ενημερώσεις & αποδοχές», διάβασε το κείμενο και επίλεξε επιβεβαίωση παραλαβής. Δεν αποτελεί υπογραφή ασφαλιστηρίου.'],
        policies:['policies','Άνοιξε «Τα συμβόλαιά μου» και διάλεξε το συμβόλαιο για τις πληροφορίες και τα κοινοποιημένα έγγραφά του.'],
        documents:['files','Στο «Ο φάκελός μου» εμφανίζονται μόνο τα έγγραφα που έχει κοινοποιήσει το γραφείο σε εσένα.'],
        requests:['requests','Από εδώ υποβάλλεις μήνυμα στο γραφείο και διαβάζεις την απάντησή του στην ίδια καρτέλα.'],
        other:['requests','Από τα «Αιτήματα & επικοινωνία» μπορείς να επικοινωνήσεις με το γραφείο σου. Οι ρυθμίσεις γραφείου και πλατφόρμας ανήκουν στους διαχειριστές τους.']
      };
      [route,text]=recipes[topic]||recipes.other;
    } else {
      const recipes={
        customers:['customers','Άνοιξε «Πελάτες». Αναζήτησε όνομα, email ή τηλέφωνο. Πάτησε το όνομα για την καρτέλα ή άνοιξε τη φόρμα νέου πελάτη για χειροκίνητη καταχώριση.'],
        renewals:['renewals','Άνοιξε «Ανανεώσεις & πληρωμές» στο μενού. Η λίστα δείχνει τις λήξεις των επόμενων 30 ημερών. Διάλεξε «Κοντινότερη λήξη» στην ταξινόμηση.'],
        policies:['policies','Άνοιξε «Συμβόλαια» ή την ενότητα συμβολαίων στην καρτέλα πελάτη. Από εκεί βλέπεις σύνοψη, καλύψεις και έγγραφα.'],
        documents:['files','Άνοιξε «Έγγραφα & φάκελοι» ή την καρτέλα πελάτη → «Φάκελος & έγγραφα». Στο συμβόλαιο, η ενότητα «Έγγραφα» δείχνει τα συνδεδεμένα αρχεία.'],
        email:['settings','Στις «Ρυθμίσεις γραφείου», καρτέλα Email, ρυθμίζεις τις αποστολές του γραφείου. Οι προσκλήσεις ενεργοποίησης χρησιμοποιούν το SMTP της πλατφόρμας. Στο staging ο admin ορίζει τους επιτρεπόμενους παραλήπτες.'],
        users:['users','Από τις προσβάσεις του γραφείου διαχειρίζεσαι τους χρήστες και τους ρόλους, σύμφωνα με τα δικαιώματά σου.'],
        imports:['imports','Άνοιξε «Εισαγωγές & συγχρονισμοί». Το χειροκίνητο import δέχεται τις υποστηριζόμενες δομές JSON/CSV/XML/ZIP. Δεν δέχεται SQL dump της βάσης. Έλεγξε την προεπισκόπηση πριν εφαρμόσεις την εισαγωγή.'],
        filters:['customers','Στο πελατολόγιο γράψε όνομα, κωδικό, email ή τηλέφωνο: η λίστα ενημερώνεται καθώς γράφεις. Διάλεξε ταξινόμηση ή 10/20/50/100 εγγραφές ανά σελίδα. Κάτω από τη λίστα βρίσκονται οι σελίδες.'],
        other:['','Μπορώ να σε καθοδηγήσω σε πελάτες, συμβόλαια, λήξεις, έγγραφα, εισαγωγές και ρυθμίσεις. Για όρους ή καλύψεις χρειάζεται έλεγχος του ασφαλιστηρίου από το γραφείο.']
      };
      [route,text]=recipes[topic]||recipes.other;
    }
    if(route&&!available[route]) return {text:'Η σχετική ενότητα δεν είναι διαθέσιμη στο μενού του λογαριασμού σου. Ζήτησε από τον διαχειριστή έλεγχο των δικαιωμάτων ή των ενεργών λειτουργιών.',link:null};
    const link=route?{...available[route]}:null;
    if(link&&topic==='email'&&route==='settings')link.href+=(link.href.includes('?')?'&':'?')+'tab=email';
    return {text,link};
  }
  // Actual activity resets idle time; offers can return after a quiet cooldown.
  function idleOffer({schedule,cancel,onOffer,onHide,canOffer,now=Date.now,delay=25000,cooldown=120000}) {
    let timer=null,lastOffer=-Infinity,open=false;
    function stop(){if(timer!==null)cancel(timer);timer=null;}
    function activity(){
      stop();onHide();
      if(open||!canOffer())return;
      timer=schedule(()=>{timer=null;if(!open&&canOffer()){lastOffer=now();onOffer();}},Math.max(delay,cooldown-(now()-lastOffer)));
    }
    return {activity,pause:stop,offerExpired:activity,dismiss(){lastOffer=now();activity();},setOpen(value){open=value;stop();onHide();if(!value){lastOffer=now();activity();}},destroy(){stop();onHide();}};
  }
  function blink({schedule,cancel,onClose,onOpen,canAnimate,initialDelay=900,gap=4000,closedFor=220}) {
    let timer=null;
    function pause(){if(timer!==null)cancel(timer);timer=null;onOpen();}
    function later(fn,ms){timer=schedule(()=>{timer=null;if(canAnimate())fn();else pause();},ms);}
    function cycle(){onClose();later(()=>{onOpen();later(()=>{onClose();later(()=>{onOpen();later(cycle,gap);},closedFor);},180);},closedFor);}
    return {pause,resume(){pause();if(canAnimate())later(cycle,initialDelay);}};
  }
  const api={advice,topicFor,idleOffer,blink};
  if(typeof module!=='undefined'&&module.exports)module.exports=api;
  scope.TalosGuide=api;
})(typeof window!=='undefined'?window:globalThis);
