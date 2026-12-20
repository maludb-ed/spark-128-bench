<?php
declare(strict_types=1);
function canned_may_change(array $c): bool { return true; }
function json_ts($v) { return $v; }
require $argv[1] . '/app/features/canned/present.php';
$p = 0; $f = 0;
function t(string $n, $got, $want): void { global $p, $f; if ($got === $want) { $p++; } else { $f++; echo "FAIL $n: got " . json_encode($got, JSON_UNESCAPED_UNICODE) . " want " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n"; } }
t('empty', canned_first_line(''), '');
t('ws only', canned_first_line("  \n\t\r\n "), '');
t('skip blanks', canned_first_line("\n\n  Hello\nWorld"), 'Hello');
t('crlf', canned_first_line("First\r\nSecond"), 'First');
t('cr', canned_first_line("First\rSecond"), 'First');
t('heading', canned_first_line("## Title here\nbody"), 'Title here');
t('h6', canned_first_line("###### Deep"), 'Deep');
t('7 hashes not heading', canned_first_line("####### x"), '####### x');
t('hash no space', canned_first_line("#tag line"), '#tag line');
t('collapse', canned_first_line("a   b\t\tc"), 'a b c');
t('120 kept', canned_first_line(str_repeat('é', 120)), str_repeat('é', 120));
t('121 cut', canned_first_line(str_repeat('é', 121)), str_repeat('é', 117) . '…');
t('old chips', side_effect_words(['status' => 'on_hold', 'priority' => 'high', 'assign' => 'me', 'add_tags' => ['billing']]), ['→ On hold', '↑ High', 'assign me', '+billing']);
t('assign id', side_effect_words(['assign' => 7]), ['assign #7']);
t('remove+cc order', side_effect_words(['add_tags' => ['a'], 'cc' => ['x@y.z'], 'remove_tags' => ['b', 'c']]), ['+a', '-b', '-c', 'cc x@y.z']);
t('cc skips junk', side_effect_words(['cc' => ['', null, 5, 'ok@x.io']]), ['cc ok@x.io']);
t('none', side_effect_words([]), []);
echo "$p passed, $f failed\n"; exit($f ? 1 : 0);
