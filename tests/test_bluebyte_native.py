import copy,datetime as dt,importlib.util,json,pathlib,tempfile,unittest,sys
path=pathlib.Path(__file__).parents[1]/'bin/bridge/bluebyte_native.py'
spec=importlib.util.spec_from_file_location('native',path);b=importlib.util.module_from_spec(spec);spec.loader.exec_module(b)
def fixture():
 t={k:[] for k in b.FIELDS};today=dt.datetime.now(b.ZoneInfo('Europe/Athens')).date()
 def day(n):return (today+dt.timedelta(days=n)).isoformat()
 def row(table,**values):return dict.fromkeys(b.FIELDS[table])|values
 t['FPOTYPE']=[row('FPOTYPE',Code=1,Group='NEW',Description='New',Cancel=False),row('FPOTYPE',Code=2,Group='PIV',Description='Endorsement',Cancel=False)]
 t['FINSCOMP']=[dict(Code=1,Description='Synthetic insurer')];t['FBRANCH']=[dict(BranchCode='A',Description='Auto')];t['FBRCOVER']=[dict(Branch='A',Cover='LIAB',Description='Liability')]
 t['FCUSTOMR']=[row('FCUSTOMR',Code=1,Description='Native Customer 1',Email='invalid',Email2='native1@example.test'),row('FCUSTOMR',Code=2,Description='Native Expired Customer')]
 t['FCUSADDR']=[row('FCUSADDR',Customer=1,Code=1,PrimaryAddress=True,PhoneNo='bad'),row('FCUSADDR',Customer=1,Code=2,PrimaryAddress=False,Mobile='6941234567')]
 def policy(pid,cid,start,end,**kw):return row('Fpolicy',PolicyCode=pid,Customer=cid,Category=1,EffectiveDate=start,ExpDate=end,IssueDate=start,RegDate=start,GrossPremium='150.00',NetPremium='125.00',InsCo=1,Branch='A',Policy='N-'+str(pid),IsValid=True,**kw)
 t['Fpolicy']=[policy(10,1,day(-20),day(20),NextPolicy=11),policy(11,1,day(-1),day(20),PrPolicy=10),policy(20,2,day(-60),day(-1))]
 t['Fpolicy'][1].update(Category=2,GrossPremium='20.00',NetPremium='20.00')
 t['Fpolicy'][2].update(GrossPremium=None,NetPremium=None)
 t['FCHANGE']=[row('FCHANGE',PolicyCode=10,Code=1,Customer=1,ChEffectiveDate=day(-2),ChExpDate=day(22),PGrossPremium='100.00',ChGrossPremium='20.00',GrossPremium='120.00',PNetPremium='80.00',ChNetPremium='20.00',NetPremium='100.00'),row('FCHANGE',PolicyCode=10,Code=2,Customer=1,ChEffectiveDate=day(5),ChExpDate=day(30),PGrossPremium='120.00',ChGrossPremium='30.00',GrossPremium='150.00',PNetPremium='100.00',ChNetPremium='25.00',NetPremium='125.00')]
 t['FPOCOVER']=[row('FPOCOVER',Policy=10,Object=1,Cover='LIAB',Branch='A',CoveredAmount='100000.00')]
 t['FCHCOVER']=[row('FCHCOVER',Policy=10,Change=1,Object=1,Cover='LIAB',Branch='A',CoveredAmount='200000.00'),row('FCHCOVER',Policy=10,Change=2,Object=1,Cover='LIAB',Branch='A',CoveredAmount='300000.00')]
 t['FPOCOVER'].extend([t['FPOCOVER'][0]|dict(Object=2,Cover='LARGE',CoveredAmount='123456789012.34'),t['FPOCOVER'][0]|dict(Object=3,Cover='ZERO',CoveredAmount='-0.00'),t['FPOCOVER'][0]|dict(Object=4,Cover='OVERFLOW',CoveredAmount='99999999999999999.99')])
 return t,today.isoformat()
def make(t,asof,path,mode='bootstrap',retain=()):
 return b.build_export(t,'native-fixture',(dt.datetime.now(dt.timezone.utc)-dt.timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M:%SZ'),path,as_of=asof,contact_filter=dict(mode=mode,field='Group2',value='TALOS',period_from=asof[:4]+'-01-01',period_to=asof[:4]+'-12-31',include_future=True),retain_ids=retain)
class NativeTests(unittest.TestCase):
 def test_snapshot_and_future_endorsement(self):
  t,day=fixture()
  with tempfile.TemporaryDirectory() as d:
   out=make(t,day,pathlib.Path(d)/'h');p=next(p for p in out['policies'] if p['external_id']=='10')
   self.assertEqual(p['gross_premium'],'120.00');self.assertEqual(p['net_premium'],'100.00');self.assertEqual(out['coverages'][0]['sum_insured'],'200000.00');self.assertEqual(len(out['customers']),2)
   records=[json.loads(x) for x in (pathlib.Path(d)/'h').read_text().splitlines()];self.assertEqual(sum(x['kind']=='endorsement' for x in records),2);self.assertEqual(sum(x['kind']=='policy' for x in records),3)
 def test_secondary_contact_and_unknown_amount(self):
  t,day=fixture()
  with tempfile.TemporaryDirectory() as d:
   out=make(t,day,pathlib.Path(d)/'h');self.assertEqual(out['customers'][0]['email'],'native1@example.test');self.assertEqual(out['customers'][0]['mobile'],'6941234567');self.assertIsNone(next(p for p in out['policies'] if p['external_id']=='20')['gross_premium'])

 def test_wide_capital_and_negative_zero_match_php_storage(self):
  t,day=fixture()
  with tempfile.TemporaryDirectory() as d:
   out=make(t,day,pathlib.Path(d)/'h');covers={c['label']:c['sum_insured'] for c in out['coverages']}
   self.assertEqual(covers['LARGE'],'123456789012.34');self.assertEqual(covers['ZERO'],'0.00');self.assertIsNone(covers['OVERFLOW'])
   self.assertEqual(out['bluebyte']['quality']['coverage_amount_exceeds_storage'],1)
   rows=[json.loads(s) for s in (pathlib.Path(d)/'h').read_text().splitlines()]
   self.assertTrue(any(r['kind']=='coverage' and r['data'].get('CoveredAmount')=='99999999999999999.99' for r in rows))
 def test_maximum_money_and_excess_source_premiums(self):
  self.assertEqual(b.amount(b.MAX_MONEY),'92233720368547758.07');self.assertEqual(b.amount('-0.00'),'0.00')
  t,day=fixture();t['Fpolicy'][2].update(GrossPremium='99999999999999999.99',NetPremium='99999999999999999.99')
  with tempfile.TemporaryDirectory() as d:
   out=make(t,day,pathlib.Path(d)/'h');p=next(p for p in out['policies'] if p['external_id']=='20')
   self.assertIsNone(p['gross_premium']);self.assertIsNone(p['net_premium'])
   self.assertEqual(out['bluebyte']['quality']['gross_premium_exceeds_storage'],1);self.assertEqual(out['bluebyte']['quality']['net_premium_exceeds_storage'],1)
 def test_new_active_or_future_and_retention(self):
  t,day=fixture();template=t['FCUSTOMR'][1]
  for cid in [3,4,5]:t['FCUSTOMR'].append(template|dict(Code=cid,Description='New '+str(cid),Group2='TALOS' if cid==5 else None))
  t['Fpolicy'].append(t['Fpolicy'][0]|dict(PolicyCode=30,Customer=3,PrPolicy=None,NextPolicy=None,EffectiveDate=(dt.date.fromisoformat(day)+dt.timedelta(days=2)).isoformat(),ExpDate=(dt.date.fromisoformat(day)+dt.timedelta(days=200)).isoformat()))
  t['Fpolicy'].append(t['Fpolicy'][2]|dict(PolicyCode=40,Customer=4))
  with tempfile.TemporaryDirectory() as d:
   out=make(t,day,pathlib.Path(d)/'h','active_policy',['1','2']);self.assertEqual({c['external_id'] for c in out['customers']},{'1','2','3','5'})
 def test_cancelled_new_contact_not_admitted(self):
  t,day=fixture();t['Fpolicy'][0]['CancelDate']=day
  with tempfile.TemporaryDirectory() as d:
   out=make(t,day,pathlib.Path(d)/'h','active_policy');self.assertNotIn('1',{c['external_id'] for c in out['customers']})
 def test_duplicate_source_codes_blocked(self):
  t,day=fixture();t['FCUSTOMR'].append(t['FCUSTOMR'][0])
  with tempfile.TemporaryDirectory() as d:
   with self.assertRaises(ValueError):make(t,day,pathlib.Path(d)/'h')
 def test_conflicting_snapshot_preserved_for_review(self):
  t,day=fixture();t['FCHANGE'][0]['ChGrossPremium']='99.00'
  with tempfile.TemporaryDirectory() as d:
   out=make(t,day,pathlib.Path(d)/'h');self.assertGreater(out['bluebyte']['quality'].get('endorsement_requires_review',0),0)
if __name__=='__main__':
 if len(sys.argv)>2 and sys.argv[1]=='--fixture':
  dest=pathlib.Path(sys.argv[2]);t,day=fixture();out=make(t,day,str(dest)+'.history.ndjson');out['bluebyte']['rule_sha256']='a'*64;dest.write_text(json.dumps(out,ensure_ascii=False));print('fixture ready')
 else:unittest.main()
