"""Loopback-only STARTTLS SMTP sink for integration tests, never a real delivery service."""
import base64,socketserver,ssl,threading
class SinkHandler(socketserver.BaseRequestHandler):
 def handle(self):
  self.request.settimeout(12);stream=self.request.makefile('rwb');authed=False;encrypted=False
  def reply(value):stream.write(value.encode()+b'\r\n');stream.flush()
  reply('220 localhost TALOS test sink')
  try:
   while True:
    raw=stream.readline()
    if not raw:break
    command=raw.decode('utf-8','replace').strip();upper=command.upper()
    if upper.startswith('EHLO'):
     reply('250-localhost');reply('250-STARTTLS');reply('250-AUTH LOGIN PLAIN');reply('250 SIZE 1000000')
    elif upper=='STARTTLS':
     reply('220 Ready to start TLS');stream.close();self.request=self.server.tls.wrap_socket(self.request,server_side=True);stream=self.request.makefile('rwb');encrypted=True
    elif upper.startswith('AUTH LOGIN'):
     args=command.split(' ',2)
     if len(args)==3:username=base64.b64decode(args[2]).decode()
     else:reply('334 VXNlcm5hbWU6');username=base64.b64decode(stream.readline()).decode()
     reply('334 UGFzc3dvcmQ6');password=base64.b64decode(stream.readline()).decode()
     authed=encrypted and username==self.server.username and password==self.server.password
     reply('235 Authentication successful' if authed else '535 Authentication failed')
    elif upper.startswith('AUTH PLAIN'):
     args=command.split(' ',2)
     if len(args)<3:reply('334 ');token=stream.readline().strip()
     else:token=args[2]
     values=base64.b64decode(token).decode().split('\0');authed=encrypted and values[-2:]==[self.server.username,self.server.password]
     reply('235 Authentication successful' if authed else '535 Authentication failed')
    elif upper.startswith('MAIL FROM:'):
     reply('250 Sender accepted' if authed else '530 Authentication required')
    elif upper.startswith('RCPT TO:'):
     reply('250 Recipient accepted' if authed else '530 Authentication required')
    elif upper=='DATA':
     if not authed:reply('530 Authentication required');continue
     reply('354 Send message');lines=[]
     while True:
      line=stream.readline()
      if not line or line==b'.\r\n':break
      lines.append(line)
     self.server.messages.append(b''.join(lines))
     if self.server.drop_after_data:return
     reply('250 Message accepted')
    elif upper=='RSET':reply('250 Reset')
    elif upper=='QUIT':reply('221 Bye');break
    elif upper=='NOOP':reply('250 OK')
    else:reply('500 Unsupported command')
  except (OSError,ssl.SSLError,ValueError):pass
  finally:stream.close()
class TestSMTPServer(socketserver.ThreadingTCPServer):
 allow_reuse_address=True;daemon_threads=True
 def __init__(self,cert,key,password):
  super().__init__(('127.0.0.1',0),SinkHandler);self.messages=[];self.username='smtp-test@example.test';self.password=password;self.drop_after_data=False
  self.tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);self.tls.load_cert_chain(str(cert),str(key))
 def start(self):
  threading.Thread(target=self.serve_forever,daemon=True).start();return self
