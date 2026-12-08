#!/usr/bin/env python3
"""Install the built ZIP in throwaway WordPress sites and verify it."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys
import tempfile
import time
from urllib.request import urlopen

ROOT = Path(__file__).resolve().parents[1]
SLUG = 'tickloom-notification-promo-bars'
DOCKER = ['docker', '--host=unix:///var/run/docker.sock']
MYSQL_IMAGE = 'mysql@sha256:a81d043930e51745522bd5c430961cf8286f0a23f0a9a2a6e0108f7ea71b0902'
WORDPRESS_IMAGE = 'wordpress@sha256:2bf7573f4d7fc3b5ba7ed97d27bdeb0c0fa94c1a46c7700fcb0086fbaf70f003'
PHP_81_IMAGE = 'wordpress@sha256:4c64df591c9a52a22eb14893ad0e842f43406dd67ce3b012ff433ab930f10695'
MINIMUM_CORE = ('wordpress-6.4.zip', 'https://wordpress.org/wordpress-6.4.zip',
                '91b2ea1843541e58baca15fa0545f098c8cc5496572e1fa08c0b5f2a630a59ed')
PAGE_CACHE = ('wp-super-cache.zip', 'https://downloads.wordpress.org/plugin/wp-super-cache.3.1.3.zip',
              'e2773f2146be15c088d5fa4e6280d433b6c08c4d155257be5580b0d69dfcf270')
TOOLS = (
    ('wp-cli.phar', 'https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar',
     'ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c'),
    ('plugin-check.zip', 'https://downloads.wordpress.org/plugin/plugin-check.2.1.0.zip',
     '6ff4bd2145f3befcf907df158cc466b1649dafed5686de8369907403c3013fc4'),
)


def docker(*args, check=True):
    result = subprocess.run(DOCKER + list(args), capture_output=True, text=True, timeout=180)
    if check and result.returncode != 0:
        raise RuntimeError('Docker operation failed: ' + result.stderr[-1200:])
    return result


def await_ready(callback, target):
    for _ in range(60):
        if callback().returncode == 0:
            return
        time.sleep(1)
    raise RuntimeError(f'{target} did not become ready')


def prepare_downloads(lab, supplied, *extras):
    for filename, url, digest in (*TOOLS, *extras):
        target = lab / filename
        if supplied:
            shutil.copyfile(supplied / filename, target)
        else:
            with urlopen(url, timeout=45) as response, target.open('wb') as handle:
                shutil.copyfileobj(response, handle)
        if hashlib.sha256(target.read_bytes()).hexdigest() != digest:
            raise RuntimeError(f'Unexpected checksum for {filename}')


def verify_one(lab, engine, run_plugin_check):
    prefix = 'tickloom-bars-' + secrets.token_hex(5)
    db = prefix + '-db'
    web = prefix + '-wp'
    labels = ('--label', 'tickloom.lab=promo-bars')
    password = secrets.token_hex(24)
    auth = {'username': 'fixture-admin', 'password': secrets.token_hex(24)}
    minimum = (lab / MINIMUM_CORE[0]).is_file()
    image = PHP_81_IMAGE if minimum else WORDPRESS_IMAGE

    def cli(*args, check=True):
        return docker('exec', web, 'php', '/opt/bars-lab/wp-cli.phar', '--allow-root',
                      '--path=/var/www/html', *args, check=check)

    docker('network', 'create', *labels, prefix)
    try:
        docker('run', '-d', '--name', db, *labels, '--network', prefix, '--network-alias', 'bars-db',
               '--memory', '640m', '-e', 'MYSQL_DATABASE=bars_lab', '-e', 'MYSQL_USER=bars_lab',
               '-e', 'MYSQL_PASSWORD=' + password, '-e', 'MYSQL_ROOT_PASSWORD=' + password, MYSQL_IMAGE)
        await_ready(lambda: docker('exec', db, 'mysqladmin', 'ping', '-h', '127.0.0.1', '--silent',
                                  check=False), 'MySQL')
        config = ("define('WP_ENVIRONMENT_TYPE','local'); define('DISABLE_WP_CRON',true); "
                  "define('WP_DEBUG_LOG',true); define('WP_DEBUG_DISPLAY',false);")
        docker('run', '-d', '--name', web, *labels, '--network', prefix, '--memory', '950m',
               '-p', '127.0.0.1::80', '--mount', f'type=bind,src={lab},dst=/opt/bars-lab,readonly',
               '-e', 'WORDPRESS_DB_HOST=bars-db:3306', '-e', 'WORDPRESS_DB_USER=bars_lab',
               '-e', 'WORDPRESS_DB_PASSWORD=' + password, '-e', 'WORDPRESS_DB_NAME=bars_lab',
               '-e', 'WORDPRESS_DEBUG=1', '-e', 'WORDPRESS_CONFIG_EXTRA=' + config, image)
        await_ready(lambda: docker('exec', web, 'test', '-f', '/var/www/html/wp-config.php', check=False),
                    'WordPress')
        address = docker('port', web, '80/tcp').stdout.strip()
        if not address.startswith('127.0.0.1:'):
            raise RuntimeError('Expected the WordPress fixture to be bound to the loopback interface')
        base = 'http://' + address
        cli('core', 'install', '--url=' + base, '--title=Tickloom fixture', '--admin_user=' + auth['username'],
            '--admin_password=' + auth['password'], '--admin_email=fixture@example.invalid', '--skip-email')
        if minimum:
            cli('core', 'update', f'/opt/bars-lab/{MINIMUM_CORE[0]}', '--force')
            cli('core', 'update-db')
        else:
            cli('core', 'update', '--version=7.2', '--force')
            cli('core', 'update-db')
        cli('option', 'update', 'show_avatars', '0')
        state = {'web': web, 'base': base, 'version': cli('core', 'version').stdout.strip(),
                 'php': cli('eval', 'echo PHP_VERSION;').stdout.strip()}
        if minimum and (state['version'] != '6.4' or not state['php'].startswith('8.1.')):
            raise RuntimeError('The minimum profile requires WordPress 6.4.0 and PHP 8.1.')
        if not minimum and not state['version'].startswith('7.2'):
            raise RuntimeError('The current profile requires WordPress 7.2.')
        print(f'Verifying {engine} on WordPress {state["version"]}, PHP {state["php"]}', flush=True)
        (lab / 'state.json').write_text(json.dumps(state))
        (lab / 'auth.json').touch(mode=0o600)
        (lab / 'auth.json').write_text(json.dumps(auth))

        subprocess.run([sys.executable, '-u', str(ROOT / 'tests/wordpress.py'), str(lab), engine],
                       cwd=ROOT, check=True, timeout=180)
        suffix = '-minimum' if minimum else ''
        evidence = ROOT / 'dist' / f'wordpress-{engine}{suffix}.json'
        shutil.copyfile(lab / 'verification.json', evidence)
        if run_plugin_check and (lab / PAGE_CACHE[0]).is_file():
            subprocess.run([sys.executable, '-u', str(ROOT / 'tests/page-cache.py'), str(lab)],
                           cwd=ROOT, check=True, timeout=145)
            shutil.copyfile(lab / 'cache-verification.json', ROOT / 'dist' / f'page-cache{suffix}.json')
        if run_plugin_check:
            cli('plugin', 'install', '/opt/bars-lab/plugin-check.zip', '--activate')
            cli('plugin', 'deactivate', SLUG)
            check = cli('--require=/var/www/html/wp-content/plugins/plugin-check/cli.php', '--no-color',
                        'plugin', 'check', SLUG, '--format=strict-json', check=False)
            (ROOT / 'dist' / f'plugin-check{suffix}.txt').write_text(check.stdout + check.stderr)
            if check.returncode or check.stderr or check.stdout.strip() not in ('Success: Checks complete. No errors found.', '[]'):
                raise RuntimeError('Plugin Check did not return an empty report. See dist/plugin-check.txt.')
            print('PASS Plugin Check 2.1.0 on the verified installer', flush=True)
    finally:
        docker('rm', '-f', '-v', web, db, check=False)
        docker('network', 'rm', prefix, check=False)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--engine', action='append', choices=('chromium', 'firefox', 'webkit'))
    parser.add_argument('--installer', type=Path, default=ROOT / 'dist' / f'{SLUG}.zip',
                        help='Verify this installer and its adjacent JSON build manifest')
    parser.add_argument('--tool-directory', type=Path, help='Reuse downloads with the expected checksums')
    parser.add_argument('--countdown-zip', type=Path, help='Also test quick creation with an installed Tickloom Countdown Timers ZIP')
    parser.add_argument('--minimum', action='store_true', help='Verify WordPress 6.4.0 with PHP 8.1')
    parser.add_argument('--page-cache', action='store_true', help='Verify with WP Super Cache on the first fixture')
    args = parser.parse_args()
    engines = args.engine or ['chromium']
    manifest = args.installer.with_suffix('.json')
    profile = json.loads(manifest.read_text()).get('profile')
    for index, engine in enumerate(engines):
        with tempfile.TemporaryDirectory(prefix='tickloom-bars-site-') as folder:
            lab = Path(folder)
            extras = []
            if args.minimum:
                extras.append(MINIMUM_CORE)
            if args.page_cache and index == 0:
                extras.append(PAGE_CACHE)
            prepare_downloads(lab, args.tool_directory, *extras)
            shutil.copyfile(args.installer, lab / f'{SLUG}.zip')
            shutil.copyfile(manifest, lab / f'{SLUG}.json')
            if profile == 'directory':
                shutil.copyfile(ROOT / 'languages' / f'{SLUG}-pl_PL.mo', lab / f'{SLUG}-pl_PL.mo')
            if args.countdown_zip:
                shutil.copyfile(args.countdown_zip, lab / 'tickloom-countdown-timers.zip')
            verify_one(lab, engine, index == 0)


if __name__ == '__main__':
    main()
