# Contributing

Format PHP changes consistently with the surrounding WordPress code. Keep the frontend assets in plain CSS and JavaScript and make the plugin work without a remote runtime service.

Run the focused domain checks with `php tests/campaign.php` and check JavaScript with `node --check assets/bar.js`. Build an installable archive and manifest with `python3 scripts/build.py`. Compare the archive hash before and after a reproducibility check.

The browser test `python3 tests/wordpress.py /path/to/fixture` expects an isolated local WordPress Docker lab with database `bars_lab`, WP-CLI mounted at `/opt/bars-lab/wp-cli.phar`, and the generated ZIP mounted in the same directory. The fixture directory supplies `state.json` (container name in `web`, localhost URL in `base`, and `version`) and `auth.json` (synthetic credentials). Python Playwright and Chromium are test dependencies. The test creates synthetic users and campaigns. Use a fresh fixture for each full verification.

Before a directory release, run the wider browser, multisite, Plugin Check, page-cache and workload verification. The first development ZIP is a functional baseline for that work.
