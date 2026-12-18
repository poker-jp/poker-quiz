<?php
/**
 * @file    verify_quiz.php
 * @brief   quiz.php の定数と2つのCSVの整合チェック（コマンドライン用）
 *
 * @details
 * 使い方: `php verify_quiz.php`
 *
 * quiz.php のソースを読み、定数 NORMAL_CSV / HARD_CSV / NORMAL_BLOCKS / HARD_COUNT を正規表現で取り出して、
 * CSVとの矛盾がないか確認します。結果は1項目ずつ「OK」「NG」で表示します。
 * 1つでもNGがあれば終了コード1、すべてOKなら0で終了します。
 * 公開前と、CSVや定数を変更した後に必ず実行してください。
 *
 * @section checks 確認する項目
 * - CSVが読み込めること。
 * - 通常の行数 = NORMAL_BLOCKS × 3、超難問の行数 = HARD_COUNT。
 * - NORMAL_BLOCKS と HARD_COUNT が奇数（同じ問題が6時間ずつずれて再登場する）。
 * - 6列未満の行、answer が A/B/C 以外の行、空セルのある行、選択肢に同じ文言がある行が0。
 * - 問題文の重複が0（同じCSV内、および通常と超難問の間）。
 * - 通常の1回分（連続3行）が必ず3つ別カテゴリ。
 * - 隣り合う行が同カテゴリでない（末尾→先頭も含む）。
 * - 通常と超難問のカテゴリ名が重ならない。
 *
 * @note quiz.php の定数は `const 名前 = 値;` の形で書かれている前提です。書式を変えると取り出せません。
 * @see quiz.php
 *
 * @author    poker.jp
 * @copyright 2026 poker.jp
 * @license   MIT-0
 */
declare(strict_types=1);

/** @var string このスクリプトがあるフォルダ（quiz.php とCSVも同じ場所にある前提）。 */
$dir = __DIR__;

/** @var string|false quiz.php のソース全文。読めなければ false で、エラーを出して終了する。 */
$src = @file_get_contents($dir . '/quiz.php');
if ($src === false) { fwrite(STDERR, "quiz.php が読めません\n"); exit(1); }

/**
 * @var Closure(string): string quiz.php から定数の値（式の文字列）を取り出す。
 * @details 引数は定数名。`const 名前 = 式;` の「式」を trim して返す。
 *          見つからなければ標準エラー出力にメッセージを出して終了コード1で終了する。
 */
$grab = static function (string $name) use ($src): string {
    if (!preg_match('/const\s+' . $name . '\s*=\s*(.+?);/s', $src, $m)) {
        fwrite(STDERR, "quiz.php に {$name} がありません\n"); exit(1);
    }
    return trim($m[1]);
};
/**
 * @var Closure(string): string 定数の式（例: `__DIR__ . '/a.csv'`）から、末尾のファイル名部分を取り出す。
 * @details 取り出せなければ空文字。
 */
$fileOf = static function (string $expr): string {
    return preg_match("/'\/?([^']+)'\s*$/", $expr, $m) ? $m[1] : '';
};

/** @var string 通常問題CSVのフルパス。 */
$normalFile   = $dir . '/' . $fileOf($grab('NORMAL_CSV'));
/** @var string 超難問CSVのフルパス。 */
$hardFile     = $dir . '/' . $fileOf($grab('HARD_CSV'));
/** @var int quiz.php の NORMAL_BLOCKS の値。 */
$normalBlocks = (int)$grab('NORMAL_BLOCKS');
/** @var int quiz.php の HARD_COUNT の値。 */
$hardCount    = (int)$grab('HARD_COUNT');

/** @var bool すべての確認項目がOKなら true。1つでもNGで false になる。 */
$ok = true;

/**
 * @var Closure(bool, string): void 1項目の結果を表示し、NGなら $ok を false にする。
 * @details 引数は「条件」と「表示メッセージ」。条件が真なら `OK   `、偽なら `NG   ` を付けて出力する。
 */
$check = static function (bool $cond, string $msg) use (&$ok): void {
    echo ($cond ? 'OK   ' : 'NG   ') . $msg . "\n";
    if (!$cond) { $ok = false; }
};

/**
 * @var Closure(string): array<int, array<int,string|null>> CSVのデータ行を配列で読み込む。
 * @details 引数はCSVのパス。1行目（ヘッダー）は読み飛ばす。読めないファイルは空配列を返す。
 */
$readRows = static function (string $path): array {
    $rows = [];
    if (!is_readable($path)) { return $rows; }
    $fp = fopen($path, 'r');
    fgetcsv($fp); // ヘッダー
    while (($d = fgetcsv($fp)) !== false) { $rows[] = $d; }
    fclose($fp);
    return $rows;
};

/** @var array<int, array<int,string|null>> 通常CSVのデータ行。 */
$N = $readRows($normalFile);
/** @var array<int, array<int,string|null>> 超難問CSVのデータ行。 */
$H = $readRows($hardFile);
$check($N !== [], '通常CSVを読み込めた: ' . basename($normalFile));
$check($H !== [], '超難問CSVを読み込めた: ' . basename($hardFile));

$check(count($N) === $normalBlocks * 3, sprintf('通常の行数 %d == NORMAL_BLOCKS(%d) × 3', count($N), $normalBlocks));
$check(count($H) === $hardCount, sprintf('超難問の行数 %d == HARD_COUNT(%d)', count($H), $hardCount));
$check($normalBlocks % 2 === 1, 'NORMAL_BLOCKS が奇数（同じ問題が6時間ずつずれて再登場する）');
$check($hardCount % 2 === 1, 'HARD_COUNT が奇数（同じ問題が6時間ずつずれて再登場する）');

/**
 * @name 行ごとの検査
 * @details 通常と超難問の全行を走査して、不正な行を数える。
 * @{
 */

/** @var array<string,string> 出現済みの問題文 => 出所（N=通常 / H=超難問）。重複の判定に使う。 */
$seen = [];
/** @var int 次の6つは、それぞれ不正な行の数（重複問題 / 不正answer / 列不足 / 同一選択肢 / 空セル / 通常と超難問の共通問題）。 */
$dupQ = 0; $badAns = 0; $badCols = 0; $dupChoice = 0; $empty = 0; $cross = 0;
foreach (['N' => $N, 'H' => $H] as $tag => $rows) {
    foreach ($rows as $r) {
        if (count($r) < 6) { $badCols++; continue; }
        $q = trim((string)$r[1]);
        if (isset($seen[$q])) { ($seen[$q] !== $tag) ? $cross++ : $dupQ++; }
        $seen[$q] = $tag;
        if (!in_array(strtoupper(trim((string)$r[5])), ['A', 'B', 'C'], true)) { $badAns++; }
        $ch = [trim((string)$r[2]), trim((string)$r[3]), trim((string)$r[4])];
        if (count(array_unique($ch)) < 3) { $dupChoice++; }
        foreach (array_slice($r, 0, 6) as $c) { if (trim((string)$c) === '') { $empty++; break; } }
    }
}
/** @} */

$check($badCols === 0, "6列未満の行 = {$badCols}");
$check($badAns === 0, "answer が A/B/C 以外の行 = {$badAns}");
$check($empty === 0, "空セルのある行 = {$empty}");
$check($dupChoice === 0, "選択肢に同一文言がある行 = {$dupChoice}");
$check($dupQ === 0, "同じCSV内の問題文の重複 = {$dupQ}");
$check($cross === 0, "通常と超難問に共通する問題 = {$cross}");

/**
 * @name カテゴリ規則の検査
 * @details ①通常の1回分（連続3行）は必ず3つ別カテゴリ。②隣り合う行は同カテゴリにしない（末尾→先頭も）。
 * @{
 */

/** @var int 3問が別カテゴリになっていない回の数。 */
$sameInBlock = 0;
for ($b = 0; $b < intdiv(count($N), 3); $b++) {
    if (count(array_unique([$N[$b * 3][0], $N[$b * 3 + 1][0], $N[$b * 3 + 2][0]])) < 3) { $sameInBlock++; }
}
/**
 * @var Closure(array): int 隣り合う行が同カテゴリの箇所を数える（末尾→先頭も隣とみなす）。
 * @details 引数はCSVのデータ行の配列。1行以下なら0を返す。
 */
$adjacent = static function (array $rows): int {
    $n = count($rows); $c = 0;
    for ($i = 0; $i < $n; $i++) { if ($rows[$i][0] === $rows[($i + 1) % $n][0]) { $c++; } }
    return $n > 1 ? $c : 0;
};
/** @} */

$check($sameInBlock === 0, "通常: 同じカテゴリが重なる回（3問が別カテゴリでない回） = {$sameInBlock}");
$check($adjacent($N) === 0, '通常: 隣り合う行の同カテゴリ（回の境目・末尾→先頭を含む） = ' . $adjacent($N));
$check($adjacent($H) === 0, '超難問: 隣り合う行の同カテゴリ（末尾→先頭を含む） = ' . $adjacent($H));
$check(count(array_intersect(array_unique(array_column($N, 0)), array_unique(array_column($H, 0)))) === 0, '通常と超難問のカテゴリ名が重ならない（超難問のカテゴリが通常3問と被らない）');

/**
 * @name 再登場の周期
 * @details 時間帯（6時間）を1スロットとして、同じ問題・同じ時刻に戻るまでの日数を表示する。
 * @{
 */

/** @var Closure(int, int): int 最大公約数（ユークリッドの互除法）。 */
$gcd = static function (int $a, int $b) use (&$gcd): int { return $b === 0 ? $a : $gcd($b, $a % $b); };
/** @var Closure(int): float 問題数 n のときに、同じ時刻に同じ問題へ戻るまでの日数。計算式は `4 ÷ gcd(n, 4) × n ÷ 4`。 */
$sameTime = static fn(int $n): float => (4 / $gcd($n, 4)) * $n / 4; // 同じ時刻に戻るまでの日数
printf("\n通常: 同じ問題が戻るのは %.2f 日後、同じ時刻に戻るのは %.0f 日後（約%.1f年）\n", $normalBlocks / 4, $sameTime($normalBlocks), $sameTime($normalBlocks) / 365.25);
printf("超難問: 同じ問題が戻るのは %.2f 日後、同じ時刻に戻るのは %.0f 日後（約%.1f年）\n", $hardCount / 4, $sameTime($hardCount), $sameTime($hardCount) / 365.25);

/** @} */

echo $ok ? "\nALL OK\n" : "\nNG あり\n";
exit($ok ? 0 : 1);
