'use strict';
// Local, role-aware navigation only. No records, credentials or questions leave the browser.
(function (scope) {
  function topicFor(question) {
    const clean=question.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase('el-GR');
    return /smtp|mail|email|προσκλ|αποστολ/.test(clean)?'email':/γραφει/.test(clean)?'offices':/χρηστ|ρολο|δικαιωμ/.test(clean)?'users':/εισαγωγ|import|συγχρον/.test(clean)?'imports':/ληξ|ανανεω/.test(clean)?'renewals':/εγγραφ|αρχει|φακελ|pdf/.test(clean)?'documents':/φιλτρ|ταξι|σελιδ|λιστ/.test(clean)?'filters':/πελατ/.test(clean)?'customers':/συμβολ/.test(clean)?'policies':'other';
  }
  function advice(context, question, topic='') {
    topic=topic||topicFor(question);
    const role=context.role, available=context.available||{};
    let route='', text='';
    if(role==='platform') {
      const recipes={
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
        policies:['policies','Άνοιξε «Τα συμβόλαιά μου» και διάλεξε το συμβόλαιο για τις πληροφορίες και τα κοινοποιημένα έγγραφά του.'],
        documents:['files','Στο «Ο φάκελός μου» εμφανίζονται μόνο τα έγγραφα που έχει κοινοποιήσει το γραφείο σε εσένα.'],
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
    return {text,link:route?available[route]:null};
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
