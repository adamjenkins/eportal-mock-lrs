# Changes

## 0.1.0 (unreleased, alpha)

- While a Basic password or OAuth client secret is still the published `change-me`, the stub logs
  a warning when it loads the configuration and answers requests from clients that are not on the
  loopback interface with HTTP 500 and an explanation. Requests from `127.0.0.1` / `::1` keep
  working.
- Source archives (`git archive`, GitHub downloads) now include `tests/` and `phpunit.xml.dist`,
  so `php bin/self-test.php` works from a downloaded archive.
- README rewritten for a public audience (English and Japanese); CONTRIBUTING.md and SECURITY.md
  added; code comments cite public sources (V6 page numbers) only.
- First version: xAPI 1.0.3 Statement Resource (PUT, POST, GET, HEAD) with conflict rules,
  all-or-nothing batches, voiding, filters including the 相互運用標準モデル Ver. 6.00
  `categoryId`/`categoryType` and partial `account` agent matching, pinned `more` paging,
  `format`, version-header enforcement, `about`, HTTP Basic and OAuth 2.0 client-credentials
  bearer tokens, 403 for State/Agents/Activities/profile resources, `strict_actor`, `_mock`
  inspection and reset, PHPUnit tests and a dependency-free self-test.
