<?php
declare(strict_types=1);
$root = $argv[1] ?? '/work';
$p = 0; $f = 0;
function t(string $name, bool $ok, string $detail = ''): void { global $p, $f; if ($ok) { $p++; echo "ok   $name\n"; } else { $f++; echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n"; } }
/** Line breaks between block elements do not matter; everything else does. */
function norm(string $h): string { return trim((string) preg_replace('/>\s*\n\s*</', '><', str_replace("\r", '', $h))); }
$lint = shell_exec('php -l ' . escapeshellarg($root . '/app/features/kb/markdown.php') . ' 2>&1');
t('app/features/kb/markdown.php has no syntax error', str_contains((string) $lint, 'No syntax errors'));
if (!str_contains((string) $lint, 'No syntax errors')) { echo "$p passed, " . ($f + 1) . " failed\n"; exit(1); }
require_once $root . '/app/http.php';
require_once $root . '/app/features/kb/markdown.php';
t('md_render() and md_inline() exist', function_exists('md_render') && function_exists('md_inline'));
foreach (['regression' => 'unchanged', 'new' => 'new'] as $file => $label) {
    foreach (json_decode((string) file_get_contents(__DIR__ . "/$file.json"), true) as [$name, $in, $want]) {
        try { $got = md_render($in); } catch (Throwable $e) { $got = '[' . get_class($e) . ': ' . $e->getMessage() . ']'; }
        t("$label: $name", norm($got) === norm($want), norm($got) === norm($want) ? '' : 'got ' . json_encode(mb_substr(norm($got), 0, 300), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
$big = str_repeat("| a | b |\n|---|---|\n| 1 | ~~2~~ |\n\n- [ ] x\n\n", 300);
$s = microtime(true); $h = md_render($big);
t('a long document (300 tables and task lists) renders in under 2 s', microtime(true) - $s < 2.0 && substr_count($h, '<table') === 300 && substr_count($h, '<del>') === 300);
t('article_summary() still works', function_exists('article_summary') && article_summary(['body_text' => "# Title\n\nSome **bold** words"], 300) !== '');
echo "$p passed, $f failed\n";
exit($f ? 1 : 0);
