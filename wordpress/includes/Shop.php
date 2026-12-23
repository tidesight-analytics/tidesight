<?php
/** WooCommerce's checkouts and orders as events, with the names and parameters of GA4's ecommerce. Adding to the cart: assets/events.js. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Shop
{
    public static function start(): void
    {
        if (function_exists('WC') && Store::get('shop')) {
            add_action('wp_footer', [self::class, 'footer'], 5);
        }
    }

    public static function footer(): void
    {
        if (!function_exists('is_order_received_page') || !Tag::wanted()) {
            return;
        }
        if (is_product()) { // for assets/events.js: the page itself shows it only in some themes
            $product = wc_get_product(get_queried_object_id());
            if ($product && $product->get_sku()) {
                wp_print_inline_script_tag('window.tidesightProduct=' . wp_json_encode([(string)$product->get_id(), (string)$product->get_sku()], JSON_HEX_TAG | JSON_HEX_AMP) . ';', Tag::LEAVE);
            }
        } elseif (is_order_received_page()) {
            self::purchase();
        } elseif (is_checkout() && !is_checkout_pay_page() && WC()->cart && !WC()->cart->is_empty()) {
            $items = [];
            foreach (array_slice(WC()->cart->get_cart(), 0, 50) as $line) {
                $items[] = self::item($line['data'], (int)$line['quantity'], (float)$line['line_total']);
            }
            self::event('begin_checkout', ['currency' => get_woocommerce_currency(), 'items' => $items], (float)WC()->cart->get_total('edit'));
        }
    }

    /** Once per order, even if its page is opened again; only by whoever has the order's key, as WooCommerce itself asks. */
    private static function purchase(): void
    {
        $order = wc_get_order(absint(get_query_var('order-received')));
        $key = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce's own link to an order: its key is what allows it
        if (!$order || !hash_equals($order->get_order_key(), (string)$key) || $order->get_meta('_tidesight_counted') || $order->has_status('failed')) {
            return;
        }
        $items = [];
        foreach (array_slice($order->get_items(), 0, 50) as $line) {
            $items[] = self::item($line->get_product(), (int)$line->get_quantity(), (float)$line->get_total(), $line->get_name());
        }
        self::event('purchase', array_filter([
            'transaction_id' => (string)$order->get_order_number(), 'currency' => $order->get_currency(), 'tax' => (float)$order->get_total_tax(),
            'shipping' => (float)$order->get_shipping_total(), 'coupon' => implode(', ', $order->get_coupon_codes()), 'items' => $items,
        ]), (float)$order->get_total());
        $order->update_meta_data('_tidesight_counted', '1');
        $order->save_meta_data();
    }

    private static function item($product, int $quantity, float $total, string $name = ''): array
    {
        return ['item_id' => $product ? (string)($product->get_sku() ?: $product->get_id()) : '', 'item_name' => $name !== '' ? $name : ($product ? $product->get_name() : ''),
            'price' => round($quantity ? $total / $quantity : $total, 2), 'quantity' => $quantity];
    }

    private static function event(string $name, array $props, float $value): void
    {
        wp_print_inline_script_tag('window.tidesight&&tidesight("track",' . wp_json_encode($name) . ',' . wp_json_encode($props, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ',' . wp_json_encode(round($value, 2)) . ');', Tag::LEAVE);
    }
}
