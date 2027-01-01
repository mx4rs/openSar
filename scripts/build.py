from pathlib import Path
import sys
import tempfile, hashlib, subprocess, zipfile, re, os, stat

root = Path(__file__).resolve().parents[1]
os.chdir(root)
subprocess.run([sys.executable, 'scripts/check_languages.py'], check=True)
slug = 'sar-control'
modules = """access admin-ui administration applications calls commands control
details equipment files information interface language notifications operations
orientations permissions personnel searches staff security vault retention""".split()
files = ['sar-control.php', 'readme.txt', 'LICENSE', 'languages/kk.json']
files += [f'includes/class-sar-{name}.php' for name in modules]
files += [f'assets/{name}.{ext}' for name in ['admin', 'app'] for ext in ['js', 'css']]


def check(ok, message):
    if not ok:
        raise ValueError(message)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


main = Path(files[0]).read_text('utf8')
version = re.search(r'Version: ([0-9.]+)', main)[1]
info = Path('readme.txt').read_text('utf8')
check(f"'SAR_CONTROL_VERSION', '{version}'" in main and
      f'Stable tag: {version}' in info and f'= {version} =' in info, 'version mismatch')
for name in files:
    path = Path(name)
    check(path.resolve() == root / path and not path.is_symlink(), name)
    for part in path.parts:
        check(part in os.listdir(path.parent if part == path.name else root), name)
    source = path.read_text('utf8')
    if name.endswith('.php'):
        check(source.startswith('<?php') and (name == files[0] or f"'{name}'" in main), name)
        subprocess.run([os.environ.get('PHP_BIN', 'php'), '-l', name], check=True)
    if name.endswith('.js'):
        subprocess.run(['node', '--check', name], check=True)
    if name.endswith(('.php', '.js', '.css')):
        check(not re.search(r'(?i)\b(var_dump|print_r|console\.log|eval)\s*\(|[a-z]:\\|-----BEGIN .*PRIVATE KEY|github_pat_|ghp_\w{30}|AKIA[A-Z0-9]{16}|[\w.+-]+@[\w.-]+\.\w+', source), name)

out = Path('dist')
out.mkdir(exist_ok=True)
archive = out / (slug + '.zip')
manifest = {slug + '/' + name: digest(Path(name)) for name in files}
with zipfile.ZipFile(archive, 'w', compression=zipfile.ZIP_DEFLATED) as z:
    for entry in manifest:
        z.write(entry.split('/', 1)[1], entry)
with zipfile.ZipFile(archive) as z, tempfile.TemporaryDirectory() as tmp:
    names = [e.orig_filename for e in z.infolist()]
    check(sorted(names) == sorted(manifest), 'unexpected ZIP entries')
    check(len(set(n.casefold() for n in names)) == len(names), 'duplicate')
    for e in z.infolist():
        check(stat.S_IFMT(e.external_attr >> 16) in (0, stat.S_IFREG), e.filename)
        check('\\' not in e.orig_filename and not set(e.filename.split('/')) & {'', '.', '..'}, e.filename)
    plugins = Path(tmp) / 'wp-content/plugins'
    plugins.mkdir(parents=True)
    z.extractall(plugins)
    check(list(plugins.iterdir()) == [plugins / slug], 'root')
    basename = (plugins / slug / files[0]).resolve().relative_to(plugins.resolve()).as_posix()
    check(basename == 'sar-control/sar-control.php' and names.count(basename) == 1, basename)
    check({f.relative_to(plugins).as_posix(): digest(f) for f in plugins.rglob('*') if f.is_file()} == manifest, 'hash mismatch')
print(version, basename, len(names), digest(archive))
