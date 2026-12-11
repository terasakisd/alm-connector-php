<?php
/**
 * ALM コネクタ PHP版 — 共通ライブラリ
 *
 * WordPress を使わないリスティングLP（rank-guide.com 等）向けに、
 * 順位管理ツールと同じ API（/alm/v1/*）と配信時の並べ替えを提供する。
 *
 * 順位ユニットの検出（LPテンプレ対応）:
 *   - ブロック: class に ranking__box / best3__list-item を含む要素、または data-rank 属性を持つ要素
 *   - 行:      /ad/○○.html リンクを含む <tr>（列型テーブル内は除く）
 *   - 列型テーブル: thead の1行に /ad/○○.html リンク入り <td> が2つ以上あるテーブル → 列ごと入れ替え
 *   - ピックアップ: class に best3__first を含む要素が複数あれば、1位ブランドのものだけ表示
 *   - ブランド: ユニット内の /ad(〜)/○○.html のファイル名（WP版の /lp/ と同じ考え方）
 */

const ALM_PHP_VERSION = '1.6.0';

/** ブランド検出用（/ad/promise.html, /ad-column67/promise.html などに対応） */
const ALM_BRAND_RE = '#/(?:ad|ad-[a-z0-9_\-]+)/([a-z0-9_\-]+)\.html#i';

/* ---------- 設定・状態 ---------- */

function alm_config(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $file = __DIR__ . '/config.php';
    $cfg = is_file($file) ? (array) (require $file) : [];
    $cfg += [
        'token'       => '',
        'docroot'     => $_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__),
        'unit_blocks' => ['ranking__box', 'best3__list-item'],
        // ピックアップ（迷ったらココ！等）: 表示順1位ブランドに連動させるブロック。LPテンプレごとに複数定義できる
        //   class … ブロック要素の class / parts … 中の部品の class（name=ブランド名 catch=キャッチ bnr=バナー<a> list=項目<ul> check=項目枠）
        //   emphasis … 組み立てた項目の値を囲む開始タグ（'' で囲まない）
        'pick_blocks' => [
            ['class' => 'best3__first', 'parts' => [
                'name' => 'best3__first-head-name', 'catch' => 'best3__first-catch', 'bnr' => 'best3__first-bnr',
                'list' => 'best3__first-check-list', 'check' => 'best3__first-check', 'emphasis' => '<span class="red">',
            ]],
            ['class' => 'lead__content', 'parts' => [
                'name' => 'lead__catch-name', 'catch' => 'lead__catch', 'bnr' => 'lead__bnr',
                'list' => 'lead__box-list', 'check' => 'lead__box', 'emphasis' => '',
            ]],
        ],
        'unit_parts'  => [
            'name'         => 'ranking__box-head-name',
            'catch'        => 'ranking__box-catch',
            'bnr'          => 'ranking__box-bnr',
            'item'         => 'ranking__box-list-item',
            'item_head'    => 'ranking__box-list-item-head',
            'item_content' => 'ranking__box-list-item-content',
        ],
        'disabled_all'=> false, // 緊急停止: true で全LPの変換を止める（元の表示に戻る）
    ];
    // 旧設定（pick_class / pick_parts）が書かれていれば1つ目のブロックに反映する
    if (isset($cfg['pick_class']) || isset($cfg['pick_parts'])) {
        $b = $cfg['pick_blocks'][0] ?? ['class' => 'best3__first', 'parts' => []];
        if (isset($cfg['pick_class'])) $b['class'] = (string) $cfg['pick_class'];
        if (isset($cfg['pick_parts'])) $b['parts'] = (array) $cfg['pick_parts'] + (array) ($b['parts'] ?? []);
        $cfg['pick_blocks'][0] = $b;
    }
    return $cfg;
}

function alm_state_file(): string {
    return __DIR__ . '/data/state.php';
}

/**
 * 状態（LPごとの順位・除外・案件）を読む。
 * ファイルは「PHPガード行 + JSON」形式：直接アクセスされても中身が漏れず、
 * require/OPcache を通らないので常に最新の値を読める。
 */
function alm_state_load(): array {
    $file = alm_state_file();
    if (!is_file($file)) return [];
    clearstatcache(true, $file);
    $raw = @file_get_contents($file);
    if (!is_string($raw)) return [];
    $nl = strpos($raw, "\n");
    if ($nl === false) return [];
    $state = json_decode(substr($raw, $nl + 1), true);
    return is_array($state) ? $state : [];
}

/** 状態を保存する */
function alm_state_save(array $state): bool {
    $dir = dirname(alm_state_file());
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $php  = "<?php exit; // ALMコネクタの保存データ（自動生成・直接編集しない） ?>\n" . $json . "\n";
    return (bool) @file_put_contents(alm_state_file(), $php, LOCK_EX);
}

/* ---------- LPの解決 ---------- */

/**
 * URL または パスから LP を特定する。
 * 戻り値: ['key' => '/cardloan', 'file' => 絶対パス] / 見つからなければ null
 * key は LPのディレクトリ（1ディレクトリ＝1LP）。
 * index.php と search-result.php（診断結果）が同じ順位設定を共有する。
 */
function alm_resolve_lp(string $url): ?array {
    $path = parse_url(trim($url), PHP_URL_PATH);
    if (!is_string($path) || $path === '') $path = '/';
    return alm_resolve_lp_path($path);
}

function alm_resolve_lp_path(string $path): ?array {
    $docroot = rtrim(alm_config()['docroot'], '/');
    if ($docroot === '' || !is_dir($docroot)) return null;

    $path = '/' . ltrim($path, '/');
    // ディレクトリ指定は index.php
    if (substr($path, -1) === '/') $path .= 'index.php';
    if (!preg_match('/\.php$/i', $path)) $path .= '/index.php';

    $file = realpath($docroot . $path);
    if ($file === false) return null;
    // docroot の外・PHP以外は拒否（パストラバーサル防止）
    $root = realpath($docroot);
    if ($root === false || strncmp($file, $root . DIRECTORY_SEPARATOR, strlen($root) + 1) !== 0) return null;
    if (!preg_match('/\.php$/i', $file)) return null;
    // コネクタ自身（alm/ 配下）のファイルはLPとして扱わない
    $self = realpath(__DIR__);
    if ($self !== false && strncmp($file, $self . DIRECTORY_SEPARATOR, strlen($self) + 1) === 0) return null;

    $rel = str_replace('\\', '/', substr($file, strlen($root)));
    $key = str_replace('\\', '/', dirname($rel));
    if ($key === '.' || $key === '') $key = '/';
    return ['key' => $key, 'file' => $file];
}

/** LPごとの安定ID（WP の post_id 相当） */
function alm_post_id(string $key): int {
    return crc32($key) & 0x7fffffff;
}

/* ---------- LPのHTMLを得る（変換なしの素の出力） ---------- */

function alm_lp_html(string $file): string {
    if (!defined('ALM_RAW')) define('ALM_RAW', true); // render.php に変換スキップを指示
    $cwd = getcwd();
    chdir(dirname($file));
    ob_start();
    try {
        include $file;
    } catch (\Throwable $e) {
        // 実行に失敗したら素のファイル内容で代用（純HTMLに近いLP向け）
    }
    $html = ob_get_clean();
    if ($cwd !== false) chdir($cwd);
    if (!is_string($html) || trim($html) === '') {
        $html = (string) @file_get_contents($file);
        // 先頭の require 行（コネクタ読み込み）を除いた素のHTML
        $html = preg_replace('/^<\?php\s+require[^;]+;\s*\?>\s*/', '', $html, 1);
    }
    return $html;
}

/* ---------- タグ解析（WP版から移植） ---------- */

/** 開始タグ位置 $from から、$tag の対応する閉じタグ直後の位置を返す（入れ子対応）。無ければ null。 */
function alm_match_element_end(string $content, string $tag, int $from): ?int {
    $depth   = 1;
    $offset  = $from;
    $pattern = '/<(\/?)' . preg_quote($tag, '/') . '\b[^>]*?(\/?)>/i';
    while ($depth > 0 && preg_match($pattern, $content, $mm, PREG_OFFSET_CAPTURE, $offset)) {
        $whole     = $mm[0][0];
        $pos       = $mm[0][1];
        $isClose   = ($mm[1][0] === '/');
        $selfClose = ($mm[2][0] === '/');
        $offset    = $pos + strlen($whole);
        if ($isClose) {
            $depth--;
            if ($depth === 0) return $offset;
        } elseif (!$selfClose) {
            $depth++;
        }
    }
    return null;
}

function alm_strip_tags_text(string $html): string {
    $t = trim(preg_replace('/\s+/u', ' ', strip_tags($html)));
    if (function_exists('mb_substr') && mb_strlen($t) > 40) $t = mb_substr($t, 0, 40) . '…';
    return $t;
}

/** ユニットHTML内からブランドを導く */
function alm_brand_of(string $html): string {
    if (preg_match(ALM_BRAND_RE, $html, $m)) return strtolower($m[1]);
    return '';
}

/**
 * class 属性の中で、指定クラス名が「1トークンとして」含まれることを見る正規表現片。
 * \b だと ranking__box-head / best3__first-catch などの派生クラスにも一致してしまうため、
 * 前後が英数字・_・- でないことを条件にする。
 */
function alm_class_token_re(array $classes): string {
    $alt = implode('|', array_map(function ($c) { return preg_quote((string) $c, '/'); }, $classes));
    return '(?<![\w-])(?:' . $alt . ')(?![\w-])';
}

/* ---------- 順位ユニットの検出 ---------- */

/**
 * ブロック/行ユニットを検出する。
 * 戻り値: [['tag','start','end','html','brand','key','heading','is_source'], ...]（位置順・入れ子は外側のみ）
 */
function alm_find_units(string $content): array {
    $cfg = alm_config();

    // 列型テーブルの範囲は行ユニット検出から除外する
    $colTables = alm_find_column_tables($content);
    $inColTable = function (int $pos) use ($colTables): bool {
        foreach ($colTables as $t) {
            if ($pos >= $t['start'] && $pos < $t['end']) return true;
        }
        return false;
    };

    $units = [];

    // (1) class 指定ブロック or data-rank 持ち要素
    $pattern = '/<([a-z][a-z0-9]*)\b(?=[^>]*(?:\bdata-rank\s*=\s*["\']|\bclass\s*=\s*["\'][^"\']*' . alm_class_token_re($cfg['unit_blocks']) . '))[^>]*>/i';
    if (preg_match_all($pattern, $content, $m, PREG_OFFSET_CAPTURE)) {
        $n = count($m[0]);
        for ($i = 0; $i < $n; $i++) {
            $full  = $m[0][$i][0];
            $start = $m[0][$i][1];
            $tag   = strtolower($m[1][$i][0]);
            $end   = alm_match_element_end($content, $tag, $start + strlen($full));
            if ($end === null) continue;

            $html  = substr($content, $start, $end - $start);
            $brand = alm_brand_of($html);

            $id = '';
            if (preg_match('/\bid\s*=\s*["\']([^"\']+)["\']/i', $full, $im)) $id = strtolower($im[1]);
            $dataRank = '';
            if (preg_match('/\bdata-rank\s*=\s*["\']([^"\']*)["\']/i', $full, $dm)) $dataRank = strtolower(trim($dm[1]));

            // 「順位の元」（管理画面に出す）= ランキング詳細ブロック or data-rank="topic_◯◯"
            $isRankingBox = (bool) preg_match('/\bclass\s*=\s*["\'][^"\']*' . alm_class_token_re(['ranking__box']) . '/i', $full);
            if ($dataRank !== '') {
                $isTopic = (strncmp($dataRank, 'topic_', 6) === 0);
                $key = $isTopic ? substr($dataRank, 6) : $dataRank;
                $isSource = $isTopic;
            } else {
                $key = $brand !== '' ? $brand : $id;
                $isSource = $isRankingBox;
            }
            if ($key === '') continue;

            // 見出しテキスト（管理画面表示用）
            $heading = '';
            if (preg_match('/class\s*=\s*["\'][^"\']*ranking__box-head-name[^"\']*["\'][^>]*>(.*?)<\/a>/is', $html, $hm)) {
                $heading = alm_strip_tags_text($hm[1]);
            }
            if ($heading === '') $heading = $key;

            $units[] = [
                'tag' => $tag, 'start' => $start, 'end' => $end, 'html' => $html,
                'brand' => $brand, 'key' => strtolower($key), 'heading' => $heading,
                'is_source' => $isSource,
            ];
        }
    }

    // (2) 行ユニット: /ad/リンクを含む <tr>（列型テーブル外・ブロックユニット外）
    if (preg_match_all('/<tr\b[^>]*>/i', $content, $tm, PREG_OFFSET_CAPTURE)) {
        foreach ($tm[0] as $t) {
            $start = $t[1];
            if ($inColTable($start)) continue;
            $end = alm_match_element_end($content, 'tr', $start + strlen($t[0]));
            if ($end === null) continue;
            $html  = substr($content, $start, $end - $start);
            $brand = alm_brand_of($html);
            if ($brand === '') continue;
            $units[] = [
                'tag' => 'tr', 'start' => $start, 'end' => $end, 'html' => $html,
                'brand' => $brand, 'key' => $brand, 'heading' => $brand,
                'is_source' => false,
            ];
        }
    }

    // 位置順に整列し、入れ子・重複は外側だけ残す
    usort($units, function ($a, $b) { return $a['start'] <=> $b['start']; });
    $result = [];
    $lastEnd = -1;
    foreach ($units as $u) {
        if ($u['start'] < $lastEnd) continue;
        $result[] = $u;
        $lastEnd = $u['end'];
    }
    return $result;
}

/**
 * 列型テーブル（thead の1行に /ad/リンク入り <td> が2つ以上）を検出する。
 * 戻り値: [['start','end','html','brands'=>[列順のブランド]], ...]
 */
function alm_find_column_tables(string $content): array {
    $tables = [];
    if (!preg_match_all('/<table\b[^>]*>/i', $content, $m, PREG_OFFSET_CAPTURE)) return $tables;
    foreach ($m[0] as $t) {
        $start = $t[1];
        $end = alm_match_element_end($content, 'table', $start + strlen($t[0]));
        if ($end === null) continue;
        $html = substr($content, $start, $end - $start);

        // thead の最初の行の <td> 群からブランド列を読む
        if (!preg_match('/<thead\b[^>]*>(.*?)<\/thead>/is', $html, $hm)) continue;
        if (!preg_match('/<tr\b[^>]*>(.*?)<\/tr>/is', $hm[1], $rm)) continue;
        $cells = alm_split_cells($rm[1]);
        $brands = [];
        $adCells = 0;
        foreach ($cells as $c) {
            if ($c['tag'] !== 'td') continue;
            $b = alm_brand_of($c['html']);
            if ($b !== '') $adCells++;
            $brands[] = $b;
        }
        if ($adCells < 2) continue;
        $tables[] = ['start' => $start, 'end' => $end, 'html' => $html, 'brands' => $brands];
    }
    return $tables;
}

/** 行HTML（<tr>の中身）を <th>/<td> セルに分割する */
function alm_split_cells(string $rowInner): array {
    $cells = [];
    $offset = 0;
    while (preg_match('/<(th|td)\b[^>]*>/i', $rowInner, $m, PREG_OFFSET_CAPTURE, $offset)) {
        $tag   = strtolower($m[1][0]);
        $start = $m[0][1];
        $end   = alm_match_element_end($rowInner, $tag, $start + strlen($m[0][0]));
        if ($end === null) break;
        $cells[] = ['tag' => $tag, 'start' => $start, 'end' => $end, 'html' => substr($rowInner, $start, $end - $start)];
        $offset = $end;
    }
    return $cells;
}

/* ---------- 並べ替えの適用 ---------- */

/**
 * ブロック/行ユニットを「連続したまとまり(run)」ごとに order の順へ並べ替え、
 * hidden のキーは出力から除外する（WP版 apply_order_inplace と同じ考え方）。
 * run の区切り判定では HTMLコメント（<!-- 1位 --> 等）だけの隙間は連続とみなす。
 */
function alm_apply_order(string $content, array $units, array $order, array $hidden): string {
    if (empty($units)) return $content;

    $hiddenSet = [];
    foreach ($hidden as $h) { $h = strtolower(trim((string) $h)); if ($h !== '') $hiddenSet[$h] = true; }

    $rank = [];
    $r = 0;
    foreach ($order as $k) {
        $k = strtolower(trim((string) $k));
        if ($k !== '' && !isset($rank[$k])) $rank[$k] = $r++;
    }

    // 連続（間が空白・コメントのみ）のユニットを run にまとめる
    $runs = [];
    $cur = [];
    $count = count($units);
    for ($i = 0; $i < $count; $i++) {
        if ($i > 0) {
            $gapStart = $units[$i - 1]['end'];
            $gap = substr($content, $gapStart, $units[$i]['start'] - $gapStart);
            $gap = preg_replace('/<!--.*?-->/s', '', $gap);
            if (trim($gap) !== '') { $runs[] = $cur; $cur = []; }
        }
        $cur[] = $i;
    }
    if (!empty($cur)) $runs[] = $cur;

    $replacements = [];
    foreach ($runs as $run) {
        $visible = array_values(array_filter($run, function ($i) use ($units, $hiddenSet) {
            return !isset($hiddenSet[$units[$i]['key']]);
        }));
        usort($visible, function ($a, $b) use ($units, $rank) {
            $ra = $rank[$units[$a]['key']] ?? PHP_INT_MAX;
            $rb = $rank[$units[$b]['key']] ?? PHP_INT_MAX;
            if ($ra !== $rb) return $ra <=> $rb;
            return $a <=> $b;
        });
        $runCount = count($run);
        for ($s = 0; $s < $runCount; $s++) {
            $slot = $units[$run[$s]];
            $html = ($s < count($visible)) ? $units[$visible[$s]]['html'] : '';
            $replacements[] = ['start' => $slot['start'], 'len' => $slot['end'] - $slot['start'], 'html' => $html];
        }
    }

    usort($replacements, function ($a, $b) { return $b['start'] <=> $a['start']; });
    foreach ($replacements as $rp) {
        $content = substr_replace($content, $rp['html'], $rp['start'], $rp['len']);
    }
    return $content;
}

/** 列型テーブルの列を order の順に並べ替え、hidden の列は落とす */
function alm_apply_column_tables(string $content, array $order, array $hidden): string {
    $hiddenSet = [];
    foreach ($hidden as $h) { $h = strtolower(trim((string) $h)); if ($h !== '') $hiddenSet[$h] = true; }
    $rank = [];
    $r = 0;
    foreach ($order as $k) {
        $k = strtolower(trim((string) $k));
        if ($k !== '' && !isset($rank[$k])) $rank[$k] = $r++;
    }

    $tables = alm_find_column_tables($content);
    // 後ろから置換
    usort($tables, function ($a, $b) { return $b['start'] <=> $a['start']; });

    foreach ($tables as $t) {
        $brands = $t['brands']; // <td> 列ごとのブランド（'' あり）
        $colCount = count($brands);
        if ($colCount < 2) continue;

        // 新しい列順（元の列index の並び）: 表示列を順位順に、hidden列は落とす
        $cols = range(0, $colCount - 1);
        $visible = array_values(array_filter($cols, function ($i) use ($brands, $hiddenSet) {
            return $brands[$i] === '' || !isset($hiddenSet[$brands[$i]]);
        }));
        usort($visible, function ($a, $b) use ($brands, $rank) {
            $ra = $brands[$a] !== '' ? ($rank[$brands[$a]] ?? PHP_INT_MAX) : PHP_INT_MAX;
            $rb = $brands[$b] !== '' ? ($rank[$brands[$b]] ?? PHP_INT_MAX) : PHP_INT_MAX;
            if ($ra !== $rb) return $ra <=> $rb;
            return $a <=> $b;
        });
        if ($visible === $cols) continue; // 変化なし

        // テーブル内の全 <tr> について <td> 群を新しい列順に差し替える
        $newTable = preg_replace_callback('/(<tr\b[^>]*>)(.*?)(<\/tr>)/is', function ($m) use ($visible, $colCount) {
            $cells = alm_split_cells($m[2]);
            $tds = array_values(array_filter($cells, function ($c) { return $c['tag'] === 'td'; }));
            if (count($tds) !== $colCount) return $m[0]; // 列数が合わない行（colspan等）は触らない
            $inner = $m[2];
            // 後ろから: 各<td>スロットへ新しい列のHTMLを差し込む
            for ($slot = $colCount - 1; $slot >= 0; $slot--) {
                $srcHtml = ($slot < count($visible)) ? $tds[$visible[$slot]]['html'] : '';
                $dst = $tds[$slot];
                $inner = substr_replace($inner, $srcHtml, $dst['start'], $dst['end'] - $dst['start']);
            }
            return $m[1] . $inner . $m[3];
        }, $t['html']);

        if (is_string($newTable) && $newTable !== '') {
            $content = substr_replace($content, $newTable, $t['start'], $t['end'] - $t['start']);
        }
    }
    return $content;
}

/**
 * ピックアップ（迷ったらココ！等）を表示順1位のブランドに連動させる。
 * config の pick_blocks に定義したブロックごとに:
 *  - ブロック内のブランドが1種類（同じブランドの再掲が複数あっても可）なら、各ブロックを
 *    1位ブランドの商標コンテンツ（ranking__box）の内容で組み替える
 *    （リンク先・ブランド名・キャッチ・バナー・CHECK項目）。1位ブランドの商標コンテンツが無ければ何もしない
 *  - ブランドごとのバリアントが複数あれば、1位ブランドのものだけ残す（手書きの内容を優先できる）
 */
function alm_apply_pick(string $content, array $order, array $hidden, array $units = []): string {
    $cfg = alm_config();

    $hiddenSet = [];
    foreach ($hidden as $h) { $h = strtolower(trim((string) $h)); if ($h !== '') $hiddenSet[$h] = true; }
    $top = '';
    foreach ($order as $k) {
        $k = strtolower(trim((string) $k));
        if ($k !== '' && !isset($hiddenSet[$k])) { $top = $k; break; }
    }
    // $top が空（順位未設定）でも、会社ごとの枠が複数並んでいる LP は先頭の枠だけ残す
    // （枠が1つだけの LP は何も変えない）

    foreach ((array) $cfg['pick_blocks'] as $block) {
        $cls = (string) ($block['class'] ?? '');
        if ($cls === '') continue;
        $content = alm_apply_pick_block($content, $cls, (array) ($block['parts'] ?? []), $top, $units);
    }
    return $content;
}

/** 1種類のピックアップブロック（class）について、1位連動を適用する */
function alm_apply_pick_block(string $content, string $cls, array $parts, string $top, array $units): string {
    $pattern = '/<([a-z][a-z0-9]*)\b[^>]*\bclass\s*=\s*["\'][^"\']*' . alm_class_token_re([$cls]) . '[^"\']*["\'][^>]*>/i';
    if (!preg_match_all($pattern, $content, $m, PREG_OFFSET_CAPTURE)) return $content;

    $picks = [];
    $n = count($m[0]);
    for ($i = 0; $i < $n; $i++) {
        $start = $m[0][$i][1];
        $tag   = strtolower($m[1][$i][0]);
        $end   = alm_match_element_end($content, $tag, $start + strlen($m[0][$i][0]));
        if ($end === null) continue;
        $html  = substr($content, $start, $end - $start);
        $brand = alm_brand_of($html);
        if ($brand === '') continue; // 広告リンクの無い枠は対象外
        $picks[] = ['start' => $start, 'end' => $end, 'html' => $html, 'brand' => $brand];
    }
    if (empty($picks)) return $content;
    $brands = array_values(array_unique(array_column($picks, 'brand')));
    usort($picks, function ($a, $b) { return $b['start'] <=> $a['start']; }); // 後ろから置換

    // ブランドが1種類 → 各枠を1位ブランドの商標コンテンツで組み替える
    if (count($brands) === 1) {
        if ($top === '' || $brands[0] === $top) return $content; // 順位未設定 or すでに1位ブランド
        $unit = alm_unit_for_brand($units, $top);
        if ($unit === null) return $content;      // 組み替え元が無い（安全側）
        $nameCls = (string) (((array) alm_config()['unit_parts'])['name'] ?? '');
        if ($nameCls !== '' && alm_inner_of($unit['html'], $nameCls) === null) return $content; // ブランド名を取れない要素（行・帯）からは作らない
        foreach ($picks as $p) {
            $new = alm_build_pick($p['html'], $unit['html'], $top, $parts);
            if ($new === '' || $new === $p['html']) continue;
            $content = substr_replace($content, $new, $p['start'], $p['end'] - $p['start']);
        }
        return $content;
    }

    // 複数ブランドのバリアント → 1位ブランドのものだけ残す
    // （1位ブランドの枠が無い・順位未設定なら、HTML 上で最初に書かれている枠を既定として残す）
    if ($top === '' || !in_array($top, $brands, true)) $top = $picks[count($picks) - 1]['brand']; // 後ろ順なので末尾が先頭
    foreach ($picks as $p) {
        if ($p['brand'] === $top) continue;
        $content = substr_replace($content, '', $p['start'], $p['end'] - $p['start']);
    }
    return $content;
}

/** ユニット一覧からブランドの商標コンテンツを返す（順位の元 = ranking__box を優先） */
function alm_unit_for_brand(array $units, string $brand): ?array {
    foreach ($units as $u) { if (!empty($u['is_source']) && $u['brand'] === $brand) return $u; }
    foreach ($units as $u) { if ($u['brand'] === $brand) return $u; }
    return null;
}

/** class を持つ最初の要素の位置（start / inner_start / inner_end / end）。無ければ null */
function alm_element_by_class(string $html, string $class, int $offset = 0): ?array {
    $re = '/<([a-z][a-z0-9]*)\b[^>]*\bclass\s*=\s*["\'][^"\']*' . alm_class_token_re([$class]) . '[^"\']*["\'][^>]*>/i';
    if (!preg_match($re, $html, $m, PREG_OFFSET_CAPTURE, $offset)) return null;
    $start = $m[0][1];
    $tag   = strtolower($m[1][0]);
    $innerStart = $start + strlen($m[0][0]);
    $end = alm_match_element_end($html, $tag, $innerStart);
    if ($end === null) return null;
    $innerEnd = strrpos(substr($html, 0, $end), '<');
    if ($innerEnd === false || $innerEnd < $innerStart) return null;
    return ['tag' => $tag, 'start' => $start, 'inner_start' => $innerStart, 'inner_end' => $innerEnd, 'end' => $end];
}

/** class を持つ最初の要素の内側HTML。無ければ null */
function alm_inner_of(string $html, string $class): ?string {
    $e = alm_element_by_class($html, $class);
    return $e === null ? null : substr($html, $e['inner_start'], $e['inner_end'] - $e['inner_start']);
}

/** class を持つ最初の要素の内側HTMLを差し替える（要素が無ければそのまま） */
function alm_replace_inner(string $html, string $class, string $inner): string {
    $e = alm_element_by_class($html, $class);
    if ($e === null) return $html;
    return substr_replace($html, $inner, $e['inner_start'], $e['inner_end'] - $e['inner_start']);
}

/** タグを除いた素のテキスト（空白を詰める。切り詰めない） */
function alm_text(string $html): string {
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
}

/**
 * ピックアップ枠（$pick）を、ブランド $top の商標コンテンツ（$unit）の内容で組み替える。
 * $pp は枠の部品クラス（pick_blocks[].parts）、商標コンテンツ側の部品は config の unit_parts。
 */
function alm_build_pick(string $pick, string $unit, string $top, array $pp): string {
    $cfg = alm_config();
    $up  = (array) $cfg['unit_parts'];
    $old = alm_brand_of($pick);

    // 旧ブランド名（最後にテキストとして残っている分を置き換えるために控える）
    $oldName = '';
    if (!empty($pp['name'])) { $v = alm_inner_of($pick, $pp['name']); if ($v !== null) $oldName = alm_text($v); }

    // 1) リンク先: /ad/旧.html → /ad/新.html（計測用のクエリはそのまま）
    if ($old !== '') {
        $pick = preg_replace('#(/(?:ad|ad-[a-z0-9_\-]+)/)' . preg_quote($old, '#') . '(\.html)#i', '${1}' . $top . '$2', $pick);
    }

    // 2) ブランド名
    $newName = '';
    if (!empty($up['name'])) { $v = alm_inner_of($unit, $up['name']); if ($v !== null) $newName = alm_text($v); }
    if ($newName !== '' && !empty($pp['name'])) $pick = alm_replace_inner($pick, $pp['name'], $newName);

    // 3) キャッチコピー（キャッチ要素の中にブランド名要素が入っている型は、ブランド名要素を残して手前のテキストだけ差し替える）
    if (!empty($up['catch']) && !empty($pp['catch'])) {
        $v = alm_inner_of($unit, $up['catch']);
        $ce = alm_element_by_class($pick, $pp['catch']);
        if ($v !== null && alm_text($v) !== '' && $ce !== null) {
            $inner = substr($pick, $ce['inner_start'], $ce['inner_end'] - $ce['inner_start']);
            $ne = !empty($pp['name']) ? alm_element_by_class($inner, $pp['name']) : null;
            if ($ne !== null) {
                $head = substr($inner, 0, $ne['start']);
                $sep  = preg_match('/<br\s*\/?>/i', $head) ? '<br>' : '';
                $newInner = "\n" . trim($v) . $sep . "\n" . substr($inner, $ne['start']);
            } else {
                $newInner = trim($v);
            }
            $pick = substr_replace($pick, $newInner, $ce['inner_start'], $ce['inner_end'] - $ce['inner_start']);
        }
    }

    // 4) バナー: 商標コンテンツのバナー（<picture>/<img>）をそのまま使う。無ければファイル名の 旧_bnr → 新_bnr だけ置換
    $bnrDone = false;
    if (!empty($up['bnr']) && !empty($pp['bnr'])) {
        $v = alm_inner_of($unit, $up['bnr']);
        if ($v !== null && preg_match('/<(?:img|picture)\b/i', $v)) { $pick = alm_replace_inner($pick, $pp['bnr'], trim($v)); $bnrDone = true; }
    }
    if (!$bnrDone && $old !== '') {
        $pick = preg_replace('/\b' . preg_quote($old, '/') . '(_bnr\.)/i', $top . '$1', $pick);
    }

    // 5) CHECK 項目: 商標コンテンツの「項目名 / 値」から作る（good → normal → その他 の順、数は元の項目数）
    if (!empty($pp['list'])) {
        $list = alm_element_by_class($pick, $pp['list']);
        if ($list !== null) {
            $listInner = substr($pick, $list['inner_start'], $list['inner_end'] - $list['inner_start']);
            $liOpen = '<li>';
            if (preg_match('/<li\b[^>]*>/i', $listInner, $lm)) $liOpen = $lm[0];
            $liCount = max(1, preg_match_all('/<li\b/i', $listInner));
            $emOpen  = (string) ($pp['emphasis'] ?? '');
            $emClose = '';
            if ($emOpen !== '' && preg_match('/^<([a-z][a-z0-9]*)\b/i', $emOpen, $em)) $emClose = '</' . strtolower($em[1]) . '>';

            $items = alm_unit_spec_items($unit, $up);
            usort($items, function ($a, $b) { return $a['rank'] <=> $b['rank']; });
            $items = array_slice($items, 0, $liCount);

            if (!empty($items)) {
                $lis = [];
                foreach ($items as $it) {
                    $val = htmlspecialchars($it['content'], ENT_QUOTES, 'UTF-8');
                    $lis[] = $liOpen . htmlspecialchars($it['head'], ENT_QUOTES, 'UTF-8') . 'は' . $emOpen . $val . $emClose . '</li>';
                }
                $pick = substr_replace($pick, "\n" . implode("\n", $lis) . "\n", $list['inner_start'], $list['inner_end'] - $list['inner_start']);
            } elseif (!empty($pp['check']) && ($chk = alm_element_by_class($pick, $pp['check'])) !== null) {
                $pick = substr_replace($pick, '', $chk['start'], $chk['end'] - $chk['start']); // 項目を作れない → 枠ごと外す
            } else {
                $pick = substr_replace($pick, '', $list['inner_start'], $list['inner_end'] - $list['inner_start']);
            }
        }
    }

    // 6) テキストとして残っている旧ブランド名を新ブランド名に（alt など）
    if ($oldName !== '' && $newName !== '' && $oldName !== $newName) {
        $pick = str_replace($oldName, $newName, $pick);
    }
    return $pick;
}

/** 商標コンテンツのスペック表（項目名・値・評価クラス）を取り出す。rank: good=0, normal=1, その他=2 */
function alm_unit_spec_items(string $unit, array $up): array {
    $items = [];
    if (empty($up['item'])) return $items;
    $offset = 0;
    while (($e = alm_element_by_class($unit, $up['item'], $offset)) !== null) {
        $offset = $e['end'];
        $li = substr($unit, $e['start'], $e['end'] - $e['start']);
        $head = !empty($up['item_head']) ? alm_inner_of($li, $up['item_head']) : null;
        $cont = !empty($up['item_content']) ? alm_element_by_class($li, $up['item_content']) : null;
        if ($head === null || $cont === null) continue;
        $headText = alm_text($head);
        $contHtml = substr($li, $cont['inner_start'], $cont['inner_end'] - $cont['inner_start']);
        $contText = alm_text($contHtml);
        if ($headText === '' || $contText === '') continue;
        $open = substr($li, $cont['start'], $cont['inner_start'] - $cont['start']);
        $rank = 2;
        if (preg_match('/\bclass\s*=\s*["\'][^"\']*(?<![\w-])good(?![\w-])/i', $open)) $rank = 0;
        elseif (preg_match('/\bclass\s*=\s*["\'][^"\']*(?<![\w-])normal(?![\w-])/i', $open)) $rank = 1;
        $items[] = ['head' => $headText, 'content' => $contText, 'rank' => $rank];
    }
    return $items;
}
/** リンク停止: 停止ブランドの /ad/○○.html アンカーをコメントアウト（置換テキスト対応） */
function alm_apply_disabled(string $content, array $campaigns): string {
    foreach ($campaigns as $c) {
        if (empty($c['disabled'])) continue;
        $keywords = [];
        foreach ((array) ($c['values'] ?? []) as $v) {
            $kw = trim((string) ($v['bt'] ?? ''));
            if ($kw !== '') $keywords[] = $kw;
        }
        if (empty($keywords) && !empty($c['brand'])) $keywords[] = $c['brand'] . '.html';
        $replacement = '';
        foreach ((array) ($c['values'] ?? []) as $v) {
            if (!empty($v['replacement'])) { $replacement = (string) $v['replacement']; break; }
        }
        foreach ($keywords as $kw) {
            $kwq = preg_quote($kw, '/');
            $new = preg_replace_callback(
                '/<a\b[^>]*href\s*=\s*["\'][^"\']*' . $kwq . '[^"\']*["\'][^>]*>.*?<\/a>/is',
                function ($m) use ($replacement) {
                    $out = '<!-- alm:off -->';
                    if ($replacement !== '') $out .= htmlspecialchars($replacement, ENT_QUOTES, 'UTF-8');
                    return $out;
                },
                $content
            );
            if (is_string($new)) $content = $new; // 置換失敗（上限超過等）時は元のまま
        }
    }
    return $content;
}

/* ---------- プレビュー（保存せずに順位案を見る） ---------- */

/**
 * プレビューは「順位案を署名付きで URL に載せて LP を開く」方式。状態ファイルには何も書かない。
 *   ?alm_preview=<base64url(JSON)>&alm_sig=<HMAC-SHA256(payload, token)>
 * JSON: {"o":[order…],"h":[hidden…],"x":[リンク停止するブランド…],"e":有効期限(unix)}
 * 署名はコネクタの共有トークンで作るので、ツール（トークンを知っている側）だけが発行できる。
 */
const ALM_PREVIEW_TTL = 7200; // 発行から2時間有効

function alm_b64url_encode(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function alm_b64url_decode(string $s): string { return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

/** 順位案からプレビュー用のクエリ文字列（alm_preview=…&alm_sig=…）を作る */
function alm_preview_query(array $order, array $hidden, array $off, ?int $expires = null): string {
    $token = (string) (alm_config()['token'] ?? '');
    if ($token === '') return '';
    $norm = function (array $xs): array {
        $out = [];
        foreach ($xs as $x) { $x = strtolower(trim((string) $x)); if ($x !== '' && !in_array($x, $out, true)) $out[] = $x; }
        return $out;
    };
    $payload = alm_b64url_encode(json_encode([
        'o' => $norm($order), 'h' => $norm($hidden), 'x' => $norm($off),
        'e' => $expires ?? (time() + ALM_PREVIEW_TTL),
    ], JSON_UNESCAPED_SLASHES));
    $sig = hash_hmac('sha256', $payload, $token);
    return 'alm_preview=' . rawurlencode($payload) . '&alm_sig=' . $sig;
}

/** リクエストのプレビュー指定を検証して返す。無い・不正・期限切れなら null */
function alm_preview_from_request(array $get): ?array {
    $payload = (string) ($get['alm_preview'] ?? '');
    $sig     = (string) ($get['alm_sig'] ?? '');
    if ($payload === '' || $sig === '') return null;
    $token = (string) (alm_config()['token'] ?? '');
    if ($token === '') return null;
    if (!hash_equals(hash_hmac('sha256', $payload, $token), $sig)) return null;
    $data = json_decode(alm_b64url_decode($payload), true);
    if (!is_array($data)) return null;
    if ((int) ($data['e'] ?? 0) < time()) return null;
    return [
        'order'  => array_values(array_map('strval', (array) ($data['o'] ?? []))),
        'hidden' => array_values(array_map('strval', (array) ($data['h'] ?? []))),
        'off'    => array_values(array_map('strval', (array) ($data['x'] ?? []))),
    ];
}

/** 保存済み状態にプレビューの順位案を重ねた状態を返す（状態ファイルは変更しない） */
function alm_preview_state(array $lpState, array $preview, string $html): array {
    $lpState['order']  = $preview['order'];
    $lpState['hidden'] = $preview['hidden'];
    $brands = alm_detect_brands($html);
    $lpState = alm_ensure_campaigns($lpState, $brands);
    $off = array_map('strtolower', $preview['off']);
    foreach ($lpState['campaigns'] as &$c) {
        $c['disabled'] = in_array(strtolower((string) ($c['brand'] ?? '')), $off, true);
    }
    unset($c);
    return $lpState;
}

/** プレビュー表示であることが分かる小さな帯を </body> の前に入れる */
function alm_preview_banner(string $content): string {
    $banner = '<div data-alm-preview="1" style="position:fixed;left:0;right:0;bottom:0;z-index:2147483647;background:#1f2937;color:#fff;font:600 13px/1.4 -apple-system,BlinkMacSystemFont,sans-serif;text-align:center;padding:8px 12px;opacity:.92;pointer-events:none">プレビュー（未保存の順位案を表示中。この URL は公開ページではありません）</div>';
    $pos = strripos($content, '</body>');
    return $pos === false ? $content . $banner : substr($content, 0, $pos) . $banner . substr($content, $pos);
}

/* ---------- 状態→配信反映（render.php から使う） ---------- */

/** LPキーの状態を取り、HTMLへ全変換を適用する */
/* ---------- 診断結果ページ（search-result.php）の JS 並べ替えへの追従 ---------- */

/**
 * 診断結果ページでは script-search.js が assets/data/search-filters.json を fetch し、
 * その rank 値で .result-item を並べ直す（DOM の順番は使われない）。そのため HTML を並べ替えても
 * 表示順は JSON の rank のまま。ここでは script-search.js の読み込みの直前に小さな script を差し込み、
 * fetch を横取りして rank を保存順（order）に置き換える。hidden のブランドは enabled=false にする。
 * JSON ファイルも JS ファイルも書き換えない（配信時の出力だけ）。
 */
function alm_apply_search_filters(string $content, array $order, array $hidden): string {
    if (!preg_match('/<script\b[^>]*\bsrc\s*=\s*["\'][^"\']*script-search[^"\']*\.js[^"\']*["\'][^>]*>/i', $content, $m, PREG_OFFSET_CAPTURE)) {
        return $content;
    }
    if (strpos($content, 'data-alm-search-filters') !== false) return $content; // 二重挿入防止

    $norm = function (array $xs): array {
        $out = [];
        foreach ($xs as $x) { $x = strtolower(trim((string) $x)); if ($x !== '' && !in_array($x, $out, true)) $out[] = $x; }
        return $out;
    };
    $o = json_encode($norm($order), JSON_UNESCAPED_SLASHES);
    $h = json_encode($norm($hidden), JSON_UNESCAPED_SLASHES);
    if ($o === false || $h === false) return $content;

    $js = '<script data-alm-search-filters="1">(function(){var o=' . $o . ',h=' . $h . ';'
        . 'if(!window.fetch)return;var f=window.fetch;'
        . 'window.fetch=function(u){var s=typeof u==="string"?u:((u&&u.url)||"");var p=f.apply(this,arguments);'
        . 'if(!/\/data\/search-filters\.json(\?|$)/.test(s))return p;'
        . 'return p.then(function(r){if(!r.ok)return r;return r.clone().json().then(function(d){'
        . 'if(!d||typeof d!=="object")return r;var n=o.length;'
        . 'Object.keys(d).forEach(function(k){var v=d[k];if(!v||typeof v!=="object")return;var key=k.toLowerCase();'
        . 'var i=o.indexOf(key);var r0=typeof v.rank==="number"?v.rank:999;v.rank=i>=0?i+1:n+1+r0;'
        . 'if(h.indexOf(key)>=0)v.enabled=false;});'
        . 'return new Response(JSON.stringify(d),{status:200,headers:{"Content-Type":"application/json"}});'
        . '}).catch(function(){return r;});});};})();</script>' . "\n";

    $pos = $m[0][1];
    return substr($content, 0, $pos) . $js . substr($content, $pos);
}

function alm_transform(string $content, array $lpState): string {
    $order  = (array) ($lpState['order'] ?? []);
    $hidden = (array) ($lpState['hidden'] ?? []);
    $campaigns = (array) ($lpState['campaigns'] ?? []);

    try {
        $before = strlen($content);
        if (!empty($order) || !empty($hidden)) {
            $units = alm_find_units($content);
            $content = alm_apply_order($content, $units, $order, $hidden);
            $content = alm_apply_column_tables($content, $order, $hidden);
            $content = alm_apply_pick($content, $order, $hidden, $units);
            $content = alm_apply_search_filters($content, $order, $hidden);
        } else {
            // 順位未設定でも、会社ごとのピックアップ枠が複数並ぶ LP は先頭の枠だけ表示する
            $content = alm_apply_pick($content, [], [], []);
        }
        $content = alm_apply_disabled($content, $campaigns);
        // 安全策: 出力が空になったら変換を破棄
        if (!is_string($content) || trim($content) === '') return '';
        return $content;
    } catch (\Throwable $e) {
        return ''; // 呼び出し側で元のHTMLに戻す
    }
}

/* ---------- 案件（キャンペーン）の自動構築 ---------- */

/** LPのHTMLからブランド一覧（出現順・ランキング詳細優先）を得る */
function alm_detect_brands(string $content): array {
    $units = alm_find_units($content);
    $brands = [];
    foreach ($units as $u) {
        if (!$u['is_source'] || $u['brand'] === '') continue;
        if (!in_array($u['brand'], $brands, true)) $brands[] = $u['brand'];
    }
    // ランキング詳細が無いLPは全ユニットから
    if (empty($brands)) {
        foreach ($units as $u) {
            if ($u['brand'] !== '' && !in_array($u['brand'], $brands, true)) $brands[] = $u['brand'];
        }
    }
    // 列型テーブルからも補完
    foreach (alm_find_column_tables($content) as $t) {
        foreach ($t['brands'] as $b) {
            if ($b !== '' && !in_array($b, $brands, true)) $brands[] = $b;
        }
    }
    return $brands;
}

/** state に無い案件をブランドから自動補完する */
function alm_ensure_campaigns(array $lpState, array $brands): array {
    $existing = [];
    foreach ((array) ($lpState['campaigns'] ?? []) as $c) {
        if (!empty($c['brand'])) $existing[strtolower($c['brand'])] = true;
    }
    foreach ($brands as $b) {
        if (isset($existing[$b])) continue;
        $lpState['campaigns'][] = [
            'name'     => $b,
            'brand'    => $b,
            'disabled' => false,
            'values'   => [['bt' => $b . '.html', 'replacement' => '', 'parent' => false, 'parent_selectors' => []]],
        ];
    }
    return $lpState;
}
