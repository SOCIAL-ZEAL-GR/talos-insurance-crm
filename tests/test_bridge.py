import datetime as dt, decimal, importlib.util, pathlib, tempfile, unittest, struct, zlib
spec=importlib.util.spec_from_file_location('bridge',pathlib.Path(__file__).parents[1]/'bin/bridge/bluebyte_bridge.py');b=importlib.util.module_from_spec(spec);spec.loader.exec_module(b)
class FakeCursor:
    def execute(self,q,args=()):
        self.q=q;self.args=args
    def fetchall(self):
        if '[dbo].[Customers]' in self.q:return [{'external_id':'C001','full_name':'Synthetic','__key':12}]
        if '[dbo].[Policies]' in self.q:return [{'external_id':'P1','customer_external_id':12,'number':'N1','expires_on':dt.date(2026,12,31),'gross_premium':decimal.Decimal('240.10'),'insurer':3,'__key':21}]
        if '[dbo].[Insurers]' in self.q:return [{'k':3,'v':'Synthetic insurer'}]
        if '[dbo].[Coverage]' in self.q:return [{'policy_external_id':21,'label':'Liability','sum_insured':decimal.Decimal('100000.00')}]
        if '[dbo].[Addresses]' in self.q:return [{'customer_external_id':12,'phone':'2100000000'}]
        raise AssertionError(self.q)
class BridgeTests(unittest.TestCase):
    def meta(self):
        fields={'Customers':['ID','Code','Name'],'Policies':['ID','Code','Customer','Number','EndDate','Premium','Insurer'],'Insurers':['ID','Name'],'Coverage':['Policy','Name','Amount'],'Addresses':['Customer','Phone']}
        return {'columns':[{'schema_name':'dbo','table_name':t,'column_name':c} for t,cols in fields.items() for c in cols]}
    def mapping(self):
        return {'customers':{'table':'dbo.Customers','key_column':'ID','columns':{'external_id':'Code','full_name':'Name'}},'policies':{'table':'dbo.Policies','key_column':'ID','columns':{'external_id':'Code','customer_external_id':'Customer','number':'Number','expires_on':'EndDate','gross_premium':'Premium','insurer':'Insurer'}},'lookups':{'insurer':{'table':'dbo.Insurers','key':'ID','label':'Name'}},'coverages':{'table':'dbo.Coverage','columns':{'policy_external_id':'Policy','label':'Name','sum_insured':'Amount'}},'addresses':{'table':'dbo.Addresses','columns':{'customer_external_id':'Customer','phone':'Phone'}}}
    def test_relations_and_money(self):
        v=b.export_data(FakeCursor(),self.mapping(),self.meta(),'bluebyte','2026-01-01T10:00:00Z')
        self.assertEqual(v['policies'][0]['customer_external_id'],'C001');self.assertEqual(v['policies'][0]['gross_premium'],'240.10');self.assertEqual(v['policies'][0]['insurer'],'Synthetic insurer');self.assertEqual(v['coverages'][0]['policy_external_id'],'P1');self.assertEqual(v['customers'][0]['phone'],'2100000000')
    def test_unmapped_table_rejected(self):
        m=self.mapping();m['customers']['table']='dbo.Customers; DROP TABLE policies'
        with self.assertRaises(b.BridgeError):b.export_data(FakeCursor(),m,self.meta(),'bluebyte','2026-01-01T10:00:00Z')
    def test_unmapped_column_rejected(self):
        m=self.mapping();m['policies']['columns']['number']='Missing'
        with self.assertRaises(b.BridgeError):b.export_data(FakeCursor(),m,self.meta(),'bluebyte','2026-01-01T10:00:00Z')
    def test_unapproved_filter_rejected(self):
        m=self.mapping();m['policies']['filters']=[{'sql':'1=1'}]
        with self.assertRaises(b.BridgeError):b.export_data(FakeCursor(),m,self.meta(),'bluebyte','2026-01-01T10:00:00Z')
    def test_no_implicit_money_rounding(self):
        with self.assertRaises(b.BridgeError):b.money(decimal.Decimal('240.105'))
    def test_backup_stream(self):
        with tempfile.TemporaryDirectory() as d:
            source=pathlib.Path(d)/'input.bck';out=pathlib.Path(d)/'generated.bak';name=b'C:\\demo\\db.bak';data=b'TAPE'+b'physical-sql-backup';stamp=1700000000;listing=name+b'\t'+str(stamp).encode()+b'='+str(len(data)).encode()+b'\r\n'
            def entry(n,v,raw=False):
                payload=v if raw else zlib.compress(v);length=2**32-len(payload) if raw else len(payload)
                return struct.pack('<I',len(n))+n+struct.pack('<I',stamp)+b'EC2\0'+struct.pack('<I',length)+payload+struct.pack('<I',0)
            content=struct.pack('<I',15)+b'BlueByte Backup'+struct.pack('<Q',stamp*1000)+entry(b'FILE:LIST',listing)+entry(name,data,True)+struct.pack('<I',0);source.write_bytes(content)
            v=b.read_bluebyte(source,out,'db.bak');self.assertEqual(out.read_bytes(),data);self.assertEqual(v['databases'][0]['bytes'],len(data))
            source.write_bytes(content[:-4])
            with self.assertRaises(b.BridgeError):b.read_bluebyte(source,out,'db.bak')
if __name__=='__main__':unittest.main()
