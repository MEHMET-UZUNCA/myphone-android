const h=require('http2'),c=require('crypto'),fs=require('fs'),d=require('dgram').createSocket('udp4');
const pub=c.createPublicKey(fs.readFileSync(process.argv[2]));
h.createServer((q,r)=>{let b='';q.on('data',x=>b+=x);q.on('end',()=>{const [a,p,s]=(q.headers.authorization||'').replace('bearer ','').split('.');
 const ok=c.verify('sha256',Buffer.from(a+'.'+p),{key:pub,dsaEncoding:'ieee-p1363'},Buffer.from(s,'base64url'));
 const gone=q.url.endsWith('dead'.repeat(16)); console.log(ok?'JWT-OK':'JWT-BAD',q.headers['apns-topic'],q.headers['apns-push-type'],q.url.slice(0,20),b);
 r.writeHead(gone?410:ok?200:403);r.end(gone?'{"reason":"Unregistered"}':'');
 if(ok&&!gone){d.send(b,5997,'127.0.0.1')}})}).listen(5998,'127.0.0.1');
