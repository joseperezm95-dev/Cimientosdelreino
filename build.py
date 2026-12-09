"""Arma el plugin instalable a partir de src/.

Uso:  python3 build.py
Crea  dist/cimientos-del-reino.zip  (se sube en WordPress → Plugins → Subir plugin).
"""
import os, re, shutil, zipfile

ROOT = os.path.dirname(os.path.abspath(__file__))
SRC, OUT = os.path.join(ROOT, 'src'), os.path.join(ROOT, 'dist')
PKG = os.path.join(OUT, 'cimientos-del-reino')
SILENCE = "<?php\n// Silence is golden.\n"

h = open(os.path.join(SRC, 'app.html'), encoding='utf-8').read()
css = h[h.index('<style>') + 7:h.index('</style>')]
mo = re.search(r'<script>(new MutationObserver.*?)</script>', h, re.S).group(1)
body = h[h.index('<body>') + 6:]
shell = body[:body.index('<script>')]
js = body[body.index('<script>') + 8:body.rindex('</script>')].replace('/*SEED*/', '')

shutil.rmtree(OUT, ignore_errors=True)
os.makedirs(os.path.join(PKG, 'assets'))
files = {
    'assets/app.css': css,
    'assets/shell.html': shell.strip() + '\n',
    'assets/app.js': mo + '\n' + js,
    'assets/seed.js': open(os.path.join(SRC, 'seed.js'), encoding='utf-8').read(),
    'index.php': SILENCE,
    'assets/index.php': SILENCE,
}
for rel, text in files.items():
    open(os.path.join(PKG, rel), 'w', encoding='utf-8').write(text)
shutil.copy(os.path.join(ROOT, 'cimientos-del-reino.php'), PKG)
for n in ('logo-64.png', 'logo-180.png', 'logo-256.png'):
    shutil.copy(os.path.join(ROOT, 'img', n), os.path.join(PKG, 'assets'))

zpath = os.path.join(OUT, 'cimientos-del-reino.zip')
with zipfile.ZipFile(zpath, 'w', zipfile.ZIP_DEFLATED) as z:
    for d, _, fs in os.walk(PKG):
        for f in fs:
            full = os.path.join(d, f)
            z.write(full, os.path.relpath(full, OUT))
print('Listo:', zpath, round(os.path.getsize(zpath) / 1024), 'KB')
