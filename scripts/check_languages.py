"""Check the four translations on each UI call before packaging."""
from pathlib import Path
import re
import json

ROOT = Path(__file__).resolve().parents[1]
# Restrict UI arguments to literals. Template expressions may contain nested
# backticks, so a template ends only at the next argument or closing paren.
LITERAL = r"""(?:'(?:\\.|[^'\\\n])*'|"(?:\\.|[^"\\\n])*"|\x60[^\n]*?\x60)"""
START = r'\b(?:sarText|sar_control_text)\s*\('
CALL = re.compile(START + r'\s*(' + LITERAL + r'),\s*(' + LITERAL + r'),\s*(' + LITERAL + r')(?:,\s*(\x60[^\n]*?\x60))?\s*\)')
TOKENS = re.compile(r'%[dsf]|\$\{[\w.]+|</?[a-zA-Z][^>]*>')
DIRECT = re.compile(r"""\b(?:button|field|formSubmit|el|new Error)\(\s*(?:(?:form|['"]\w+['"])\s*,\s*)?['"]([A-Z][A-Za-z ]+)['"]""")
BRANDS = {'SAR CONTROL', 'Telegram', 'SAR Control', 'WordPress'}


def tokens(value):
    # Accessible labels are translated, structural attributes must stay intact.
    value = re.sub(r'(aria-label|data-label)="[^"]+"', r'\1=""', value)
    return sorted(TOKENS.findall(value))


def validate(line, catalog=None):
    if 'function sar_control_text(' in line:
        return 0
    calls = CALL.findall(line)
    remaining = CALL.sub('null', line)
    if re.search(START, remaining):
        raise ValueError('expected three literal translations on the same line')
    for en, ru, uk, kk in calls:
        if catalog is not None:
            if en.startswith(chr(96)):
                if not kk:
                    raise ValueError('missing kk template')
            else:
                value = catalog.get(en[1:-1])
                if not isinstance(value, str) or not value.strip():
                    raise ValueError('missing kk translation ' + en)
                kk = value
            if not kk.strip(chr(96) + ' ') or tokens(kk) != tokens(en):
                raise ValueError('invalid kk markup or placeholders ' + en)
        if not all(v[1:-1].strip() for v in (en, ru, uk)):
            raise ValueError('empty translation')
        if re.search('[А-Яа-яЁёІіЇїЄєҐґ]', en):
            raise ValueError('Cyrillic text in English')
        if any(tokens(v) != tokens(en) for v in (ru, uk)):
            raise ValueError('markup or placeholder mismatch')
    for label in DIRECT.findall(remaining):
        if label not in BRANDS:
            raise ValueError('untranslated UI literal ' + label)
    # Catch literal menu items bypassing the helpers in both renderers.
    if re.search(r"""\[\s*['"][a-z_-]+['"]\s*,\s*['"][A-ZА-ЯІЇЄҐ][^'"]*['"]\s*\]""", remaining):
        raise ValueError('untranslated menu item')
    if re.search(r"""(?:textContent|placeholder|innerText)\s*=\s*['"][A-Za-zА-Яа-яІіЇїЄєҐґ]""", remaining):
        raise ValueError('untranslated text assignment')
    return len(calls)


def main():
    catalogs = json.loads((ROOT / 'languages/kk.json').read_text('utf8'))
    count = 0
    for pattern in ('*.php', 'includes/**/*.php', 'assets/**/*.js'):
        for path in ROOT.glob(pattern):
            for i, line in enumerate(path.read_text('utf8').splitlines(), 1):
                try:
                    count += validate(line, catalogs['php' if path.suffix == '.php' else path.stem])
                except ValueError as exc:
                    raise SystemExit(f'{path.name}:{i} {exc}') from exc
    if not count:
        raise SystemExit('No translations found')
    print(f'{count} translation calls checked (en, ru, uk, kk)')


if __name__ == '__main__':
    main()
