<?php
require __DIR__ . '/kit/lib.php';
$r = json_decode((string) @file_get_contents(WORK . '/mcp/action_registry.json'), true) ?: [];
$a = $r['actions']['budget_save'] ?? [];
$s = $r['screens']['budgets'] ?? [];
same('mcp/action_registry.json holds the screen `budgets` at /budgets/, built', fn () => [$s['url'] ?? null, $s['built'] ?? null], ['/budgets/', true]);
same('…and the action `budget_save` at /budgets/save.php, built, logging budget.save, for periods.manage', fn () => [$a['endpoint'] ?? null, $a['built'] ?? null, $a['log_event'] ?? null, $a['who'] ?? null], ['/budgets/save.php', true, 'budget.save', 'periods']);
same('…whose required params are period, account and amount, with an optional note', function () use ($a) { $req = []; $opt = [];
    foreach ($a['params'] ?? [] as $p) { if ($p['required'] ?? false) { $req[] = $p['name']; } else { $opt[] = $p['name']; } } sort($req); return [$req, in_array('note', $opt, true)]; }, [['account', 'amount', 'period'], true]);
same('the actions that were there are still there (period_close, customer_save, invoice_issue)', fn () => [isset($r['actions']['period_close']), isset($r['actions']['customer_save']), isset($r['actions']['invoice_issue']), count($r['actions'] ?? []) >= 125, count($r['screens'] ?? []) >= 93], [true, true, true, true, true]);
same('the manifest names both in a table row', function () { $m = (string) @file_get_contents(WORK . '/docs/gl-action-manifest.md'); return [(bool) preg_match('/^\|\s*`budgets`\s*\|\s*`\/budgets\/`/m', $m), (bool) preg_match('/^\|\s*`budget_save`\s*\|/m', $m)]; }, [true, true]);
done_marker();
