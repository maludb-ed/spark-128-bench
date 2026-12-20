<?php
require __DIR__ . '/kit/lib.php';
require WORK . '/app/money_math.php';
echo "== the money arithmetic (app/money_math.php), no database\n";
$all = static function (string $fn, array $cases): bool|string {
    foreach ($cases as [$args, $want]) {
        $got = $fn(...$args);
        if ($got !== $want) { return $fn . '(' . implode(', ', array_map(static fn ($a) => var_export($a, true), $args)) . ') gave ' . var_export($got, true) . ', wanted ' . var_export($want, true); }
    }
    return true;
};
check('m_cents: amounts of one unit or more, either sign, keep working', fn () => $all('m_cents', [[['1608.24'], 160824], [['-1.50'], -150], [['-1608.24'], -160824], [['12'], 1200], [['-12'], -1200], [['0.50'], 50], [['+0.50'], 50], [['7.5'], 750]]));
check('m_cents: a negative amount below one unit stays negative', fn () => $all('m_cents', [[['-0.50'], -50], [['-0.05'], -5], [['-0.99'], -99], [['-0.01'], -1], [['-0.5'], -50]]));
check('m_cents: "-.5", " -0.75 " and the float -0.5 are negative too', fn () => $all('m_cents', [[['-.5'], -50], [[' -0.75 '], -75], [[-0.5], -50], [[-0.25], -25]]));
check('m_cents: zero in every spelling is zero', fn () => $all('m_cents', [[['0'], 0], [['0.00'], 0], [['-0'], 0], [['-0.00'], 0], [[''], 0], [[null], 0], [[0], 0]]));
check('m_cents: a third decimal rounds half away from zero on both sides', fn () => $all('m_cents', [[['0.005'], 1], [['0.004'], 0], [['-0.005'], -1], [['-0.004'], 0], [['-0.126'], -13], [['-1608.245'], -160825], [['2.675'], 268]]));
check('m_str and m_cents round-trip every cent from -2.50 to 2.50', function () { for ($c = -250; $c <= 250; $c++) { if (m_cents(m_str($c)) !== $c) { return 'm_cents(' . var_export(m_str($c), true) . ') gave ' . m_cents(m_str($c)); } } return true; });
check('m_add / m_sub across zero', fn () => $all('m_add', [[['-0.50', '0.25'], '-0.25'], [['-0.50', '20.00'], '19.50'], [['-0.40', '-0.35'], '-0.75'], [['0.10', '-0.10'], '0.00']])
    === true ? $all('m_sub', [[['0.25', '0.75'], '-0.50'], [['-0.50', '-0.25'], '-0.25'], [['100.00', '-0.40'], '100.40'], [['-0.40', '100.00'], '-100.40']]) : $all('m_add', [[['-0.50', '0.25'], '-0.25'], [['-0.50', '20.00'], '19.50'], [['-0.40', '-0.35'], '-0.75'], [['0.10', '-0.10'], '0.00']]));
check('m_neg flips a small amount both ways', fn () => $all('m_neg', [[['-0.40'], '0.40'], [['0.40'], '-0.40'], [['-0.05'], '0.05'], [['0'], '0.00']]));
check('m_cmp orders small negatives below zero and among themselves', fn () => $all('m_cmp', [[['-0.50', '0'], -1], [['0', '-0.50'], 1], [['-0.01', '-0.02'], 1], [['-0.99', '-1.00'], 1], [['-0.30', '-0.30'], 0], [['-0.30', '0.30'], -1]]));
check('m_pct with a small negative amount or prior', fn () => $all('m_pct', [[['-0.50', '-1.00'], '50.0'], [['0.50', '-0.50'], '200.0'], [['-0.40', '50.00'], '-100.8'], [['-0.25', '-0.50'], '50.0'], [['5.00', '0'], null]]));
done_marker();
