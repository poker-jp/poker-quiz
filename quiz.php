<?php
/**
 * @file    quiz.php
 * @brief   ポーカークイズ（6時間ごとに出題が切り替わる日本語3択クイズ）のページ本体
 *
 * @details
 * 1ファイルで「出題の決定」「採点」「解説表示」「SNSシェアリンクの生成」「HTML出力」を行います。
 * データベースは使わず、同じフォルダの2つのCSVだけを読みます。
 *
 * @section overview 動作の概要
 * - 更新は1日4回（日本時間 0 / 6 / 12 / 18 時）。1回の出題は通常問題3問。
 * - 3問すべて正解すると、超難問1問が表示されます（POST後のみ。GETでは表示しません）。
 * - 出題は問題ID（qid）だけで決まります。`?qid=N` を付けたURLは、いつ開いても同じ問題になります。
 *
 * @section qid 問題ID（qid）の仕組み
 * | 項目 | 計算 |
 * |---|---|
 * | 現在のqid | `基準日からの経過日数 × 4 + 時間帯（0〜3）` |
 * | 時間帯 | `min(3, 時 ÷ 6 の商)`（0〜5時=0, 6〜11時=1, 12〜17時=2, 18〜23時=3） |
 * | 通常問題 | CSVの `(qid % NORMAL_BLOCKS) × 3` 行目から連続3行 |
 * | 超難問 | CSVの `qid % HARD_COUNT` 行目の1行 |
 *
 * NORMAL_BLOCKS と HARD_COUNT は奇数です。そのため同じ問題は6時間ずつずれて再登場し、
 * 同じ時刻に同じ問題へ戻るのは、通常は1,359日後、超難問は433日後です。
 *
 * @section csv CSVの形式
 * 1行目はヘッダー。列は次の順です。
 * `category, question, choice_a, choice_b, choice_c, answer, explanation`
 * - answer は A / B / C のいずれか。
 * - 通常CSVは「3の倍数の行数」で、連続3行（1回分）は必ず3つ別カテゴリ。隣り合う行も同カテゴリにしません。
 * - 超難問CSVのカテゴリ名は、通常CSVのカテゴリ名と重ならないようにしています。
 *
 * @section request リクエストの扱い
 * | 入力 | 内容 |
 * |---|---|
 * | GET `qid` | 数字1〜9桁のみ有効。現在より先の値は現在の回に丸める。不正値は現在の回。 |
 * | POST `q3[0..2]` | 通常3問の回答（A/B/C）。 |
 * | POST `hard` | 超難問の回答（A/B/C）。 |
 *
 * 回答値は A/B/C 以外を空文字に正規化します。出力する値はすべて htmlspecialchars でエスケープします。
 *
 * @section files 関連ファイル
 * - poker_miniquiz_unique.csv : 通常問題
 * - poker_miniquiz_ultrahard.csv : 超難問
 * - verify_quiz.php : 定数とCSVの整合チェック（CLI）
 *
 * @warning 公開後は、CSVの行の追加・削除・並べ替え、NORMAL_BLOCKS / HARD_COUNT の変更、
 *          基準日（変数 $baseDate）の変更をしないでください。共有済みの `?qid=` が指す問題が変わります。
 *          変更したときは必ず `php verify_quiz.php` で整合を確認してください。
 *
 * @author    poker.jp
 * @copyright 2026 poker.jp
 * @license   MIT-0
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');

/**
 * @name 出題に関する定数
 * @warning 公開後は変更しないこと（共有済みの問題IDが指す問題が変わります）。
 * @{
 */

/** @brief 通常問題CSVのパス（このファイルと同じフォルダ）。 */
const NORMAL_CSV    = __DIR__ . '/poker_miniquiz_unique.csv';

/** @brief 超難問CSVのパス（このファイルと同じフォルダ）。 */
const HARD_CSV      = __DIR__ . '/poker_miniquiz_ultrahard.csv';

/**
 * @brief 通常問題のブロック数（= 通常CSVのデータ行数 ÷ 3）。
 * @details 現在は 4,077行 ÷ 3問 = 1,359。奇数にすることで、同じ問題が6時間ずれて再登場し、
 *          同じ時刻に戻るのは1,359日後になります。CSVの行数と必ず一致させてください。
 */
const NORMAL_BLOCKS = 1359;

/**
 * @brief 超難問の問題数（= 超難問CSVのデータ行数）。
 * @details 現在は 433問（奇数）。同じ問題は約108日ごとに、時刻をずらして再登場します。
 */
const HARD_COUNT    = 433;

/**
 * @brief 「戻る」ボタンで辿れる日数。
 * @details 直指定の `?qid=` にはこの制限を掛けず、過去のどの回でも同じ問題を再現します。
 */
const MAX_BACK_DAYS = 7;

/** @} */

/**
 * @brief 通常問題CSVから「1回分（連続3行）」を取り出す。
 *
 * @details
 * ブロック番号は `((blockIndex % blockCount) + blockCount) % blockCount` で求めます
 * （負の値でも0以上の剰余になります）。開始行は `ブロック番号 × 3`、終了行は開始行 + 2 です。
 * 1行目（ヘッダー）は読み飛ばし、データ行を0始まりで数えます。終了行を過ぎたら読み込みを打ち切ります。
 * 6列未満の行は結果に含めません（そのため戻り値が3件未満になることがあります）。
 * 念のため、先頭列に付いたUTF-8のBOMは取り除きます。各値は trim し、answer は大文字にします。
 *
 * @param string $path       CSVファイルのパス。
 * @param int    $blockIndex ブロック番号の元になる値（通常は qid）。
 * @param int    $blockCount ブロックの総数（NORMAL_BLOCKS）。0以下なら空配列を返します。
 *
 * @return array<int, array{category:string, question:string, choice_a:string, choice_b:string, choice_c:string, answer:string, explanation:string}>
 *         問題の配列。ファイルが読めない場合や blockCount が0以下の場合は空配列。
 *
 * @see fetchHardOne() 超難問を1問取り出す関数
 */
function fetchBlock(string $path, int $blockIndex, int $blockCount): array {
    if ($blockCount <= 0 || !is_readable($path)) {
        return [];
    }
    $targetBlock = (($blockIndex % $blockCount) + $blockCount) % $blockCount;
    $startRow    = $targetBlock * 3;
    $endRow      = $startRow + 2;

    $fp = fopen($path, 'r');
    if ($fp === false) {
        return [];
    }
    fgetcsv($fp);

    $result = [];
    $row = 0;
    while (($data = fgetcsv($fp)) !== false) {
        if ($row < $startRow) {
            $row++;
            continue;
        }
        if ($row > $endRow) {
            break;
        }
        if (count($data) >= 6) {
            $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$data[0]);
            $result[] = [
                'category' => trim((string)$data[0]),
                'question' => trim((string)$data[1]),
                'choice_a' => trim((string)$data[2]),
                'choice_b' => trim((string)$data[3]),
                'choice_c' => trim((string)$data[4]),
                'answer'   => strtoupper(trim((string)$data[5])),
                'explanation' => trim((string)($data[6] ?? '')),
            ];
        }
        $row++;
    }
    fclose($fp);
    return $result;
}

/**
 * @brief 超難問CSVから1問を取り出す。
 *
 * @details
 * 行番号は `((offsetIndex % totalCount) + totalCount) % totalCount` で求めます（ヘッダーを除いた0始まり）。
 * 該当行が6列未満の場合は null を返します。値の整形（BOM除去・trim・answerの大文字化）は fetchBlock() と同じです。
 *
 * @param string $path        CSVファイルのパス。
 * @param int    $offsetIndex 行番号の元になる値（通常は qid）。
 * @param int    $totalCount  超難問の総数（HARD_COUNT）。0以下なら null を返します。
 *
 * @return array{category:string, question:string, choice_a:string, choice_b:string, choice_c:string, answer:string, explanation:string}|null
 *         問題。読み込めない場合や該当行が不正な場合は null。
 *
 * @see fetchBlock() 通常問題を1回分取り出す関数
 */
function fetchHardOne(string $path, int $offsetIndex, int $totalCount): ?array {
    if ($totalCount <= 0 || !is_readable($path)) {
        return null;
    }
    $targetIdx = (($offsetIndex % $totalCount) + $totalCount) % $totalCount;

    $fp = fopen($path, 'r');
    if ($fp === false) {
        return null;
    }
    fgetcsv($fp);

    $picked = null;
    $row = 0;
    while (($data = fgetcsv($fp)) !== false) {
        if ($row === $targetIdx && count($data) >= 6) {
            $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$data[0]);
            $picked = [
                'category' => trim((string)$data[0]),
                'question' => trim((string)$data[1]),
                'choice_a' => trim((string)$data[2]),
                'choice_b' => trim((string)$data[3]),
                'choice_c' => trim((string)$data[4]),
                'answer'   => strtoupper(trim((string)$data[5])),
                'explanation' => trim((string)($data[6] ?? '')),
            ];
            break;
        }
        $row++;
    }
    fclose($fp);
    return $picked;
}

/**
 * @name 現在の回の計算
 * @{
 */

/** @var DateTimeImmutable 基準日（問題ID 0 の開始時刻、日本時間）。公開後は変更禁止。 */
$baseDate      = new DateTimeImmutable('2026-12-14 00:00:00');
/** @var DateTimeImmutable 現在時刻（日本時間）。 */
$now           = new DateTimeImmutable('now');
/** @var int 基準日からの経過日数（基準日より前は0）。 */
$days          = max(0, intdiv($now->getTimestamp() - $baseDate->getTimestamp(), 86400));
/** @var int 時間帯の番号。0=0〜5時, 1=6〜11時, 2=12〜17時, 3=18〜23時。 */
$slot          = min(3, intdiv((int)$now->format('G'), 6));
/** @var int 現在の問題ID（経過日数 × 4 + 時間帯）。 */
$currentQid    = $days * 4 + $slot;
/** @var int 「戻る」ボタンで辿れる最小の問題ID（URL直指定には適用しない）。 */
$minNavQid     = max(0, $currentQid - (MAX_BACK_DAYS * 4));

/** @} */

/**
 * @name 表示する回（問題ID）の決定
 * @details `?qid=` が1〜9桁の数字なら、その回を再現します（現在より先の値は現在の回に丸める）。
 *          数字以外・未指定・桁あふれは現在の回にします。
 * @{
 */

/** @var mixed GETで渡された qid の生の値（未指定なら null）。 */
$rawQid = $_GET['qid'] ?? null;
if (is_string($rawQid) && preg_match('/^\d{1,9}$/', $rawQid) === 1) {
    /** @var int 実際に表示する問題ID。 */
    $qid = min($currentQid, (int)$rawQid);
} else {
    $qid = $currentQid;
}

/** @var int 現在の回から何日前に相当するか（同日内の過去回は0）。 */
$backSteps = intdiv(max(0, $currentQid - $qid), 4);
/** @var int 「1日前へ戻る」の移動先の問題ID（下限は $minNavQid）。 */
$prevQid   = max($minNavQid, $qid - 4);
/** @var string 出題時刻の表示文字列（例: 2026/12/18 12時〜）。 */
$issuedAt  = $baseDate->modify('+' . intdiv($qid, 4) . ' days')->format('Y/m/d') . ' ' . (($qid % 4) * 6) . '時〜';

/** @var array<int, array<string,string>> 今回の通常問題（通常は3問）。CSVが読めない場合は空。 */
$questions = fetchBlock(NORMAL_CSV, $qid, NORMAL_BLOCKS);
/** @var array<string,string>|null 今回の超難問。解放前でも取得だけはしておき、表示は全問正解のPOST後に限る。 */
$hardQ     = fetchHardOne(HARD_CSV, $qid, HARD_COUNT);

/** @} */

/**
 * @name 回答の受け取りと採点
 * @{
 */

/** @var bool 回答が送信された（POST）かどうか。 */
$submitted = $_SERVER['REQUEST_METHOD'] === 'POST';
/**
 * @var Closure(mixed): string 回答値の正規化。A/B/C（大小文字可）の1文字だけを大文字で返し、それ以外は空文字。
 */
$pickOf    = static fn($v): string => (is_string($v) && preg_match('/^[ABCabc]$/', $v) === 1) ? strtoupper($v) : '';
/** @var array<mixed> POSTされた通常3問の回答（q3）。配列でなければ空。 */
$rawAns3   = is_array($_POST['q3'] ?? null) ? $_POST['q3'] : [];
/** @var array<int,string> 通常3問の正規化済み回答（添字0〜2、未回答は空文字）。 */
$picks3    = [0 => $pickOf($rawAns3[0] ?? null), 1 => $pickOf($rawAns3[1] ?? null), 2 => $pickOf($rawAns3[2] ?? null)];
/** @var string 超難問の正規化済み回答（未回答は空文字）。 */
$userHard  = $pickOf($_POST['hard'] ?? null);

/** @var int 通常3問の正解数（0〜3）。3のときだけ超難問を表示する。 */
$score3 = 0;
if ($submitted && count($questions) === 3) {
    foreach ($questions as $i => $q) {
        $pick = $picks3[$i] ?? '';
        if ($pick === $q['answer']) {
            $score3++;
        }
    }
}

/** @} */

/**
 * @name シェア用URLと文面
 * @details ホスト名は HTTP_HOST、スキームは HTTPS / X-Forwarded-Proto から判定します。
 *          共有URLは常に `?qid=` を付けた形（現在の回でも qid を明示）にします。
 * @{
 */

/** @var bool HTTPSでアクセスされたか（リバースプロキシの X-Forwarded-Proto も考慮）。 */
$isHttps  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
/** @var string URLのスキーム（http / https）。 */
$scheme   = $isHttps ? 'https' : 'http';
/** @var string ホスト名（ポート含む）。取得できない場合は localhost:8000。 */
$host     = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
/** @var string リクエストのパス部分（クエリ文字列は除く）。 */
$pathOnly = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
/** @var string この回を再現する共有URL。 */
$shareUrl = "{$scheme}://{$host}{$pathOnly}?qid={$qid}";

/** @var string 3問のカテゴリ名を「 / 」でつないだ文字列（問題がなければ既定文言）。 */
$catsLabel  = !empty($questions) ? implode(' / ', array_column($questions, 'category')) : 'ポーカー3択クイズ';
/** @var string ページタイトル（title / og:title / twitter:title にも使用）。 */
$pageTitle  = "問題ID #{$qid} | ポーカークイズ";
/** @var string ページの説明文（description / og:description / twitter:description）。 */
$ogDesc     = "問題ID #{$qid}（{$catsLabel}）に挑戦！ポーカーの3択クイズ。3問全問正解で超難問にも挑戦可能。";
/** @var string SNSに投稿する文面。 */
$shareText  = "ポーカークイズ 問題ID #{$qid}（{$catsLabel}）に挑戦！";
/** @var Closure(string): string URLエンコード（rawurlencode）。 */
$enc        = static fn(string $v): string => rawurlencode($v);
/**
 * @var array<int, array{0:string, 1:string}> シェアボタンの一覧。[表示名, 共有先URL] の組。
 * @details X / LINE / Facebook / Bluesky / Threads / はてなブックマーク。
 *          HTMLに出力するときに htmlspecialchars で属性エスケープします。
 *          LINE・Facebook・はてブはURLのみ、X・Bluesky・Threads は文面も渡します。
 */
$shareLinks = [
    ['X',          'https://twitter.com/intent/tweet?text=' . $enc($shareText) . '&url=' . $enc($shareUrl)],
    ['LINE',       'https://social-plugins.line.me/lineit/share?url=' . $enc($shareUrl)],
    ['Facebook',   'https://www.facebook.com/sharer/sharer.php?u=' . $enc($shareUrl)],
    ['Bluesky',    'https://bsky.app/intent/compose?text=' . $enc($shareText . ' ' . $shareUrl)],
    ['Threads',    'https://www.threads.net/intent/post?text=' . $enc($shareText . ' ' . $shareUrl)],
    ['はてブ',      'https://b.hatena.ne.jp/add?mode=confirm&url=' . $enc($shareUrl) . '&title=' . $enc($pageTitle)],
];

/** @} */
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<!-- Copyright (c) 2026 poker.jp -->
<!-- SPDX-License-Identifier: MIT-0 -->
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" href="../favicon.ico" sizes="any">
<title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
<meta name="description" content="<?= htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') ?>">
<link rel="canonical" href="<?= htmlspecialchars($shareUrl, ENT_QUOTES, 'UTF-8') ?>">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?>">
<meta property="og:description" content="<?= htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') ?>">
<meta property="og:url" content="<?= htmlspecialchars($shareUrl, ENT_QUOTES, 'UTF-8') ?>">
<meta name="twitter:card" content="summary">
<meta name="twitter:title" content="<?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?>">
<meta name="twitter:description" content="<?= htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') ?>">
<script type="application/ld+json">{"@context":"https://schema.org","@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","position":1,"name":"poker.jp","item":"https://poker.jp/"},{"@type":"ListItem","position":2,"name":"ポーカークイズ","item":"https://poker.jp/quiz/quiz.php"}]}</script>
<style>
:root{--bg:#0f3b2e;--panel:#0a2a20;--ink:#f4efdf;--mute:#9fb8a9;--gold:#e0b659;--line:#2c5a49;--ok:#2ecc71;--warn:#e06c6c}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:"Hiragino Kaku Gothic ProN","Yu Gothic UI","Noto Sans JP",system-ui,sans-serif;line-height:1.6}
main{max-width:680px;margin:0 auto;padding:max(20px,env(safe-area-inset-top)) 16px 48px;display:flex;flex-direction:column;gap:18px}
h1{font-size:22px;margin:0}
.lead{color:var(--mute);margin:4px 0 0;font-size:13px}
.lead a,.sub-link{color:var(--gold)}
section{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:16px}
h2{font-size:15px;color:var(--gold);margin:0 0 10px;font-weight:700}
.meta-bar{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;font-size:13px;color:var(--mute);margin-bottom:10px}
.nav-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.nav-btn{display:inline-block;text-decoration:none;background:var(--bg);color:var(--ink);border:1px solid var(--line);border-radius:10px;padding:8px 14px;font-size:13px}
.nav-btn.active{background:var(--gold);color:#14261f;border-color:var(--gold);font-weight:700}
.nav-btn.disabled{opacity:.4;pointer-events:none}
.share-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:12px}
input[type="text"].share-input{flex:1;min-width:190px;background:var(--bg);color:var(--ink);border:1px solid var(--line);border-radius:8px;padding:8px 10px;font-size:13px;font-family:inherit}
input[type="text"].share-input:focus{border-color:var(--gold);outline:none}
button,.btn-link{display:inline-block;text-decoration:none;background:var(--gold);color:#14261f;border:none;border-radius:10px;padding:9px 15px;font-size:13px;font-weight:700;cursor:pointer;font-family:inherit}
button.sub,.btn-link.sub{background:var(--bg);color:var(--ink);border:1px solid var(--line);font-weight:400}
button:hover,.btn-link:hover,button:focus-visible,.btn-link:focus-visible{opacity:.92;outline:2px solid var(--gold);outline-offset:1px}
.status{font-size:12px;color:var(--ok);min-height:18px;margin-top:6px}
.q-card{background:var(--bg);border:1px solid var(--line);border-radius:12px;padding:14px;margin-bottom:12px}
.q-card:last-of-type{margin-bottom:14px}
.q-card.hard{border-color:var(--gold);background:#123328}
.q-cat{font-size:12px;color:var(--gold);font-weight:700;margin-bottom:4px}
.q-text{margin:0 0 10px;font-weight:700;font-size:15px}
.opt{display:flex;align-items:flex-start;gap:8px;padding:6px 8px;border-radius:8px;cursor:pointer;font-size:14px}
.opt:hover{background:rgba(224,182,89,.08)}
.opt input{margin-top:3px;accent-color:var(--gold)}
.res-line{margin:10px 0 0;padding-top:8px;border-top:1px dashed var(--line);font-size:13px}
.res-ok{color:var(--ok);font-weight:700}
.res-ng{color:var(--warn);font-weight:700}
.expl{margin:8px 0 0;padding:8px 10px;border-left:3px solid var(--gold);background:rgba(224,182,89,.07);border-radius:0 8px 8px 0;font-size:13px;line-height:1.6}
.expl b{color:var(--gold)}
.note{font-size:12px;color:var(--mute)}
.pj-bc ol{display:flex;flex-wrap:wrap;margin:0;padding:0;list-style:none;font-size:14px;line-height:1.5;color:var(--mute)}
.pj-bc li{margin:0}
.pj-bc li+li::before{content:"›";margin:0 8px}
.pj-bc a{color:inherit;text-decoration:none}
.pj-bc a:hover,.pj-bc a:focus-visible{color:var(--gold)}
.pj-bc{max-width:680px;margin:0 auto;padding:max(8px,env(safe-area-inset-top)) 16px 0}
</style>
</head>
<body>
<div class="pj-bc" role="navigation" aria-label="パンくずリスト"><ol><li><a href="../index.html">♠ poker.jp</a></li><li aria-current="page">ポーカークイズ</li></ol></div>
<main>
<header>
  <h1>ポーカークイズ</h1>
  <p class="lead">0 / 6 / 12 / 18時に更新される3択クイズです。3問全問正解で超難問にも挑戦できます。</p>
</header>


<section>
  <h2>クイズに挑戦</h2>
  <?php if (empty($questions)): ?>
    <p class="res-ng">クイズCSVが読み込めませんでした。配置場所を確認してください。</p>
  <?php else: ?>
    <form method="post" action="?qid=<?= $qid ?>">
      <?php foreach ($questions as $i => $q): ?>
        <?php $picked = $picks3[$i] ?? ''; ?>
        <div class="q-card">
          <div class="q-cat">第<?= $i + 1 ?>問 ／ <?= htmlspecialchars($q['category'], ENT_QUOTES, 'UTF-8') ?></div>
          <p class="q-text"><?= htmlspecialchars($q['question'], ENT_QUOTES, 'UTF-8') ?></p>
          <?php foreach (['A' => 'choice_a', 'B' => 'choice_b', 'C' => 'choice_c'] as $code => $col): ?>
            <label class="opt">
              <input type="radio" name="q3[<?= $i ?>]" value="<?= $code ?>" <?= $picked === $code ? 'checked' : '' ?> required>
              <span><strong><?= $code ?>.</strong> <?= htmlspecialchars($q[$col], ENT_QUOTES, 'UTF-8') ?></span>
            </label>
          <?php endforeach; ?>
          <?php if ($submitted): ?>
            <p class="res-line">
              <?php if ($picked === $q['answer']): ?>
                <span class="res-ok">正解</span>
              <?php else: ?>
                <span class="res-ng">不正解</span>
              <?php endif; ?>
              （選択：<?= htmlspecialchars($picked, ENT_QUOTES, 'UTF-8') ?> ／ 正解：<strong><?= htmlspecialchars($q['answer'], ENT_QUOTES, 'UTF-8') ?></strong>）
            </p>
            <?php if ($q['explanation'] !== ''): ?>
              <p class="expl"><b>解説</b><br><?= nl2br(htmlspecialchars($q['explanation'], ENT_QUOTES, 'UTF-8'), false) ?></p>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>

      <?php if ($submitted && $score3 === 3 && $hardQ !== null): ?>
        <div class="q-card hard">
          <div class="q-cat">全問正解ボーナス：超難問 ／ <?= htmlspecialchars($hardQ['category'], ENT_QUOTES, 'UTF-8') ?></div>
          <p class="q-text"><?= htmlspecialchars($hardQ['question'], ENT_QUOTES, 'UTF-8') ?></p>
          <?php foreach (['A' => 'choice_a', 'B' => 'choice_b', 'C' => 'choice_c'] as $code => $col): ?>
            <label class="opt">
              <input type="radio" name="hard" value="<?= $code ?>" <?= strtoupper($userHard) === $code ? 'checked' : '' ?>>
              <span><strong><?= $code ?>.</strong> <?= htmlspecialchars($hardQ[$col], ENT_QUOTES, 'UTF-8') ?></span>
            </label>
          <?php endforeach; ?>
          <?php if (strtoupper($userHard) !== ''): ?>
            <p class="res-line">
              <?php if (strtoupper($userHard) === $hardQ['answer']): ?>
                <span class="res-ok">超難問も正解</span>
              <?php else: ?>
                <span class="res-ng">不正解</span>
              <?php endif; ?>
              （正解：<strong><?= htmlspecialchars($hardQ['answer'], ENT_QUOTES, 'UTF-8') ?></strong>）
            </p>
            <?php if ($hardQ['explanation'] !== ''): ?>
              <p class="expl"><b>解説</b><br><?= nl2br(htmlspecialchars($hardQ['explanation'], ENT_QUOTES, 'UTF-8'), false) ?></p>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="nav-row">
        <button type="submit">回答・判定する</button>
      </div>
    </form>
  <?php endif; ?>
</section>

<section>
  <h2>出題回とリンク共有</h2>
  <div class="meta-bar">
    <span>問題ID：<strong>#<?= $qid ?></strong>（<?= $qid === $currentQid ? '現在の回' : ($backSteps === 0 ? '本日の過去回' : "過去回（約{$backSteps}日前相当）") ?>）</span>
    <span>出題：<?= htmlspecialchars($issuedAt, ENT_QUOTES, 'UTF-8') ?> ／ ブロック：<?= $qid % NORMAL_BLOCKS ?></span>
  </div>
  <div class="nav-row">
    <?php if ($qid > $minNavQid): ?>
      <a class="nav-btn" href="?qid=<?= $prevQid ?>">← 1日前へ戻る（#<?= $prevQid ?>）</a>
    <?php else: ?>
      <span class="nav-btn disabled">7日より前は共有URLからのみ表示</span>
    <?php endif; ?>
    <a class="nav-btn <?= $qid === $currentQid ? 'active' : '' ?>" href="?qid=<?= $currentQid ?>">現在の回（#<?= $currentQid ?>）</a>
  </div>

  <div class="share-row">
    <input id="shareUrlInput" class="share-input" type="text" readonly value="<?= htmlspecialchars($shareUrl, ENT_QUOTES, 'UTF-8') ?>" onclick="this.select();" aria-label="この問題のURL">
    <button type="button" class="sub" id="copyUrlBtn">URLをコピー</button>
  </div>
  <div class="share-row">
    <?php foreach ($shareLinks as [$label, $href]): ?>
      <a class="btn-link sub" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></a>
    <?php endforeach; ?>
  </div>
  <div class="status" id="copyStatus" aria-live="polite"></div>
</section>

<p class="note">© 2026 poker.jp（MIT-0）</p>
</main>

<script>
(()=>{
  const btn = document.getElementById('copyUrlBtn');
  const input = document.getElementById('shareUrlInput');
  const status = document.getElementById('copyStatus');
  if(!btn || !input) return;

  btn.addEventListener('click', async ()=>{
    const text = input.value;
    try{
      await navigator.clipboard.writeText(text);
      status.textContent = 'クリップボードにコピーしました。';
    }catch(_){
      input.focus();
      input.select();
      document.execCommand('copy');
      status.textContent = 'クリップボードにコピーしました。';
    }
  });
})();
</script>
</body>
</html>