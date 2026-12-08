# Mock LRS (eportal-mock-lrs)

A minimal **xAPI 1.0.3 LRS stub** for testing a 学習eポータル (learning e-portal) against the
LRS rules of the ICT CONNECT 21 「初等中等教育におけるシステム間連携のための相互運用標準モデル」
**Ver. 6.00** (March 2026), called "V6" below.

It is part of the **学習eポータル suite for Moodle**, a set of Moodle plugins and test helpers
that let a Moodle site act as a learning e-portal under V6:

- [moodle-ltisource_eportal](https://github.com/adamjenkins/moodle-ltisource_eportal): identity and LTI 1.3 launch layer (learner UUID, school code, roles)
- [moodle-tool_oneroster](https://github.com/adamjenkins/moodle-tool_oneroster): class-list import (OneRoster 1.2 Japan Profile)
- [moodle-mod_mexcbt](https://github.com/adamjenkins/moodle-mod_mexcbt): MEXCBT activity (LTI 1.3 launch, Deep Linking, grades)
- [moodle-tool_eportal_xapi](https://github.com/adamjenkins/moodle-tool_eportal_xapi): study-log link (MEXCBT study logs, xAPI to an LRS)
- [moodle-report_eportal](https://github.com/adamjenkins/moodle-report_eportal): results view
- [moodle-block_eportal_home](https://github.com/adamjenkins/moodle-block_eportal_home): home page block
- [eportal-fixtures](https://github.com/adamjenkins/eportal-fixtures): test fixtures and generators
- [eportal-mock-mexcbt](https://github.com/adamjenkins/eportal-mock-mexcbt): mock MEXCBT for local testing
- [eportal-mock-lrs](https://github.com/adamjenkins/eportal-mock-lrs): this repository

> **Local development and CI only. Not for production.** This is a stub, not a conformant LRS:
> it implements only the Statement Resource, `about` and an OAuth 2.0 token endpoint, and xAPI
> itself says a partial implementation "is simply not an LRS". Bind it to `127.0.0.1` (never
> `0.0.0.0`). `/_mock/*` has no authentication. Use fictional test data only, never real study
> logs or real children's data.

## Status

**ALPHA (0.1.0, unreleased).** Built and tested only against the other parts of this suite
(the Moodle plugins, the mock MEXCBT and generated rosters). Not verified against a real LRS or
real MEXCBT study logs, and not conformance-certified.

## Requirements

- PHP 8.3 or 8.4 with `pdo_sqlite` and `json`. No Composer packages at run time.
- No Moodle needed. The suite's plugins that talk to it need Moodle 5.3
  (`tool_eportal_xapi` sends statements to it).
- Composer and PHPUnit 11 or 12 only to run the PHPUnit tests.

## Installation

```
git clone https://github.com/adamjenkins/eportal-mock-lrs.git
cd eportal-mock-lrs
```

Any directory works; nothing is installed into Moodle. State lives in `var/lrs.sqlite`
(git-ignored).

## Configuration and running

1. Copy the sample configuration and **change both `change-me` values** (the Basic password and
   the OAuth client secret):

   ```
   cp config/config.dist.json config/config.json
   ```

2. Start the stub on the loopback interface:

   ```
   php -S 127.0.0.1:8302 -t public public/index.php
   ```

   Base URL `http://127.0.0.1:8302`. `MOCK_CONFIG=/path/to/config.json` overrides the config
   path.

3. On the Moodle test site, allow the stub's host and port. Moodle's default HTTP security
   blocks `127.0.0.0/8`, `localhost` and ports other than 80/443: in Site administration ›
   Security › HTTP security (`/admin/settings.php?section=httpsecurity`), remove the loopback entries from "cURL blocked hosts
   list" (`curlsecurityblockedhosts`) and add `8302` to "cURL allowed ports list"
   (`curlsecurityallowedport`). Do this on a test site only.

**Safe defaults.** Without `config/config.json` the stub falls back to `config.dist.json` and
logs a warning. While any password or client secret in the loaded file is still `change-me`,
the stub logs a warning and answers every request from a client that is not on the loopback
interface (`127.0.0.0/8`, `::1`) with HTTP 500 and an explanation; requests from `127.0.0.1`
keep working, so local development is not affected. Do not put the stub behind a reverse proxy
on the same host: every client would then look like loopback.

### Configuration keys (`config/config.dist.json`)

```json
{"base_url":"http://127.0.0.1:8302","basic_users":{"moodle":"change-me"},
 "oauth_clients":{"moodle":{"secret":"change-me","scope":"statements/write statements/read"}},
 "strict_actor":true,"page_size":100}
```

| Key | Meaning |
|---|---|
| `base_url` | Public base URL; its path (if any) prefixes every route and the `more` links. |
| `basic_users` | HTTP Basic users (`user: password`); they may read and write. |
| `oauth_clients` | OAuth 2.0 clients (`id: {secret, scope}`) for `/oauth/token` (client_secret_basic). |
| `strict_actor` | Reject statements whose agents carry `mbox`, `mbox_sha1sum`, `openid` or `name` (default true). |
| `page_size` | Maximum statements per GET page (`limit=0` or larger → this). |
| `var_dir`, `token_ttl`, `max_body_bytes` | Optional: state directory, token lifetime (3600 s), body limit (10 MiB). |

## Endpoints

| Method | Path | Behaviour |
|---|---|---|
| GET | `/xapi/about` | `{"version":["1.0.3"]}`, no authentication |
| PUT | `/xapi/statements?statementId=` | 204; same id + equivalent body → 204; different body → 409 |
| POST | `/xapi/statements` | one statement or an array → 200 `[ids]`; any invalid statement, duplicate id or conflict rejects the whole batch |
| GET/HEAD | `/xapi/statements` | `statementId` \| `voidedStatementId` \| filters `agent`, `verb`, `activity`, `registration`, `related_activities`, `related_agents`, `since` (exclusive), `until`, `limit`, `ascending`, `format` (`ids`/`exact`/`canonical`), `attachments`, plus the V6 **`categoryId`** and **`categoryType`**. `more` is a relative IRL `/xapi/statements?more=<token>` |
| any | `/xapi/activities/state`, `/xapi/agents`, `/xapi/agents/profile`, `/xapi/activities`, `/xapi/activities/profile` | **403** `{"error":"forbidden by 相互運用標準モデル Ver.6.00 Ⅱ-4.1.4"}` |
| POST | `/oauth/token` | client credentials, `client_secret_basic` → `{access_token, token_type:"bearer", expires_in:3600, scope}` |
| GET | `/_mock/statements` | every stored statement with `seq`, `stored`, `voided` (test inspection) |
| POST | `/_mock/reset` | delete all statements and tokens |

The `/_mock/*` endpoints have no authentication: bind the stub to `127.0.0.1` only.

### Rules implemented

- **Version header:** every `/xapi/*` request except `about` must send
  `X-Experience-API-Version: 1.0` or `1.0.x` (else 400); every `/xapi/*` response carries
  `X-Experience-API-Version: 1.0.3`. Statement responses carry
  `X-Experience-API-Consistent-Through`; single GETs carry `Last-Modified`.
- **Authentication:** Basic, or a Bearer token from `/oauth/token`. Token scopes: reading needs
  `statements/read`, `all/read` or `all`; writing needs `statements/write` or `all` (403 otherwise).
- **Validation** (xAPI Data §2 and Communication §3.0): required properties, unknown or wrong-case
  keys, nulls outside extensions, JSON types, UUIDs, IRIs, language maps, one identifier per Agent,
  interaction types, score ranges, durations, timestamps (no `-00:00`), `version` 1.0.x, voiding
  rules, SubStatement rules, context `revision`/`platform` only with an Activity object.
- **V6 LRS rules:** the Statement Resource MUSTs above (Ⅱ-4.1.1, V6 p.99-100); the `agent`
  filter matches `account.name` and/or `account.homePage`, plus the `categoryId` and
  `categoryType` filters (V6 p.100-101); no State, Agents, Activities or profile resources,
  which answer 403 (Ⅱ-4.1.4, V6 p.104). `strict_actor` enforces Ⅱ-2.3.1.2 (V6 p.85) and
  Ⅱ-4.1.4: an actor is identified by `account` (portal IRI + UUID) only. It applies to the actor,
  an Agent object, `context.instructor`, `context.team` and SubStatements; the LRS-set
  `authority` is exempt.
- **Stored values:** the stub sets `stored`, `authority` (`account` = base URL + the Basic user
  or OAuth client), `version` (`1.0.0` if absent) and `timestamp` (= `stored` if absent).
- **Voiding:** the target is hidden from GET except via `voidedStatementId`; a voiding statement
  cannot be voided (400); a missing target is accepted.
- **Paging:** newest `stored` first (or `ascending=true`); the `more` token pins the result set,
  so statements stored while paging do not shift pages.

## Known limitations

- IRI checks ignore trailing white space, because the V6 資料8 `completed` sample has
  `"homePage": "https://example.platform.jp "`.
- Not implemented: attachments / `multipart/mixed` (MEXCBT statements carry none), OAuth 1.0,
  JWT-bearer client authentication (`client_secret_basic` only), the alternate request syntax,
  matching statements that target a matching statement through a StatementRef, and every
  non-statement xAPI resource.
- No TLS: run it on loopback only.

## Tests

```
composer install
vendor/bin/phpunit
php bin/self-test.php      # no Composer, no server needed
```

`tests/fixtures/` holds byte-identical copies of the V6 資料8 statement samples (© ICT CONNECT 21,
copied for interoperability testing; not covered by this repository's GPL licence); see its README.

## Privacy

The stub stores whatever statements it receives in `var/lrs.sqlite`, plus issued bearer tokens.
With `strict_actor` on (the default) it refuses statements that carry an e-mail address, an
OpenID or a name, so a statement identifies a learner only by the portal IRI and a UUID. Use
fictional data only. `POST /_mock/reset` deletes all statements and tokens.

## Support

Report bugs and ask questions at <https://github.com/adamjenkins/eportal-mock-lrs/issues>.
Report security problems privately as described in [SECURITY.md](SECURITY.md). See
[CONTRIBUTING.md](CONTRIBUTING.md) for pull requests.

## Licence

Copyright 2026 Adam Jenkins <adam@wisecat.net>. GNU GPL v3 or later (see `LICENSE`). The
files in `tests/fixtures/` are excerpts of 相互運用標準モデル Ver. 6.00, © ICT CONNECT 21, and are
not covered by the GPL.

---

# 日本語: 模擬 LRS（eportal-mock-lrs）

ICT CONNECT 21「初等中等教育におけるシステム間連携のための相互運用標準モデル」**Ver. 6.00**
（2026年3月、以下「V6」）の LRS に関する規定に沿って、学習eポータルを試験するための最小限の
**xAPI 1.0.3 LRS スタブ**です。

本リポジトリは、Moodle を V6 に沿った学習eポータルとして動かすためのプラグインと試験用ツールの集まり
「**学習eポータル スイート（Moodle 用）**」の一部です。

- [moodle-ltisource_eportal](https://github.com/adamjenkins/moodle-ltisource_eportal): 利用者識別と LTI 1.3 起動（利用者識別子（UUID）、学校コード、ロール）
- [moodle-tool_oneroster](https://github.com/adamjenkins/moodle-tool_oneroster): 名簿の取込（OneRoster 1.2 Japan Profile）
- [moodle-mod_mexcbt](https://github.com/adamjenkins/moodle-mod_mexcbt): MEXCBT 活動（LTI 1.3 起動、ディープリンク、成績）
- [moodle-tool_eportal_xapi](https://github.com/adamjenkins/moodle-tool_eportal_xapi): スタディ・ログ連携（MEXCBT のスタディ・ログ、LRS への xAPI 送信）
- [moodle-report_eportal](https://github.com/adamjenkins/moodle-report_eportal): 学習結果の表示
- [moodle-block_eportal_home](https://github.com/adamjenkins/moodle-block_eportal_home): ホーム画面ブロック
- [eportal-fixtures](https://github.com/adamjenkins/eportal-fixtures): テスト用データと生成ツール
- [eportal-mock-mexcbt](https://github.com/adamjenkins/eportal-mock-mexcbt): ローカル試験用の模擬 MEXCBT
- [eportal-mock-lrs](https://github.com/adamjenkins/eportal-mock-lrs): 本リポジトリ

> **ローカル開発と CI 専用です。本番環境では使わないでください。** これはスタブであり、適合した
> LRS ではありません。ステートメント・リソース、`about`、OAuth 2.0 のトークン発行のみを実装しています。
> 必ず `127.0.0.1` で待ち受けてください（`0.0.0.0` は不可）。`/_mock/*` には認証がありません。
> 架空の試験用データだけを使い、実際のスタディ・ログや実在の児童生徒のデータは使わないでください。

## 状況

**アルファ版（0.1.0、未リリース）。** 本スイートの他の部品（Moodle プラグイン、模擬 MEXCBT、生成した名簿）
とだけ組み合わせて開発・試験しています。実際の LRS や実際の MEXCBT のスタディ・ログでの動作は未検証で、
適合性の認証も受けていません。

## 動作要件

- PHP 8.3 または 8.4（`pdo_sqlite`、`json`）。実行時の Composer パッケージは不要です。
- Moodle は不要です。本スタブにステートメントを送る `tool_eportal_xapi` などのプラグインは Moodle 5.3 が必要です。
- PHPUnit のテストを実行する場合のみ Composer と PHPUnit 11 または 12 が必要です。

## 導入

```
git clone https://github.com/adamjenkins/eportal-mock-lrs.git
cd eportal-mock-lrs
```

置き場所は任意です。Moodle には何もインストールしません。データは `var/lrs.sqlite` に保存されます（git の管理対象外）。

## 設定と起動

1. 設定ファイルの見本をコピーし、**2か所の `change-me`（Basic 認証のパスワードと OAuth クライアントのシークレット）を必ず変更**します。

   ```
   cp config/config.dist.json config/config.json
   ```

2. ループバックで起動します。

   ```
   php -S 127.0.0.1:8302 -t public public/index.php
   ```

   ベース URL は `http://127.0.0.1:8302` です。環境変数 `MOCK_CONFIG=/path/to/config.json` で設定ファイルを指定できます。

3. Moodle の試験用サイトで、スタブのホストとポートへの通信を許可します。Moodle は初期設定で
   `127.0.0.0/8`・`localhost` と 80・443 以外のポートを遮断します。「サイト管理 › セキュリティ ›
   HTTP セキュリティ」（`/admin/settings.php?section=httpsecurity`）で「cURL ブロックホストリスト」（`curlsecurityblockedhosts`）からループバックを外し、
   「cURL 許可ポートリスト」（`curlsecurityallowedport`）に `8302` を追加してください。試験用サイトでのみ行ってください。

**安全のための既定動作。** `config/config.json` がない場合は `config.dist.json` を使い、警告をログに出します。
読み込んだ設定のパスワードまたはクライアントシークレットが `change-me` のままの間は、警告をログに出し、
ループバック（`127.0.0.0/8`、`::1`）以外からのリクエストにはすべて HTTP 500 と理由を返します。
`127.0.0.1` からのリクエストはそのまま動作するため、ローカル開発には影響しません。同じホスト上の
リバースプロキシの後ろには置かないでください（すべての接続元がループバックに見えるため）。

設定項目は英語の「Configuration keys」の表のとおりです。

## エンドポイントと主な動作

- エンドポイントの一覧は英語の「Endpoints」の表のとおりです。
- `/xapi/about` 以外の `/xapi/*` へのリクエストには `X-Experience-API-Version: 1.0.x` ヘッダーが必要です（ない場合は 400）。
- 認証は Basic 認証、または `/oauth/token`（クライアントクレデンシャル、client_secret_basic）で発行したベアラートークンです。
- 同じ ID で内容が異なるステートメントは 409、一括送信で1件でも不正があれば全件を拒否します（400）。
- 取消（voided）されたステートメントは、`voidedStatementId` 指定時以外は返しません。
- V6 の規定（V6 p.100-101）どおり、`agent` 指定は `account.name` と `account.homePage` のどちらか一方、
  または両方で絞り込めます。`categoryId`・`categoryType` による絞り込みにも対応しています。
- State・Agents・Activities・Agent Profile・Activity Profile の各リソースは保存せず、常に 403 を返します（Ⅱ-4.1.4、V6 p.104）。
- `strict_actor`（既定で有効）では、メールアドレス（`mbox`）・`mbox_sha1sum`・`openid`・氏名（`name`）を
  含むステートメントを拒否します。行為者は `account`（学習eポータルの IRI と利用者識別子（UUID））のみで識別します（Ⅱ-2.3.1.2、V6 p.85）。
- `/_mock/statements`（保存内容の確認）と `/_mock/reset`（全削除）は認証なしで使えるため、
  必ず 127.0.0.1 でのみ待ち受けてください。

## 既知の制限

- IRI の検査では末尾の空白を無視します（V6 資料8 の `completed` の見本に末尾の空白があるため）。
- 未対応: 添付ファイル（multipart）、OAuth 1.0、JWT によるクライアント認証、代替リクエスト構文、
  StatementRef を介した一致、ステートメント以外の xAPI リソース。
- TLS には対応していません。ループバックでのみ動かしてください。

## テスト

```
composer install
vendor/bin/phpunit
php bin/self-test.php      # Composer もサーバーも不要
```

`tests/fixtures/` には V6 資料8 のステートメントの見本をそのまま写したもの（© ICT CONNECT 21、相互運用の
試験のために複製、本リポジトリの GPL の対象外）があります。出典は同ディレクトリの README を参照してください。

## 個人情報

受け取ったステートメントと発行したベアラートークンを `var/lrs.sqlite` に保存します。`strict_actor`
（既定で有効）では、メールアドレス・OpenID・氏名を含むステートメントを拒否するため、学習者は
学習eポータルの IRI と利用者識別子（UUID）でのみ識別されます。架空のデータだけを使ってください。
`POST /_mock/reset` ですべてのステートメントとトークンを削除できます。

## サポート

不具合の報告や質問は <https://github.com/adamjenkins/eportal-mock-lrs/issues> へ。
セキュリティ上の問題は [SECURITY.md](SECURITY.md) のとおり非公開で報告してください。
プルリクエストについては [CONTRIBUTING.md](CONTRIBUTING.md) を参照してください。

## ライセンス

Copyright 2026 Adam Jenkins <adam@wisecat.net>。GNU GPL v3 以降（`LICENSE` を参照）。
`tests/fixtures/` のファイルは相互運用標準モデル Ver. 6.00（© ICT CONNECT 21）からの抜粋で、GPL の対象外です。
