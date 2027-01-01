#!/usr/bin/env python3
"""Build the release package and the demo site.  Usage: python3 build.py [version] [output-folder]"""
import pathlib, shutil, sys, tarfile

ROOT = pathlib.Path(__file__).resolve().parent
version = sys.argv[1] if len(sys.argv) > 1 else 'dev'
dist = pathlib.Path(sys.argv[2] if len(sys.argv) > 2 else ROOT / 'dist').resolve()


def copy_web(to):
    shutil.copytree(ROOT / 'src/www', to)
    (to / 'htaccess').rename(to / '.htaccess')
    index = to / 'index.html'
    index.write_text(index.read_text().replace('__VERSION__', version))


if dist.exists():
    shutil.rmtree(dist)
package = dist / 'homemap'
copy_web(package / 'www')
(package / 'www/version.txt').write_text(version + '\n')
(package / 'private').mkdir()
shutil.copy(ROOT / 'src/private/config.sample.php', package / 'private')
with tarfile.open(dist / 'homemap.tar.gz', 'w:gz', format=tarfile.USTAR_FORMAT) as tar:
    tar.add(package, arcname='homemap')

site = dist / 'demo'
copy_web(site)
for server_only in ('api.php', 'admin.php', 'security.php', '.htaccess'):
    (site / server_only).unlink()
shutil.copy(ROOT / 'demo/demo.js', site)
index = site / 'index.html'
page = index.read_text().replace('<script src="admin.js', '<script src="demo.js"></script>\n<script src="admin.js')
page = page.replace('<body>', '<body>\n<div class="warn">Demo with made-up data. Reload to reset. Sign in as admin, editor or viewer with any password.</div>')
index.write_text(page)
print(f'Built version {version} in {dist}')
