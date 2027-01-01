"""End-to-end test: builds the app, runs it against a stand-in git server, and drives it in a browser.
Needs: php, python3, playwright with chromium.  Run:  python3 tests/e2e.py [local|forgejo]"""
import atexit, base64, hmac, re, struct, gzip, hashlib, io, json, os, pathlib, shutil, subprocess, sys, tarfile, tempfile, threading, time
from http.server import BaseHTTPRequestHandler, SimpleHTTPRequestHandler, ThreadingHTTPServer
from functools import partial
from playwright.sync_api import sync_playwright, expect

ROOT = pathlib.Path(__file__).resolve().parent.parent
TMP = pathlib.Path(tempfile.mkdtemp())
U = 'http://127.0.0.1:8702/'
errors = []
STORAGE = sys.argv[1] if len(sys.argv) > 1 else 'local'
koofr_files = {}


def build(version, out):
    subprocess.run([sys.executable, str(ROOT / 'build.py'), version, str(out)], check=True)


build('v1.1', TMP / 'old')
build('v1.2', TMP / 'new')
app = TMP / 'old/homemap'
release = {'data': (TMP / 'new/homemap.tar.gz').read_bytes(), 'sig': None}


def totp(secret, step):
    key = base64.b32decode(secret + '=' * (-len(secret) % 8))
    h = hmac.new(key, struct.pack('>Q', step), hashlib.sha1).digest()
    o = h[19] & 15
    return f'{(struct.unpack(">I", h[o:o+4])[0] & 0x7fffffff) % 1000000:06d}'


class Release(BaseHTTPRequestHandler):
    def log_message(self, *a): pass

    # Stand-in for Koofr's WebDAV.
    def dav(self):
        body = self.rfile.read(int(self.headers.get('Content-Length') or 0))
        ok = self.headers.get('Authorization') == 'Basic ' + base64.b64encode(b'me@example.com:app-pass').decode()
        if ok and self.command == 'PUT': koofr_files[self.path] = body
        self.send_response(201 if ok else 401); self.send_header('Content-Length', '0'); self.end_headers()

    do_PUT = do_MKCOL = dav

    def do_GET(self):
        data = release['sig'] if self.path.endswith('.sig') else release['data']
        if self.path.endswith('/releases/latest'):
            assets = [{'name': 'homemap.tar.gz', 'browser_download_url': 'http://127.0.0.1:8703/dl/homemap.tar.gz',
                       'digest': 'sha256:' + hashlib.sha256(release['data']).hexdigest()}]
            if release['sig']:
                assets.append({'name': 'homemap.tar.gz.sig', 'browser_download_url': 'http://127.0.0.1:8703/dl/homemap.tar.gz.sig'})
            data = json.dumps({'tag_name': 'v1.2', 'body': 'Test release', 'assets': assets}).encode()
        self.send_response(200); self.end_headers(); self.wfile.write(data)


def serve(port, handler):
    server = ThreadingHTTPServer(('127.0.0.1', port), handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()


class Quiet(SimpleHTTPRequestHandler):
    def log_message(self, *a): pass


serve(8703, Release)
serve(8704, partial(Quiet, directory=str(TMP / 'new/demo')))
(app / 'private/config.php').write_text("""<?php return ['storage'=>'""" + STORAGE + """','forgejo_url'=>'http://127.0.0.1:8701','repo'=>'me/home',
'branch'=>'main','token'=>'T','setup_key'=>'test-setup-key-123','update_repo'=>'me/app',
'backup_passphrase'=>'correct horse battery staple',
'update_api'=>'http://127.0.0.1:8703','koofr_url'=>'http://127.0.0.1:8703/dav','koofr_email'=>'me@example.com','koofr_app_password'=>'app-pass','update_prefix'=>'http://127.0.0.1:8703/dl/'];""")
procs = [subprocess.Popen([sys.executable, str(ROOT / 'tests/mock_forgejo.py')]),
         subprocess.Popen(['php', '-S', '127.0.0.1:8702', '-t', str(app / 'www')], env={**os.environ, 'PHP_CLI_SERVER_WORKERS': '4'},
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)]
atexit.register(lambda: [p.kill() for p in procs])
time.sleep(1)


def evil_release():
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode='w:gz', format=tarfile.USTAR_FORMAT) as tar:
        info = tarfile.TarInfo('homemap/www/../../private/x.php'); info.size = 5
        tar.addfile(info, io.BytesIO(b'<?php'))
    return buf.getvalue()


def dlg(pg, ok='Save', **f):
    for label,v in f.items():
        el=pg.locator('dialog label',has_text=label.replace('_',' ')).locator('input,select').first
        if el.evaluate('e=>e.tagName')=='SELECT': el.select_option(label=v)
        else: el.fill(v)
    pg.locator('dialog button',has_text=ok).click(); expect(pg.locator('dialog')).to_be_hidden()
def btn(pg,name): return pg.get_by_role('button',name=name,exact=True)
def login(pg,u,p):
    pg.goto(U); pg.get_by_label('Username').fill(u); pg.get_by_label('Password').fill(p); btn(pg,'Sign in').click()
def add(pg,n,q='1'):
    pg.get_by_role('textbox',name='Item name').fill(n); pg.get_by_role('spinbutton',name='Quantity').fill(q); btn(pg,'Add').click()
    expect(pg.locator('ul.list li',has_text=n)).to_be_visible()
with sync_playwright() as p:
    b=p.chromium.launch()
    def page(w=1200,h=850):
        pg=b.new_context(viewport={'width':w,'height':h}).new_page()
        pg.on('pageerror',lambda e:errors.append(str(e)))
        pg.on('console',lambda m:m.type=='error' and 'Failed to load resource' not in m.text and errors.append(m.text))
        pg.on('dialog',lambda d:d.accept())
        return pg
    a=page(); a.goto(U)
    a.get_by_label('Setup key').fill('test-setup-key-123'); a.get_by_label('Username').fill('admin'); a.get_by_label('Password').fill('admin-password-1'); btn(a,'Create admin').click()
    # ---- admins must enrol a second factor before anything else ----
    expect(btn(a,'Set up two-factor sign-in')).to_be_visible()
    assert a.evaluate("async()=>(await fetch('api.php?a=load')).status")==403
    btn(a,'Set up two-factor sign-in').click(); a.locator('dialog input').fill('admin-password-1'); a.locator('dialog button',has_text='Continue').click()
    expect(a.get_by_text('Add this key to your authenticator app')).to_be_visible()
    expect(a.locator('dialog a')).to_have_attribute('href', re.compile('^otpauth://totp/'))
    secret=a.locator('dialog input').first.input_value().replace(' ','')
    used=totp(secret,int(time.time()//30))
    a.locator('dialog label',has_text='Then enter').locator('input').fill(used); a.locator('dialog button',has_text='Turn on').click()
    expect(a.locator('#recovery')).to_be_visible(); recovery=a.locator('#recovery').inner_text().split()
    assert len(recovery)==8
    btn(a,'I saved them').click()
    k=page(); k.goto(U)
    signin="async b=>{const r=await fetch('api.php?a=login',{method:'POST',headers:{'X-Requested-With':'homemap'},body:JSON.stringify(b)});return [r.status,await r.json()]}"
    creds={'username':'admin','password':'admin-password-1'}
    assert k.evaluate(signin,creds)==[200,{'needCode':True}]
    assert k.evaluate("async()=>(await fetch('api.php?a=load')).status")==401                 # password alone is not enough
    assert k.evaluate(signin,{**creds,'code':used})[0]==401                                    # a used code cannot be replayed
    assert k.evaluate(signin,{**creds,'code':'000000' if used!='000000' else '111111'})[0]==401
    btn(a,'Add an apartment').click(); dlg(a,Name='City flat')
    for n in ('Bedroom',):
        btn(a,'+ Room').click(); dlg(a,Room_name=n)
    btn(a,'+ Shelf').click(); dlg(a,Shelf_name='White shelf',Number_of_levels='3')
    expect(a.locator('rect.shelf')).to_have_count(1)
    # drag shelf, check saved and persisted
    r=a.locator('rect.shelf').bounding_box(); a.mouse.move(r['x']+10,r['y']+r['height']/2); a.mouse.down(); a.mouse.move(r['x']+10,r['y']+90,steps=5); a.mouse.up()
    expect(a.locator('.split ul.list').first).to_be_visible(); a.wait_for_timeout(500)
    y=float(a.locator('rect.shelf').get_attribute('y')); assert y>0.5,y
    btn(a,'+ Section').click() if False else a.get_by_role('button',name='+ Section').first.click(); a.wait_for_timeout(300)
    btn(a,'Done building').click(); a.locator('rect.shelf').click()
    a.get_by_role('button',name='+ Box').first.click(); dlg(a,Box_name='Cables')
    add(a,'HDMI cable','2'); add(a,'<img src=x onerror=alert(1)>')
    # users
    btn(a,'Users').click()
    for u,role in (('viewer','View only'),('editor','Can edit'),('nobody','No access')):
        btn(a,'+ User').click(); dlg(a,Username=u,Password=u+'-password-1',City_flat=role,Your_own='admin-password-1'); expect(a.locator('li',has_text=u)).to_be_visible()
    v=page(390,800); login(v,'viewer','viewer-password-1'); v.locator('rect.shelf').click(); v.get_by_role('button',name='📦 Cables').click()
    expect(v.locator('li',has_text='HDMI cable')).to_be_visible()
    assert v.get_by_role('button',name='Edit layout').count()==0 and btn(v,'Add').count()==0 and btn(v,'Users').count()==0
    for act,body in (('save','{id:x[0].id,sha:x[0].sha,data:x[0].data}'),('create','{data:{}}'),('user_save','{username:"viewer",admin:true}')):
        st=v.evaluate(f"async()=>{{const x=await (await fetch('api.php?a=load')).json();return (await fetch('api.php?a={act}',{{method:'POST',headers:{{'X-Requested-With':'homemap'}},body:JSON.stringify({body})}})).status}}")
        assert st==403,(act,st)
    assert v.evaluate("async()=>(await fetch('api.php?a=users')).status")==403
    assert v.evaluate("document.documentElement.scrollWidth<=390")
    v.screenshot(path=str(TMP/'phone.png'),full_page=True)
    n=page(); login(n,'nobody','nobody-password-1'); expect(n.get_by_text('Ask an admin')).to_be_visible()
    # editor saves while admin holds a stale copy: both changes must survive
    e=page(); login(e,'editor','editor-password-1'); e.locator('rect.shelf').click(); e.get_by_role('button',name='📦 Cables').click(); add(e,'USB charger')
    btn(a,'Home').click(); a.get_by_role('button',name='📦 Cables').click(); add(a,'Ethernet cable')
    expect(a.locator('li',has_text='USB charger')).to_be_visible()
    a.get_by_role('searchbox').fill('charger'); expect(a.get_by_text('1 found')).to_be_visible(); btn(a,'Show').click(); expect(a.locator('li',has_text='USB charger')).to_be_visible()
    a.screenshot(path=str(TMP/'after.png'),full_page=True)
    btn(a,'History').click(); a.locator('li',has_text='USB charger').get_by_role('button',name='Details').click()
    expect(a.get_by_text('Added: "USB charger"')).to_be_visible()
    a.locator('li',has_text='USB charger').get_by_role('button',name='Restore this version').click(); expect(a.locator('#toast')).to_have_text('Restored.')
    # removed user loses access immediately
    btn(a,'Users').click(); a.locator('li',has_text='viewer').get_by_role('button',name='Delete').click(); dlg(a,ok='Delete user',Your_password='admin-password-1'); a.wait_for_timeout(400)
    assert v.evaluate("async()=>(await fetch('api.php?a=load')).status")==401
    # ---- admin page: health, backup, restore, update, rollback ----
    btn(a,'Admin').click(); expect(a.get_by_text('Installed: v1.1')).to_be_visible()
    assert a.get_by_text('✗ Problem').count()==1   # only HTTPS, which the test server lacks
    btn(a,'Back up to Koofr').click(); expect(a.locator('#toast')).to_contain_text('Saved to Koofr')
    (path, sent), = koofr_files.items()
    assert re.fullmatch(r'/dav/HomeInventory/\d{8}_\d{4}_HomeInventory_Backup\.json', path), path
    assert json.loads(sent)['homemapEncrypted'] == 1 and b'HDMI' not in sent and b'hash' not in sent
    expect(a.get_by_text('Last Koofr backup')).to_be_visible()
    btn(a,'Download backup').click()
    with a.expect_download() as d: dlg(a,ok='Download',Your_password='admin-password-1')
    backup=d.value.path().read_bytes(); assert json.loads(backup)['homemapEncrypted']==1 and b'HDMI' not in backup
    btn(a,'Users').click(); a.locator('li',has_text='nobody').get_by_role('button',name='Delete').click(); dlg(a,ok='Delete user',Your_password='admin-password-1'); expect(a.locator('li',has_text='nobody')).to_have_count(0)
    btn(a,'Admin').click()
    a.get_by_label('Backup file').set_input_files({'name':'b.json','mimeType':'application/json','buffer':backup})
    btn(a,'Restore').click(); a.locator('dialog label',has_text='Backup passphrase').locator('input').fill('not the right passphrase'); a.locator('dialog label',has_text='Your password').locator('input').fill('admin-password-1')
    a.locator('dialog button',has_text='Restore').click(); expect(a.locator('#toast')).to_contain_text('Wrong backup passphrase')
    a.locator('dialog label',has_text='Backup passphrase').locator('input').fill(''); a.locator('dialog label',has_text='Also restore').locator('input').check()
    a.locator('dialog button',has_text='Restore').click(); expect(a.locator('#toast')).to_have_text('Added 0 apartments and 1 users.')
    btn(a,'Admin').click(); btn(a,'I logged in today').click(); dlg(a); btn(a,'Admin').click(); expect(a.get_by_text('120 days left')).to_be_visible()
    signer=page(); signer.goto((ROOT/'tools/sign.html').as_uri()); signer.click('#make')
    expect(signer.locator('#made')).not_to_have_value('')
    public=signer.input_value('#pub'); private=signer.input_value('#made')
    def sign(data):
        signer.fill('#key',private); signer.set_input_files('#file',{'name':'homemap.tar.gz','mimeType':'application/gzip','buffer':data})
        with signer.expect_download() as got: signer.click('#sign')
        return got.value.path().read_bytes()
    cfg=app/'private/config.php'; cfg.write_text(cfg.read_text().replace("'update_api'=>",f"'release_public_key'=>'{public}','update_api'=>"))
    time.sleep(3)   # PHP may cache config.php for a couple of seconds
    def install():
        a.locator('dialog input').fill('admin-password-1'); a.locator('dialog button',has_text='Install').click()
    good=release['data']
    btn(a,'Check for updates').click(); btn(a,'Update to v1.2').click(); install()
    expect(a.locator('#toast')).to_contain_text('not signed'); a.locator('dialog button',has_text='Cancel').click()
    release['sig']=sign(b'some other file')
    btn(a,'Update to v1.2').click(); install()
    expect(a.locator('#toast')).to_contain_text('signature is not valid'); a.locator('dialog button',has_text='Cancel').click()
    release['data']=evil_release(); release['sig']=sign(release['data'])
    btn(a,'Check for updates').click(); btn(a,'Update to v1.2').click()
    a.locator('dialog input').fill('admin-password-1'); a.locator('dialog button',has_text='Install').click()
    expect(a.locator('#toast')).to_contain_text('Unexpected file'); assert not (app/'private/x.php').exists()
    a.locator('dialog button',has_text='Cancel').click(); release['data']=good; release['sig']=sign(good)
    a.locator('dialog').wait_for(state='hidden'); btn(a,'Update to v1.2').click()
    a.locator('dialog input').fill('admin-password-1'); a.locator('dialog button',has_text='Install').click()
    expect(btn(a,'Admin')).to_be_visible(); a.wait_for_timeout(800); btn(a,'Admin').click()
    expect(a.get_by_text('Installed: v1.2')).to_be_visible()
    assert 'null' not in a.locator('#app').inner_text()
    a.screenshot(path=str(TMP/'admin.png'),full_page=True)
    btn(a,'Go back to v1.1').click(); a.locator('dialog input').fill('admin-password-1'); a.locator('dialog button',has_text='Go back').click()
    a.wait_for_timeout(800); btn(a,'Admin').click(); expect(a.get_by_text('Installed: v1.1')).to_be_visible()
    # ---- local history is capped at 50 versions; reminders and backup dates are both kept ----
    if STORAGE == 'local':
        a.evaluate("""async()=>{for(let i=0;i<55;i++){const x=(await (await fetch('api.php?a=load')).json())[0];
          await fetch('api.php?a=save',{method:'POST',headers:{'X-Requested-With':'homemap'},body:JSON.stringify({id:x.id,sha:x.sha,data:x.data,message:'n'+i})})}}""")
        kept = list((app/'private/data/history').glob('*/*.json'))
        assert len(kept) == 51, len(kept)   # 50 newest plus the first of today
        # A version from an earlier day survives a flood of saves.
        d = kept[0].parent
        old = d / (f'{int((time.time() - 2*86400) * 1000):014d}' + 'abcdef.json')
        old.write_text(kept[0].read_text())
        a.evaluate("""async()=>{for(let i=0;i<55;i++){const x=(await (await fetch('api.php?a=load')).json())[0];
          await fetch('api.php?a=save',{method:'POST',headers:{'X-Requested-With':'homemap'},body:JSON.stringify({id:x.id,sha:x.sha,data:x.data,message:'flood'})})}}""")
        assert old.exists(), 'daily snapshot was pruned'
        assert len(list(d.glob('*.json'))) == 52, len(list(d.glob('*.json')))   # 50 newest, earlier day, first of today
    maintenance = json.loads((app/'private/maintenance.json').read_text())
    assert 'lastLogin' in maintenance and 'lastBackup' in maintenance, maintenance
    # ---- phone with touch: theme, no sideways scrolling, dragging in the builder ----
    t=b.new_context(viewport={'width':360,'height':740},has_touch=True,is_mobile=True).new_page()
    t.on('pageerror',lambda e:errors.append(str(e)))
    def fits(): assert t.evaluate('document.documentElement.scrollWidth')<=360, t.evaluate('document.documentElement.scrollWidth')
    theme=lambda: t.evaluate('document.documentElement.dataset.theme')
    t.goto(U); expect(btn(t,'Sign in')).to_be_visible(); assert theme()=='dark'; fits()
    btn(t,'Light theme').tap(); assert theme()=='light'; t.reload(); expect(btn(t,'Dark theme')).to_be_visible(); assert theme()=='light'; btn(t,'Dark theme').tap()
    t.get_by_label('Username').fill('admin'); t.get_by_label('Password').fill('admin-password-1'); btn(t,'Sign in').tap()
    t.get_by_label('Code from your authenticator').fill(recovery[0]); btn(t,'Sign in').tap()
    for name in ('Users','Admin','History','admin','Home'):
        btn(t,name).tap(); t.wait_for_timeout(600); fits()
    t.screenshot(path=str(TMP/'mobile-home.png'))
    t.locator('rect.shelf').tap(); expect(t.get_by_role('button',name='📦 Cables')).to_be_visible(); fits()
    t.screenshot(path=str(TMP/'mobile-shelf.png'),full_page=True)
    btn(t,'Edit layout').tap(); fits()
    before=float(t.locator('rect.shelf').get_attribute('x')); r=t.locator('rect.shelf').bounding_box()
    cdp=t.context.new_cdp_session(t)
    def touch(kind,x=None,y=None): cdp.send('Input.dispatchTouchEvent',{'type':kind,'touchPoints':[] if x is None else [{'x':x,'y':y}]})
    cx,cy=r['x']+r['width']/2,r['y']+r['height']/2
    touch('touchStart',cx,cy)
    for i in range(1,9): touch('touchMove',cx+i*10,cy)
    touch('touchEnd'); t.wait_for_timeout(800)
    assert float(t.locator('rect.shelf').get_attribute('x'))>before+1, 'touch drag did not move the shelf'
    t.screenshot(path=str(TMP/'mobile-builder.png'))
    # ---- public demo site ----
    m=page(); m.goto('http://127.0.0.1:8704/'); m.locator('rect.shelf').first.click(); m.get_by_role('button',name='📦 Documents').click()
    expect(m.get_by_text('Passport folder')).to_be_visible(); add(m,'Demo item'); btn(m,'History').click(); expect(m.get_by_text('Add "Demo item"',exact=False)).to_be_visible()
    m.screenshot(path=str(TMP/'demo.png'),full_page=True)
    # ---- attacks that must fail ----
    status=lambda pg,act,body: pg.evaluate("async([a,b])=>(await fetch('api.php?a='+a,{method:'POST',headers:{'X-Requested-With':'homemap'},body:JSON.stringify(b)})).status",[act,body])
    assert status(a,'user_save',{'username':'admin','admin':True,'password':'hijacked-pass-1'})==403          # no password
    assert status(a,'user_save',{'username':'admin','admin':True,'password':'hijacked-pass-1','adminPassword':'admin-password-1'})==400
    assert status(a,'user_save',{'username':'evil','admin':True,'password':'evil-password-1','isNew':True})==403
    assert status(a,'user_delete',{'username':'editor'})==403
    cur=a.evaluate("async()=>(await (await fetch('api.php?a=load')).json())[0]")
    assert status(a,'delete',{'id':cur['id']})==403
    for bad in ({**cur['data'],'shelves':[{}]}, {**cur['data'],'extra':1}, {**cur['data'],'width':'10'}, {**cur['data'],'name':'x'*101}):
        assert status(a,'save',{'id':cur['id'],'sha':cur['sha'],'data':bad,'message':'bad'})==400, bad
    for verb in ('HEAD','PUT','DELETE'):
        assert a.evaluate("async v=>(await fetch('api.php?a=signout_all',{method:v})).status",verb)==405
    codes=[status(e,'password',{'old':'wrong-guess-1','password':'another-pass-1'}) for _ in range(6)]
    assert codes==[403]*5+[429],codes
    assert status(a,'cleanup',{})==403
    assert status(a,'cleanup',{'password':'admin-password-1'})==200 and status(e,'password',{'old':'wrong-guess-1','password':'another-pass-1'})==429
    bad={'homemapBackup':1,'apartments':{'abcdef123456':{'name':'broken'}},'users':{}}
    assert status(a,'restore',{'password':'admin-password-1','backup':bad,'withUsers':True,'passphrase':'correct horse battery staple'})==400   # unencrypted files are refused
    got=a.evaluate("""async b=>{const te=new TextEncoder(),b64=u=>btoa(String.fromCharCode(...new Uint8Array(u)));
      const salt=crypto.getRandomValues(new Uint8Array(16)),iv=crypto.getRandomValues(new Uint8Array(12));
      const km=await crypto.subtle.importKey('raw',te.encode('correct horse battery staple'),'PBKDF2',false,['deriveKey']);
      const key=await crypto.subtle.deriveKey({name:'PBKDF2',salt,iterations:600000,hash:'SHA-256'},km,{name:'AES-GCM',length:256},false,['encrypt']);
      const out=new Uint8Array(await crypto.subtle.encrypt({name:'AES-GCM',iv},key,te.encode(JSON.stringify(b))));
      const file={homemapEncrypted:1,salt:b64(salt),iv:b64(iv),tag:b64(out.slice(-16)),data:b64(out.slice(0,-16))};
      return (await fetch('api.php?a=restore',{method:'POST',headers:{'X-Requested-With':'homemap'},body:JSON.stringify({password:'admin-password-1',backup:file})})).json()}""",bad)
    assert got=={'apartments':0,'users':0,'skipped':1}, got
    before=len(list((app/'private/sessions').glob('sess_*')))
    import urllib.request
    for i in range(20): urllib.request.urlopen(urllib.request.Request(U+'api.php?a=status',headers={'Cookie':f'homemap=junk{i}'} if i%2 else {})).read()
    for i in range(3):
        try: urllib.request.urlopen(urllib.request.Request(U+'api.php?a=login',data=b'{"username":"ghost","password":"nope-nope-1"}',headers={'X-Requested-With':'homemap'}))
        except urllib.error.HTTPError as err: assert err.code==401
    assert len(list((app/'private/sessions').glob('sess_*')))==before, 'anonymous requests left session files'
    # lockout
    x=page(); x.goto(U)
    codes=[x.evaluate("async()=>(await fetch('api.php?a=login',{method:'POST',headers:{'X-Requested-With':'homemap'},body:JSON.stringify({username:'admin',password:'wrong-wrong'})})).status") for _ in range(6)]
    assert codes==[401]*5+[429],codes
    assert page().goto(U) and k.evaluate(signin,creds)[0]==429                  # a new browser on that address
    assert a.evaluate(signin,{**creds,'code':recovery[1]})[0]==200              # the admin's own browser
    assert a.evaluate(signin,{**creds,'code':recovery[1]})[0]==401              # recovery codes work once
    # moving to a new phone needs the old one or a recovery code
    assert status(a,'totp_start',{'password':'admin-password-1'})==403
    btn(a,'admin').click(); btn(a,'New phone or new recovery codes').click()
    a.locator('dialog label',has_text='Your password').locator('input').fill('admin-password-1')
    a.locator('dialog label',has_text='Code from your old').locator('input').fill(recovery[2]); a.locator('dialog button',has_text='Continue').click()
    expect(a.get_by_text('Add this key to your authenticator app')).to_be_visible()
    fresh=a.locator('dialog input').first.input_value().replace(' ',''); assert fresh!=secret
    a.locator('dialog label',has_text='Then enter').locator('input').fill(totp(fresh,int(time.time()//30))); a.locator('dialog button',has_text='Turn on').click()
    expect(a.locator('#recovery')).to_be_visible(); renewed=a.locator('#recovery').inner_text().split(); btn(a,'I saved them').click()
    assert len(renewed)==8 and a.evaluate(signin,{**creds,'code':recovery[3]})[0]==401 and a.evaluate(signin,{**creds,'code':renewed[0]})[0]==200
    b.close()
assert not errors, errors
print('ALL PASSED. Screenshots in', TMP)
