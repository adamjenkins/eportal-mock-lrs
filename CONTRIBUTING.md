# Contributing to eportal-mock-lrs

Issues and pull requests are welcome.

- **Bugs and ideas:** open an issue at <https://github.com/adamjenkins/eportal-mock-lrs/issues>. Say what
  you ran, what you expected and what happened. Never paste real personal data (names, real
  learner IDs, real study logs); use fictional data.
- **Security problems:** do not open a public issue; see [SECURITY.md](SECURITY.md).
- **Pull requests:** keep them small and focused, one topic each. Add or update tests for every
  behaviour change, and add an entry to `CHANGES.md`.
- **Coding style:** follow the existing code, which uses the Moodle coding style (4-space indent,
  `snake_case` functions, a GPL header and a docblock on every file, class and function) although
  this is standalone PHP, not a Moodle plugin. PHP 8.3 or later, no runtime Composer dependencies.
- **Spec references:** cite the public source a rule rests on, for example
  「相互運用標準モデル Ver. 6.00」 (ICT CONNECT 21) as "V6 p.NN", or the xAPI, LTI, OAuth or RFC
  section.

Run the tests before you open a pull request (the CI runs the same on PHP 8.3 and 8.4):

```
composer install
vendor/bin/phpunit
php bin/self-test.php
```

---

# eportal-mock-lrs への貢献（日本語）

Issue（不具合報告・要望）とプルリクエストを歓迎します。

- **不具合・要望:** <https://github.com/adamjenkins/eportal-mock-lrs/issues> に Issue を作成してください。
  実行した内容、期待した結果、実際の結果を書いてください。実在の個人情報（氏名、実際の利用者識別子、
  実際のスタディ・ログなど）は貼らず、架空のデータを使ってください。
- **セキュリティ上の問題:** 公開の Issue にはせず、[SECURITY.md](SECURITY.md) に従ってください。
- **プルリクエスト:** 1つの話題に絞り、小さくまとめてください。動作を変える場合はテストを追加・更新し、
  `CHANGES.md` に項目を追加してください。
- **コーディングスタイル:** 既存のコードに合わせてください。Moodle プラグインではありませんが、
  Moodle のコーディングスタイル（4 スペースのインデント、`snake_case` の関数名、各ファイルの GPL ヘッダーと、
  ファイル・クラス・関数ごとの docblock）に従っています。PHP 8.3 以上、実行時の Composer 依存はありません。
- **仕様の出典:** 規則の根拠となる公開資料を書いてください。たとえば「相互運用標準モデル Ver. 6.00」
  （ICT CONNECT 21）は「V6 p.NN」、xAPI・LTI・OAuth・RFC は節番号で示します。

プルリクエストの前にテストを実行してください（CI でも PHP 8.3 と 8.4 で同じものを実行します）。

```
composer install
vendor/bin/phpunit
php bin/self-test.php
```
