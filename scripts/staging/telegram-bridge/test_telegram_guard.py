import hashlib
import json
from unittest import TestCase, main, mock
import telegram_guard as g

A = g.Identity('primary','100:'+'a'*32,'100:'+'b'*32)
B = g.Identity('seller','200:'+'c'*32,'200:'+'d'*32)

def message(actor=91, sender=91, chat_type='private', text='/start'):
    return {'update_id': 10, 'message': {'chat': {'id':actor,'type':chat_type}, 'from':{'id':sender,'is_bot':False}, 'text':text}}

def callback(actor=91, sender=91, query='1234'):
    return {'update_id': 11,'callback_query':{'message':{'chat':{'id':actor,'type':'private'}},'from':{'id':sender,'is_bot':False},'data':'menu','id':query}}

class GuardTest(TestCase):
    def setUp(self): self.guard=g.Guard([A,B],[91],['https://staging.example.test'])
    def rejects(self, fn, *args):
        with self.assertRaises(g.Denied): fn(*args)
    def test_offline_miniapp_button_does_not_block_safe_welcome(self):
        markup={'inline_keyboard':[[{'text':'Offline Mini App','web_app':{'url':'https://localhost/app/'}},{'text':'Account','callback_data':'accountbtn'}]]}
        _,_,safe=self.guard.authorize(A.alias,'sendMessage',{'chat_id':91,'text':'welcome','reply_markup':json.dumps(markup)})
        self.assertEqual(safe['reply_markup'],{'inline_keyboard':[[{'text':'Account','callback_data':'accountbtn'}]]})
        markup['inline_keyboard'][0][0]['web_app']['url']='https://production.example.test/app/'
        self.rejects(self.guard.authorize,A.alias,'sendMessage',{'chat_id':91,'text':'welcome','reply_markup':json.dumps(markup)})
    def test_identity(self):
        reply={'ok':True,'result':{'is_bot':True,'id':100,'username':'StageBot'}}
        self.rejects(A.verify, reply)
        with mock.patch.dict(g.PINS,{'primary':hashlib.sha256(b'stagebot').hexdigest()}):
            A.verify(reply)
            self.rejects(A.verify,{'ok':True,'result':{'is_bot':True,'id':200,'username':'StageBot'}})
    def test_empty_allowlist(self): self.rejects(g.Guard,[A,B],[])
    def test_live_token_not_alias(self): self.rejects(g.Guard,[g.Identity('primary',A.token,A.token),B],[91])
    def test_privacy(self):
        self.assertEqual(self.guard.accept_update(A.alias,message()),91)
        for update in (message(92,92),message(91,92),message(91,91,'group'),message(text=''),{'update_id':10,'pre_checkout_query':{}}, {'update_id':10,'message':{**message()['message'],'successful_payment':{}}}):
            self.rejects(self.guard.accept_update,A.alias,update)
    def test_callbacks_bound_to_bot(self):
        self.rejects(self.guard.authorize,A.alias,'answerCallbackQuery',{'callback_query_id':'1234'})
        self.guard.accept_update(A.alias,callback())
        self.guard.authorize(A.alias,'answerCallbackQuery',{'callback_query_id':'1234'})
        self.rejects(self.guard.authorize,B.alias,'answerCallbackQuery',{'callback_query_id':'1234'})
        self.rejects(self.guard.accept_update,B.alias,callback(91,92))
    def test_outbound(self):
        identity,method,data=self.guard.authorize(B.alias,'sendMessage',{'chat_id':'91','text':'hello'})
        self.assertEqual((identity,method),(B,'sendmessage'))
        self.assertTrue(data['protect_content']); self.assertEqual(data['link_preview_options'],{'is_disabled':True})
        for alias,method,fields in ((A.token,'sendMessage',{'chat_id':91,'text':'test'}),(A.alias,'sendMessage',{'chat_id':92,'text':'test'}),(A.alias,'setWebhook',{}),(A.alias,'getUpdates',{}),(A.alias,'forwardMessage',{}),(A.alias,'sendInvoice',{}),(A.alias,'sendMessage',{'chat_id':91,'text':'test','allow_paid_broadcast':True}),(A.alias,'sendMessage',{'chat_id':91,'text':'test','unknown':True}),(A.alias,'editMessageText',{'chat_id':91,'text':'test'})):
            self.rejects(self.guard.authorize,alias,method,fields)
    def test_links(self):
        self.guard.authorize(A.alias,'sendMessage',{'chat_id':91,'text':'test','reply_markup':{'inline_keyboard':[[{'text':'shop','web_app':{'url':'https://staging.example.test/app'}}]]}})
        for button in ({'url':'https://production.example.test/app'},{'web_app':{'url':'https://staging.example.test.evil.test/app'}},{'pay':True},{'switch_inline_query':'secret'},{'url':'https://staging.example.test@evil.test/app'}):
            self.rejects(self.guard.authorize,A.alias,'sendMessage',{'chat_id':91,'text':'test','reply_markup':{'inline_keyboard':[[button]]}})
    def test_parse(self):
        self.assertEqual(g.parse_body('application/json',b'{"chat_id":91,"text":"hello"}'),{'chat_id':91,'text':'hello'})
        self.assertEqual(g.parse_body('application/x-www-form-urlencoded',b'chat_id=91&text=hello'),{'chat_id':'91','text':'hello'})
        payload=b'--sep\r\nContent-Disposition: form-data; name="chat_id"\r\n\r\n91\r\n--sep\r\nContent-Disposition: form-data; name="text"\r\n\r\nhello\r\n--sep--\r\n'
        self.assertEqual(g.parse_body('multipart/form-data; boundary=sep',payload),{'chat_id':'91','text':'hello'})
        for content,body in [('application/json',b'{"chat_id":91,"chat_id":92}'),('application/x-www-form-urlencoded',b'chat_id=91&chat_id=92'),('application/json',b'[]'),('application/json',b'{"x":NaN}'),('multipart/form-data; boundary=sep',payload.replace(b'name="text"',b'name="text"; filename="data.txt"')),('text/plain',b'hello')]:
            self.rejects(g.parse_body,content,body)
if __name__=='__main__': main()
