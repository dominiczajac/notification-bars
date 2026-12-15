#!/usr/bin/env python3
"""Build the installer from the explicit runtime file list."""
import argparse
import gettext
import hashlib
import json
from pathlib import Path
import re
import struct
import subprocess
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[1]
SLUG = 'tickloom-notification-promo-bars'
FILES = (
    'includes/admin-design-preview.php', 'assets/admin-preview.css', 'assets/admin-preview.js',
    'LICENSE', 'readme.txt', 'uninstall.php', f'{SLUG}.php',
    'includes/admin.php', 'includes/admin-suite.php', 'includes/url-rules.php', 'includes/admin-troubleshooting.php', 'includes/campaign.php', 'includes/countdown.php', 'includes/forms.php', 'assets/form-host.js', 'assets/form-frame.js', 'assets/form-frame.css', 'includes/frontend.php', 'includes/presets.php', 'includes/repository.php', 'includes/statistics.php',
    'assets/admin.css', 'assets/admin-review.js', 'assets/admin-review.css', 'assets/admin.js', 'assets/admin-tabs.js', 'assets/admin-presets.js', 'assets/block.js', 'includes/woo-shipping.php', 'includes/woo-cross-sell.php', 'includes/woo-coupon.php', 'assets/woo-coupon.js', 'includes/shared-campaign.php',
    'assets/companions/tickloom-signups.webp', 'assets/companions/tickloom-countdown-timers.webp', 'assets/companions/tickloom-popups.webp', 'assets/bar.css', 'assets/bar.js',
)
TRANSLATIONS = (
    f'languages/{SLUG}-pl_PL.po', f'languages/{SLUG}-pl_PL.mo',
)


def check_catalog(path):
    payload = path.read_bytes()
    if len(payload) < 28:
        raise ValueError('Polish MO catalog is truncated')
    magic, revision, count, originals, translations, hash_count, hash_offset = struct.unpack_from('<7I', payload)
    if (magic != 0x950412de or revision != 0 or count == 0 or originals != 28
            or translations != originals + count * 8 or hash_offset != translations + count * 8
            or hash_offset + hash_count * 4 > len(payload)):
        raise ValueError('Polish MO catalog has an invalid GNU index header')
    with path.open('rb') as handle:
        catalog = gettext.GNUTranslations(handle)
    if catalog.gettext('Tickloom bars') != 'Tickloom paski':
        raise ValueError('Polish MO catalog does not contain the expected menu translation')


check_catalog(ROOT / f'languages/{SLUG}-pl_PL.mo')
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--directory', action='store_true', help='Build a WordPress.org ZIP without bundled translations')
parser.add_argument('--output', type=Path)
args = parser.parse_args()
suffix = '-directory' if args.directory else ''
output = (args.output or ROOT / 'dist' / f'{SLUG}{suffix}.zip').resolve()
if output.suffix != '.zip':
    parser.error('output must end in .zip')
expected = {f for f in FILES + TRANSLATIONS if f.startswith(('assets/', 'includes/', 'languages/'))}
actual = {p.relative_to(ROOT).as_posix() for d in ('assets', 'includes', 'languages')
          for p in (ROOT / d).rglob('*') if p.is_file() or p.is_symlink()}
if expected != actual:
    parser.error('unexpected or missing runtime file')
packaged = FILES if args.directory else FILES + TRANSLATIONS
for f in packaged:
    candidate = ROOT / f
    if not candidate.is_file() or any(path.is_symlink() for path in (candidate, candidate.parent)):
        parser.error(f'unsafe or missing file: {f}')
contents = {f: (ROOT / f).read_bytes() for f in sorted(packaged)}
main = contents[f'{SLUG}.php'].decode()
version = re.search(r'^ \* Version: ([\d.]+)$', main, re.M).group(1)
if not (f'* Text Domain: {SLUG}' in main and f"const SLUG = '{SLUG}';" in main
        and f"const VERSION = '{version}';" in main
        and f'Stable tag: {version}\n' in contents['readme.txt'].decode()
        and contents['readme.txt'].startswith(b'=== Tickloom Notification & Promo Bars ===')):
    parser.error('inconsistent plugin metadata')
output.parent.mkdir(parents=True, exist_ok=True)
temporary = output.with_suffix('.partial')
with zipfile.ZipFile(temporary, 'w') as archive:
    for name, payload in contents.items():
        entry = zipfile.ZipInfo(f'{SLUG}/{name}', (2020, 1, 1, 0, 0, 0))
        entry.create_system = 3
        entry.external_attr = 0o100644 << 16
        archive.writestr(entry, payload, zipfile.ZIP_DEFLATED, compresslevel=9)
with zipfile.ZipFile(temporary) as archive:
    if archive.testzip() is not None:
        raise RuntimeError('installer ZIP verification failed')
temporary.replace(output)
revision = subprocess.check_output(['git', '-C', str(ROOT), 'rev-parse', 'HEAD'], text=True).strip()
dirty = bool(subprocess.check_output(['git', '-C', str(ROOT), 'status', '--porcelain'], text=True).strip())
receipt = {'slug': SLUG, 'version': version, 'commit': revision, 'dirty_source': dirty,
           'profile': 'directory' if args.directory else 'standalone',
           'toolchain': sys.version.split()[0], 'zip_sha256': hashlib.sha256(output.read_bytes()).hexdigest(),
           'files': {name: hashlib.sha256(payload).hexdigest() for name, payload in contents.items()}}
output.with_suffix('.json').write_text(json.dumps(receipt, indent=2) + '\n', encoding='utf-8')
print(f'{output}: {len(contents)} files · {receipt["zip_sha256"]}')
