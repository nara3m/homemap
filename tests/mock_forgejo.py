# Minimal stand-in for the Forgejo endpoints api.php uses.
import json,base64,hashlib,re
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
from urllib.parse import urlparse,parse_qs,unquote
files={}; commits=[]
def sha(b): return hashlib.sha1(b).hexdigest()
class H(BaseHTTPRequestHandler):
    def log_message(self,*a): pass
    def send(self,code,obj):
        b=json.dumps(obj).encode(); self.send_response(code); self.send_header('Content-Type','application/json'); self.end_headers(); self.wfile.write(b)
    def handle_any(self):
        if self.headers.get('Authorization')!='token T': return self.send(401,{})
        u=urlparse(self.path); q=parse_qs(u.query); p=unquote(u.path).replace('/api/v1/repos/me/home','')
        body=json.loads(self.rfile.read(int(self.headers.get('Content-Length') or 0)) or b'{}')
        if p=='/branches/main': return self.send(200,{})
        if p=='/contents/apartments':
            l=[{'name':k.split('/')[-1]} for k in files]
            return self.send(200 if l else 404,l)
        if p=='/commits':
            path=q['path'][0]
            return self.send(200,[{'sha':c['sha'],'commit':{'message':c['msg'],'author':{'name':c['who'],'date':c['date']}}} for c in reversed(commits) if c['path']==path])
        if p.startswith('/contents/'):
            path=p[len('/contents/'):]; ref=q.get('ref',['main'])[0]
            if self.command=='GET':
                data=files.get(path) if ref=='main' else next((c['data'] for c in commits if c['sha']==ref and c['path']==path),None)
                if data is None: return self.send(404,{})
                return self.send(200,{'content':base64.b64encode(data).decode(),'sha':sha(data)})
            cur=files.get(path)
            if self.command=='POST' and cur is not None: return self.send(422,{})
            if self.command in('PUT','DELETE') and (cur is None or sha(cur)!=body.get('sha')): return self.send(409,{})
            if self.command=='DELETE': del files[path]; return self.send(200,{})
            data=base64.b64decode(body['content']); files[path]=data
            commits.append({'sha':sha(data+str(len(commits)).encode()),'path':path,'data':data,'msg':body['message'],'who':body['author']['name'],'date':'2026-12-30T22:00:00Z'})
            return self.send(201,{'content':{'sha':sha(data)}})
        self.send(404,{})
    do_GET=do_POST=do_PUT=do_DELETE=handle_any
ThreadingHTTPServer(('127.0.0.1',8701),H).serve_forever()
