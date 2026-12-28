<?php
/*
 * This file is part of the Tax GST plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Beside a Tax plugin with India GST built in, the filters change nothing and the only notice says
 * this plugin can be uninstalled.
 */

putenv('SHOPCLASS_TAX=/nonexistent');
require __DIR__ . '/lib/bootstrap.php';

$GLOBALS['hooks'] = array();
function osc_register_plugin($path, $fn)
{
}
function osc_plugin_path($file)
{
    return 'tax-gst/index.php';
}
function osc_add_hook($hook, $fn, $priority = 5)
{
    $GLOBALS['hooks'][$hook][] = $fn;
}
function osc_esc_html($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES);
}
function osc_settings_value($section, $name)
{
    return array('seller_country' => 'IN', 'seller_state' => 'Narnia')[$name] ?? '';
}

require __DIR__ . '/../index.php';
$delhi   = ctx('Delhi', 'Delhi');
$parts   = array(array('id' => 'gst', 'label' => 'GST', 'share' => 10000));
$check   = array('valid' => true, 'value' => 'ABCD1234', 'message' => '', 'label' => 'Tax number', 'ask' => true);
$invoice = array('tax_id_label' => 'Tax number', 'extra' => array());

harness_section('Tax loads after this plugin');
eval('namespace mindstellar\tax; final class Plugin { public const INDIA_GST = true; }');
pin('no split', $parts, osc_apply_filter('tax_parts', $parts, $delhi));
pin('no invoice rows', $invoice, osc_apply_filter('tax_invoice', $invoice, null, $delhi));
pin('no GSTIN check', $check, osc_apply_filter('tax_buyer_id', $check, 'ABCD1234', $delhi));
pin('Tax can see this version hands over', true, defined('mindstellar\\taxgst\\Plugin::HANDS_OVER'));

harness_section('the notice');
ob_start();
($GLOBALS['hooks']['admin_page_header'][0])();
$banner = (string) ob_get_clean();
check('one banner on a core without notices', substr_count($banner, 'flashmessage-warning') === 1 && str_contains($banner, 'uninstall Tax GST'), $banner);

$GLOBALS['notices'] = array();
function osc_admin_base_url($with_index = false)
{
    return 'index.php';
}
if (!function_exists('osc_add_admin_notice')) {
    function osc_add_admin_notice($type, $text, $options = array())
    {
        if ($options['when']()) {
            $GLOBALS['notices'][$options['id']] = array($type, $text(), $options['link']);
        }
    }
}
\mindstellar\taxgst\Plugin::registerNotices();
pin('one notice with them, linked to the Plugins page', array('tax_gst:moved' => array('info', 'Tax GST is no longer needed: Tax has India GST built in. You can uninstall Tax GST.', 'index.php?page=plugins')), $GLOBALS['notices']);

exit(harness_result());
