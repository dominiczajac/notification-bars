"""Exercise the built plugin behind a real page cache on a disposable site."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

lab = Path(sys.argv[1])
state = json.loads((lab / 'state.json').read_text())
manifest = lab / 'tickloom-notification-promo-bars.json'
if not manifest.is_file():
    manifest = Path(__file__).resolve().parents[1] / 'dist/tickloom-notification-promo-bars.json'
report = json.loads(manifest.read_text())
assert hashlib.sha256((lab / f'{report["slug"]}.zip').read_bytes()).hexdigest() == report['zip_sha256']
base = state['base']
assert urlsplit(base).hostname == '127.0.0.1'
docker = ['docker', '--host=unix:///var/run/docker.sock', 'exec', state['web']]


def wp(*args):
    return subprocess.check_output(docker + ['php', '/opt/bars-lab/wp-cli.phar', '--allow-root',
                                           '--path=/var/www/html', *args], text=True, timeout=45).strip()


assert wp('eval', 'echo wp_get_environment_type() . "|" . DB_NAME;') == 'local|bars_lab'
wp('eval', '''
    foreach ( array_keys( \\Tickloom\\PromoBars\\Repository::published() ) as $id ) {
        wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
    }
''')
wp('option', 'update', 'timezone_string', 'UTC')
wp('plugin', 'install', '/opt/bars-lab/wp-super-cache.zip', '--activate')
wp('config', 'set', 'WP_CACHE', 'true', '--raw')
wp('config', 'set', 'WPCACHEHOME', '/var/www/html/wp-content/plugins/wp-super-cache/')
wp('eval', '''
    if ( ! wp_cache_verify_cache_dir() || ! wpsc_check_advanced_cache() || ! wp_cache_verify_config_file() ) {
        WP_CLI::error( 'Could not set up the page cache.' );
    }
    wp_cache_enable();
    wp_super_cache_enable();
    wp_cache_setting( 'wp_cache_slash_check', 0 );
    if ( 'WPSC' !== wpsc_identify_advanced_cache() ) {
        WP_CLI::error( 'Unexpected page cache drop-in.' );
    }
''')
subprocess.run(docker + ['chown', '-R', 'www-data:www-data', '/var/www/html/wp-content/cache'], check=True, timeout=30)
subprocess.run(docker + ['chown', 'www-data:www-data', '/var/www/html/wp-content/wp-cache-config.php'], check=True, timeout=30)
campaign = int(wp('eval', r'''echo \Tickloom\PromoBars\Repository::save(0, 0, 'Cache fixture', 'draft', array());'''))
endpoint = wp('eval', f'echo rest_url("{report["slug"]}/v1/resolve");')
checks = []


def publish(paused=False, ends_after=0):
    values = r"""
        $id = %d;
        $revision = \Tickloom\PromoBars\Repository::config( $id )['config_revision'];
        $input = array( 'message_html' => '<p>Cached page offer</p>', 'paused' => '%s' );
        if ( %d ) {
            $end = intdiv( time() + %d + 59, 60 ) * 60;
            $input['ends_at'] = gmdate( 'Y-m-d\TH:i', $end );
        }
        \Tickloom\PromoBars\Repository::save( $id, $revision, 'Cache fixture', 'publish', $input );
        echo (int) \Tickloom\PromoBars\Repository::config( $id )['end'];
    """ % (campaign, '1' if paused else '0', ends_after, ends_after)
    return int(wp('eval', values))


with sync_playwright() as playwright:
    chromium = Path('/usr/bin/chromium')
    options = {'executable_path': str(chromium)} if chromium.is_file() else {}
    browser = playwright.chromium.launch(**options)
    context = browser.new_context()
    home = base + '/'
    context.request.get(home)
    cached = context.request.get(home).body()
    assert b'<!-- super cache -->' in cached and b'tickloom-pb-slot' in cached, 'Expected a WP Super Cache hit'
    cache_hash = hashlib.sha256(cached).hexdigest()
    page = context.new_page()
    bar = page.locator('.tickloom-pb-bar')

    def check_decision(active, label, reload=True):
        response = context.request.get(endpoint, params={'path': '/', 'token': 'b' * 32, 'deviceTargeting': '1'})
        assert response.ok and 'no-store' in response.headers['cache-control']
        winner = response.json()['winner']
        assert (winner['id'] if winner else None) == (campaign if active else None), label
        assert context.request.get(home).body() == cached, 'The cached homepage changed during ' + label
        if reload:
            with page.expect_response(lambda reply: '/v1/resolve' in reply.url or 'rest_route=' in reply.url):
                page.goto(home)
        if active:
            expect(bar).to_contain_text('Cached page offer')
        else:
            expect(page.locator('#tickloom-pb-slot')).to_be_hidden()
        checks.append(label)
        print('PASS', label, flush=True)
        return response.json()

    check_decision(False, 'The warm HTML cache shows no draft campaign')
    publish()
    check_decision(True, 'Publication appears on the same cached homepage')
    publish(paused=True)
    check_decision(False, 'Pausing hides the campaign on the same cached homepage')
    end = publish(ends_after=8)
    scheduled = check_decision(True, 'A campaign with a scheduled end appears on the same cached homepage')
    assert scheduled['validUntil'] == min(scheduled['serverNow'] + 60000, end * 1000)
    # The frontend expires conservatively, up to one request round trip early.
    # Wait for the real boundary before checking the resolver and open page together.
    page.wait_for_function('end => Date.now() >= end', arg=end * 1000 + 100, polling=250,
                           timeout=end * 1000 - scheduled['serverNow'] + 5000)
    check_decision(False, 'The scheduled end removes the bar from the open page without an HTML purge', reload=False)
    browser.close()

assert wp('plugin', 'get', 'wp-super-cache', '--field=version') == '3.1.3'
wp('plugin', 'deactivate', 'wp-super-cache')
(lab / 'cache-verification.json').write_text(json.dumps({
    'cache': 'WP Super Cache 3.1.3', 'wordpress': state['version'], 'php': state['php'],
    'commit': report['commit'], 'zip_sha256': report['zip_sha256'], 'cached_html_sha256': cache_hash,
    'checks': checks,
}, indent=2) + '\n')
