<?php
declare(strict_types=1);
require __DIR__ . "/../app/bootstrap.php";
use function Talos\{cents, validDate, addPeriod, can, validateExport, money, amount, e};
$count = 0;
function verify(string $label, bool $ok): void
{
    global $count;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $count++;
    echo "PASS " . $label . PHP_EOL;
}
function rejects(callable $f): bool
{
    try {
        $f();
        return false;
    } catch (Throwable) {
        return true;
    }
}
verify("decimal cents exact", cents("240.10") === 24010 && cents("0,01") === 1);
verify("unknown is null", cents("", true) === null);
verify("large insured capital preserves exact cents", cents("123456789012.34") === 12345678901234);
verify("signed BIGINT maximum accepted exactly", cents("92233720368547758.07") === PHP_INT_MAX);
verify("overflow by one cent rejected", rejects(fn() => cents("92233720368547758.08")));
verify("SQL decimal above BIGINT range rejected", rejects(fn() => cents("99999999999999999.99")));
verify("large amount formatting remains exact", money(PHP_INT_MAX) === "92.233.720.368.547.758,07 €");
verify("negative formatting remains exact", money(PHP_INT_MIN) === "-92.233.720.368.547.758,08 €");
verify("extra precision remains rejected", rejects(fn() => cents("1.001")));
verify("scientific notation remains rejected", rejects(fn() => cents("1e12")));

verify("negative money rejected", rejects(fn() => cents("-1")));
verify("Greek thousands and two decimals accepted", cents("1.234.567,89") === 123456789);
verify("malformed grouping rejected", rejects(fn() => cents("1.23,45")));
verify("Greek money field roundtrips exact maximum", amount(PHP_INT_MAX) === "92.233.720.368.547.758,07" && cents(amount(PHP_INT_MAX)) === PHP_INT_MAX);
verify(
    "invalid calendar date rejected",
    rejects(fn() => validDate("2026-02-30")),
);
verify("month-end clamped", addPeriod("2027-01-31", 1) === "2027-02-28");
verify("leap-year clamped", addPeriod("2028-02-29", 12) === "2029-02-28");
$u = [
    "active" => 1,
    "kind" => "office",
    "office_id" => "a",
    "role_office" => "a",
    "all_access" => 0,
    "permissions" => '["customers.view"]',
];
verify("specific permission allowed", can("customers.view", $u));
verify("unassigned permission rejected", !can("customers.edit", $u));
$u["role_office"] = "b";
verify("cross-office role rejected", !can("customers.view", $u));
$u["role_office"] = "a";
$u["active"] = 0;
verify("inactive user rejected", !can("customers.view", $u));
verify("HTML escaped", e("<script>") === "&lt;script&gt;");
$export = [
    "schema_version" => "talos.export.v1",
    "source_id" => "test",
    "generated_at" => gmdate("Y-m-d\TH:i:s\Z"),
    "customers" => [["external_id" => "C", "full_name" => "Synthetic"]],
    "policies" => [],
    "coverages" => [],
];
verify(
    "valid normalized export",
    validateExport(json_encode($export))["customers"] === 1,
);

$withPolicy = $export;
$withPolicy["policies"] = [["external_id"=>"POL-CONTEXT", "customer_external_id"=>"C", "number"=>"N", "expires_on"=>"2027-12-31", "gross_premium"=>"12.345"]];
$message = "";
try { validateExport(json_encode($withPolicy)); } catch (DomainException $e) { $message=$e->getMessage(); }
verify("policy money error includes source ID field and value", str_contains($message,"POL-CONTEXT") && str_contains($message,"gross_premium") && str_contains($message,"12.345"));
$withPolicy["policies"][0]["gross_premium"]="120.00";
$withPolicy["coverages"]=[["policy_external_id"=>"POL-CONTEXT", "label"=>"CAPITAL", "sum_insured"=>"12.345"]];
try { validateExport(json_encode($withPolicy)); } catch (DomainException $e) { $message=$e->getMessage(); }
verify("coverage money error includes policy and coverage", str_contains($message,"POL-CONTEXT") && str_contains($message,"CAPITAL") && str_contains($message,"sum_insured"));
$withPolicy["coverages"][0]["sum_insured"]="123456789012.34";
verify("large coverage validates in canonical export", validateExport(json_encode($withPolicy))["policies"]===1);
$export["generated_at"] = "2026-02-30T12:00:00Z";
verify(
    "normalized-overflow export timestamp rejected",
    rejects(fn() => validateExport(json_encode($export))),
);

verify("source historic refunds display Greek currency", Talos\blueByteSourceMoney("-1234.56") === "-1.234,56 €");
verify("source signed zero displays ordinary zero", Talos\blueByteSourceMoney("-0.00") === "0,00 €");
verify("unrepresentable money has visible review warning", str_contains(Talos\blueByteMoneyWarnings(["quality"=>["coverage_amount_exceeds_storage"=>2]]),"Ποσά προς έλεγχο"));
verify('customer code strips only the import source UUID', Talos\uiCustomerCode(str_repeat('a',32).':933')==='933');
verify('customer code preserves leading zeroes', Talos\uiCustomerCode(str_repeat('a',32).':000933')==='000933');
verify('customer code preserves zero', Talos\uiCustomerCode(str_repeat('a',32).':0')==='0');
verify('customer code keeps meaningful colons', Talos\uiCustomerCode(str_repeat('a',32).':A:B')==='A:B' && Talos\uiCustomerCode('A:B')==='A:B');
verify('missing customer code stays empty without invented ID', Talos\uiCustomerCode(null)==='');
verify('forecast ten-day range includes exactly ten days', Talos\forecastRange(['horizon'=>'10d'],'2026-11-01')['end']==='2026-11-10');
verify('forecast rolling month clamps month end', Talos\forecastRange(['horizon'=>'1m'],'2026-01-31')['end']==='2026-02-27');
verify('forecast YTD starts January first', Talos\forecastRange(['horizon'=>'ytd'],'2026-11-01')['start']==='2026-01-01');
verify('forecast custom rejects reversed dates', Talos\forecastRange(['horizon'=>'custom','from'=>'2026-12-01','to'=>'2026-01-01'],'2026-11-01')['error']!=='');
verify('forecast custom rejects impossible date', Talos\forecastRange(['horizon'=>'custom','from'=>'2026-02-30','to'=>'2026-12-01'],'2026-11-01')['error']!=='');
verify('forecast custom permits one day', Talos\forecastRange(['horizon'=>'custom','from'=>'2026-11-01','to'=>'2026-11-01'],'2026-11-01')['error']==='');

$chartDays=[['day'=>'2026-11-01','cents'=>0,'records'=>0,'unknown'=>0],['day'=>'2026-11-02','cents'=>24000,'records'=>1,'unknown'=>0]];
verify('line chart renders daily points and connected line', substr_count(Talos\uiForecastChart($chartDays,'line'),'class="forecast-point"')===2 && str_contains(Talos\uiForecastChart($chartDays,'line'),'class="forecast-line"'));
verify('bars remain the default chart', substr_count(Talos\uiForecastChart($chartDays),'class="forecast-bar"')===2);
$gapDays=[$chartDays[0],['day'=>'2026-11-02','cents'=>0,'records'=>1,'unknown'=>1],['day'=>'2026-11-03','cents'=>100,'records'=>1,'unknown'=>0]];
verify('unknown daily amount breaks line instead of inventing zero', substr_count(Talos\uiForecastChart($gapDays,'line'),'class="forecast-line"')===2 && substr_count(Talos\uiForecastChart($gapDays,'line'),'class="forecast-point"')===2);
verify('empty chart is safe', Talos\uiForecastChart([],'line')==='');
verify('Greek period labels', Talos\forecastRange([],'2026-11-01')['options']['10d']==='10 μέρες' && Talos\forecastRange([],'2026-11-01')['options']['3m']==='3 μήνες');

verify('year-end range starts today and includes December 31', Talos\forecastRange(['horizon'=>'year_end'],'2026-11-02')['start']==='2026-11-02' && Talos\forecastRange(['horizon'=>'year_end'],'2026-11-02')['end']==='2026-12-31');
verify('year-end range on December 31 contains one day', Talos\forecastRange(['horizon'=>'year_end'],'2026-12-31')['start']===Talos\forecastRange(['horizon'=>'year_end'],'2026-12-31')['end']);
verify('year-end range follows current year', Talos\forecastRange(['horizon'=>'year_end'],'2027-01-01')['end']==='2027-12-31');

verify('curve uses exact measured endpoints', Talos\forecastLinePath([[10,200],[30,100]])==='M 10,200 C 17,200 23,100 30,100');
verify('line fill respects missing-value breaks', substr_count(Talos\uiForecastChart($gapDays,'line'),'class="forecast-area"')===2);

verify('CSV shields spreadsheet formulas after whitespace', Talos\uiCustomerCsvCell('  =SUM(A1:A2)')==="'  =SUM(A1:A2)");
verify('CSV preserves source codes and empty values', Talos\uiCustomerCsvCell('0003')==='0003' && Talos\uiCustomerCsvCell(null)==='');
verify('CSV shields plus-prefixed phones from formula evaluation', Talos\uiCustomerCsvCell('+306901234567')==="'+306901234567");

verify('assistant understands expected premiums question', Talos\assistantIntent('Πόσα χρήματα είναι να εισπράξω μέσα στον μήνα;')==='expected');
verify('assistant understands actual receipts separately', Talos\assistantIntent('Πόσα εισέπραξα αυτόν τον μήνα;')==='received');
verify('assistant interprets expiry question and navigation separately', Talos\assistantIntent('Πόσα συμβόλαια λήγουν σε 10 μέρες;')==='expiries' && Talos\assistantIntent('Πού βρίσκω τους πελάτες;')==='');
verify('assistant calendar month boundaries', Talos\assistantRange('μέσα στον μήνα','2026-11-02')===['2026-11-01','2026-11-30']);
verify('assistant next-month range crosses year', Talos\assistantRange('τον επόμενο μήνα','2026-12-15')===['2027-01-01','2027-01-31']);
verify('assistant next ten days includes today', Talos\assistantRange('σε 10 μέρες','2026-11-02')===['2026-11-02','2026-11-11']);
verify('assistant accepts exact ISO interval', Talos\assistantRange('από 2026-11-10 έως 2026-11-12','2026-11-02')===['2026-11-10','2026-11-12']);
verify('assistant rejects oversized intervals', rejects(fn()=>Talos\assistantRange('σε 9999 μέρες','2026-11-02')));
verify('assistant rejects ambiguous week interval', rejects(fn()=>Talos\assistantRange('σε δύο εβδομάδες','2026-11-02')));

verify('policy branch icons cover source Latin and Greek labels', Talos\uiPolicyBranchKind('AYTOKINHTO')==='car' && Talos\uiPolicyBranchKind('ΑΥΤΟΚΙΝΗΤΟ')==='car' && Talos\uiPolicyBranchKind('ΠΥΡΟΣ')==='flame');
verify('unknown branch keeps neutral icon without inventing category', Talos\uiPolicyBranchKind('ΑΓΝΩΣΤΟΣ ΚΛΑΔΟΣ')==='shield');
verify('insurer display groups only the leading star alias', Talos\uiPolicyInsurer('*ERGO')==='ERGO' && Talos\uiPolicyInsurer('ERGO BU')==='ERGO BU');
verify('branch label escapes markup', !str_contains(Talos\uiPolicyBranch('<script>'),' <script>') && str_contains(Talos\uiPolicyBranch('<script>'),'&lt;script&gt;'));

verify('policy history is opt-in by default', !Talos\uiPolicyShowPast([]) && Talos\uiPolicyShowPast(['show_past'=>'1']));
verify('past period explicitly requests historical policies', Talos\uiPolicyShowPast(['period'=>'past']));
verify('policy branch SVG renders without JS', str_contains(Talos\uiPolicyBranchIcon('Αυτοκίνητο'),'<svg') && str_contains(Talos\uiPolicyBranchIcon('Πυρός'),'lucide-flame'));
verify('branch options keep raw original labels', Talos\uiPolicyBranchOption('AYTOKINHTO')==='AYTOKINHTO');

verify('history cutoff is January 1 not today', Talos\uiPolicyHistoryCutoff('2026-11-02')==='2026-01-01');
verify('combined policy title retains branch number and custom text', Talos\uiPolicyDisplayTitle(['branch'=>'Αυτοκίνητο','number'=>'000123','title'=>'Το όχημά μου'])==='Αυτοκίνητο · 000123 — Το όχημά μου');
verify('combined title avoids duplicate generated category title', Talos\uiPolicyDisplayTitle(['branch'=>'Πυρός','number'=>'001','title'=>'Πυρός - 001'])==='Πυρός · 001');
verify('new requested branch symbols mapped', Talos\uiPolicyBranchKind('Φωτοβολταϊκά')==='sun' && Talos\uiPolicyBranchKind('Γεν. Αστική Ευθύνη')==='shield-check' && Talos\uiPolicyBranchKind('Κατά παντός κινδύνου')==='traffic-sign' && Talos\uiPolicyBranchKind('Προσωπικό ατύχημα')==='accessibility');
verify('dropdown and list use identical branch markup', str_contains(Talos\uiPolicyBranchSelect([''=>'Όλοι','Πυρός'=>'Πυρός'],'Πυρός'),Talos\uiPolicyBranch('Πυρός')));
verify('insurer option aliases collapse without grouping other suffixes', count(Talos\uiPolicyInsurerChoices(['*ERGO','ERGO','ERGO BU']))===3);

verify('default hidden periods retain prior-year baseline only', Talos\uiPolicyHiddenPeriods([])===['before'=>true,'ytd'=>false,'month'=>false,'quarter'=>false]);
verify('hidden periods are independently selectable', Talos\uiPolicyHiddenPeriods(['hide_before'=>'1','hide_month'=>'1'])===['before'=>true,'ytd'=>false,'month'=>true,'quarter'=>false]);
verify('hidden periods use current year and rolling calendar intervals', Talos\uiPolicyHiddenRanges('2026-11-02')===['ytd'=>['2026-01-01','2026-11-02'],'month'=>['2026-10-02','2026-11-02'],'quarter'=>['2026-08-02','2026-11-02']]);
verify('hidden month interval clamps month end', Talos\uiPolicyHiddenRanges('2026-03-31')['month']===['2026-02-28','2026-03-31']);
verify('roadside assistance has a tow truck and boat has modern hull', Talos\uiPolicyBranchKind('Οδική βοήθεια')==='tow-truck' && Talos\uiPolicyBranchKind('Σκάφος')==='motorboat');


verify('European day-month-year parses to ISO without American ambiguity', validDate('11/02/2026') === '2026-02-11');
verify('ISO date inputs remain compatible', validDate('2026-11-02') === '2026-11-02');
verify('European invalid date rejected', rejects(fn() => validDate('31/02/2026')));
verify('European leap day accepted', validDate('29/02/2028') === '2028-02-29');
verify('American date format rejected', rejects(fn() => validDate('11/30/2026')));
verify('empty optional date preserved', validDate('', true) === null);
verify('date field has deterministic European format', str_contains(Talos\field('test_date','Ημερομηνία','2026-11-02','date',true),'value="02/11/2026"') && str_contains(Talos\field('test_date','Ημερομηνία','','date'),'data-european-date'));
verify('custom forecast normalizes European dates before comparison', Talos\forecastRange(['horizon'=>'custom','from'=>'28/11/2026','to'=>'02/12/2026'])['start'] === '2026-11-28' && Talos\forecastRange(['horizon'=>'custom','from'=>'28/11/2026','to'=>'02/12/2026'])['error'] === '');
verify('display dates preserve original calendar day', Talos\uiDate('2026-11-02') === '02/11/2026');
verify('timezone validation accepts IANA identifiers', Talos\validTimezone('Europe/Athens') === 'Europe/Athens' && Talos\validTimezone('UTC') === 'UTC');
verify('timezone validation rejects arbitrary offsets', rejects(fn() => Talos\validTimezone('UTC+42')));
verify('Athens daylight saving converts UTC timestamp correctly', Talos\uiDateTime('2026-03-29 00:30:00','Europe/Athens') === '29/03/2026 02:30' && Talos\uiDateTime('2026-03-29 01:30:00','Europe/Athens') === '29/03/2026 04:30');
verify('timezone conversion can cross calendar year', Talos\uiDateTime('2026-01-01 01:00:00','America/New_York') === '31/12/2025 20:00');
verify('technical UTC labels can preserve UTC display', Talos\uiTemporalValue('2026-01-01 01:00:00 UTC','UTC') === '01/01/2026 01:00');


verify('analytics last ten days includes exactly ten calendar days', Talos\operationsRange(['range'=>'10d'],'2026-11-02')['from']==='2026-10-24');
verify('analytics YTD uses current reference year', Talos\operationsRange(['range'=>'ytd'],'2027-03-02')['from']==='2027-01-01');
verify('analytics custom normalizes European dates', Talos\operationsRange(['range'=>'custom','from'=>'31/10/2026','to'=>'02/11/2026'])['from']==='2026-10-31');
verify('analytics rejects reversed custom interval', rejects(fn()=>Talos\operationsRange(['range'=>'custom','from'=>'02/11/2026','to'=>'01/11/2026'])));
verify('customer period query has fixed scoped EXISTS conditions', str_contains(Talos\customerPeriodSql('current'),'cp.office_id=c.office_id') && str_contains(Talos\customerPeriodSql('current'),'cp.customer_id=c.id'));
verify('unknown customer period never injects SQL', Talos\customerPeriodSql("' OR 1=1 --")==='');
verify('customer past period excludes any recent stored policy', str_contains(Talos\customerPeriodSql('past'),'NOT EXISTS') && !str_contains(Talos\customerPeriodSql('past'),"management<>"));
verify('WordPress configuration accepts HTTPS installation subdirectories', Talos\wordpressBaseUrl('https://office.example.gr/portal/')==='https://office.example.gr/portal');
verify('WordPress configuration rejects plaintext credentials and HTTP', rejects(fn()=>Talos\wordpressBaseUrl('https://user:pass@example.gr')) && rejects(fn()=>Talos\wordpressBaseUrl('http://example.gr')));
verify('WordPress configuration rejects fragment and custom ports', rejects(fn()=>Talos\wordpressBaseUrl('https://example.gr/#secret')) && rejects(fn()=>Talos\wordpressBaseUrl('https://example.gr:1234')));
verify('WordPress probes reject private loopback and mapped addresses', !Talos\wordpressPublicIp('127.0.0.1') && !Talos\wordpressPublicIp('192.168.1.2') && !Talos\wordpressPublicIp('::1') && !Talos\wordpressPublicIp('::ffff:127.0.0.1'));
verify('WordPress probes accept public addresses', Talos\wordpressPublicIp('8.8.8.8'));
verify('assistant suggestions follow current settings page', isset(Talos\operationsAssistantSuggestions('office','settings')['email']) && !isset(Talos\operationsAssistantSuggestions('office','settings')['metric-expiry']));

verify('client payment form labels have per-payment identities', Talos\clientUniqueFormIds('<label for="reported_on">Date</label><input id="reported_on" name="reported_on">','payment1')==='<label for="reported_on-payment1">Date</label><input id="reported_on-payment1" name="reported_on">');
echo "PASS total " . $count . PHP_EOL;
