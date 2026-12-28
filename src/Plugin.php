<?php

/*
 * This file is part of the Tax GST plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\taxgst;

/**
 * The hooks: thin wrappers that hand the Tax plugin's filters to Split and Invoice. They do
 * nothing beside a Tax plugin that has India's GST rules built in.
 */
final class Plugin
{
    /** Tells the Tax plugin that this version steps aside for its built-in rules. */
    public const HANDS_OVER = true;

    public static function install(): void
    {
    }

    /**
     * Whether the Tax plugin runs the GST rules itself. Asked on each call, so plugin load order
     * does not matter.
     */
    public static function taxHasGst(): bool
    {
        return class_exists('mindstellar\\tax\\Plugin') && defined('mindstellar\\tax\\Plugin::INDIA_GST');
    }

    /**
     * `tax_parts`.
     *
     * @param mixed $parts
     * @param mixed $context
     *
     * @return mixed
     */
    public static function parts($parts, $context = array())
    {
        return is_array($context) && !self::taxHasGst() ? Split::parts($parts, $context) : $parts;
    }

    /**
     * `tax_invoice`.
     *
     * @param mixed $invoice
     * @param mixed $order
     * @param mixed $context
     *
     * @return mixed
     */
    public static function invoice($invoice, $order = null, $context = array())
    {
        return is_array($invoice) && is_array($context) && !self::taxHasGst() ? Invoice::apply($invoice, $context, $order) : $invoice;
    }

    /**
     * `tax_buyer_id`: when GST applies, the number is a GSTIN, normalised and format-checked.
     *
     * @param mixed $check   {valid, value, message}
     * @param mixed $raw
     * @param mixed $context
     *
     * @return mixed
     */
    public static function buyerId($check, $raw = '', $context = array())
    {
        if (!is_array($check) || !is_array($context) || self::taxHasGst() || Split::intraState($context) === null) {
            return $check;
        }
        $value          = Gstin::normalise((string) $raw);
        $check['label'] = 'GSTIN';
        if ($value === '') {
            return $check;
        }
        if (!Gstin::isValid($value)) {
            return array('valid' => false, 'value' => $value, 'message' => __('Enter a valid 15-character GSTIN, such as 27AAPFU0939F1ZV.', 'tax-gst')) + $check;
        }

        return array('valid' => true, 'value' => $value, 'message' => '') + $check;
    }

    /**
     * The warning text for the Tax plugin missing, or null.
     */
    public static function needsTaxText(): ?string
    {
        return class_exists('mindstellar\\tax\\Plugin')
            ? null
            : __('Tax GST does nothing without the Tax plugin. Install and enable Tax 0.4.0 or later, which has India GST built in.', 'tax-gst');
    }

    /**
     * The text saying this plugin is no longer needed, or null.
     */
    public static function movedText(): ?string
    {
        return self::taxHasGst()
            ? __('Tax GST is no longer needed: Tax has India GST built in. You can uninstall Tax GST.', 'tax-gst')
            : null;
    }

    /**
     * The text asking to update a Tax plugin without the GST rules, or null.
     */
    public static function updateTaxText(): ?string
    {
        return class_exists('mindstellar\\tax\\Plugin') && !self::taxHasGst()
            ? __('Tax 0.4.0 has India GST built in. Update Tax, then uninstall Tax GST.', 'tax-gst')
            : null;
    }

    /**
     * The warning text for a seller state GST cannot place, or null.
     */
    public static function sellerStateText(): ?string
    {
        if (!class_exists('mindstellar\\tax\\Plugin') || self::taxHasGst() || !function_exists('osc_settings_value')
            || strtoupper((string) osc_settings_value('tax', 'seller_country')) !== 'IN'
            || States::code((string) osc_settings_value('tax', 'seller_state')) !== null) {
            return null;
        }

        return __('Tax GST: set the seller state under Plugins → Tax → Settings to one of India\'s states, so GST can be split into CGST and SGST.', 'tax-gst');
    }

    /**
     * Registers the standing checks with core's notices; older cores use the page banner instead.
     */
    public static function registerNotices(): bool
    {
        if (!function_exists('osc_add_admin_notice')) {
            return false;
        }
        $link = function_exists('osc_settings_page_url') ? osc_settings_page_url('tax') : '';
        $base = array(
            'menu'       => 'plugins',
            'submenu'    => 'settings-page-tax',
            'source'     => 'Tax GST',
            'link'       => $link,
            'link_label' => __('Tax settings', 'tax-gst'),
        );
        $plugins = array('link' => osc_admin_base_url(true) . '?page=plugins', 'link_label' => __('Plugins', 'tax-gst')) + $base;
        osc_add_admin_notice('warning', static fn (): string => (string) self::needsTaxText(), array(
            'id'   => 'tax_gst:needs_tax',
            'when' => static fn (): bool => self::needsTaxText() !== null,
        ) + $plugins);
        osc_add_admin_notice('warning', static fn (): string => (string) self::sellerStateText(), array(
            'id'   => 'tax_gst:seller_state',
            'when' => static fn (): bool => self::sellerStateText() !== null,
        ) + $base);
        osc_add_admin_notice('info', static fn (): string => (string) self::movedText(), array(
            'id'   => 'tax_gst:moved',
            'when' => static fn (): bool => self::movedText() !== null,
        ) + $plugins);
        osc_add_admin_notice('info', static fn (): string => (string) self::updateTaxText(), array(
            'id'   => 'tax_gst:update_tax',
            'when' => static fn (): bool => self::updateTaxText() !== null,
        ) + $plugins);

        return true;
    }

    /**
     * The page banner for older cores. Core's notices replace it when they exist.
     */
    public static function notice(): void
    {
        if (function_exists('osc_add_admin_notice')) {
            return;
        }
        $text = self::needsTaxText() ?? self::movedText() ?? self::sellerStateText() ?? self::updateTaxText();
        if ($text === null) {
            return;
        }
        echo '<div class="flashmessage flashmessage-warning" role="status">' . osc_esc_html($text) . '</div>';
    }
}
