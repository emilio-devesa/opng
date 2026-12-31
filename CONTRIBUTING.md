# Contributing to Open Pastebin NG

Thank you for helping improve Open Pastebin NG. Contributions can include bug reports, improvement ideas, documentation, translations, tests, and code.

## How to Contribute

### Report issues

Open an issue in the [GitHub issue tracker](https://github.com/emilio-devesa/opng/issues). Include:

- A clear summary and the expected and actual behavior.
- Steps to reproduce, including sample input where it is safe to share.
- The affected OPNG revision, PHP version and SAPI, database product/version, and browser when relevant.
- Relevant error messages or logs with credentials, session values, personal data, and paste contents removed.

Search existing issues first, and add information to an existing report if it describes the same problem. Do not publish credentials or sensitive security details in a public issue.

### Suggest improvements

Open an issue describing the problem or use case, the proposed behavior, and any relevant accessibility, security, or compatibility considerations. For substantial or user-visible changes, discuss the approach before investing in a large implementation.

### Submit code

1. Fork the repository and create a focused branch from the appropriate base branch. Use `main` unless the maintainers specify another target.
2. Make a small, coherent change that follows the existing patterns. Include or update tests, documentation, and all six translation catalogs where relevant.
3. Run the checks listed in [Development setup and repository structure](#development-setup-and-repository-structure).
4. Open a pull request describing the motivation, implementation, tests run, and any deployment or migration implications. Link the related issue and include screenshots for visible UI changes when useful.
5. Keep the change reviewable; avoid bundling unrelated formatting or refactoring.

Never commit `src/config.php`, credentials, production data, or other secrets. The repository intentionally ignores the local config file.

## License of contributions

OPNG is distributed under the GNU General Public License, version 2 or later (`GPL-2.0-or-later`). By sending a contribution you agree to release it under that license, and you confirm that you have the right to do so. You keep your copyright.

- Start each new code file with the comment `SPDX-License-Identifier: GPL-2.0-or-later`, like the existing ones. `tests/release_contract_test.php` checks it.
- If you include code, images or text by somebody else, say where they come from and under which license, and add them to [`NOTICE`](NOTICE). The license must be compatible with GPL version 2 or later.

## Communication

- Use GitHub issues for reproducible bugs and improvement proposals, and pull request discussions for implementation and review.
- Be respectful, constructive, and specific. Explain disagreements with technical context and stay open to feedback.
- Do not include private user data, real paste contents, passwords, tokens, or database dumps in issues, pull requests, screenshots, or logs.
- For a suspected security vulnerability, do not publish exploit details or sensitive information in a public issue. Use **Security → Report a vulnerability** in the GitHub repository, which only the maintainers can read.

## Development setup and repository structure

### Local setup

You need Composer and the versions of PHP, its extensions and MySQL or MariaDB listed in the [README](README.md#%EF%B8%8F-requirements). Any local Apache or Nginx setup is suitable if it includes them. Check both the CLI PHP and the PHP runtime used by the web server.

1. Clone the repository and install development dependencies:

   ```bash
   git clone https://github.com/emilio-devesa/opng.git
   cd opng
   composer install
   ```

2. Create a local database and configure a dedicated runtime account. Copy `src/config.example.php` to `src/config.php` and enter local credentials, or set the documented `OPNG_DB_*` environment variables. Do not use production credentials or data, and do not reuse the example development credentials in a deployed environment. Use a unique, non-empty runtime password and rotate it if it was ever committed or shared.

3. Create the schema using the separate migration account and CLI installer, as described in the [installation guide](README.md#-installation). Point the web server document root at `src/`, not the repository root.

4. Run static checks:

   ```bash
   composer lint
   composer phpcs
   composer phpstan
   ```

   `phpcs` currently enforces the adapted PSR-12 ruleset in `phpcs.xml` for `src/includes`; new includes must pass it. The rest of the tree will be added to the ruleset as it is cleaned up.

   PHPStan runs at level 6 for `src/` and `tools/`, with `reportUnmatchedIgnoredErrors: true`. Keep the level and fix types instead of adding ignores; the target is to move to level 7 once the legacy entry points have typed boundaries.

5. Run the regression tests that do not need a database. The others print `SKIP`, except two that are only for CI:

   ```bash
   for test in tests/*_test.php; do php "$test" >/dev/null || echo "FAILED: $test"; done
   ```

   The database and HTTP tests create and drop their own databases, and some of them write thousands of rows. Run them only against a disposable server, with the opt-in variables described in the [README](README.md#-development). Never run them against a shared or production database.

   Prefer a test that uses the application, such as a scenario in `tests/http_behavior_test.py`, to one that looks for text in the source code: the second kind fails after a harmless change and passes when the feature is broken (HYG-18).

   For rendered HTML and axe checks, start a PHP server against a disposable seeded database and run `npm install && node tools/a11y_check.mjs`. `OPNG_A11Y_BASE` selects a different base URL; the script signs in as the administrator created by `tools/seed.php`, so set the same `OPNG_SEED_PASSWORD` for both commands.

6. `tools/seed.php` is a CLI-only development seeder. It asks for confirmation, or takes `--force`, and stops if the database has any account that it did not create. The sample accounts share a random password that it prints at the end; `OPNG_SEED_PASSWORD` sets it instead. Never run it in production.

### Repository structure

| Path | Purpose |
| --- | --- |
| `src/` | Web document root and application entry points. |
| `src/admin/` | Administrator panel, user/entry actions, backup, and database guidance. |
| `src/auth/` | Login, registration, logout, CAPTCHA, and password-reset flows. |
| `src/includes/` | Shared database, session, CSRF, validation, permissions, pagination, and layout helpers. |
| `src/assets/` | CSS, JavaScript, six translation catalogs, and locally served vendor assets. |
| `src/install.php` | CLI-only database schema installer and upgrade routine. |
| `tests/` | Regression tests, and integration and HTTP tests on disposable databases. |
| `tools/` | CLI tools for administrators (installer, migrations, doctor, backups, maintenance) and for development (seeder, release and vendor builders). |
| `deploy/` | Example deployment configuration, including Nginx. |
| `docs/` | Installation, upgrade, backup/restore, security and website guides. |
| `.github/workflows/` | Reusable CI suite (`ci-tests.yml`), branch CI, release gate, container workflow and source code of the image. |
| `screenshots/` | Project screenshots used by the README and the GitHub Pages site. |
| `gh-pages` branch | Static project website (no PHP application files). See [`docs/WEBSITE.md`](docs/WEBSITE.md). |

### Releasing a version

The application version has a single source of truth: `OPNG_VERSION` in `src/includes/version.php`. When preparing a release:

1. Bump `OPNG_VERSION` there.
2. Update the current version in `README.md`, `docs/APPLE-CONTAINER.md`, `deploy/apple-container/` and `tools/build_release.sh`, and add the corresponding release section to `CHANGELOG.md`, with the release date instead of `unreleased`. `tests/release_contract_test.php` fails when a version is left behind, and `release.yml` when the date is missing.
3. Refresh the screenshots and the version/features on the `gh-pages` site if the interface or release changed.
4. Run `composer lint`, `composer phpstan` and the non-database tests listed above.
5. Push the tag `vX.Y.Z`. `release.yml` runs every test again, builds the packages and the container image, collects the source code of its GPL programs, and publishes the GitHub Release at the end. To repeat it for a tag that already exists, run `gh workflow run release.yml --ref vX.Y.Z`; never move a published tag.

The footer reads the constant at runtime, so no template needs to be edited.

The bundled libraries in `src/assets/vendor/` are generated: change the version in `tools/build_vendor.sh`, run it, and update the checksums in `tests/frontend_contract_test.php`.

For application requirements, production deployment, and database privileges, see the [README](README.md).
