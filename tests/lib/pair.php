<?php
/*
 * This file is part of the Tax GST plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * One pair for pairs.php, in a process of its own: loads the plugins of a plugins folder in the given
 * order on core's real pricer, checkout and invoice, and prints what they did as JSON after "PAIR ".
 *
 * Usage: php pair.php <core> <plugins folder> <slug,slug> [swap <slug> <new folder> | gone <slug> | uninstall <slug>]
 *   swap: the plugin's files are replaced after it loaded and priced a cart; gone: they are removed.
 */

define('PLUGINS_PATH', $argv[2] . '/');
define('OC_ADMIN', true);
$core = $argv[1];
require_once $core . '/tests/lib/harness.php';
require_once $core . '/tests/lib/api-admin-kit.php';

$admin = api_admin_boot('osc_tax_gst_plugin');
$p     = DB_TABLE_PREFIX;
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSettings.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hDatabase.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminNotices.php';

use mindstellar\billing\Billing;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\CartPricer;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\GoodsCheckout;
use mindstellar\billing\Order;
use mindstellar\billing\OrderLineStore;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGateway;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Receipts;
use mindstellar\listing\VariantStore;

$locale = seed_locale($admin);
seed_currency($admin, 'INR', 'Indian Rupee');
seed_country($admin, 'IN', 'India');
$books  = seed_category($admin, 'Books', null, $locale);
$tea    = seed_category($admin, 'Tea', null, $locale);
$seller = seed_user($admin, 'seller', 'seller@example.test');
$buyer  = seed_user($admin, 'buyer', 'buyer@example.test');
$m      = static fn (float $units): int => (int) round($units * 1000000);
foreach (array('enabled_users' => '1', 'language' => 'en_US', 'currency' => 'INR', 'billing_enabled' => '1', 'billing_currency' => 'INR', 'billing_shipping_flat' => (string) $m(49.5)) as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

if (!function_exists('osc_admin_base_url')) {
    function osc_admin_base_url($with_index = false)
    {
        return 'https://example.test/oc-admin/' . ($with_index ? 'index.php' : '');
    }
}

final class GstFakeGateway implements PaymentGateway
{
    public function getId(): string
    {
        return 'fake';
    }

    public function getName(): string
    {
        return 'Fake';
    }

    public function getSupportedCurrencies(): array
    {
        return array('INR');
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createCheckout(Order $order): CheckoutIntent
    {
        return CheckoutIntent::redirect('https://pay.example.test/' . $order->getId());
    }

    public function handleCallback(array $request): CallbackResult
    {
        return CallbackResult::ignored('none');
    }
}
PaymentGatewayRegistry::getInstance()->register(new GstFakeGateway());

$cart = array();
foreach (array(array($books, 'Book', 1180.0, 1), array($books, 'Pen', 33.35, 3), array($tea, 'Tea', 0.99, 1)) as [$category, $title, $price, $qty]) {
    $item = seed_item($admin, $category, $seller, $title, $price);
    $admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'INR' WHERE pk_i_id = $item");
    $cart[] = array('variant' => VariantStore::saveDefault($item, array('i_price' => $m($price), 'i_stock' => null)), 'qty' => $qty);
}

$slugs = explode(',', $argv[3]);
$paths = array_map(static fn (string $slug): string => $slug . '/index.php', $slugs);
osc_set_preference('installed_plugins', serialize($paths));
osc_set_preference('active_plugins', serialize($paths));
osc_reset_preferences();
foreach ($paths as $path) {
    require PLUGINS_PATH . $path;
}
$settings = static function (array $values): void {
    foreach ($values as $k => $v) {
        osc_set_preference($k, $v, 'tax');
    }
    osc_reset_preferences();
};
$settings(array('rates' => '{"default_bp":1800,"by_country":{},"by_category":{"' . $tea . '":{"bp":500,"code":"0902"}}}', 'tax_shipping' => '1', 'ask_buyer_tax_id' => 'optional', 'seller_tax_id' => '07AAACM1234A1Z5', 'tax_label' => 'GST'));

$off = static fn ($lines) => array_merge((array) $lines, array(array('id' => 'discount.test', 'label' => 'Test', 'amount' => -$m(33.33), 'currency' => 'INR')));
osc_add_filter('cart_discount_lines', $off, 10);
$calls = 0;
osc_add_filter('tax_gst_reverse_charge', static function ($rcm) use (&$calls) {
    $calls++;

    return $rcm;
}, 10);

$tax   = static fn ($q): array => array_column($q->extraLines('tax'), 'amount', 'id');
$place = static function (string $country, string $state, array $fields) use ($buyer, $cart): Order {
    $address = array('name' => 'Asha', 'phone' => '9800000000', 'line1' => '1 Marine Drive', 'line2' => '', 'city' => 'Town', 'state' => $state, 'postcode' => $country === 'DE' ? '80331' : '400001', 'country' => $country);
    $order   = (new GoodsCheckout())->place($buyer, $cart, $address, 'standard', 'fake', '', null, $fields)['order'];
    Billing::markPaid(OrderStore::find($order->getId()), 'ext-' . $order->getId());

    return OrderStore::find($order->getId());
};
$paper = static function (Order $order): array {
    $details = Receipts::details($order);
    $frozen  = \mindstellar\billing\DocumentStore::invoiceOf($order->getId())?->data ?? array();

    return array(
        'total'   => $order->getAmount(),
        'lines'   => array_map(static fn ($l) => array($l['kind'], $l['title'], $l['unit'], $l['amount']), OrderLineStore::ofOrder($order->getId())),
        'extra'   => array_column($details['extra'], 'value', 'label'),
        'rows'    => array_column($details['extra'], 'label'),
        'summary' => $details['summary'],
        'wording' => $frozen['wording'] ?? null,
        'fields'  => $frozen['buyer']['fields'] ?? null,
    );
};
$pricer  = new CartPricer();
$stored  = static fn (): array => $admin->query("SELECT s_name, s_value FROM {$p}t_preference WHERE s_section = 'tax' ORDER BY s_name")->fetch_all(MYSQLI_ASSOC);
$changed = null;
if (isset($argv[4])) {
    $settings(array('seller_country' => 'IN', 'seller_state' => 'Delhi'));
    $live   = PLUGINS_PATH . $argv[5];
    $before = array($tax($pricer->quote($cart)), $pricer->quote($cart)->total(), $stored());
    if ($argv[4] === 'uninstall') {
        Plugins::uninstall($argv[5] . '/index.php');
    } else {
        rename($live, $live . '.old');
        $argv[4] === 'swap' && rename($argv[6], $live);
        clearstatcache();
    }
    osc_reset_preferences();
    $changed = $before !== array($tax($pricer->quote($cart)), $pricer->quote($cart)->total(), $stored());
}

$out = array();
foreach (array('IN' => 'Delhi', 'DE' => 'Berlin') as $country => $state) {
    $settings(array('seller_country' => $country, 'seller_state' => $state));
    foreach (array('included' => '1', 'on top' => '0') as $name => $inclusive) {
        osc_set_preference('prices_include_tax', $inclusive, 'tax', 'BOOLEAN');
        osc_reset_preferences();
        $one = array('no address' => $tax($pricer->quote($cart)), 'no address total' => $pricer->quote($cart)->total());
        foreach (array('Delhi' => 'IN', 'Maharashtra' => 'IN', 'Bavaria' => 'DE') as $to => $where) {
            $calls    = 0;
            $one[$to] = $paper($place($where, $to, array('tax_id' => $where === 'IN' ? '27aapfu0939f1zv' : 'de 123456789')));
            $one[$to]['tax'] = $tax($pricer->quote($cart, array('address' => CartPricer::quoteAddress($where, $to, '400001'))));
        }
        $calls = 0;
        $paper($place('IN', 'Delhi', array()));
        $one['reverse charge asked'] = $calls;
        $out[$country][$name]        = $one;
    }
    $refused = false;
    try {
        $place('IN', 'Delhi', array('tax_id' => 'ABCD1234'));
    } catch (\Throwable) {
        $refused = true;
    }
    $out[$country]['bad GSTIN refused'] = $refused;
}

$notices = static function (string $country, string $state) use ($settings): array {
    $settings(array('seller_country' => $country, 'seller_state' => $state));
    $found = array();
    \mindstellar\admin\AdminNotices::getInstance()->clear('none'); // drops the view it cached
    foreach (\mindstellar\admin\AdminNotices::getInstance()->view(1, false)->active as $n) {
        if (str_starts_with($n->id, 'tax')) {
            $found[$n->id] = $n->text;
        }
    }

    return $found;
};
$out = array(
    'result'  => $out,
    'notices' => array('good state' => $notices('IN', 'Delhi'), 'bad state' => $notices('IN', 'Narnia')),
    'changed' => $changed,
    'active'  => unserialize((string) osc_get_preference('active_plugins')),
);
echo "\nPAIR " . json_encode($out, JSON_UNESCAPED_UNICODE) . "\n";
exit(0);
