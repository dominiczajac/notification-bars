"""Verify the built installer in a disposable, local WordPress fixture."""
from datetime import datetime, timedelta
from html import escape
from pathlib import Path
import hashlib
import json
import os
import re
import secrets
import subprocess
import sys
from urllib.parse import parse_qs, urlsplit
from zoneinfo import ZoneInfo

from playwright.sync_api import expect, sync_playwright

lab = Path(sys.argv[1]).resolve()
state = json.loads((lab / 'state.json').read_text())
auth = json.loads((lab / 'auth.json').read_text())
root = Path(__file__).resolve().parents[1]
manifest = lab / 'tickloom-notification-promo-bars.json'
if not manifest.is_file():
    manifest = root / 'dist/tickloom-notification-promo-bars.json'
report = json.loads(manifest.read_text())
slug = report['slug']
base = state['base']
assert urlsplit(base).hostname in ('localhost', '127.0.0.1')
assert hashlib.sha256((lab / f'{slug}.zip').read_bytes()).hexdigest() == report['zip_sha256']
env = {key: value for key, value in os.environ.items()
       if key not in ('DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_TLS', 'DOCKER_TLS_VERIFY', 'DOCKER_CERT_PATH')}


def wp(*args):
    response = subprocess.run(
        ['docker', '--host=unix:///var/run/docker.sock', 'exec', state['web'],
         'php', '/opt/bars-lab/wp-cli.phar', '--allow-root', '--path=/var/www/html', *args],
        env=env, capture_output=True, text=True, timeout=60)
    if response.returncode:
        raise RuntimeError(response.stderr.replace(auth['password'], '[REDACTED]')[-1400:])
    return response.stdout.strip()


assert wp('eval', 'echo wp_get_environment_type() . "|" . DB_NAME;') == 'local|bars_lab'
wp('plugin', 'install', f'/opt/bars-lab/{slug}.zip', '--force', '--activate')
payload = json.dumps(list(report['files']))
verified = wp('eval', 'echo wp_json_encode(array_map(static fn($f) => hash_file("sha256", dirname(\\Tickloom\\PromoBars\\FILE)."/".$f), json_decode(' + repr(payload) + ')));')
assert json.loads(verified) == list(report['files'].values())
endpoint = wp('eval', f'echo rest_url("{slug}/v1/resolve");')
screen = f'{base}/wp-admin/admin.php?page={slug}'
help_screen = screen + '-troubleshooting'
homepage = base + '/'
route = f'**/*{slug}*v1*resolve*'
token = 'b' * 32
checks = []
suffix = secrets.token_hex(4)
editor_role = 'bars_editor_' + suffix
editor = 'bars-editor-' + suffix
editor_password = secrets.token_hex(20)
wp('role', 'create', editor_role, 'Fixture promo editor')
wp('cap', 'add', editor_role, 'read', 'manage_tickloom_bars')
wp('user', 'create', editor, editor + '@example.invalid', '--role=' + editor_role, '--user_pass=' + editor_password)
wp('option', 'update', 'timezone_string', 'Europe/Warsaw')
assert wp('eval', 'wp_set_current_user(get_user_by("login",' + repr(editor) + ')->ID); echo current_user_can("manage_tickloom_bars") && !current_user_can("unfiltered_html") ? "yes" : "no";') == 'yes'


def check(value, label):
    assert value, label
    checks.append(label)
    print('PASS', label, flush=True)


if report.get('profile') == 'directory':
    check(wp('eval', 'echo is_dir(dirname(\\Tickloom\\PromoBars\\FILE) . "/languages") ? "yes" : "no";') == 'no',
          'The directory installer has no bundled translation directory')
    wp('eval', f'wp_mkdir_p(WP_LANG_DIR . "/plugins"); if (!copy("/opt/bars-lab/{slug}-pl_PL.mo", '
               f'WP_LANG_DIR . "/plugins/{slug}-pl_PL.mo")) WP_CLI::error("Could not install fixture translation");')
    # WP-CLI booted in English before wp eval runs. Reset the domain so the
    # translation registry resolves it under the selected request locale. WP 6.4
    # needs an explicit load after this late locale switch in the same process.
    locale_lookup = (f'add_filter("locale", static fn() => "pl_PL"); '
                     f'add_filter("pre_determine_locale", static fn() => "pl_PL"); '
                     f'unload_textdomain("{slug}", true); '
                     f'if (version_compare(get_bloginfo("version"), "6.5", "<")) '
                     f'load_textdomain("{slug}", WP_LANG_DIR . "/plugins/{slug}-pl_PL.mo"); '
                     f'echo get_locale()."|".determine_locale()."|".__("Tickloom bars", "{slug}");')
    actual = wp('eval', locale_lookup)
    check(actual == 'pl_PL|pl_PL|Tickloom paski',
          f'WordPress loads the Polish catalog from its standard plugin language directory (got {actual!r})')


def check_button_styles(bar):
    for selector, expected in (
        ('.tickloom-pb-cta', ['rgb(18, 52, 86)', 'rgb(250, 240, 220)', 'Georgia', '18px', '800']),
        ('.tickloom-pb-close', ['rgb(250, 250, 250)', 'rgb(43, 33, 64)', 'monospace', '24px', '700']),
    ):
        actual = bar.locator(selector).evaluate("""button => {
            const style = getComputedStyle(button);
            return [style.color, style.backgroundColor, style.fontFamily.split(',')[0], style.fontSize, style.fontWeight];
        }""")
        check(actual == expected, selector + ' uses its own saved colors and typography')


def coupon_geometry(bar, label):
    # The coupon module creates this nested flex group. Test its layout without a WooCommerce install.
    return bar.locator('.tickloom-pb-inner').evaluate("""(inner, label) => {
        const holder = document.createElement('div');
        const button = document.createElement('button');
        holder.className = 'tickloom-pb-coupon';
        button.className = 'tickloom-pb-cta';
        button.type = 'button';
        button.textContent = label;
        holder.append(button);
        inner.append(holder);
        try {
            const range = document.createRange();
            range.selectNodeContents(button);
            const text = [...range.getClientRects()];
            const rect = button.getBoundingClientRect();
            const style = getComputedStyle(inner);
            const available = inner.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
            return {lines: new Set(text.map(part => part.top)).size, width: rect.width, height: rect.height,
                fits: rect.width <= available + 1 && text.every(part => part.left >= rect.left - 1 && part.right <= rect.right + 1)};
        } finally {
            holder.remove();
        }
    }""", label)


def decision(context, modern=True, **target):
    parameters = {'path': '/', 'token': token, **target}
    if modern:
        parameters['deviceTargeting'] = '1'
    response = context.request.get(endpoint, params=parameters)
    assert response.ok, (response.status, response.text()[:300])
    return response.json(), response.headers


def save_campaign(page):
    # Successive saves redirect to the same URL and render the same success notice.
    with page.expect_navigation(wait_until='domcontentloaded'):
        page.get_by_role('button', name='Save campaign').click()
    expect(page.get_by_text('Campaign saved.', exact=True)).to_be_visible()


with sync_playwright() as playwright:
    engine = sys.argv[2] if len(sys.argv) > 2 else 'chromium'
    assert engine in ('chromium', 'firefox', 'webkit')
    browser_type = getattr(playwright, engine)
    chromium = Path('/usr/bin/chromium')
    options = {'executable_path': str(chromium)} if engine == 'chromium' and chromium.is_file() else {}
    browser = browser_type.launch(**options)
    browser_version = browser.version
    visitor = browser.new_context(viewport={'width': 320, 'height': 800})
    blank = visitor.request.get(homepage)
    cached_html = blank.text()
    empty, headers = decision(visitor)
    check(empty['winner'] is None and empty['token'] == token and 'tickloom-pb-slot' in cached_html,
          'Empty site emits a cacheable loader and an empty resolver decision')
    check('data-resolver="/' in cached_html and 'data-resolver="//' not in cached_html,
          'The frontend markup keeps the REST endpoint relative to the public origin')
    check('data-datalayer="0"' in cached_html and wp('eval', 'echo empty(((array)get_option("tickloom_pb_datalayer",array()))["enabled"]) ? "off" : "on";') == 'off',
          'Analytics data layer is disabled by default')
    analytics_id = int(wp('eval', r'echo \Tickloom\PromoBars\Repository::save(0,0,"Analytics fixture","publish",'
                          + 'array("message_html"=>"<p>Analytics fixture</p>","priority"=>"1000"));'))
    try:
        wp('eval', 'update_option("tickloom_pb_datalayer",array("enabled"=>true,"revision"=>1),false);')
        tracked = visitor.new_page()
        tracked.goto(homepage)
        expect(tracked.get_by_role('region', name='Site announcement')).to_be_visible()
        tracked.wait_for_function("window.dataLayer?.some(item => item.event === 'tickloom_bar_view')")
        tracked.get_by_role('button', name='Dismiss announcement').click()
        events = tracked.evaluate("window.dataLayer.filter(item => item.tickloom_plugin === 'bars')")
        check([item['event'] for item in events] == ['tickloom_bar_view', 'tickloom_bar_close']
              and all(item['tickloom_id'] == analytics_id for item in events),
              'Opt-in dataLayer reports one visible view and an actual close without visitor data')
        tracked.close()
    finally:
        wp('option', 'delete', 'tickloom_pb_datalayer')
        wp('post', 'delete', str(analytics_id), '--force')
    check('private' in headers['cache-control'] and 'no-store' in headers['cache-control'] and headers['x-content-type-options'] == 'nosniff',
          'Public resolver disables response caching and sets nosniff')
    invalid = visitor.request.get(endpoint, params={'path': '/', 'token': 'bad'})
    check(invalid.status == 400, 'Resolver rejects a malformed correlation token')

    admin = browser.new_context(viewport={'width': 1200, 'height': 1000}).new_page()
    # Share WordPress's real login cookies with the browser without depending on login-page scripts.
    login_url = base + '/wp-login.php'
    check(admin.context.request.get(login_url).ok, 'WordPress serves the test login page')
    authenticated = admin.context.request.post(login_url, form={
        'log': editor, 'pwd': editor_password, 'wp-submit': 'Log In',
        'redirect_to': base + '/wp-admin/', 'testcookie': '1',
    })
    check(authenticated.ok and '/wp-admin/' in authenticated.url,
          'WordPress authenticates the test administrator')
    admin.add_init_script("if (!location.hash && new URLSearchParams(location.search).get('page') === 'tickloom-notification-promo-bars') history.replaceState(null, '', location.href + '#tickloom-all');")
    tabbed = admin.context.new_page()
    tabbed.goto(screen)
    general = tabbed.get_by_role('tab', name='General', exact=True)
    appearance = tabbed.get_by_role('tab', name='Appearance', exact=True)
    expect(general).to_have_attribute('aria-selected', 'true')
    expect(tabbed.locator('#tickloom-panel-appearance')).to_be_hidden()
    woo_tab = tabbed.get_by_role('tab', name='WooCommerce', exact=True)
    woo_tab.click()
    woo_panel = tabbed.get_by_role('tabpanel', name='WooCommerce', exact=True)
    expect(woo_panel.get_by_text('Activate WooCommerce to use cart summaries, cross-sells, free shipping goals and discount buttons.')).to_be_visible()
    appearance.click()
    cta_template = tabbed.get_by_label('CTA button template')
    cta_template.select_option('berry-pill')
    expect(tabbed.locator('[name="cta_radius"]')).to_have_value('48')
    expect(tabbed.locator('[name="cta_background"]')).to_have_value('#9b2549')
    tabbed.locator('[name="cta_radius"]').fill('11')
    expect(cta_template).to_have_value('')
    woo_tab.click()
    expect(tabbed.locator('#tickloom-panel-integrations')).to_be_hidden()
    general.click()
    companion = tabbed.get_by_role('region', name='Other Tickloom plugins')
    expect(companion.get_by_role('link')).to_have_count(2)
    expect(companion.locator('img')).to_have_count(2)
    companion.scroll_into_view_if_needed()
    assert companion.locator('img').evaluate_all('images => Promise.all(images.map(image => image.decode())).then(() => images.every(image => image.naturalWidth === 640 && image.naturalHeight === 640))')
    assert all(link.startswith('https://wordpress.org/plugins/')
               for link in companion.get_by_role('link').evaluate_all('links => links.map(link => link.href)'))
    expect(companion.get_by_role('link').locator('img')).to_have_count(2)
    expect(companion.locator('.tickloom-companion-status--inactive')).to_have_count(2)
    expect(companion.get_by_text('Inactive', exact=True)).to_have_count(2)
    expect(tabbed.locator('[data-tickloom-review-card], #tickloom-review-links')).to_have_count(0)
    general.focus()
    general.press('ArrowRight')
    expect(appearance).to_be_focused()
    expect(tabbed.locator('#tickloom-panel-general')).to_be_hidden()
    expect(companion).to_be_visible()
    tabbed.get_by_role('button', name='Show all sections').click()
    expect(tabbed.locator('#tickloom-panel-general')).to_be_visible()
    expect(tabbed.locator('#tickloom-panel-appearance')).to_be_visible()
    tabbed.wait_for_load_state('load')
    help_nav = tabbed.get_by_role('navigation', name='Tickloom navigation')
    help_nav.get_by_role('link', name='Troubleshooting').click()
    tabbed.wait_for_url(help_screen)
    expect(help_nav.get_by_role('link', name='Troubleshooting')).to_have_attribute('aria-current', 'page')
    check(True, 'The campaign navigation link opens the troubleshooting screen')
    tabbed.close()
    check(True, 'Editor tabs support the keyboard and preserve the independent companion sidebar')
    reviewer = browser.new_context(java_script_enabled=False)
    review_page = reviewer.new_page()
    review_page.goto(base + '/wp-login.php')
    review_page.locator('#user_login').fill(auth['username'])
    review_page.locator('#user_pass').fill(auth['password'])
    review_page.locator('#wp-submit').click()
    review_page.wait_for_url('**/wp-admin/**')
    review_screen = screen
    review_key = 'tickloom_pb_review_prompt_v2'
    review_name = 'Tickloom Notification & Promo Bars'
    review_page.goto(base + '/wp-admin/options-general.php')
    expect(review_page.locator('[data-tickloom-review-card], #tickloom-review-links')).to_have_count(0)
    review_page.goto(review_screen)
    expect(review_page.locator('[data-tickloom-review-card]')).to_have_count(0)
    expect(review_page.locator('#tickloom-review-links')).to_be_visible()
    review_page.goto(base + '/wp-admin/index.php')
    review_page.locator('#tickloom_pb_quick_create').get_by_role('button', name='Create and publish bar').press('Enter')
    review_page.wait_for_url('**&saved=1')
    expect(review_page.locator('[data-tickloom-review-card]')).to_have_count(0)
    review_post = int(parse_qs(urlsplit(review_page.url).query)['edit'][0])
    review_user = '--user=' + auth['username']
    assert wp(review_user, 'eval', f'echo (int) (get_user_option("{review_key}")["candidate"] ?? 0);') == str(review_post)
    review_page.goto(review_screen)
    expect(review_page.locator('[data-tickloom-review-card]')).to_have_count(0)
    wp(review_user, 'eval', f'if (empty(get_user_option("{review_key}")["used_at"])) {{ WP_CLI::error("A return after publication must qualify"); }} '
       f'update_user_option(get_current_user_id(), "{review_key}", ["used_at" => time()-7*DAY_IN_SECONDS]);')
    review_page.reload()
    prompt = review_page.get_by_role('region', name=f'Have you used {review_name} on your site?')
    expect(prompt).to_be_visible()
    expect(prompt.get_by_role('button', name='Remind me later')).to_be_visible()
    expect(prompt.locator('.tickloom-review-stars')).to_have_count(0)
    prompt.get_by_role('button', name='Already reviewed').press('Enter')
    expect(review_page.locator('#tickloom-review-links').get_by_role('status')).to_have_text('Review preference saved.')
    review_page.goto(review_screen)
    expect(prompt).to_have_count(0)
    reviewer.close()
    wp('post', 'delete', str(review_post), '--force')
    check(True, 'The review card is limited to ready campaigns and their main screen, with a seven-day wait and native confirmation')
    dashboard = base + '/wp-admin/index.php'
    fallback = browser.new_context(java_script_enabled=False, storage_state=admin.context.storage_state()).new_page()
    fallback.goto(dashboard)
    widget = fallback.locator('#tickloom_pb_quick_create')
    expect(widget.get_by_role('heading', name='Tickloom bars', exact=True)).to_be_visible()
    expect(widget.get_by_label('Countdown timer')).to_have_count(0)
    expect(widget.get_by_text('Install and activate Tickloom Countdown Timers', exact=False)).to_be_visible()
    widget.get_by_label('Campaign preset').select_option('mist')
    widget.get_by_role('button', name='Create and publish bar').click()
    expect(fallback.get_by_text('Campaign saved.', exact=True)).to_be_visible()
    quick_id = int(parse_qs(urlsplit(fallback.url).query)['edit'][0])
    quick_winner = decision(visitor)[0]['winner']
    check(quick_winner['id'] == quick_id and quick_winner['preset'] == 'mist' and not quick_winner['timerUrl'],
          'A bars editor can publish a preset from the Dashboard without JavaScript, a name or Countdown Timers')
    settings_nav = fallback.get_by_role('navigation', name='Tickloom navigation')
    help_link = settings_nav.get_by_role('link', name='Troubleshooting')
    expect(help_link).to_be_visible()
    expect(help_link).to_have_attribute('href', help_screen)
    # Follow the normal href in a no-JS context to verify server rendering independently of click hit-testing.
    help_response = fallback.goto(help_link.get_attribute('href'))
    assert help_response and help_response.ok
    expect(settings_nav.get_by_role('link', name='Troubleshooting')).to_have_attribute('aria-current', 'page')
    expect(fallback.locator('#adminmenu').get_by_role('link', name='Troubleshooting', exact=True)).to_be_visible()
    help_content = fallback.locator('.tickloom-pb-troubleshooting')
    for heading in ('Start here', 'Server and WordPress', 'WP Rocket, FlyingPress, and LiteSpeed Cache', 'Cloudflare', 'Placement and WooCommerce'):
        expect(help_content.get_by_role('heading', name=heading, exact=True)).to_be_visible()
    expect(help_content.get_by_text(f'/wp-json/{slug}/v1/resolve', exact=True)).to_be_visible()
    expect(help_content.get_by_text(f'?rest_route=/{slug}/v1/resolve', exact=True)).to_be_visible()
    expect(help_content.get_by_text(f'?rest_route=%2F{slug}%2Fv1%2Fresolve', exact=True)).to_be_visible()
    expect(help_content.locator('form')).to_have_count(0)
    campaigns_link = settings_nav.get_by_role('link', name='Campaigns')
    expect(campaigns_link).to_have_attribute('href', screen + '#tickloom-pb-campaigns')
    campaigns_response = fallback.goto(campaigns_link.get_attribute('href'))
    assert campaigns_response and campaigns_response.ok
    expect(settings_nav.get_by_role('link', name='Campaigns')).to_have_attribute('aria-current', 'page')
    check(decision(visitor)[0]['winner']['id'] == quick_id, 'The read-only troubleshooting tab works without JavaScript and leaves the published campaign unchanged')
    wp('post', 'delete', str(quick_id), '--force')

    draft = admin.context.new_page()
    draft.goto(screen + '#tickloom-all')
    show_all = draft.locator('[data-tickloom-show-all]')
    expect(show_all).to_be_visible()
    if show_all.get_attribute('aria-pressed') != 'true':
        show_all.click()
    expect(show_all).to_have_attribute('aria-pressed', 'true')
    draft.locator('#tickloom_pb_message-tmce').click()
    draft.wait_for_function("() => window.tinymce?.get('tickloom_pb_message') && !tinymce.get('tickloom_pb_message').isHidden()")
    draft.evaluate("""() => {
        tinymce.get('tickloom_pb_message').setContent('<p><strong>Spring offer</strong></p>');
        document.getElementById('tickloom_pb_message').value = 'Stale textarea';
    }""")
    draft.get_by_label('Campaign name', exact=True).fill('Unsaved campaign')
    draft.locator('select[name=preset]').select_option('mist')
    draft.get_by_label('Button label', exact=True).fill('See the offer')
    draft.get_by_label('Button URL', exact=True).fill('/spring')
    draft.locator('select[name=position]').select_option('header')
    draft.locator('select[name=display_scope]').select_option('posts')
    draft.get_by_label('Priority', exact=True).fill('17')
    draft.locator('#tickloom-pb-preset-name').fill('Seasonal design')
    draft.locator('#tickloom-pb-preset-name').press('Enter')
    expect(draft.locator('#tickloom-pb-preset-save-status')).to_have_text('Preset saved. The campaign was not changed.')
    expect(draft.get_by_label('Campaign name', exact=True)).to_have_value('Unsaved campaign')
    check(decision(visitor)[0]['winner'] is None, 'Saving the unsaved visual editor as a preset does not publish a campaign')
    draft.locator('#tickloom-pb-preset-name').fill('seasonal design')
    draft.locator('#tickloom-pb-save-preset').click()
    expect(draft.locator('#tickloom-pb-preset-save-status')).to_have_text('A preset with this name already exists.')
    stored = json.loads(wp('option', 'get', 'tickloom_pb_presets', '--format=json'))
    check(len(stored) == 1 and 'Spring offer' in next(iter(stored.values()))['fields']['message_html'],
          'Duplicate names are rejected and the preset captures unsaved TinyMCE content')

    draft.get_by_label('Background color HEX', exact=True).fill('#fff')
    draft.get_by_label('Button label', exact=True).fill('Changed button')
    draft.evaluate("tinymce.get('tickloom_pb_message').setContent('<p>Different text</p>')")
    draft.locator('#tickloom-pb-apply-preset').click()
    expect(draft.locator('#tickloom-pb-preset-status')).to_contain_text('Preset applied to the editor.')
    check('Spring offer' in draft.evaluate("tinymce.get('tickloom_pb_message').getContent()"), 'The active visual editor displays the applied message')
    expect(draft.get_by_label('Button label', exact=True)).to_have_value('See the offer')
    expect(draft.get_by_label('Use custom colors')).not_to_be_checked()
    expect(draft.get_by_label('Background color HEX', exact=True)).to_have_value('#e1f1ed')
    expect(draft.locator('select[name=position]')).to_have_value('header')
    expect(draft.locator('select[name=display_scope]')).to_have_value('posts')
    expect(draft.get_by_label('Priority', exact=True)).to_have_value('17')
    check(decision(visitor)[0]['winner'] is None, 'Applying a preset changes presentation without publishing or changing campaign settings')
    failed_nonce = admin.request.post(base + '/wp-admin/admin-ajax.php', form={
        'action': 'tickloom_pb_preset', 'preset_operation': 'read', 'preset_id': next(iter(stored)), 'preset_nonce': 'invalid',
    })
    check(failed_nonce.status == 403, 'The preset endpoint requires its own valid nonce')

    fallback.goto(dashboard)
    widget.get_by_label('Campaign preset').select_option(label='Seasonal design')
    widget.get_by_label('Campaign name (optional)').fill('A real seasonal campaign')
    widget.get_by_role('button', name='Create and publish bar').click()
    expect(fallback.get_by_text('Campaign saved.', exact=True)).to_be_visible()
    quick_id = int(parse_qs(urlsplit(fallback.url).query)['edit'][0])
    quick_winner = decision(visitor)[0]['winner']
    check(quick_winner['id'] == quick_id and quick_winner['preset'] == 'mist' and quick_winner['position'] == 'bottom'
          and 'Spring offer' in quick_winner['messageHtml'] and quick_winner['ctaLabel'] == 'See the offer'
          and not quick_winner['timerUrl'] and not quick_winner['background'],
          'Without JavaScript the Dashboard materializes the saved bar design using the built-in frontend palette and no integrations')
    draft.once('dialog', lambda dialog: dialog.accept())
    draft.locator('#tickloom-pb-delete-preset').click()
    expect(draft.locator('#tickloom-pb-preset-status')).to_contain_text('Preset deleted.')
    check(decision(visitor)[0]['winner']['id'] == quick_id, 'Deleting a preset does not change existing campaigns')
    wp('post', 'delete', str(quick_id), '--force')
    draft.close()
    duplicate = wp('eval', r'''
        require_once dirname( \Tickloom\PromoBars\FILE ) . '/includes/presets.php';
        $preset = \Tickloom\PromoBars\Presets::save( 'Große Aktion', array() );
        add_filter( 'locale', static fn() => 'de_DE' );
        try {
            \Tickloom\PromoBars\Presets::save( 'Grose Aktion', array() );
        } catch ( \InvalidArgumentException $error ) {
            echo $error->getMessage();
        } finally {
            \Tickloom\PromoBars\Presets::remove( $preset['id'] );
        }
    ''')
    check(duplicate == 'A preset with this name already exists.', 'A language switch does not change duplicate-name detection')

    subscriber = 'bars-subscriber-' + suffix
    wp('user', 'create', subscriber, subscriber + '@example.invalid', '--role=subscriber', '--user_pass=' + editor_password)
    restricted = browser.new_context().new_page()
    restricted.goto(base + '/wp-login.php')
    restricted.locator('#user_login').fill(subscriber)
    restricted.locator('#user_pass').fill(editor_password)
    restricted.locator('#wp-submit').click()
    restricted.wait_for_url('**/wp-admin/**')
    restricted.goto(dashboard)
    expect(restricted.locator('#tickloom_pb_quick_create')).to_have_count(0)
    check(True, 'The Dashboard quick-create widget is hidden from subscribers')
    forbidden_help = restricted.goto(help_screen)
    check(forbidden_help.status == 403 and restricted.locator('.tickloom-pb-troubleshooting').count() == 0,
          'Subscribers cannot access the troubleshooting screen directly')
    restricted.context.close()

    if (lab / 'tickloom-countdown-timers.zip').is_file():
        wp('plugin', 'install', '/opt/bars-lab/tickloom-countdown-timers.zip', '--activate')
        fallback.goto(dashboard)
        expect(widget.get_by_text('Create an active timer', exact=False)).to_be_visible()
        wp('eval', '''
            $timer = array( 'deadline' => gmdate( 'Y-m-d\\TH:i:s', time() + 86400 ), 'tz' => 'UTC',
                'campaign_name' => 'Dashboard fixture timer', 'fixed_width' => 300 );
            update_option( 'easy_countdown_timers', array( 'dashboard-fixture' => $timer,
                'archived-fixture' => array_replace( $timer, array( 'archived' => true ) ) ), false );
        ''')
        fallback.goto(dashboard)
        timer_select = widget.get_by_label('Countdown timer')
        expect(timer_select).to_have_value('')
        expect(timer_select.locator('option')).to_have_count(2)
        timer_select.select_option(label='Dashboard fixture timer')
        widget.get_by_label('Campaign name (optional)').fill('Dashboard launch')
        widget.get_by_label('Campaign preset').select_option('coral')
        widget.get_by_role('button', name='Create and publish bar').click()
        expect(fallback.get_by_text('Campaign saved.', exact=True)).to_be_visible()
        saved_timer = fallback.get_by_label('Countdown timer')
        expect(saved_timer).to_have_value('dashboard-fixture')
        expect(fallback.get_by_label('Show a Tickloom countdown on this bar')).to_be_checked()
        quick_id = int(parse_qs(urlsplit(fallback.url).query)['edit'][0])
        quick_winner = decision(visitor)[0]['winner']
        check(quick_winner['id'] == quick_id and quick_winner['preset'] == 'coral' and quick_winner['timerUrl'],
              'A selected timer is saved and included in the published Dashboard bar')
        quick_front = visitor.new_page()
        quick_front.goto(homepage)
        canvas = quick_front.frame_locator('iframe.tickloom-pb-timer').locator('#ect-frame-canvas')
        expect(canvas).to_be_visible()
        starting_time = canvas.get_attribute('data-remaining')
        expect(canvas).not_to_have_attribute('data-remaining', starting_time, timeout=5000)
        check(True, 'The selected timer counts down on the public Dashboard-created bar')
        quick_front.close()
        wp('post', 'delete', str(quick_id), '--force')
        wp('plugin', 'deactivate', 'tickloom-countdown-timers')
    fallback.context.close()
    admin.goto(screen)
    expect(admin.get_by_role('heading', name='Tickloom bars', exact=True)).to_be_visible()
    expect(admin.locator('#adminmenu').get_by_role('link', name='Tickloom bars', exact=True)).to_be_visible()
    expect(admin.get_by_role('checkbox', name='Show a Tickloom countdown on this bar')).to_be_disabled()
    check(True, 'The countdown checkbox is disabled without the timer plugin')

    admin.locator('select[name=preset]').select_option('coral')
    background = admin.get_by_label('Background color HEX', exact=True)
    background_picker = admin.get_by_label('Choose Background color', exact=True)
    expect(background).to_have_attribute('type', 'text')
    expect(background_picker).to_have_value('#fce7e3')
    expect(background).to_have_value('#fce7e3')
    save_campaign(admin)
    blank_campaign_url = admin.url
    site_link = admin.get_by_role('link', name='View website')
    expect(site_link).to_have_attribute('href', homepage)
    auto = visitor.new_page()
    auto.goto(homepage)
    empty_bar = auto.locator('.tickloom-pb-coral')
    expect(empty_bar).to_be_visible()
    expect(empty_bar.get_by_role('button', name='Dismiss announcement')).to_have_text('X')
    check(empty_bar.locator('.tickloom-pb-message').inner_text().strip() == ''
          and admin.get_by_label('Campaign name').input_value() == 'Untitled campaign',
          'A new campaign publishes a visible empty bar with its selected preset and an automatic name')

    background.fill('abc')
    expect(background_picker).to_have_value('#aabbcc')
    background_picker.fill('#234567')
    expect(background).to_have_value('#234567')
    admin.get_by_label('Text color HEX', exact=True).fill('dEf')
    expect(admin.get_by_label('Choose Text color', exact=True)).to_have_value('#ddeeff')
    expect(admin.get_by_label('Use custom colors')).to_be_checked()
    admin.get_by_label('Button label', exact=True).fill('Add the URL later')
    admin.get_by_label('Priority').fill('')
    admin.get_by_role('checkbox', name='Mobile', exact=True).uncheck()
    admin.get_by_role('checkbox', name='Desktop', exact=True).uncheck()
    save_campaign(admin)
    tablet_winner, _ = decision(visitor)
    check(tablet_winner['winner']['devices'] == ['tablet'] and tablet_winner['winner']['background'] == '#234567'
          and tablet_winner['winner']['foreground'].lower() == '#def',
          'Synchronized HEX and picker values save even with a blank priority and partial button')
    check(decision(visitor, modern=False)[0]['winner'] is None,
          'Old frontend scripts receive no winner when they cannot enforce the selected devices')
    auto.reload()
    expect(empty_bar).to_be_hidden()
    for width, shown in ((767, False), (768, True), (1023, True), (1024, False)):
        auto.set_viewport_size({'width': width, 'height': 800})
        if shown:
            expect(empty_bar).to_be_visible()
            expect(empty_bar.locator('.tickloom-pb-cta')).to_have_count(0)
        else:
            expect(empty_bar).to_be_hidden()
    check(True, 'Tablet-only visibility follows both breakpoints and an incomplete CTA stays hidden')

    ids = [int(wp('post', 'create', f'--post_type={post_type}', '--post_status=publish',
                  f'--post_title={title}', '--porcelain'))
           for post_type, title in (('post', 'Included post'), ('post', 'Excluded post'), ('page', 'Included page'))]
    included_post, excluded_post, included_page = ids
    admin.get_by_label('Use custom colors').uncheck()
    admin.get_by_role('checkbox', name='Tablet', exact=True).uncheck()
    admin.locator('select[name=display_scope]').select_option('posts')
    admin.get_by_label('Include rules').fill(str(included_page))
    admin.get_by_label('Exclude rules').fill(str(excluded_post))
    save_campaign(admin)
    check(decision(visitor, postId=included_post, frontPage='0')[0]['winner'] is not None
          and decision(visitor, postId=included_page, frontPage='0')[0]['winner'] is not None
          and decision(visitor, postId=excluded_post, frontPage='0')[0]['winner'] is None,
          'All posts and included page IDs display while excluded post IDs take precedence')
    config, _ = decision(visitor, postId=included_page, frontPage='0')
    check(config['winner']['devices'] == ['mobile', 'tablet', 'desktop'] and config['winner']['background'] == '',
          'Clearing device and custom color selections restores all devices and the preset')
    auto.goto(homepage + f'?p={included_post}')
    expect(empty_bar).to_be_visible()
    with auto.expect_response(lambda response: 'resolve' in response.url):
        auto.goto(homepage + f'?p={excluded_post}')
    expect(empty_bar).to_be_hidden()
    check(True, 'The public WordPress loader applies ID rules on real post URLs')

    admin.locator('select[name=display_scope]').select_option('pages')
    admin.get_by_label('Include rules').fill('')
    admin.get_by_label('Exclude rules').fill('')
    save_campaign(admin)
    check(decision(visitor, postId=included_post, frontPage='0')[0]['winner'] is None
          and decision(visitor, postId=included_page, frontPage='0')[0]['winner'] is not None,
          'All pages excludes posts and matches actual pages')
    admin.locator('select[name=display_scope]').select_option('homepage')
    save_campaign(admin)
    check(decision(visitor, frontPage='1')[0]['winner'] is not None
          and decision(visitor, frontPage='0')[0]['winner'] is None
          and decision(visitor, modern=False)[0]['winner'] is None,
          'Homepage scope requires affirmative homepage context even with old cached loaders')
    wp('option', 'update', 'show_on_front', 'page')
    wp('option', 'update', 'page_on_front', str(included_page))
    auto.goto(homepage)
    expect(empty_bar).to_be_visible()
    check(True, 'Homepage scope also renders on the actual static WordPress front page')
    wp('option', 'update', 'show_on_front', 'posts')
    wp('option', 'update', 'page_on_front', '0')
    auto.close()
    audience_ids = []
    for audience, message in (('new', 'First visit fixture'), ('returning', 'Returning visit fixture')):
        popup = {'visit_audience': audience, 'message_html': '<p>' + message + '</p>', 'priority': '900'}
        payload = json.dumps(popup)
        audience_ids.append(int(wp('eval', r'echo \Tickloom\PromoBars\Repository::save(0,0,"Audience fixture","publish",json_decode('
                                    + repr(payload) + ',true));')))
    first_tab = visitor.new_page()
    first_tab.goto(homepage)
    expect(first_tab.get_by_text('First visit fixture', exact=True)).to_be_visible()
    first_tab.reload()
    expect(first_tab.get_by_text('First visit fixture', exact=True)).to_be_visible()
    first_tab.close()
    next_tab = visitor.new_page()
    next_tab.goto(homepage)
    expect(next_tab.get_by_text('Returning visit fixture', exact=True)).to_be_visible()
    next_tab.close()
    for audience_id in audience_ids:
        wp('post', 'delete', str(audience_id), '--force')
    check(True, 'First and returning browser visits select separate bars across tab sessions')
    protected_id = int(wp('eval', r'echo \Tickloom\PromoBars\Repository::save(0,0,"Page-only fixture","publish",'
                          + 'array("dismissal"=>"page","priority"=>"900"));'))
    try:
        modern_winner = decision(visitor, frontPage='1', pageOnlyDismissalSupport='1')[0]['winner']
        cached_winner = decision(visitor, frontPage='1')[0]['winner']
        check(modern_winner and modern_winner['id'] == protected_id and modern_winner['dismissOnPageOnly'] is True
              and (cached_winner is None or cached_winner['id'] != protected_id),
              'The resolver withholds page-only bars from old loaders unable to enforce the policy')
    finally:
        wp('post', 'delete', str(protected_id), '--force')
    admin.goto(blank_campaign_url)
    scroll_input = admin.get_by_label('Show after scrolling (px)', exact=True)
    expect(scroll_input).to_have_value('0')
    scroll_input.fill('600')
    save_campaign(admin)
    expect(scroll_input).to_have_value('600')
    scroll_winner, _ = decision(visitor, frontPage='1', scrollSupport='1')
    check(scroll_winner['winner']['scrollAfter'] == 600
          and decision(visitor, frontPage='1')[0]['winner'] is None,
          'Resolver returns the saved threshold only to loaders that support it')

    scroll_page = visitor.new_page()
    scroll_page.emulate_media(reduced_motion='reduce')
    with scroll_page.expect_response(lambda response: 'resolve' in response.url and 'scrollSupport=1' in response.url):
        scroll_page.goto(homepage)
    scroll_page.add_style_tag(content='html { scroll-behavior: auto !important } body { min-height: 3000px }')
    delayed_bar = scroll_page.get_by_role('region', name='Site announcement')
    expect(delayed_bar).to_have_count(0)
    scroll_page.evaluate('async () => { scrollTo(0, 599); await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))); }')
    expect(delayed_bar).to_have_count(0)
    scroll_page.evaluate('scrollTo(0, 600)')
    expect(delayed_bar).to_be_visible()
    check(delayed_bar.evaluate('bar => getComputedStyle(bar).animationName') == 'none',
          'Scroll reveal respects reduced motion')
    scroll_page.evaluate('scrollTo(0, 0)')
    expect(delayed_bar).to_be_visible()
    delayed_bar.get_by_role('button', name='Dismiss announcement').click()
    scroll_page.evaluate('scrollTo(0, 800)')
    expect(delayed_bar).to_have_count(0)
    scroll_page.close()
    check(True, 'Bar appears at the configured pixel, stays visible on return and respects dismissal')
    scroll_input.fill('0')
    save_campaign(admin)
    campaign_id = int(admin.locator('.tickloom-pb-admin-form input[name=campaign_id]').input_value())
    wp('eval', f'''
        $settings = get_post_meta({campaign_id}, "_tickloom_pb_config", true);
        unset($settings["display_scope"], $settings["devices"]);
        $settings["hide_small"] = true;
        $settings["target_posts"] = range(100, 140);
        $settings["include_paths"] = array_map(static fn($n) => ["exact", "/" . str_repeat("$n", 1014)], range(1, 4));
        update_post_meta({campaign_id}, "_tickloom_pb_config", wp_slash($settings));
    ''')
    admin.reload()
    legacy_rules = admin.get_by_label('Include rules').input_value()
    check(len(legacy_rules.encode()) > 4096 and not admin.get_by_role('checkbox', name='Mobile', exact=True).is_checked(),
          'The editor combines long legacy ID and path rules and retains legacy device selections')
    admin.get_by_label('Pause this campaign').check()
    save_campaign(admin)
    check(admin.get_by_label('Include rules').input_value() == legacy_rules,
          'Saving an older campaign retains all of its combined include rules')

    admin.goto(screen)
    admin.get_by_label('Campaign name').fill('Private marketing fixture')
    admin.locator('#tickloom_pb_message-html').click()
    admin.locator('#tickloom_pb_message').fill('<p>Oferta <strong>na dziś</strong>. <a href="/details/" title="discard">Szczegóły</a></p>')
    admin.get_by_label('Button label', exact=True).fill('See offer')
    admin.get_by_label('Button URL', exact=True).fill('/offer/')
    admin.get_by_label('Border thickness').select_option('3')
    admin.get_by_label('Border color HEX', exact=True).fill('123abc')
    expect(admin.get_by_label('Choose Border color', exact=True)).to_have_value('#123abc')
    admin.get_by_label('Vertical padding (px)', exact=True).fill('9')
    admin.get_by_label('Horizontal padding (px)', exact=True).fill('18')
    admin.get_by_label('Corner radius (px)', exact=True).fill('14')
    admin.get_by_label('Close character').fill('↗')
    alignment = admin.get_by_role('group', name='Align text, timer and CTA')
    alignment.get_by_role('radio', name='Right', exact=True).check()
    for name, color, fill, font, size, weight in (
        ('CTA button', '#123456', '#faf0dc', 'georgia', '18', '800'),
        ('Close button', '#fafafa', '#2b2140', 'mono', '24', '700'),
    ):
        controls = admin.get_by_role('group', name=name, exact=True)
        controls.get_by_label('Label color HEX', exact=True).fill(color.removeprefix('#'))
        expect(controls.get_by_label('Choose Label color', exact=True)).to_have_value(color)
        controls.get_by_label('Choose Fill color', exact=True).fill(fill)
        expect(controls.get_by_label('Fill color HEX', exact=True)).to_have_value(fill.upper())
        controls.get_by_label('Font family').select_option(font)
        controls.get_by_label('Font size').select_option(size)
        controls.get_by_label('Font weight').select_option(weight)
    admin.locator('#tickloom-pb-css').evaluate("(textarea) => { const editor = textarea.nextElementSibling?.CodeMirror; if (editor) editor.setValue('border-radius: 12px;'); else textarea.value = 'border-radius: 12px;'; }")
    preview = admin.frame_locator('[data-preview-stage] iframe:not(.tickloom-preview-pending)').locator('.tickloom-pb-bar')
    expect(preview).to_be_visible(timeout=15000)
    expect(preview).to_have_attribute('data-alignment', 'right', timeout=15000)
    expect(preview).to_have_css('border-top-left-radius', '12px', timeout=15000)
    check_button_styles(preview)
    expect(preview.get_by_role('button', name='Dismiss announcement')).to_have_text('↗')
    check(preview.locator('.tickloom-pb-cta').evaluate("""cta => {
        const style = getComputedStyle(cta);
        return style.borderTopWidth === '3px' && style.borderTopColor === 'rgb(18, 58, 188)'
            && style.paddingTop === '9px' && style.paddingLeft === '18px' && style.borderTopLeftRadius === '14px';
    }"""), 'The preview displays the custom CTA border, padding and radius')
    expect(preview.get_by_role('button', name='Dismiss announcement')).to_have_css('border-top-width', '0px')
    hide_close = admin.get_by_role('checkbox', name='Hide close button')
    hide_close.check()
    expect(preview).to_have_class(re.compile('tickloom-pb-no-close'), timeout=15000)
    expect(preview.get_by_role('button', name='Dismiss announcement')).to_have_count(0)
    hide_close.uncheck()
    expect(admin.locator('select[name="campaign_status"]')).to_have_count(0)
    pause_campaign = admin.get_by_label('Pause this campaign')
    pause_campaign.check()
    save_campaign(admin)
    edit_url = admin.url
    check(decision(visitor)[0]['winner'] is None, 'A campaign saved with Pause checked stays out of the public resolver')
    check(admin.locator('input[name="config_revision"]').input_value() == '1', 'The paused campaign has a stable revision')

    expect(pause_campaign).to_be_checked()
    pause_campaign.uncheck()
    bad_url = 'mailto:someone@example.invalid'
    admin.get_by_label('Button URL', exact=True).fill(bad_url)
    with admin.expect_response(lambda response: 'admin.php?page=' in response.url and response.request.method == 'POST') as rejected:
        admin.get_by_role('button', name='Save campaign').click()
    check(rejected.value.status == 422 and decision(visitor)[0]['winner'] is None,
          'Invalid CTA leaves the previously saved campaign paused')
    expect(admin.get_by_label('Button URL', exact=True)).to_have_attribute('aria-invalid', 'true')
    expect(admin.locator('#tickloom-pb-error-cta_url')).to_be_visible()
    check(admin.get_by_label('Button URL', exact=True).input_value() == bad_url and not pause_campaign.is_checked(),
          'The inline error keeps both the rejected value and the requested pause setting')

    admin.get_by_label('Button URL', exact=True).fill('/offer/')
    save_campaign(admin)
    public, _ = decision(visitor)
    winner = public['winner']
    check(winner['closeSymbol'] == '↗' and not winner['hideClose']
          and winner['ctaStyle']['border_width'] == '3' and winner['ctaStyle']['border_color'] == '#123abc'
          and winner['ctaStyle']['padding_block'] == '9' and winner['ctaStyle']['padding_inline'] == '18'
          and winner['ctaStyle']['radius'] == '14',
          'The published campaign stores the close character and CTA dimensions')
    check(winner['alignment'] == 'right' and alignment.get_by_role('radio', name='Right', exact=True).is_checked(),
          'Alignment is retained in the editor and projected to the winning bar')
    check(winner['messageHtml'] == '<p>Oferta <strong>na dziś</strong>. <a href="/details/">Szczegóły</a></p>',
          'Message preserves Unicode and allowed formatting while removing attributes')
    check('Private marketing fixture' not in json.dumps(public) and 'schedule' not in winner,
          'Public response contains only a presentation projection')
    check(winner['ctaUrl'] == base + '/offer/' and winner['displayRevision'] == 1,
          'CTA is normalized and a status-only update keeps the display revision')

    form = admin.locator('.tickloom-pb-admin-form').evaluate('(form) => Object.fromEntries(new FormData(form))')
    bad_nonce = dict(form, _wpnonce='invalid')
    check(admin.request.post(base + '/wp-admin/admin-post.php', form=bad_nonce).status == 403,
          'A logged-in campaign editor still needs a valid WordPress nonce')
    old_form = dict(form, config_revision='1', message_html='Old browser form')
    stale_save = admin.request.post(base + '/wp-admin/admin-post.php', form=old_form)
    check(stale_save.status == 422 and decision(visitor)[0]['winner']['messageHtml'] == winner['messageHtml'],
          'A stale admin form cannot replace the published configuration')

    endpoint_parts = urlsplit(endpoint)
    foreign_origin = endpoint_parts._replace(scheme='http', netloc='wordpress-origin.invalid').geturl()
    old_markup, count = re.subn(r'data-resolver="[^"]+"', 'data-resolver="' + escape(foreign_origin, quote=True) + '"', cached_html)
    assert count == 1
    alternate = visitor.new_page()
    alternate.set_viewport_size({'width': 1200, 'height': 850})
    alternate.route(homepage, lambda request: request.fulfill(status=200, content_type='text/html; charset=utf-8', body=old_markup))
    with alternate.expect_response(lambda response: 'resolve' in response.url and response.request.resource_type == 'fetch') as resolver:
        alternate.goto(homepage)
    expect(alternate.get_by_role('link', name='See offer')).to_be_visible()
    check(urlsplit(resolver.value.url).netloc == urlsplit(homepage).netloc,
          'A cached loader with a different REST origin still shows the bar using a same-origin request')
    desktop_bar = alternate.get_by_role('region', name='Site announcement')
    short_coupon = coupon_geometry(desktop_bar, 'Apply discount')
    longer_coupon = coupon_geometry(desktop_bar, 'Apply my weekend discount')
    check(short_coupon['fits'] and longer_coupon['fits'] and short_coupon['lines'] == longer_coupon['lines'] == 1
          and short_coupon['height'] == longer_coupon['height'] and longer_coupon['width'] > short_coupon['width'],
          'Desktop coupon buttons follow their label width without splitting ordinary words')
    alternate.close()

    # Exercise the browser-side contract with a linked-popup decision, without assuming Popups is installed.
    landing = base + '/campaign-landing/?utm_source=newsletter&ref=first%20touch'
    landing_context = browser.new_context(viewport={'width': 1200, 'height': 850})
    landing_page = landing_context.new_page()
    reads = []
    landing_page.on('request', lambda request: reads.append(request.url) if request.resource_type == 'document' else None)
    # An isolated page with the installed client makes this a navigation contract, not a check of theme scripts.
    markup = '<!doctype html><div id="tickloom-pb-slot" hidden data-resolver="/fixture-resolve" data-site="a" ' \
             'data-label="Site announcement" data-close="Close"></div>' \
             f'<script src="{escape(base)}/wp-content/plugins/{slug}/assets/bar.js"></script>'
    landing_page.route(re.compile(r'/campaign-landing/\?'), lambda request: request.fulfill(content_type='text/html', body=markup))

    def linked_decision(request):
        sent = parse_qs(urlsplit(request.request.url).query)['token'][0]
        now = int(datetime.now().timestamp() * 1000)
        offer = {'id':7, 'displayRevision':1, 'position':'bottom', 'preset':'midnight', 'hideSmall':False,
                 'messageHtml':'Linked campaign fixture', 'ctaLabel':'Open linked popup', 'ctaUrl':'',
                 'sharedPopupId':42, 'newTab':False}
        request.fulfill(json={'schemaVersion':1, 'token':sent, 'serverNow':now, 'validUntil':now+60000,
                              'nextCheckAt':now+52000, 'configRevision':1, 'winner':offer})

    landing_page.route('**/fixture-resolve?*', linked_decision)
    landing_page.goto(landing)
    linked_cta = landing_page.get_by_role('link', name='Open linked popup')
    expect(linked_cta).to_have_attribute('href', landing + '#tickloom-popup-42')
    landing_page.evaluate("""() => {
        history.replaceState(null, '', '?utm_source=newsletter&ref=second%20touch');
        window.landingFixture = true;
    }""")
    rewritten = landing.replace('first%20touch', 'second%20touch')
    expect(landing_page).to_have_url(rewritten)
    linked_cta.click()
    expect(landing_page).to_have_url(rewritten + '#tickloom-popup-42')
    check(reads == [landing] and landing_page.evaluate('window.landingFixture === true'),
          f'An automatic popup link keeps the current landing and query without a document reload (document requests {len(reads)})')
    landing_context.close()

    page = visitor.new_page()
    page.route(homepage, lambda request: request.fulfill(status=200, content_type='text/html; charset=utf-8', body=cached_html))
    page.goto(homepage)
    expect(page.get_by_role('region', name='Site announcement')).to_be_visible(timeout=10000)
    expect(page.get_by_role('link', name='See offer')).to_be_visible()
    expect(page.get_by_role('link', name='See offer')).to_have_css('padding-inline-start', '18px')
    expect(page.get_by_role('link', name='See offer')).to_have_css('padding-block-start', '9px')
    expect(page.get_by_role('link', name='See offer')).to_have_css('border-top-left-radius', '14px')
    expect(page.get_by_role('button', name='Dismiss announcement')).to_have_css('border-top-width', '0px')
    check(page.locator('.tickloom-pb-bar').evaluate("""bar => {
        const box = bar.getBoundingClientRect();
        const close = bar.querySelector('.tickloom-pb-close').getBoundingClientRect();
        const text = bar.querySelector('.tickloom-pb-message');
        return getComputedStyle(text).textAlign === 'right'
            && close.top - box.top < 16 && box.right - close.right <= 17
            && text.getBoundingClientRect().right < close.left;
    }"""), 'Mobile right alignment keeps the close button at the upper right with room for the content')
    check_button_styles(page.get_by_role('region', name='Site announcement'))
    long_coupon = coupon_geometry(page.get_by_role('region', name='Site announcement'), 'WeekendDiscount' * 8)
    check(long_coupon['fits'] and long_coupon['lines'] > 1 and long_coupon['height'] >= 44,
          'At 320 CSS pixels even an unbroken label wraps within the available width')
    check(page.evaluate('document.documentElement.scrollWidth') == 320, 'The old HTML loader renders the new campaign at 320 CSS pixels')
    page.evaluate("""() => {
        const overlay = document.createElement('div');
        overlay.id = 'fixture-layer';
        overlay.style.cssText = 'position:fixed;inset:0;background:white;z-index:2147483647';
        document.body.append(overlay);
        document.body.style.minHeight = '240vh';
        window.scrollTo(0, 500);
    }""")
    bar = page.locator('.tickloom-pb-bar')
    check(bar.evaluate("""bar => {
        const rect = bar.getBoundingClientRect();
        return bar.matches(':popover-open') && bar.contains(document.elementFromPoint(rect.x + 20, rect.y + 12))
            && Math.abs(rect.bottom - window.innerHeight) < 2 && window.scrollY > 0;
    }"""), 'The bottom bar stays fixed while scrolling and paints above a maximum-z-index element')
    page.evaluate("""() => {
        document.getElementById('fixture-layer').remove();
        const dialog = document.createElement('dialog');
        dialog.textContent = 'Fixture modal';
        document.body.append(dialog); dialog.showModal();
    }""")
    expect(bar).to_be_hidden()
    page.evaluate("document.querySelector('dialog').close()")
    expect(bar).to_be_visible()
    check(True, 'Native modal dialogs remain above the bar')
    page.get_by_role('link', name='See offer').focus()
    page.keyboard.press('Tab')
    expect(page.get_by_role('button', name='Dismiss announcement')).to_be_focused()
    page.keyboard.press('Enter')
    expect(page.locator('#tickloom-pb-slot')).to_be_hidden()
    check(page.evaluate('document.activeElement === document.body'), 'Keyboard dismissal returns focus to the document')
    with page.expect_response(lambda r: 'resolve' in r.url and r.request.resource_type == 'fetch'):
        page.reload()
    expect(page.locator('#tickloom-pb-slot')).to_be_hidden()
    check(True, 'Dismissal survives a reload in the same browser session')

    site = page.locator('#tickloom-pb-slot').get_attribute('data-site')
    active_key = f'tickloom-pb:{site}:{winner["id"]}:{winner["displayRevision"]}'
    expired_key = f'tickloom-pb:{site}:{winner["id"]}:9999'
    foreign_key = 'other-plugin:fixture'
    no_store_context = browser.new_context()
    no_store = no_store_context.new_page()
    no_store.add_init_script('''
        window.storageReads = [];
        for (const name of ['sessionStorage', 'localStorage']) {
            const store = window[name];
            Object.defineProperty(window, name, {
                get() { if (new Error().stack.includes('/assets/bar.js')) window.storageReads.push(name); return store; }
            });
        }
    ''')
    def page_only_response(request):
        parameters = parse_qs(urlsplit(request.request.url).query)
        decision = dict(winner, dismissHours=0, dismissOnPageOnly=True, hideClose=False)
        decision.pop('statistics', None)
        request.fulfill(json=dict(public, token=parameters['token'][0], winner=decision))
    no_store.route(route, page_only_response)
    no_store.goto(homepage)
    plain_banner = no_store.get_by_role('region', name='Site announcement')
    expect(plain_banner).to_be_visible()
    plain_banner.get_by_role('button', name='Dismiss announcement').click()
    expect(plain_banner).to_be_hidden()
    check(no_store.evaluate('window.storageReads') == [], 'Page-only dismissal does not access browser storage')
    no_store.reload()
    expect(plain_banner).to_be_visible()
    check(no_store.evaluate('window.storageReads') == [], 'Page-only dismissal is forgotten on reload without storage')
    no_store_context.close()
    for storage_enabled, hours in ((True, 1), (False, 720)):
        timed_context = browser.new_context()
        timed = timed_context.new_page()
        timed.add_init_script('''
            const fixtureNow = Date.now.bind(Date);
            window.dismissalClockOffset = 0;
            Date.now = () => fixtureNow() + window.dismissalClockOffset;
        ''')
        if storage_enabled:
            timed.add_init_script(f'''localStorage.setItem({json.dumps(expired_key)}, '1');
                localStorage.setItem({json.dumps(foreign_key)}, '1');''')
        else:
            timed.add_init_script('''Object.defineProperty(window, 'localStorage', {
                get() { throw new DOMException('Fixture storage denied', 'SecurityError'); }
            });''')
        timed_requests = []

        def timed_response(request):
            parameters = parse_qs(urlsplit(request.request.url).query)
            timed_requests.append(request.request.url)
            request.fulfill(json=dict(public, token=parameters['token'][0], winner=dict(winner, dismissHours=hours)))

        timed.route(route, timed_response)
        timed.goto(homepage)
        banner = timed.get_by_role('region', name='Site announcement')
        expect(banner).to_be_visible()
        if storage_enabled:
            check(timed.evaluate('keys => keys.map(key => localStorage.getItem(key))', [expired_key, foreign_key]) == [None, '1'],
                  'A public visit cleans expired dismissals from older display revisions and preserves unrelated storage')
        before_click = timed.evaluate('Date.now()')
        banner.get_by_role('button', name='Dismiss announcement').click()
        expect(banner).to_be_hidden()
        after_click = timed.evaluate('Date.now()')
        if storage_enabled:
            expiry_time = int(timed.evaluate('key => localStorage.getItem(key)', active_key))
            check(before_click <= expiry_time - hours * 3600000 <= after_click,
                  'Timed dismissal stores the configured expiration timestamp')
        else:
            expiry_time = after_click + hours * 3600000
        # Move the wall clock near the deadline while preserving the live resolver decision.
        timed.evaluate('''expiry => {
            window.dismissalClockOffset = expiry - Date.now() - 1500;
            window.dispatchEvent(new Event('resize'));
        }''', expiry_time)
        expect(banner).to_be_hidden()
        expect(banner).to_be_visible(timeout=6000)
        check(len(timed_requests) == 1, 'The open tab restores the bar without a new resolver request' +
              (' even when storage is blocked at the maximum duration' if not storage_enabled else ''))
        if storage_enabled:
            check(timed.evaluate('key => localStorage.getItem(key)', active_key) is None,
                  'The expired dismissal is removed from local storage when the open tab restores the bar')
        timed_context.close()

    stale = browser.new_context().new_page()
    def stale_response(request):
        fresh = dict(public)
        fresh['token'] = 'c' * 32
        request.fulfill(json=fresh)
    stale.route(route, stale_response)
    with stale.expect_response(lambda r: 'resolve' in r.url and r.request.resource_type == 'fetch'):
        stale.goto(homepage)
    expect(stale.locator('#tickloom-pb-slot')).to_be_hidden()
    check(True, 'The browser rejects cached JSON echoed for a different request')

    expiry = browser.new_context().new_page()
    def expire_response(request):
        parameters = parse_qs(urlsplit(request.request.url).query)
        fresh = dict(public, token=parameters['token'][0], serverNow=100000, validUntil=101500, nextCheckAt=101500)
        request.fulfill(json=fresh) if expire_response.calls == 0 else request.abort()
        expire_response.calls += 1
    expire_response.calls = 0
    expiry.route(route, expire_response)
    expiry.goto(homepage)
    expect(expiry.get_by_role('region', name='Site announcement')).to_be_visible()
    expect(expiry.locator('#tickloom-pb-slot')).to_be_hidden(timeout=4000)
    check(True, 'A valid decision expires even when the next request fails')

    responsive = browser.new_page(viewport={'width': 767, 'height': 800}, reduced_motion='reduce')
    layout_winner = dict(winner, hideSmall=True, messageHtml='<p>Oferta ważna przez ograniczony czas w naszym sklepie internetowym</p>')
    layout_winner.pop('devices')
    def responsive_decision(request):
        parameters = parse_qs(urlsplit(request.request.url).query)
        request.fulfill(json=dict(public, token=parameters['token'][0], winner=layout_winner))
    responsive.route(route, responsive_decision)
    with responsive.expect_response(lambda response: 'resolve' in response.url):
        responsive.goto(homepage)
    responsive.evaluate("document.documentElement.dir = 'rtl'")
    expect(responsive.locator('#tickloom-pb-slot')).to_be_hidden()
    responsive.set_viewport_size({'width': 768, 'height': 800})
    expect(responsive.get_by_role('region', name='Site announcement')).to_be_visible()
    check(responsive.evaluate('document.documentElement.scrollWidth === innerWidth'),
          'A long RTL message fits at the 768 px breakpoint with reduced motion')
    responsive.set_viewport_size({'width': 767, 'height': 800})
    expect(responsive.locator('#tickloom-pb-slot')).to_be_hidden()
    check(True, 'A valid decision honors hide-on-mobile while resizing across 768 CSS pixels')

    compact = browser.new_page(viewport={'width': 320, 'height': 560})
    timer_url = homepage + '?fixture=compact-timer'
    compact_winner = dict(winner, alignment='center', timerUrl=timer_url, timerLabel='Countdown',
                          timerSize={'width': 350, 'height': 79},
                          messageHtml='Wiadomość, Wiadomość, Wiadomość, Wiadomość, Wiadomość, Wiadomość')
    compact.route(timer_url, lambda request: request.fulfill(content_type='text/html', body='<!doctype html>'))
    def compact_decision(request):
        token = parse_qs(urlsplit(request.request.url).query)['token'][0]
        request.fulfill(json=dict(public, token=token, winner=compact_winner))
    compact.route(route, compact_decision)
    compact.goto(homepage)
    compact_bar = compact.get_by_role('region', name='Site announcement')
    expect(compact_bar.locator('iframe')).to_be_visible()
    check(compact_bar.evaluate('(bar) => bar.scrollHeight === bar.clientHeight && bar.scrollWidth === bar.clientWidth'),
          'A centered message, countdown and CTA fit at 320 by 560 without a scrollbar')
    compact.close()

    admin.goto(edit_url)
    admin.get_by_label('Close button horizontal position').select_option('left')
    admin.get_by_label('Close button vertical position').select_option('bottom')
    save_campaign(admin)
    expect(admin.get_by_label('Close button horizontal position')).to_have_value('left')
    expect(admin.get_by_label('Close button vertical position')).to_have_value('bottom')
    placed = browser.new_page(viewport={'width': 320, 'height': 750})
    placed.goto(homepage)
    placement = placed.get_by_role('region', name='Site announcement')
    expect(placement).to_have_attribute('data-close-x', 'left')
    expect(placement).to_have_attribute('data-close-y', 'bottom')
    check(placement.evaluate("""bar => {
        const box = bar.getBoundingClientRect();
        const button = bar.querySelector('.tickloom-pb-close').getBoundingClientRect();
        const message = bar.querySelector('.tickloom-pb-message').getBoundingClientRect();
        return button.left - box.left < 18 && box.bottom - button.bottom < 18 && message.left > button.right;
    }"""), 'The saved bottom-left close button stays clear of the mobile bar content')
    placed.close()
    admin.get_by_role('checkbox', name='Hide close button').check()
    save_campaign(admin)
    check(decision(visitor)[0]['winner']['hideClose'] is True, 'The saved hide option reaches the public resolver')
    hidden_close = browser.new_page()
    hidden_close.goto(homepage)
    hidden_bar = hidden_close.get_by_role('region', name='Site announcement')
    expect(hidden_bar).to_have_class(re.compile('tickloom-pb-no-close'))
    expect(hidden_bar.get_by_role('button', name='Dismiss announcement')).to_have_count(0)
    hidden_close.close()
    admin.get_by_label('Pause this campaign').check()
    save_campaign(admin)
    check(decision(visitor)[0]['winner'] is None, 'Pausing removes the published campaign from fresh decisions')

    admin.goto(screen)
    admin.get_by_label('Campaign name').fill('Schedule fixture')
    admin.locator('#tickloom_pb_message-html').click()
    admin.locator('#tickloom_pb_message').fill('Scheduled message')
    schedule = admin.locator('select[name=schedule]')
    starts_at = admin.locator('input[name=starts_at]')
    ends_at = admin.locator('input[name=ends_at]')
    now = datetime.now(ZoneInfo('Europe/Warsaw'))
    future_start = (now + timedelta(days=2)).strftime('%Y-%m-%dT%H:%M')
    future_end = (now + timedelta(days=4)).strftime('%Y-%m-%dT%H:%M')
    starts_at.fill(future_start)
    ends_at.fill(future_end)
    expect(schedule).to_have_value('once')
    # An older form or disabled admin JavaScript can submit dates with the original mode.
    schedule.evaluate("control => { control.value = 'always'; }")
    save_campaign(admin)
    expect(starts_at).to_have_value(future_start)
    expect(ends_at).to_have_value(future_end)
    check(schedule.input_value() == 'once' and decision(visitor)[0]['winner'] is None,
          'Dates entered under Always are saved as a range and a future campaign stays hidden')

    current_start = (now - timedelta(days=2)).strftime('%Y-%m-%dT%H:%M')
    starts_at.fill(current_start)
    save_campaign(admin)
    expect(starts_at).to_have_value(current_start)
    active_page = visitor.new_page()
    active_page.goto(homepage)
    expect(active_page.get_by_text('Scheduled message', exact=True)).to_be_visible()
    active_page.close()
    check(True, 'A campaign appears on the website during its saved local date range')

    schedule.select_option('always')
    expect(starts_at).to_have_value('')
    expect(ends_at).to_have_value('')
    save_campaign(admin)
    check(schedule.input_value() == 'always' and decision(visitor)[0]['winner'] is not None,
          'Explicitly switching back to Always clears the date limits')
    schedule.select_option('once')
    admin.locator('input[name=starts_at]').fill('2030-10-27T02:30')
    admin.locator('input[name=ends_at]').fill('2030-10-27T04:00')
    save_campaign(admin)
    occurrences = admin.locator('select[name=start_fold]')
    expect(occurrences).to_have_value('earlier')
    options = occurrences.locator('option').all_text_contents()
    check(any('UTC+02:00' in value for value in options) and any('UTC+01:00' in value for value in options),
          'An ambiguous date defaults to the first occurrence and displays both UTC offsets')
    occurrences.select_option('later')
    save_campaign(admin)
    expect(occurrences).to_have_value('later')
    friday = admin.get_by_role('checkbox', name='Friday')
    friday.check()
    expect(schedule).to_have_value('weekly')
    # Cached admin scripts may still submit the old mode when new weekdays are checked.
    schedule.evaluate("control => { control.value = 'once'; }")
    save_campaign(admin)
    expect(schedule).to_have_value('weekly')
    expect(friday).to_be_checked()
    expect(starts_at).to_have_value('2030-10-27T02:30')
    expect(ends_at).to_have_value('2030-10-27T04:00')
    expect(occurrences).to_have_value('later')
    expect(admin.get_by_label('Weekly start')).to_have_value('00:00')
    expect(admin.get_by_label('Weekly end')).to_have_value('00:00')
    check(True, 'Checking a weekday saves the weekly schedule and preserves existing date limits even with an older editor script')

    schedule.evaluate("control => { control.value = 'once'; }")
    save_campaign(admin)
    expect(schedule).to_have_value('once')
    expect(friday).not_to_be_checked()
    expect(starts_at).to_have_value('2030-10-27T02:30')
    expect(ends_at).to_have_value('2030-10-27T04:00')
    check(True, 'An explicit date-only selection with unchanged weekly settings still works without the new script')

    starts_at.fill('')
    ends_at.fill('')
    admin.get_by_label('Weekly start').fill('22:00')
    expect(schedule).to_have_value('weekly')
    friday.check()
    admin.get_by_label('Weekly end').fill('02:00')
    save_campaign(admin)
    heading = admin.get_by_role('heading', name='Upcoming windows in the saved schedule')
    expect(heading).to_be_visible()
    windows = admin.locator('h3 + .ul-disc li')
    expect(windows).to_have_count(3)
    check(all('22:00' in text and '02:00' in text for text in windows.all_text_contents()),
          'The saved weekly schedule lists three overnight windows in local time')
    admin.get_by_role('checkbox', name='Friday').uncheck()
    admin.get_by_label('Weekly start').fill('')
    admin.get_by_label('Weekly end').fill('')
    save_campaign(admin)
    check(decision(visitor)[0]['winner'] is not None,
          'Missing weekdays and times still publish an all-day weekly bar')
    schedule.select_option('once')
    expect(friday).not_to_be_checked()
    expect(admin.get_by_label('Weekly start')).to_have_value('')
    expect(admin.get_by_label('Weekly end')).to_have_value('')
    check(True, 'Explicitly choosing a date-only schedule clears the weekly controls in the editor')
    legacy_label = 'Legacy draft campaign fixture'
    legacy = int(wp('eval', r"echo \Tickloom\PromoBars\Repository::save(0,0,'Legacy campaign','draft',"
                    "['message_html'=>'<p>" + legacy_label + "</p>','priority'=>'1000']);"))
    admin.goto(screen + '&edit=' + str(legacy))
    expect(pause_campaign).to_be_checked()
    legacy_form = admin.locator('.tickloom-pb-admin-form')
    old_fields = legacy_form.evaluate('form => Object.fromEntries(new FormData(form))')
    old_fields.pop('paused')
    old_fields.update(campaign_status='publish', campaign_name='x' * 161)
    old_error = admin.request.post(legacy_form.get_attribute('action'), form=old_fields, max_redirects=0)
    pause_markup = re.search(r'<input type="checkbox" name="paused"[^>]*>', old_error.text())
    check(old_error.status == 422 and pause_markup and 'checked=' not in pause_markup.group(),
          'An invalid save from an old editor keeps its explicit request to activate the draft')
    save_campaign(admin)
    check(legacy_label not in (decision(visitor)[0]['winner'] or {}).get('messageHtml', ''),
          'Saving an old draft preserves its visibility through Pause')
    pause_campaign.uncheck()
    save_campaign(admin)
    check(legacy_label in decision(visitor)[0]['winner']['messageHtml'],
          'Unchecking Pause activates an old draft without creating a new campaign')
    settings_admin = browser.new_page()
    settings_admin.goto(base + '/wp-login.php')
    settings_admin.locator('#user_login').fill(auth['username'])
    settings_admin.locator('#user_pass').fill(auth['password'])
    settings_admin.locator('#wp-submit').click()
    settings_admin.wait_for_url('**/wp-admin/**')
    settings_admin.goto(screen)
    analytics_form = settings_admin.locator('form:has(input[name="action"][value="tickloom_pb_datalayer_setting"])')
    values = analytics_form.evaluate('form => Object.fromEntries(new FormData(form))')
    values['datalayer'] = '1'
    first = settings_admin.request.post(base + '/wp-admin/admin-post.php', form=values, max_redirects=0)
    stale = settings_admin.request.post(base + '/wp-admin/admin-post.php', form=dict(values, datalayer=''), max_redirects=0)
    check(first.status == 302 and stale.status == 409
          and wp('eval', 'echo !empty(((array)get_option("tickloom_pb_datalayer",array()))["enabled"]) ? "on" : "off";') == 'on',
          'A stale analytics settings form cannot turn off a newer opt-in choice')
    wp('option', 'delete', 'tickloom_pb_datalayer')
    settings_admin.close()
    browser.close()

debug = wp('eval', 'echo is_file(WP_CONTENT_DIR."/debug.log") ? file_get_contents(WP_CONTENT_DIR."/debug.log") : "";')
check('/plugins/' + slug + '/' not in debug, 'WP_DEBUG contains no plugin-origin warnings or errors')
(lab / 'verification.json').write_text(json.dumps({'wordpress': state['version'], 'php': state.get('php'), 'browser': {'engine': engine, 'version': browser_version}, 'commit': report['commit'],
    'zip_sha256': report['zip_sha256'], 'checks': checks}, indent=2) + '\n')
