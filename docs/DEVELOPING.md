# Developing Ike's Fast Site Search

`readme.txt` is the text for wordpress.org, and `README.md` the one for GitHub. What other plugins can use is in [HOOKS.md](HOOKS.md).

## Develop

```bash
composer install   # coding standards and tests
composer lint      # WordPress standards, and compatibility with PHP 8.3 and up
composer fix       # fix what can be fixed automatically
composer test      # unit tests, without WordPress
node --test tests/scripts/*.test.js   # the scripts of the browser; needs only Node.js
bin/build          # dist/ikes-fast-site-search.zip, holding exactly what wordpress.org gets
```

`bin/build` copies an explicit allowlist (`ikes-fast-site-search.php`, `uninstall.php`, `readme.txt`, `LICENSE`, `src/`,
`assets/`) into the release archive so stray local files never ship.

The settings page ranks results in the browser too, and both rankings have to agree. After a change to the formula in
`Relevance.php`, run `WRITE_RANKINGS=1 composer test` to write what it says to `tests/scripts/rankings.json`, then change
`assets/settings/ranking.js` until its tests pass.

### Tests in a real WordPress

They need WP-CLI and an empty database with "test" in its name, because they empty it:

```bash
export DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=root DB_NAME=wp_test
bin/test-site ../test-site          # makes the site; add a version for an older WordPress, or NETWORK=1 for a network
WP_TESTS_PATH=../test-site composer test:wordpress
```

CI runs them on MySQL 5.7 and 8.0 and MariaDB 10.11, on WordPress 6.5 and the latest, and on a network. The tests for WPGraphQL
and TablePress are skipped without these plugins. `wp plugin install wp-graphql tablepress --activate --path=../test-site` adds
them.

`wp eval-file tests/plugins/members-only.php` protects posts with the membership plugins that a throwaway site has, and looks at
the page and the search as a visitor. `tests/plugins/page-builders.php` does the same with pages of Elementor, Beaver Builder and
Page Builder by SiteOrigin that have a part for some people only. The site has to be open at its own address.

### Benchmark

`bin/benchmark ../test-site nfcorpus` fills such a site with documents that people have judged searches for, and measures how
good and how fast the results are, next to WordPress's own. A change to the ranking has to make them better. See
[the measurements](DESIGN.md#measurements).

## Architecture

The code is domain-driven. Each bounded context has its own directory in `src/`:

```text
src/
  Plugin.php             builds every context's module and boots it
  <Context>/
    <Context>Module.php  connects the context's classes
    Domain/              rules and the interfaces they need; pure PHP
    Application/         use cases, one invokable class each; pure PHP
    Infrastructure/      implementations of those interfaces: tables, WordPress data
    WordPress/           hooks, screens, routes and commands that call the use cases
```

A context uses another one only through `Application/Contracts/` there, and only from its `Infrastructure` or `WordPress`.
`Language/Domain` is open to all, and `Shared` to the outer layers.

`tests/ArchitectureTest.php` fails when Domain or Application uses WordPress or an outer layer, and when a context
reaches into another. [DESIGN.md](DESIGN.md) has the context map, and explains the index, the search and the
settings page.

`assets/` has that page's style and scripts. The browser gets them as they are written, so there is nothing to build.
