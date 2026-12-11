# ALM コネクタ PHP版（alm-connector-php）

WordPress を使わないリスティングLP（rank-guide.com 等の素のPHPサイト）を、
既存の【SD】案件順位管理ツールから操作できるようにするコネクタ。
WordPress プラグイン「ALM コネクタ」と同じ API（`/alm/v1/*`）と応答形を PHP 単体で提供する。

## できること

- **掲載順の入れ替え**（ツールの画面からドラッグ → 保存）
  - 商標コンテンツ（`ranking__box`、診断結果ページ含む）
  - BEST3帯（`best3__list-item`）
  - 比較テーブル（行型・列型の両方。列型は列ごと入れ替え、1〜3位の装飾はCSSが位置基準なので自動で追従）
- **リンク停止**（ブランド単位で `/ad/○○.html` へのアンカーをコメントアウト）
- **記事から外す**（ブランドのブロック・列を表示から除外。戻すと再表示）
- **ピックアップ（迷ったらココ！）の1位連動**
  - 対象はページ上部の `best3__first` と、下部の再掲 `lead__content` の両方（`config.php` の `pick_blocks` で追加・変更可）
  - ブロック内のブランドが1種類（同じブランドの再掲が2か所あっても可）: 各枠を表示順1位ブランドの商標コンテンツ（`ranking__box`）の内容で組み替える。
    リンク先（計測クエリはそのまま）・ブランド名・キャッチ・バナー・CHECK項目（スペック表の good → normal の順、項目数は元と同じ）
  - ブランドごとのバリアントを複数用意してあるLP: 表示順1位のものだけを出す（手書きの内容を優先できる）
  - 1位がもともとのブランドなら何も変えない。1位ブランドの商標コンテンツが無ければ触らない
- 会社ごとの枠を複数並べて書いた LP では、1位の会社の枠だけを残す（文言・CHECK 項目・バナーは LP に書いた通り）。順位未設定のときは最初の枠が既定
- **診断結果ページ（`search-result.php`）の表示順も追従**。診断結果は `script-search.js` が `assets/data/search-filters.json` の `rank` で並べ直すため HTML の並べ替えだけでは効かない。配信時に `script-search.js` の直前へ小さな script を差し込み、その JSON の `rank` を保存順に置き換える（記事から外したブランドは `enabled=false`）。JSON も JS も書き換えない

元のPHP/HTMLファイルは一切書き換えず、配信時の表示だけを変える。
設定が無いLP・解析に失敗した場合は元の表示をそのまま出す。

## サーバへの設置（1回だけ）

1. `alm/` フォルダをドキュメントルート直下にアップロード（例: `https://rank-guide.com/alm/`）
2. `alm/config.sample.php` を `alm/config.php` にコピーし、`token` を設定
   （生成例: `php -r "echo bin2hex(random_bytes(32));"`）
3. `alm/data/` に Web サーバの書き込み権限を付与（例: `chmod 775 alm/data`）
4. 管理したい各LPの `index.php`（診断結果がある場合は `search-result.php` も）の**先頭**に1行追加:

   ```php
   <?php require $_SERVER['DOCUMENT_ROOT'] . '/alm/render.php'; ?>
   ```

## ツール側の登録

記事設定に次を登録するだけ（ツール v0.49.0 以降は接続方式を自動判別）:

| 項目 | 値 |
|---|---|
| サイトURL（baseUrl） | `https://rank-guide.com` |
| 記事URL | 各LPのURL（例: `https://rank-guide.com/shinsa5/index.php`） |
| 共有トークン（token） | `alm/config.php` に設定した値 |

## 仕組み・前提

- **1ディレクトリ＝1LP**。`index.php` と `search-result.php`（診断結果）は同じ順位設定を共有する
- ブランドは各ブロック内の `/ad/○○.html`（`/ad-xxx/○○.html` も可）のファイル名から自動判別
- 順位データは `alm/data/state.php` に保存（PHPガード付きJSON。直接アクセスしても中身は出ない）
- 緊急時は `config.php` の `'disabled_all' => true` で全LPの変換を止められる（元の表示に戻る）
- `data-rank="topic_◯◯"` / `data-rank="◯◯"`（WP版と同じ記法）での明示指定にも対応

## ローカルでの動作テスト

自動テスト（LPの見本 `tests/fixtures/docroot/` を使い、解析・変換と API・配信をまとめて検証）:

```bash
sh tests/run.sh        # docker の php:8.2-cli で実行（ローカルに php があれば php tests/test.php）
```

手で叩いて確かめる場合:

```bash
# docroot/ に alm/ とLP（index.php）を置いて:
docker run --rm -p 8099:8099 -v $(pwd)/docroot:/app -w /app php:8.2-cli php -S 0.0.0.0:8099 -t /app

# 順位の取得
curl "http://localhost:8099/alm/api.php?rest_route=/alm/v1/ranking&url=http://localhost:8099/shinsa5/index.php" \
  -H "X-ALM-Token: <token>"

# 順位の保存
curl -X POST "http://localhost:8099/alm/api.php?rest_route=/alm/v1/ranking" \
  -H "X-ALM-Token: <token>" -H "Content-Type: application/json" \
  -d '{"url":"http://localhost:8099/shinsa5/index.php","order":["mobit","lake","promise"],"hidden":[]}'
```

## APIルート（WP版と同一）

`GET/POST /alm/api.php?rest_route=/alm/v1/<route>`（認証: `X-ALM-Token` ヘッダ）

| ルート | メソッド | 役割 |
|---|---|---|
| `ranking` | GET / POST | 順位の取得／保存（order・hidden） |
| `article` | GET | 案件一覧（ブランド自動検出） |
| `comment-out` | POST | 1案件のリンク停止切替 |
| `article/sync` | POST | リンク停止の一括反映 |
| `campaigns` | GET / POST | 詳細設定の取得／保存 |
| `campaign/delete` | POST | 案件の削除 |
| `scan-links` | GET | 記事内広告リンクの一覧 |

- `POST /preview-url`（PHP 版のみ）: `{url, order, hidden, off}` → `{urls: {index, result?}, expires_in}`。保存せずに順位案を見る署名付き URL

## 変更履歴

- **1.6.0** 保存せずに順位案を見る「プレビュー」に対応。ツールが `POST /preview-url` で署名付き URL（`?alm_preview=…&alm_sig=…`、2時間有効）を受け取り、その URL で開いた LP だけに順位案（並び・記事から外す・リンク停止）を重ねて表示する。状態ファイルには書かない。プレビュー表示には下部に帯が付き、`X-Robots-Tag: noindex` を返す
- **1.5.0** 「迷ったらココ！」を会社ごとに複数並べて書いた LP で、順位未設定のとき（または1位の会社の枠が無いとき）は HTML 上で最初の枠だけを表示するように。以前は全部の枠がそのまま並んで出ていた。`render.php` は設定の無い LP でも通るようになったが、枠が1つ以下の LP の出力は変わらない
- **1.4.0** 診断結果ページの表示順が JS（`search-filters.json` の `rank`）で決まるLPに対応。配信時に `rank` を保存順へ置き換えるスクリプトを差し込む
- **1.3.0** 順位管理ツールの「ブラウザ直接」接続（ツールのサーバではなく操作している人のブラウザから API を叩く方式）に対応。`api.php` が CORS ヘッダを返し、プリフライト（OPTIONS）に 204 で応答する。Cloudflare 等がツールの配置先（Vercel）からのアクセスを弾くサイト向け
- **1.2.0** ページ下部の再掲「迷ったらココ！」（`lead__content`）も1位連動の対象に。ピックアップの定義を `pick_blocks`（複数ブロック）に拡張し、同じブランドの再掲が複数あるLPは全部組み替える。キャッチの中にブランド名要素がある型（`lead__catch` + `lead__catch-name`）に対応。旧設定 `pick_class` / `pick_parts` も引き続き有効
- **1.1.0** ピックアップ（`best3__first`）が1つしか無いLPでも、1位ブランドの商標コンテンツから枠を組み替えて1位連動するように（リンク先・ブランド名・キャッチ・バナー・CHECK項目）。部品のクラス名は `config.php` の `pick_parts` / `unit_parts` で変更可
- **1.0.1** ピックアップ（`best3__first`）の判定が `best3__first-catch` などの派生クラスにも一致し、1位ブランドのバリアントだけ残す処理で内側の要素まで削除されていた不具合を修正。ユニット検出・`ranking__box` 判定も同じくクラス名の完全一致に変更。`alm/` 配下のファイルを LP として解決しないよう制限。自動テスト（`tests/`）を追加
- **1.0.0** 初回公開
