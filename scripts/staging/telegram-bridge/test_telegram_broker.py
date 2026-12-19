import hashlib
from unittest import TestCase, main, mock
import telegram_guard as g
from telegram_broker import Broker
from test_telegram_guard import A,B,message

class FakeProvider:
    def __init__(self): self.calls=[]; self.updates=[]; self.webhook=''; self.alter=False
    def call(self, identity, method, fields):
        self.calls.append((identity.role,method,fields))
        if method=='getMe': return {'ok':True,'result':{'is_bot':True,'id':int(identity.token.split(':')[0]),'username':identity.role+'Bot' if not self.alter else 'wrong'}}
        if method=='getWebhookInfo': return {'ok':True,'result':{'url':self.webhook}}
        if method=='getUpdates': return {'ok':True,'result':self.updates}
        return {'ok':True,'result':{'message_id':7}}

class BrokerTest(TestCase):
    def setUp(self):
        self.provider=FakeProvider(); self.delivered=[]; self.allow=True
        self.broker=Broker(g.Guard([A,B],[91]),self.provider,self.deliver)
    def deliver(self,identity,update): self.delivered.append((identity.role,update['update_id'])); return self.allow
    def verify(self):
        with mock.patch.dict(g.PINS,{i:hashlib.sha256((i+'bot').encode()).hexdigest() for i in ('primary','seller')}): self.broker.verify()
    def test_requires_verified_both(self):
        with self.assertRaises(g.Denied): self.broker.outbound('/bot'+A.alias+'/getMe','application/json',b'{}')
        self.verify(); self.assertTrue(self.broker.ready)
        self.provider.webhook='https://existing.example.test'
        with self.assertRaises(g.Denied): self.verify()
        self.assertFalse(self.broker.ready)
        self.assertFalse(any(method.lower() in ('setwebhook','deletewebhook') for _,method,_ in self.provider.calls))
    def test_unexpected_identity(self):
        self.provider.alter=True
        with self.assertRaises(g.Denied): self.verify()
        self.assertFalse(self.broker.ready)
    def test_poll_rejects_non_tester_and_retries_failed_delivery(self):
        self.verify(); self.provider.updates=[{**message(92,92),'update_id':5},{**message(),'update_id':6}]; self.allow=False
        self.assertEqual(self.broker.poll_once(A.alias,0),0); self.assertEqual(self.broker.offset[A.alias],6); self.assertEqual(self.delivered,[('primary',6)])
        self.allow=True
        self.assertEqual(self.broker.poll_once(A.alias,0),1); self.assertEqual(self.broker.offset[A.alias],7)
        self.assertEqual(self.broker.poll_once(A.alias,0),0)
        self.assertEqual(self.broker.offset[B.alias],0)
    def test_outbound_exact_alias_and_recipient(self):
        self.verify(); self.broker.outbound('/bot'+B.alias+'/sendMessage','application/json',b'{"chat_id":91,"text":"hello"}')
        role,method,body=self.provider.calls[-1]; self.assertEqual((role,method),('seller','sendmessage')); self.assertTrue(body['protect_content'])
        n=len(self.provider.calls)
        for path,body in [('/bot'+B.token+'/sendMessage',b'{"chat_id":91,"text":"hello"}'),('/bot'+A.alias+'/sendMessage',b'{"chat_id":92,"text":"hello"}'),('/bot'+A.alias+'/setWebhook',b'{}'),('/bot'+A.alias+'/sendMessage?x=1',b'{"chat_id":91,"text":"hello"}')]:
            with self.assertRaises(g.Denied): self.broker.outbound(path,'application/json',body)
        self.assertEqual(len(self.provider.calls),n)
    def test_role_observation_preserves_aggregate_and_independent_delivery(self):
        aggregate=[]; scoped=[]
        self.broker.observe=aggregate.append
        self.broker.observe_role=lambda role,event: scoped.append((role,event))
        self.verify()
        for identity in (A,B):
            self.provider.updates=[{**message(),'update_id':5}]
            self.assertEqual(self.broker.poll_once(identity.alias,0),1)
            self.broker.outbound('/bot'+identity.alias+'/sendMessage','application/json',b'{"chat_id":91,"text":"hello"}')
        events=['UPDATE_ACCEPTED','APP_DELIVERY_OK','OUTBOUND_MESSAGE_OK']
        self.assertEqual(aggregate, events*2)
        self.assertEqual(scoped,[(role,event) for role in ('primary','seller') for event in events])

if __name__=='__main__': main()
