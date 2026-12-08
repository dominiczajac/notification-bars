# Contributing

Format PHP changes consistently with the surrounding WordPress code. Keep the frontend assets in plain CSS and JavaScript and make the plugin work without a remote runtime service.

Run the focused domain checks with `php tests/campaign.php` and `php tests/statistics.php`, and check JavaScript with `node --check assets/bar.js`. Build an installable archive and manifest with `python3 scripts/build.py`. Compare the archive hash before and after a reproducibility check.

Run `python3 scripts/verify-wordpress.py --engine chromium --engine webkit` after building the archive. Install Playwright 1.62.0 and its Chromium and WebKit browsers first. The runner uses local Docker to create a fresh, loopback-only WordPress site per browser, installs the exact ZIP, and performs Plugin Check on the verified installer. Evidence is written to `dist/`. The Verify plugin GitHub workflow runs the same commands.

For a directory candidate, also run the Chromium profile with `--minimum` for WordPress 6.4.0 and PHP 8.1. Run `--page-cache` on the current WordPress profile to verify publication, pausing and scheduled expiry against the same cached HTML with WP Super Cache. Supply `--countdown-zip` to exercise the optional timer integration with a real installer.

Build the WordPress.org submission with `python3 scripts/build.py --directory` and verify that archive with `python3 scripts/verify-wordpress.py --installer dist/tickloom-notification-promo-bars-directory.zip`. The directory installer uses WordPress language packs, while the default installer includes the bundled Polish catalog.

To use a disposable fixture directly, run `python3 tests/wordpress.py /path/to/fixture [chromium|firefox|webkit]`. The fixture uses the `bars_lab` database and mounts WP-CLI and the generated ZIP under `/opt/bars-lab`. It supplies `state.json` (container name in `web`, localhost URL in `base`, and `version`) and `auth.json` (synthetic credentials).

Before a directory release, run the wider browser, multisite, Plugin Check, page-cache and workload verification. The first development ZIP is a functional baseline for that work.
