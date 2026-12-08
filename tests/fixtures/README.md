# tests/fixtures

Byte-identical copies, under the same file names, of the 相互運用標準モデル Ver. 6.00 資料8
xAPI statement samples (pp.147-155, © ICT CONNECT 21), as kept in the eportal-fixtures repo.

| Source repo | Path | Commit |
|---|---|---|
| eportal-fixtures | `spec/v6/v6-appx8_*.json` | b4214b1 |

Quirks kept on purpose: the `completed` sample's `actor.account.homePage` has a trailing
space; all samples say `"version": "1.0.0"`. See `spec/v6/README.md` in eportal-fixtures.

## Source and licence

The `v6-*` files are copied from 初等中等教育におけるシステム間連携のための相互運用標準モデル Ver. 6.00
(一般社団法人 ICT CONNECT 21, 2026-03-27), prepared under contract to 文部科学省 and published on its
教育データ標準 page: <https://www.mext.go.jp/a_menu/other/data_00001.htm>. PDF:
<https://ictconnect21.jp/ict/wp-content/uploads/2026/03/PSE_interoperability_standard_V6p00.pdf>.
They are used here as conformance-test data and are not covered by this repository's GPL licence.
