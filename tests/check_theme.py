"""Dependency-free static theme contract checks. Not a PHP/browser/runtime test."""
from pathlib import Path
import re
import subprocess

ROOT = Path(__file__).resolve().parents[1]
pages = ['index', 'login', 'register', 'profile', 'chat', 'home']
attributes = ['width', 'height', 'viewBox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin']
for page in pages:
    source = (ROOT / 'public' / f'{page}.php').read_text()
    assert 'href="assets/css/logicbloom.css"' in source, page
    assert "require __DIR__ . '/../app/views/dock.php'" in source, page
    assert 'prefers-color-scheme' not in source, page
    assert '100vw' not in source, page
    for svg in re.findall(r'<svg\b[^>]*>', source):
        for attribute in attributes:
            assert re.search(r'\b' + attribute + '=', svg), (page, attribute)
partial = (ROOT / 'app/views/dock.php').read_text()
assert 'class="lb-dock" hidden' in partial
assert 'class="lb-fallback"' in partial
script = ROOT / 'public/assets/js/logicbloom-nav.js'
subprocess.run(['node', '--check', str(script)], check=True)
js = script.read_text()
assert js.index('if (!styled) return') < js.index('dock.hidden = false')
assert 'dock.dataset.account' in js
css = (ROOT / 'public/assets/css/logicbloom.css').read_text()
assert 'prefers-reduced-motion:reduce' in css
assert 'fonts.googleapis' not in css
assert (ROOT / 'public/assets/fonts/inter-latin-wght-normal.woff2').exists()
assert (ROOT / 'public/assets/fonts/Inter-LICENSE.txt').exists()
print('PASS: six page integrations, intrinsic SVG attributes, light-only scripts, dock CSS guard, local font, and JS syntax.')
