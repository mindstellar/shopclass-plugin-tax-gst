<?php
/*
 * This file is part of the Tax GST plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Every pair of an old or new Tax with no, an old or a new Tax GST, in both load orders, on core's
 * real pricer, checkout and invoice: exactly one copy of the GST rules runs, with one result and one
 * notice, also while one of them is updated and after Tax GST is uninstalled.
 *
 * Needs core's scratch MySQL, a core with shop mode and the Tax repository beside this one (or
 * SHOPCLASS_TAX). The old versions come from both repositories' tags. It skips without any of them. Usage:
 *   SHOPCLASS_CORE=/path/to/core DRIFT_DB_PORT=33061 php tests/integration/pairs.php
 */

require __DIR__ . '/../lib/harness.php';

const OLD_TAX     = 'v0.3.2';
const OLD_TAX_GST = 'v0.2.4';

$core = rtrim(getenv('SHOPCLASS_CORE') ?: dirname(__DIR__, 3) . '/shopclass', '/');
$tax  = rtrim(getenv('SHOPCLASS_TAX') ?: dirname(__DIR__, 3) . '/shopclass-plugin-tax', '/');
$gst  = dirname(__DIR__, 2);

$skip = static function (string $why): never {
    echo "SKIP  $why\nRESULT: 0 passed, 0 failed\n";
    exit(getenv('REQUIRE_CORE') === '1' ? 1 : 0);
};
$pricer = is_file($core . '/oc-includes/classes/billing/CartPricer.php')
    ? $core . '/oc-includes/classes/billing/CartPricer.php'
    : $core . '/oc-includes/osclass/classes/billing/CartPricer.php';
if (!is_file($pricer) || !str_contains((string) file_get_contents($pricer), 'PROBLEM_POINTERS')) {
    $skip("core at $core has no shop-mode cart contract");
}
if (!is_file($tax . '/src/India/Gst.php')) {
    $skip("no Tax with India GST at $tax");
}

$tmp = sys_get_temp_dir() . '/tax-gst-pairs-' . getmypid();
register_shutdown_function(static function () use ($tmp): void {
    if (is_dir($tmp)) {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
});
$archive = static function (string $repo, string $tag, string $name) use ($tmp): ?string {
    $dir = $tmp . '/' . $name;
    mkdir($dir, 0700, true);
    exec('git -C ' . escapeshellarg($repo) . ' archive ' . escapeshellarg($tag) . ' 2>/dev/null | tar -x -C ' . escapeshellarg($dir) . ' 2>/dev/null');

    return is_file($dir . '/index.php') ? $dir : null;
};
$oldTax = $archive($tax, OLD_TAX, 'tax') ?? $skip('no tag ' . OLD_TAX . " in $tax");
$oldGst = $archive($gst, OLD_TAX_GST, 'tax-gst') ?? $skip('no tag ' . OLD_TAX_GST . " in $gst");

/** A plugins folder holding a copy of each given version. */
$folder = static function (array $versions) use ($tmp): string {
    static $n = 0;
    $root = $tmp . '/site' . ++$n . '/oc-content/plugins';
    mkdir($root, 0700, true);
    foreach ($versions as $slug => $from) {
        mkdir($root . '/' . $slug);
        foreach (array('index.php', 'settings.php', 'src') as $entry) {
            if (file_exists($from . '/' . $entry)) {
                exec('cp -R ' . escapeshellarg($from . '/' . $entry) . ' ' . escapeshellarg($root . '/' . $slug . '/'));
            }
        }
    }

    return $root;
};
$run = static function (array $versions, string ...$then) use ($core, $folder): ?array {
    $args = array_merge(array(PHP_BINARY, '-d', 'display_errors=1', dirname(__DIR__) . '/lib/pair.php', $core, $folder($versions), implode(',', array_keys($versions))), $then);
    exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $lines);
    foreach ($lines as $line) {
        if (str_starts_with($line, 'PAIR ')) {
            return json_decode(substr($line, 5), true);
        }
    }
    echo implode("\n", array_slice($lines, -15)) . "\n";

    return null;
};
/** The same two plugins, loaded the other way round. */
$both = static fn (array $versions): array => array('' => $versions, ', loaded the other way round' => array_reverse($versions, true));

$uninstall = 'Tax GST is no longer needed: Tax has India GST built in. You can uninstall Tax GST.';
$badTax    = array('tax:seller_state' => "Set the seller state to one of India's states, so GST can be split into CGST and SGST.");
$badGst    = array('tax_gst:seller_state' => "Tax GST: set the seller state under Plugins → Tax → Settings to one of India's states, so GST can be split into CGST and SGST.");

$plain    = $run(array('tax' => $oldTax));
$released = $run(array('tax' => $oldTax, 'tax-gst' => $oldGst));
if ($plain === null || $released === null) {
    check('the released versions ran', false);
    exit(harness_result());
}
$old   = $plain['result'];
$first = $released['result'];

harness_section('what the released pair does');
foreach (array('included', 'on top') as $mode) {
    $in = $first['IN'][$mode];
    pin("$mode: Delhi and no address are CGST and SGST", array_fill(0, 2, array('tax.cgst.2.5', 'tax.sgst.2.5', 'tax.cgst.9', 'tax.sgst.9')), array(array_keys($in['Delhi']['tax']), array_keys($in['no address'])));
    pin("$mode: Maharashtra is IGST", array('tax.igst.5', 'tax.igst.18'), array_keys($in['Maharashtra']['tax']));
    pin("$mode: each invoice row prints once", array('GSTIN', 'Place of supply', 'Supply', 'Reverse charge', 'Buyer GSTIN state code'), $in['Maharashtra']['rows']);
    pin("$mode: codes are HSN on the frozen invoice", 'HSN', $in['Delhi']['wording']['code_label']);
}
pin('a bad GSTIN is refused in India only', array(true, false), array($first['IN']['bad GSTIN refused'], $first['DE']['bad GSTIN refused']));

harness_section('every pair: the same tax lines, totals and invoices, and its own notice');
$pairs = array(
    'old Tax, old Tax GST'      => array(array('tax' => $oldTax, 'tax-gst' => $oldGst), array(), $badGst),
    'old Tax, new Tax GST'      => array(array('tax' => $oldTax, 'tax-gst' => $gst), array('tax_gst:update_tax' => 'Tax 0.4.0 has India GST built in. Update Tax, then uninstall Tax GST.'), $badGst),
    'new Tax, old Tax GST'      => array(array('tax' => $tax, 'tax-gst' => $oldGst), array('tax:old_tax_gst' => $uninstall), $badGst),
    'new Tax, new Tax GST'      => array(array('tax' => $tax, 'tax-gst' => $gst), array('tax_gst:moved' => $uninstall), $badTax),
    'new Tax, Tax GST off'      => array(array('tax' => $tax), array(), $badTax),
);
$sorted = static function (?array $notices): ?array {
    is_array($notices) && ksort($notices);

    return $notices;
};
foreach ($pairs as $name => [$versions, $notice, $bad]) {
    foreach (count($versions) > 1 ? $both($versions) : array('' => $versions) as $order => $list) {
        $got = $run($list);
        pin("$name$order: tax", $first, $got['result'] ?? null);
        pin("$name$order: notice", array($sorted($notice), $sorted($notice + $bad)), array($sorted($got['notices']['good state'] ?? null), $sorted($got['notices']['bad state'] ?? null)));
    }
}
foreach (array('old' => $oldGst, 'new' => $gst) as $age => $from) {
    $got = $run(array('tax-gst' => $from));
    pin("$age Tax GST without Tax: no tax", array(array(), array()), array($got['result']['IN']['on top']['Delhi']['tax'] ?? null, $got['result']['IN']['on top']['no address'] ?? null));
    $age === 'new' && pin('new Tax GST without Tax: notice', array('tax_gst:needs_tax' => 'Tax GST does nothing without the Tax plugin. Install and enable Tax 0.4.0 or later, which has India GST built in.'), $got['notices']['bad state'] ?? null);
}

harness_section('Tax alone before the merge');
foreach (array('included', 'on top') as $mode) {
    foreach (array('Delhi', 'Maharashtra', 'Bavaria') as $to) {
        pin("$mode, $to: same total and same tax", array($old['IN'][$mode][$to]['total'], array_sum($old['IN'][$mode][$to]['tax'])), array($first['IN'][$mode][$to]['total'], array_sum($first['IN'][$mode][$to]['tax'])));
    }
}
pin('it had one line per rate', array('tax.gst.5', 'tax.gst.18'), array_keys($old['IN']['included']['Delhi']['tax']));
pin('a German seller sees no change', $old['DE'], $first['DE']);

harness_section('files replaced while a request runs');
foreach (array('old Tax GST' => $oldGst, 'new Tax GST' => $gst) as $name => $other) {
    pin("Tax is updated beside the $name", $first, $run(array('tax' => $oldTax, 'tax-gst' => $other), 'swap', 'tax', $folder(array('tax' => $tax)) . '/tax')['result'] ?? null);
}
foreach (array('old Tax' => $oldTax, 'new Tax' => $tax) as $name => $other) {
    pin("Tax GST is updated beside the $name", $first, $run(array('tax' => $other, 'tax-gst' => $oldGst), 'swap', 'tax-gst', $folder(array('tax-gst' => $gst)) . '/tax-gst')['result'] ?? null);
}
pin('the new Tax GST has no files for a moment, beside the new Tax', $first, $run(array('tax' => $tax, 'tax-gst' => $gst), 'gone', 'tax-gst')['result'] ?? null);

harness_section('Tax GST uninstalled beside the new Tax');
foreach (array('old' => $oldGst, 'new' => $gst) as $age => $from) {
    $got = $run(array('tax' => $tax, 'tax-gst' => $from), 'uninstall', 'tax-gst');
    pin("$age: no Tax setting and no cart total or tax line changes", array(false, array('tax/index.php')), array($got['changed'] ?? null, array_values($got['active'] ?? array())));
}

exit(harness_result());
