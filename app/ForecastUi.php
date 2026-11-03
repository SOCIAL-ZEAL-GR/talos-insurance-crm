<?php
declare(strict_types=1);
namespace Talos;

function forecastRange(array $query, ?string $reference=null): array
{
    $today=$reference??today();
    $options=['10d'=>'10 μέρες','15d'=>'15 μέρες','20d'=>'20 μέρες','1m'=>'1 μήνας','3m'=>'3 μήνες','6m'=>'6 μήνες','ytd'=>'Year to date','year_end'=>'Έως το τέλος του έτους','custom'=>'Προσαρμοσμένο'];
    $key=is_string($query['horizon']??null)?$query['horizon']:'1m';
    if(!isset($options[$key]))$key='1m';
    $start=$today;$end=$today;$error='';
    if(in_array($key,['10d','15d','20d'],true))$end=(new \DateTimeImmutable($today))->modify('+'.((int)$key-1).' days')->format('Y-m-d');
    elseif(in_array($key,['1m','3m','6m'],true))$end=(new \DateTimeImmutable(addPeriod($today,(int)$key)))->modify('-1 day')->format('Y-m-d');
    elseif($key==='ytd')$start=substr($today,0,4).'-01-01';
    elseif($key==='year_end')$end=substr($today,0,4).'-12-31';
    else {
        $start=is_string($query['from']??null)?$query['from']:$today;
        $end=is_string($query['to']??null)?$query['to']:addPeriod($today,1);
        try {
            $start=validDate($start);$end=validDate($end);
            if($start>$end)throw new \DomainException('Η ημερομηνία «Από» πρέπει να προηγείται της «Έως».');
            if((new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days>730)throw new \DomainException('Επίλεξε διάστημα έως δύο έτη για ημερήσια ανάλυση.');
        }catch(\DomainException $e){$error=$e->getMessage();}
    }
    return compact('key','start','end','error','options');
}
function uiRenewalForecast(): string
{
    $range=forecastRange($_GET);
    $chart=($_GET['chart']??'bars')==='line'?'line':'bars';
    $form='<form method="get" class="forecast-controls" data-auto-filter><input type="hidden" name="page" value="overview">'.select('horizon','Διάστημα',$range['options'],$range['key']);
    $form.='<fieldset class="forecast-mode"><legend>Διάγραμμα</legend><div class="forecast-mode-options">';
    foreach(['bars'=>'Προβολή με στήλες','line'=>'Προβολή με γραμμή'] as $mode=>$label){
        $icon=$mode==='bars'?'<path d="M5 19V11M12 19V5M19 19V8"/>':'<path d="M3 17C7 17 6 6 11 6S16 16 21 4"/>';
        $form.='<label class="forecast-mode-choice" title="'.e($label).'"><input type="radio" name="chart" value="'.$mode.'"'.($chart===$mode?' checked':'').' aria-label="'.e($label).'"><span><svg viewBox="0 0 24 24" aria-hidden="true">'.$icon.'</svg></span></label>';
    }
    $form.='</div></fieldset>';
    if($range['key']==='custom')$form.=field('from','Από',$range['start'],'date',true).field('to','Έως',$range['end'],'date',true);
    $form.='<button class="tl-button">Εφαρμογή</button></form>';
    if($range['error']!=='')return box('Ορίζοντας ανανεώσεων',$form.'<p role="alert">'.e($range['error']).'</p>');
    [$cl,$args]=customerClause('p.customer_id');
    $grouped=rows('SELECT p.expires_on day,COUNT(*) records,SUM(p.gross_cents) gross,SUM(p.gross_cents IS NULL) unknown_amounts FROM policies p WHERE p.office_id=?'.$cl.' AND p.expires_on BETWEEN ? AND ? AND p.management<>? GROUP BY p.expires_on ORDER BY p.expires_on',[officeId(),...$args,$range['start'],$range['end'],'cancelled']);
    $map=array_column($grouped,null,'day');$days=[];$total=0;$records=0;$unknown=0;
    $date=new \DateTimeImmutable($range['start']);$end=new \DateTimeImmutable($range['end']);
    while($date<=$end){
        $key=$date->format('Y-m-d');$r=$map[$key]??['records'=>0,'gross'=>0,'unknown_amounts'=>0];
        $value=(int)($r['gross']??0);$n=(int)$r['records'];$missing=(int)$r['unknown_amounts'];
        $days[]=['day'=>$key,'cents'=>$value,'records'=>$n,'unknown'=>$missing];$total+=$value;$records+=$n;$unknown+=$missing;
        $date=$date->modify('+1 day');
    }
    $amount=$records>0&&$unknown===$records?money(null):money($total);
    $s='<section class="tl-box renewal-forecast" aria-label="Ορίζοντας ανανεώσεων"><div class="forecast-head"><div><h2>Ορίζοντας ανανεώσεων</h2><div class="forecast-value" data-forecast-total="'.$total.'">'.e($amount).'</div><p>Γνωστά μικτά ασφάλιστρα · '.e(uiDate($range['start'])).' έως '.e(uiDate($range['end'])).'</p></div>'.$form.'</div>';
    $s.='<div class="forecast-meta"><span>'.$records.' λήξεις συμβολαίων</span><span>'.count($days).' ημέρες</span><span>'.$unknown.' ποσά δεν έχουν καταγραφεί</span></div>';
    $s.=uiForecastChart($days,$chart);
    $rows=[];
    foreach($days as $d)$rows[]=[e(uiDate($d['day'])),e($d['records']),e($d['records']>0&&$d['unknown']===$d['records']?money(null):money($d['cents'])),e($d['unknown'])];
    $s.='<details class="forecast-daily"><summary>Αναλυτικά ανά ημέρα</summary>'.table(['Ημερομηνία','Λήξεις','Γνωστά ασφάλιστρα','Άγνωστα ποσά'],$rows).'</details>';
    return $s.'<p class="forecast-note">Τα ποσά βασίζονται στις λήξεις συμβολαίων. Η λήξη δεν εγγυάται ανανέωση ή είσπραξη.</p></section>';
}
function uiForecastChart(array $days, string $chart='bars'): string
{
    if(!$days)return '';
    $line=$chart==='line';
    $values=array_column($days,'cents');$max=max(0,...$values);$min=min(0,...$values);$span=max(1,$max-$min);
    $y=fn($v)=>24+($max-$v)/$span*190;
    $zero=$y(0);$step=880/max(1,count($days));$width=max(.7,$step*.72);
    $s='<div class="forecast-chart"><svg viewBox="0 0 1040 265" role="img" aria-label="Ημερήσιο γράφημα μικτών ασφαλίστρων ανά ημερομηνία λήξης. Αναλυτικά στοιχεία στον πίνακα ανά ημέρα.">';
    if($line)$s.='<defs><linearGradient id="forecast-area-gradient" x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stop-color="currentColor" stop-opacity=".22"/><stop offset="100%" stop-color="currentColor" stop-opacity=".02"/></linearGradient></defs>';
    foreach(array_unique([$max,(int)(($max+$min)/2),$min]) as $tick){
        $py=round($y($tick),2);$s.='<line x1="130" x2="1010" y1="'.$py.'" y2="'.$py.'" class="forecast-grid"/><text x="115" y="'.($py+4).'" text-anchor="end">'.e(money($tick)).'</text>';
    }
    $s.='<line x1="130" x2="1010" y1="'.$zero.'" y2="'.$zero.'" class="forecast-grid"/>';
    // Break the line on days whose entire amount is unknown.
    if($line){
        $segments=[];$points=[];
        foreach($days as $i=>$d){
            if($d['records']>0&&$d['unknown']===$d['records']){
                if($points)$segments[]=$points;
                $points=[];continue;
            }
            $points[]=[round(130+($i+.5)*$step,2),round($y($d['cents']),2)];
        }
        if($points)$segments[]=$points;
        foreach($segments as $points){
            $path=forecastLinePath($points);$first=$points[0];$last=$points[count($points)-1];
            $s.='<path class="forecast-area" d="'.$path.' L '.$last[0].','.$zero.' L '.$first[0].','.$zero.' Z"/>';
            $s.='<path class="forecast-line" d="'.$path.'"/>';
        }
    }
    foreach($days as $i=>$d){
        $py=$y($d['cents']);$height=abs($zero-$py);$x=130+$i*$step+($step-$width)/2;
        $title=$d['day'].' · '.($d['records']>0&&$d['unknown']===$d['records']?'Άγνωστο ποσό':money($d['cents'])).' · '.$d['records'].' λήξεις · '.$d['unknown'].' άγνωστα ποσά';
        if($line){
            if(!($d['records']>0&&$d['unknown']===$d['records']))$s.='<circle class="forecast-point" data-day="'.$d['day'].'" data-cents="'.$d['cents'].'" cx="'.round($x+$width/2,2).'" cy="'.round($py,2).'" r="3"><title>'.e($title).'</title></circle>';
        }else{
        $s.='<rect class="forecast-bar" data-day="'.$d['day'].'" data-cents="'.$d['cents'].'" x="'.round($x,2).'" y="'.round(min($py,$zero),2).'" width="'.round($width,2).'" height="'.round(max(0,$height),2).'"><title>'.e($title).'</title></rect>';
        }
        if($d['unknown']>0)$s.='<circle class="forecast-unknown" cx="'.round($x+$width/2,2).'" cy="'.round($zero,2).'" r="2.5"><title>'.e($title).'</title></circle>';
    }
    foreach(array_unique([0,(int)floor((count($days)-1)/4),(int)floor((count($days)-1)/2),(int)floor((count($days)-1)*3/4),count($days)-1]) as $i){
        $s.='<text x="'.round(130+($i+.5)*$step,2).'" y="246" text-anchor="middle">'.e(substr($days[$i]['day'],8,2).'/'.substr($days[$i]['day'],5,2)).'</text>';
    }
    return $s.'</svg></div>';
}

// Horizontal Bezier handles keep every segment inside its two measured values.
function forecastLinePath(array $points): string
{
    if(!$points)return '';
    $path='M '.$points[0][0].','.$points[0][1];
    for($i=1;$i<count($points);$i++){
        [$x0,$y0]=$points[$i-1];[$x1,$y1]=$points[$i];$dx=($x1-$x0)*.35;
        $path.=' C '.round($x0+$dx,2).','.$y0.' '.round($x1-$dx,2).','.$y1.' '.$x1.','.$y1;
    }
    return $path;
}
