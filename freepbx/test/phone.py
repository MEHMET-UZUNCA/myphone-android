"""Tiny SIP phone. phone.py <ext> <port> [asleep|desk] : asleep = only registers once woken up by fake APNs"""
import os,socket,sys,re,hashlib,json,time,threading,random
ext,port,mode=sys.argv[1],int(sys.argv[2]),sys.argv[3]; delay=float(sys.argv[4]) if len(sys.argv)>4 else 1.5
T0=time.time()
# In one write, as several phones share the same log
log=lambda *a:os.write(1,(" ".join(map(str,(f"{time.time():.1f} {ext}/{mode}",*a)))+"\n").encode())
md5=lambda s:hashlib.md5(s.encode()).hexdigest(); P=('127.0.0.1',int(os.environ.get('PBX_PORT','5060')))
s=socket.socket(socket.AF_INET,socket.SOCK_DGRAM); s.bind(('127.0.0.1',port)); n=[0]; cur={}; last={}
def req(method,uri,to,extra='',body='',auth=None,cseq=None,cid=None):
    n[0]+=1; cseq=cseq or n[0]; cid=cid or f"c{random.random()}"
    a=''
    if auth:
        realm=re.search('realm="(.*?)"',auth)[1]; nonce=re.search('nonce="(.*?)"',auth)[1]; op=re.search('opaque="(.*?)"',auth); 
        resp=md5(f"{md5(f'{ext}:{realm}:pw{ext}')}:{nonce}:00000001:ab:auth:{md5(method+':'+uri)}")
        a=f'Authorization: Digest username="{ext}",realm="{realm}",nonce="{nonce}",uri="{uri}",response="{resp}",qop=auth,nc=00000001,cnonce="ab",algorithm=MD5'+(f',opaque="{op[1]}"' if op else '')+'\r\n'
    m=f"{method} {uri} SIP/2.0\r\nVia: SIP/2.0/UDP 127.0.0.1:{port};branch=z9hG4bK{random.random()};rport\r\nMax-Forwards: 70\r\nFrom: <sip:{ext}@127.0.0.1>;tag=t{ext}\r\nTo: <{to}>\r\nCall-ID: {cid}\r\nCSeq: {cseq} {method}\r\n{a}{extra}Content-Length: {len(body)}\r\n\r\n{body}"
    if method=='INVITE': last['m']='\r\n'.join([f'CANCEL {uri} SIP/2.0']+[l for l in m.split('\r\n') if l.split(':')[0] in('Via','From','To','Call-ID','Max-Forwards')]+[f'CSeq: {cseq} CANCEL','Content-Length: 0','',''])
    s.sendto(m.encode(),P); cur[cid]=(method,uri,to,extra,body); return cid
def register(par=''):
    req('REGISTER','sip:127.0.0.1',f'sip:{ext}@127.0.0.1',f'Contact: <sip:{ext}@127.0.0.1:{port}{par}>\r\nExpires: 300\r\n')
sdp=f"v=0\r\no=- 1 1 IN IP4 127.0.0.1\r\ns=-\r\nc=IN IP4 127.0.0.1\r\nt=0 0\r\nm=audio {port+1} RTP/AVP 0\r\n"
def call(to): req('INVITE',f'sip:{to}@127.0.0.1',f'sip:{to}@127.0.0.1',f'Contact: <sip:{ext}@127.0.0.1:{port}>\r\nContent-Type: application/sdp\r\n',sdp); log('calls',to)
def cancel():
    return last['m']
def pushes():
    u=socket.socket(socket.AF_INET,socket.SOCK_DGRAM); u.bind(('127.0.0.1',5997))
    while 1:
        d=json.loads(u.recv(9999)); log('PUSH',d['myphone']); time.sleep(delay); register(';mp='+d['myphone']['id'])
if mode=='asleep': threading.Thread(target=pushes,daemon=True).start()
elif mode=='stale': register(';mp=1')
else: register()
if mode.startswith('call'): time.sleep(.5); call(mode[4:])
if mode.startswith('call') and len(sys.argv)>4: threading.Timer(delay,lambda:(log('hangs up'),[s.sendto(m.encode(),P) for m in [cancel()]])).start()
while 1:
    d=s.recv(9999).decode(errors='replace'); h=lambda k:re.search(rf'(?im)^{k}: (.*?)\r$',d)
    f=d.split('\r\n')[0]; cid=h('Call-ID')[1]
    if f.startswith('SIP/2.0 401'):
        if cid in cur and not cid.endswith('!'):
            c=cur[cid]
            if c[0]=='INVITE': s.sendto(f"ACK {c[1]} SIP/2.0\r\nVia: {h('Via')[1]}\r\nFrom: {h('From')[1]}\r\nTo: {h('To')[1]}\r\nCall-ID: {cid}\r\nCSeq: {h('CSeq')[1].split()[0]} ACK\r\nContent-Length: 0\r\n\r\n".encode(),P)
            req(*c,auth=h('WWW-Authenticate')[1],cid=cid)
    elif f.startswith('SIP/2.0'):
        if 'INVITE' in h('CSeq')[1]:
            log('<-',f)
            if ' 200' in f:
                s.sendto(f"ACK sip:x@127.0.0.1 SIP/2.0\r\nVia: SIP/2.0/UDP 127.0.0.1:{port};branch=z9hG4bKa{random.random()}\r\nFrom: {h('From')[1]}\r\nTo: {h('To')[1]}\r\nCall-ID: {cid}\r\nCSeq: {h('CSeq')[1].split()[0]} ACK\r\nContent-Length: 0\r\n\r\n".encode(),P); log('CONNECTED')
    else:
        m=f.split()[0]
        def rep(code,ex='',b=''):
            v='\r\n'.join('Via: '+x for x in re.findall(r'(?im)^Via: (.*?)\r$',d))
            s.sendto(f"SIP/2.0 {code}\r\n{v}\r\nFrom: {h('From')[1]}\r\nTo: {h('To')[1]};tag=u{ext}\r\nCall-ID: {cid}\r\nCSeq: {h('CSeq')[1]}\r\nContact: <sip:{ext}@127.0.0.1:{port}>\r\n{ex}Content-Length: {len(b)}\r\n\r\n{b}".encode(),P)
        if m=='INVITE' and cid not in cur and not cur.setdefault('b',0):
            cur[cid]=1; x=h('X-MyPhone-Call'); log('RINGS id=',x and x[1],'from',h('From')[1][:40]); rep('180 Ringing')
            if mode!='desk': time.sleep(1); rep('200 OK','Content-Type: application/sdp\r\n',sdp)
        elif m in('BYE','CANCEL','OPTIONS','NOTIFY'): log(m); rep('200 OK')
