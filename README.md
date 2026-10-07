# eportal-mock-lrs

A minimal **xAPI 1.0.3 LRS stub** for testing a 学習eポータル (learning e-portal) against the
LRS rules of the ICT CONNECT 21 「相互運用標準モデル」 **Ver. 6.00** (2026-03-27).

> **A stub, not a conformant LRS.** It implements only the Statement Resource, `about` and an
> OAuth 2.0 token endpoint. xAPI itself says a partial implementation "is simply not an LRS".
> Use it for local and CI testing only, never for real study logs, and never with real
> children's data.

Standalone PHP ≥ 8.3, GPL v3 or later. No runtime Composer dependencies (`pdo_sqlite`, `json`
only); no Moodle needed. State lives in `var/lrs.sqlite` (git-ignored).

## Run

```
cp config/config.dist.json config/config.json     # then change the passwords
php -S 127.0.0.1:8302 -t public public/index.php
```

Base URL `http://127.0.0.1:8302`. `MOCK_CONFIG=/path/to/config.json` overrides the config path.
Without `config/config.json` the stub falls back to `config.dist.json` and logs a warning.

Moodle's default HTTP security blocks `127.0.0.0/8`, `localhost` and ports other than 80/443
(`curlsecurityblockedhosts`, `curlsecurityallowedport`): to call the stub from a Moodle test
site, allow the host and add port 8302 on that site.

### Configuration (`config/config.dist.json`)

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
- **相互運用標準モデル LRS rules:** LRS-1 (the Statement Resource MUSTs above), LRS-2 (`agent`
  matches `account.name` and/or `account.homePage`; `categoryId`; `categoryType`), LRS-5 (no State,
  Agents, Activities or profile resources: 403). `strict_actor` enforces Ⅱ-2.3.1.2 / Ⅱ-4.1.4: an
  actor is identified by `account` (portal IRI + UUID) only. It applies to the actor, an Agent
  object, `context.instructor`, `context.team` and SubStatements; the LRS-set `authority` is exempt.
- **Stored values:** the stub sets `stored`, `authority` (`account` = base URL + the Basic user
  or OAuth client), `version` (`1.0.0` if absent) and `timestamp` (= `stored` if absent).
- **Voiding:** the target is hidden from GET except via `voidedStatementId`; a voiding statement
  cannot be voided (400); a missing target is accepted.
- **Paging:** newest `stored` first (or `ascending=true`); the `more` token pins the result set,
  so statements stored while paging do not shift pages.

### Tolerances and limits

- IRI checks ignore trailing white space, because the V6 資料8 `completed` sample has
  `"homePage": "https://example.platform.jp "`.
- Not implemented (deferred): attachments / `multipart/mixed` (MEXCBT statements carry none),
  OAuth 1.0, JWT-bearer client authentication (`client_secret_basic` only in 0.1.0), the
  alternate request syntax, matching statements that target a matching statement through a
  StatementRef, and every non-statement xAPI resource.

## Tests

```
composer install
vendor/bin/phpunit
php bin/self-test.php      # no Composer, no server needed
```

`tests/fixtures/` holds byte-identical copies of the V6 資料8 statement samples (© ICT CONNECT 21,
copied for interoperability testing; not covered by this repository's GPL licence); see its README.

---

## 日本語

学習eポータルの開発・検証用に、**相互運用標準モデル Ver. 6.00** の LRS に関する規定を確かめるための、
最小限の **xAPI 1.0.3 LRS スタブ**です。

> **これはスタブであり、適合した LRS ではありません。** ステートメント・リソース、`about`、
> OAuth 2.0 のトークン発行のみを実装しています。ローカル環境や CI でのテスト専用です。
> 実際のスタディ・ログ（学習ログ）や、実在の児童生徒のデータには使わないでください。

PHP 8.3 以上で動作し、実行時の Composer 依存はありません（`pdo_sqlite` を使用）。Moodle は不要です。
データは `var/lrs.sqlite` に保存されます。

### 起動

```
cp config/config.dist.json config/config.json     # パスワードを必ず変更する
php -S 127.0.0.1:8302 -t public public/index.php
```

Moodle のテストサイトから呼び出す場合、Moodle の HTTP セキュリティ設定（ブロックするホスト・
許可するポート）で 127.0.0.1 とポート 8302 を許可する必要があります。

### 主な動作

- `/xapi/about` 以外の `/xapi/*` へのリクエストには `X-Experience-API-Version: 1.0.x` ヘッダーが必要です（ない場合は 400）。
- 認証は Basic 認証、または `/oauth/token`（クライアントクレデンシャル、client_secret_basic）で発行したベアラートークンです。
- 同じ ID で内容が異なるステートメントは 409、一括送信で1件でも不正があれば全件を拒否します（400）。
- 取消（voided）されたステートメントは、`voidedStatementId` 指定時以外は返しません。
- 相互運用標準モデルの規定どおり、`agent` 指定は `account.name` と `account.homePage` のどちらか一方、
  または両方で絞り込めます。`categoryId`・`categoryType` による絞り込みにも対応しています。
- State・Agents・Activities・Agent Profile・Activity Profile の各リソースは保存せず、常に 403 を返します（Ⅱ-4.1.4）。
- `strict_actor`（既定で有効）では、メールアドレス（`mbox`）・`mbox_sha1sum`・`openid`・氏名（`name`）を
  含むステートメントを拒否します。行為者は `account`（学習eポータルの IRI と利用者識別子（UUID））のみで識別します。
- `/_mock/statements`（保存内容の確認）と `/_mock/reset`（全削除）は認証なしで使えるため、
  必ず 127.0.0.1 でのみ待ち受けてください。

### 未対応

添付ファイル（multipart）、OAuth 1.0、JWT によるクライアント認証、ステートメント以外の xAPI リソース。
