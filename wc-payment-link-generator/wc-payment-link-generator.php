<?php

declare(strict_types=1);

/**
 * Plugin Name: WooCommerce 付款链接生成器
 * Plugin URI: https://github.com/wuyou2001/wc-payment-link-generator
 * Description: 在 WooCommerce 后台生成自定义金额付款链接，支持自定义结账货币、设置有效期限、变体产品自动补齐属性、可自主选择保留页面内容（产品信息、账单地址、页首页脚、隐私政策），支持跳过订单验证与纯净结账模式，完美兼容移动端与所有主题，支持 GitHub Releases 一键自动升级更新。
 * Version: 2.1.1
 * Author: Wwnine
 * Author URI: https://github.com/wuyou2001
 * Text Domain: wc-payment-link-generator
 */

if (!defined('ABSPATH')) {
    exit;
}

if (is_admin()) {
    require_once __DIR__ . '/includes/class-github-updater.php';
    new WP_GitHub_Plugin_Updater(__FILE__, '', 'wuyou2001/' . basename(__DIR__));
}

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

/**
 * 标记当前响应禁止页面级静态缓存（防止 LiteSpeed / CDN 缓存短链接或结账状态）。
 */
function wplpg_disable_page_cache(bool $send_headers = false): void
{
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }

    if ($send_headers && !headers_sent() && function_exists('nocache_headers')) {
        nocache_headers();
    }
}

/**
 * 清理当前会话中的付款链接状态。
 */
function wplpg_clear_session_state(): void
{
    wplpg_unset_session('custom_payment_amount');
    wplpg_unset_session('custom_payment_product');
    wplpg_unset_session('wplpg_payment_link');
    wplpg_unset_session('wplpg_token');
    wplpg_unset_session('wplpg_currency');
    wplpg_unset_session('wplpg_skip_validation');
    wplpg_unset_session('wplpg_hide_details');
    wplpg_unset_session('wplpg_retain_products');
    wplpg_unset_session('wplpg_retain_billing');
    wplpg_unset_session('wplpg_retain_header_footer');
    wplpg_unset_session('wplpg_retain_policy');
}

/**
 * 判断旧版付款链接。
 */
function wplpg_is_payment_link_request(): bool
{
    return isset($_GET['add-to-cart'], $_GET['amount'])
        && absint($_GET['add-to-cart']) > 0
        && is_numeric($_GET['amount'])
        && (float) $_GET['amount'] > 0;
}

/**
 * WooCommerce Session。
 *
 * @param mixed $value
 */
function wplpg_set_session(string $key, $value): void
{
    if (function_exists('WC') && WC() && WC()->session) {
        WC()->session->set($key, $value);
    }
}

function wplpg_unset_session(string $key): void
{
    if (function_exists('WC') && WC() && WC()->session) {
        WC()->session->__unset($key);
    }
}

/**
 * 获取零小数货币代码列表。
 *
 * @return array<int, string>
 */
function wplpg_get_zero_decimal_currencies(): array
{
    return ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
}

/**
 * 判断是否为零小数货币。
 */
function wplpg_is_zero_decimal_currency(string $currency): bool
{
    return in_array(strtoupper(trim($currency)), wplpg_get_zero_decimal_currencies(), true);
}

/**
 * 获取目标货币对应的小数位数。
 */
function wplpg_get_currency_decimals(string $currency = ''): int
{
    $currency = strtoupper(trim($currency));
    if ($currency === '') {
        return function_exists('wc_get_price_decimals') ? absint(wc_get_price_decimals()) : 2;
    }

    if (wplpg_is_zero_decimal_currency($currency)) {
        return 0;
    }

    if (in_array($currency, ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'], true)) {
        return 3;
    }

    return 2;
}

/**
 * 获取 WooCommerce 支持的全部 ISO 4217 货币映射表。
 *
 * @return array<string, string>
 */
function wplpg_get_supported_currencies(): array
{
    if (function_exists('get_woocommerce_currencies')) {
        $currencies = get_woocommerce_currencies();
        if (is_array($currencies)) {
            return $currencies;
        }
    }

    return [];
}

/**
 * 校验并标准化 3 位货币代码（空字符串表示跟随店铺默认货币）。
 */
function wplpg_normalize_currency(string $currency): string
{
    $currency = strtoupper(trim($currency));
    if ($currency === '' || !preg_match('/^[A-Z]{3}$/', $currency)) {
        return '';
    }

    $supported = wplpg_get_supported_currencies();
    if (!empty($supported) && !isset($supported[$currency])) {
        return '';
    }

    return $currency;
}

/**
 * 判断当前请求是否处于允许覆盖结账货币的前台上下文（严禁污染后台、定时任务或回调）。
 */
function wplpg_is_checkout_currency_context(): bool
{
    if ((defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON)) {
        return false;
    }

    // 防止在 WooCommerce 核心尚未完成 init 引导（例如 WC()->countries 尚未就绪）时提前干预
    if (!did_action('before_woocommerce_init') || !function_exists('WC') || !WC() || !(WC()->countries instanceof WC_Countries)) {
        return false;
    }

    if (is_admin() && !wp_doing_ajax()) {
        return false;
    }

    if (wp_doing_ajax()) {
        $action = isset($_REQUEST['action']) ? sanitize_key((string) wp_unslash($_REQUEST['action'])) : '';
        if ($action !== '' && strpos($action, 'wplpg_') === 0) {
            return false;
        }

        $admin_only_actions = [
            'heartbeat',
            'autosave',
            'inline-save',
            'query-attachments',
            'woocommerce_load_variations',
            'woocommerce_save_variations',
            'woocommerce_add_attribute',
            'woocommerce_json_search_products',
        ];
        if (in_array($action, $admin_only_actions, true)) {
            return false;
        }

        $wc_ajax = isset($_GET['wc-ajax']) ? sanitize_key((string) wp_unslash($_GET['wc-ajax'])) : '';
        if ($wc_ajax !== '' && !in_array($wc_ajax, ['update_order_review', 'checkout', 'get_refreshed_fragments', 'apply_coupon', 'remove_coupon', 'add_to_cart'], true)) {
            return false;
        }
    }

    $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
    if (isset($_GET['wc-api']) || ($request_uri !== '' && strpos($request_uri, '/wc-api/') !== false)) {
        return false;
    }

    if (isset($_GET['pay_for_order'])) {
        return false;
    }

    global $wp;
    if (isset($wp) && is_object($wp) && isset($wp->query_vars) && is_array($wp->query_vars)) {
        if (isset($wp->query_vars['order-pay']) || isset($wp->query_vars['order-received'])) {
            return false;
        }
    }

    if (defined('REST_REQUEST') && REST_REQUEST) {
        if ($request_uri === '' || strpos($request_uri, '/wc/store/') === false) {
            return false;
        }
    }

    return true;
}

/**
 * 获取实际 Checkout 页面 Slug。
 */
function wplpg_get_checkout_slug(): string
{
    $page_id = function_exists('wc_get_page_id')
        ? wc_get_page_id('checkout')
        : 0;

    if ($page_id > 0) {
        $slug = sanitize_title((string) get_post_field('post_name', $page_id));

        if ($slug !== '') {
            return $slug;
        }
    }

    return 'checkout';
}

/**
 * 格式化有效时长。
 */
function wplpg_format_duration(int $seconds): string
{
    $seconds = absint($seconds);

    if ($seconds <= 0) {
        return '永久有效';
    }

    if ($seconds % DAY_IN_SECONDS === 0) {
        return ($seconds / DAY_IN_SECONDS) . ' 天';
    }

    if ($seconds % HOUR_IN_SECONDS === 0) {
        return ($seconds / HOUR_IN_SECONDS) . ' 小时';
    }

    if ($seconds % MINUTE_IN_SECONDS === 0) {
        return ($seconds / MINUTE_IN_SECONDS) . ' 分钟';
    }

    return ((int) ceil($seconds / HOUR_IN_SECONDS)) . ' 小时';
}

/**
 * 生成 Token。
 */
function wplpg_generate_token(): string
{
    try {
        return bin2hex(random_bytes(12));
    } catch (Exception $e) {
        if (function_exists('wp_generate_password')) {
            $pwd = preg_replace('/[^a-f0-9]/', '', strtolower(wp_generate_password(48, false, false)));
            if (strlen($pwd) >= 24) {
                return substr($pwd, 0, 24);
            }
        }
        return substr(md5(uniqid((string) mt_rand(), true)), 0, 24);
    }
}

/**
 * 智能解析变体商品与自动补全所有属性选项。
 * 当变体产品未选定具体变体或属性包含“任意/未设置”时，自动选择有效变体并填充完整属性。
 *
 * @param int   $product_id   主商品 ID
 * @param int   $variation_id 变体 ID（可选）
 * @param array $attributes   已有属性键值对（可选）
 * @return array ['variation_id' => int, 'attributes' => array]
 */
function wplpg_resolve_variation_and_attributes($product_id, $variation_id = 0, $attributes = [])
{
    $product_id = absint($product_id);
    $product = wc_get_product($product_id);

    if (!$product || !$product->is_type('variable')) {
        return [
            'variation_id' => 0,
            'attributes'   => [],
        ];
    }

    $variation = null;
    if ($variation_id > 0) {
        $candidate = wc_get_product($variation_id);
        if ($candidate && (int) $candidate->get_parent_id() === $product_id) {
            $variation = $candidate;
        }
    }

    // 如果没有指定有效变体，自动寻找一个可购买且有库存的变体（优先在库变体）
    if (!$variation) {
        $children = $product->get_children();
        if (!empty($children)) {
            foreach ($children as $cid) {
                $candidate = wc_get_product($cid);
                if ($candidate && $candidate->is_purchasable() && $candidate->is_in_stock() && (int) $candidate->get_parent_id() === $product_id) {
                    $variation = $candidate;
                    $variation_id = $candidate->get_id();
                    break;
                }
            }
            // 兜底：若所有变体库存均为0，选择第一个子变体
            if (!$variation) {
                $first_id = (int) $children[0];
                $candidate = wc_get_product($first_id);
                if ($candidate && (int) $candidate->get_parent_id() === $product_id) {
                    $variation = $candidate;
                    $variation_id = $candidate->get_id();
                }
            }
        }
    }

    if (!$variation) {
        return [
            'variation_id' => 0,
            'attributes'   => [],
        ];
    }

    $variation_id = $variation->get_id();
    $var_attributes = $variation->get_variation_attributes();
    $merged = is_array($attributes) ? array_merge($var_attributes, $attributes) : $var_attributes;

    // 自动补齐所有变体属性（解决“任何属性/Any”或漏填导致 WooCommerce 无法加入购物车的问题）
    $parent_attributes = $product->get_attributes();
    $default_attributes = $product->get_default_attributes();

    foreach ($parent_attributes as $attr_name => $attr_obj) {
        $is_variation = is_object($attr_obj) && method_exists($attr_obj, 'get_variation') ? $attr_obj->get_variation() : true;
        if (!$is_variation) {
            continue;
        }

        $clean_name = sanitize_title($attr_name);
        $attr_key = 'attribute_' . $clean_name;

        if (!isset($merged[$attr_key]) || $merged[$attr_key] === '' || $merged[$attr_key] === null) {
            // 1. 优先使用商品设置的默认属性值
            if (isset($default_attributes[$clean_name]) && $default_attributes[$clean_name] !== '') {
                $merged[$attr_key] = $default_attributes[$clean_name];
            } elseif (is_object($attr_obj) && method_exists($attr_obj, 'is_taxonomy') && $attr_obj->is_taxonomy()) {
                // 2. 属于分类法属性时取第一个 term 的 slug
                $terms = wc_get_product_terms($product_id, (string) $attr_name, ['fields' => 'slugs']);
                if (!empty($terms) && !is_wp_error($terms)) {
                    $merged[$attr_key] = (string) $terms[0];
                }
            } elseif (is_object($attr_obj) && method_exists($attr_obj, 'get_options')) {
                // 3. 属于自定义文本属性时取第一个选项
                $options = $attr_obj->get_options();
                if (!empty($options) && is_array($options)) {
                    $merged[$attr_key] = trim((string) $options[0]);
                }
            }
        }
    }

    return [
        'variation_id' => $variation_id,
        'attributes'   => $merged,
    ];
}

/**
 * 创建短链接。
 *
 * @param int    $product_id           商品 ID
 * @param float  $amount               支付金额
 * @param int    $variation_id         变体 ID
 * @param array  $attributes           变体属性
 * @param int    $expire_seconds       有效期秒数，0 为永久有效
 * @param int    $skip_validation      是否跳过订单验证（1 为跳过，0 为正常验证）
 * @param int    $hide_details         是否隐藏订单地址与详情仅显示结账模块（1 为隐藏，0 为显示）
 * @param int    $retain_products      是否保留产品明细
 * @param int    $retain_billing       是否保留账单地址
 * @param int    $retain_header_footer 是否保留页首页脚
 * @param int    $retain_policy        是否保留隐私政策
 * @param string $currency             自定义结账货币代码（空字符串表示跟随店铺默认货币）
 * @return string 短链接地址
 */
function wplpg_create_short_link(
    int $product_id,
    float $amount,
    int $variation_id = 0,
    array $attributes = [],
    int $expire_seconds = 86400,
    int $skip_validation = 1,
    int $hide_details = 1,
    int $retain_products = 0,
    int $retain_billing = 0,
    int $retain_header_footer = 0,
    int $retain_policy = 0,
    string $currency = ''
): string {
    $product_id = absint($product_id);
    $product = wc_get_product($product_id);
    $currency = wplpg_normalize_currency($currency);

    if ($product && $product->is_type('variable')) {
        $resolved = wplpg_resolve_variation_and_attributes($product_id, $variation_id, $attributes);
        $variation_id = $resolved['variation_id'];
        $attributes = $resolved['attributes'];
    } else {
        $variation_id = 0;
        $attributes = [];
    }

    $token = wplpg_generate_token();
    $slug = wplpg_get_checkout_slug();
    $expire_seconds = (int) $expire_seconds;
    $now = time();
    $expire_at = $expire_seconds > 0 ? ($now + $expire_seconds) : 0;
    $formatted_amount = wc_format_decimal((string) $amount, wplpg_get_currency_decimals($currency));
    $link_payload = [
        'slug'                 => $slug,
        'product_id'           => $product_id,
        'amount'               => $formatted_amount,
        'currency'             => $currency,
        'variation_id'         => absint($variation_id),
        'attributes'           => $attributes,
        'created_at'           => $now,
        'expire_at'            => $expire_at,
        'expire_secs'          => $expire_seconds,
        'skip_validation'      => !empty($skip_validation) ? 1 : 0,
        'hide_details'         => !empty($hide_details) ? 1 : 0,
        'retain_products'      => !empty($retain_products) ? 1 : 0,
        'retain_billing'       => !empty($retain_billing) ? 1 : 0,
        'retain_header_footer' => !empty($retain_header_footer) ? 1 : 0,
        'retain_policy'        => !empty($retain_policy) ? 1 : 0,
    ];

    // 1. 物理数据库持久化存储（主存储），设置 autoload='no'
    update_option('wplpg_link_' . $token, $link_payload, 'no');

    // 2. 内存加速 Transient 存储：严格等于有效期时长，超时即刻失效
    $transient_ttl = $expire_seconds > 0 ? min($expire_seconds, 2592000) : 0;
    set_transient('wplpg_short_' . $token, $link_payload, $transient_ttl);

    // 3. 概率触发轻量过期短链接垃圾回收（单次最多清理 20 条，避免 wp_options 长期膨胀）
    if (wp_rand(1, 10) === 1) {
        wplpg_cleanup_expired_links(20);
    }

    return trailingslashit(home_url()) .
        $slug . '-' . $token . '/';
}

/**
 * 轻量清理已过期的短链接持久化记录（带上限，防慢查询）。
 */
function wplpg_cleanup_expired_links(int $limit = 20): int
{
    global $wpdb;
    if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'prepare')) {
        return 0;
    }

    $limit = max(1, min($limit, 100));
    $like = $wpdb->esc_like('wplpg_link_') . '%';
    $option_names = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d",
            $like,
            $limit * 3
        )
    );

    if (!is_array($option_names) || empty($option_names)) {
        return 0;
    }

    $now = time();
    $deleted = 0;

    foreach ($option_names as $option_name) {
        if ($deleted >= $limit) {
            break;
        }
        $option_name = (string) $option_name;
        $payload = get_option($option_name);
        if (!is_array($payload)) {
            continue;
        }
        $expire_at = absint($payload['expire_at'] ?? 0);
        if ($expire_at > 0 && $now > $expire_at) {
            $token = str_replace('wplpg_link_', '', $option_name);
            delete_option($option_name);
            if ($token !== '') {
                delete_transient('wplpg_short_' . $token);
            }
            $deleted++;
        }
    }

    return $deleted;
}

/**
 * 解析当前付款链接的开关配置（统一读取 URL Token、购物车项与 Session）。
 */
function wplpg_get_active_link_flag(string $field, int $legacy_default = 0): int
{
    if (isset($_GET['wplpg_token'])) {
        $token = sanitize_key((string) wp_unslash($_GET['wplpg_token']));
        $data = wplpg_get_link_data($token);
        if (is_array($data)) {
            if (array_key_exists($field, $data)) {
                return !empty($data[$field]) ? 1 : 0;
            }
            return in_array($field, ['hide_details', 'skip_validation'], true) ? 1 : 0;
        }
    }

    if (wplpg_is_payment_link_request()) {
        return $legacy_default;
    }

    if (function_exists('WC') && WC() && WC()->cart && !WC()->cart->is_empty()) {
        foreach (WC()->cart->get_cart() as $cart_item) {
            if (!empty($cart_item['wplpg_payment_link'])) {
                $key = 'wplpg_' . $field;
                if (array_key_exists($key, $cart_item)) {
                    return !empty($cart_item[$key]) ? 1 : 0;
                }
                return in_array($field, ['hide_details', 'skip_validation'], true) ? 1 : 0;
            }
        }
        return 0;
    }

    if (function_exists('WC') && WC() && WC()->session) {
        if (WC()->session->get('wplpg_payment_link') || WC()->session->get('custom_payment_amount')) {
            $val = WC()->session->get('wplpg_' . $field);
            if ($val !== null) {
                return !empty($val) ? 1 : 0;
            }
            return in_array($field, ['hide_details', 'skip_validation'], true) ? 1 : 0;
        }
    }

    return 0;
}

/**
 * 获取当前请求生效的自定义结账货币（空字符串表示跟随店铺默认货币）。
 */
function wplpg_get_active_currency(): string
{
    static $resolving = false;
    if ($resolving) {
        return '';
    }

    $resolving = true;
    try {
        if (isset($_GET['wplpg_token'])) {
            $token = sanitize_key((string) wp_unslash($_GET['wplpg_token']));
            $data = wplpg_get_link_data($token);
            if (is_array($data)) {
                return wplpg_normalize_currency((string) ($data['currency'] ?? ''));
            }
            return '';
        }

        if (wplpg_is_payment_link_request()) {
            return isset($_GET['currency'])
                ? wplpg_normalize_currency((string) wp_unslash($_GET['currency']))
                : '';
        }

        if (function_exists('WC') && WC() && WC()->cart && !WC()->cart->is_empty()) {
            foreach (WC()->cart->get_cart() as $cart_item) {
                if (!empty($cart_item['wplpg_payment_link'])) {
                    return wplpg_normalize_currency((string) ($cart_item['wplpg_currency'] ?? ''));
                }
            }
            return '';
        }

        if (function_exists('WC') && WC() && WC()->session && WC()->session->get('wplpg_payment_link')) {
            return wplpg_normalize_currency((string) WC()->session->get('wplpg_currency', ''));
        }

        return '';
    } finally {
        $resolving = false;
    }
}

/**
 * 判断当前是否处于付款链接的纯支付结账模式（通用全主题）。
 */
function wplpg_is_pure_checkout(): bool
{
    return wplpg_get_active_link_flag('hide_details', 1) === 1;
}


/**
 * 获取当前付款链接请求的页面内容保留配置
 *
 * @return array<string, int>
 */
function wplpg_get_retention_options(): array
{
    return [
        'retain_products'      => wplpg_get_active_link_flag('retain_products', 0),
        'retain_billing'       => wplpg_get_active_link_flag('retain_billing', 0),
        'retain_header_footer' => wplpg_get_active_link_flag('retain_header_footer', 0),
        'retain_policy'        => wplpg_get_active_link_flag('retain_policy', 0),
    ];
}

function wplpg_is_retain_products(): bool
{
    $opts = wplpg_get_retention_options();
    return !empty($opts['retain_products']);
}

function wplpg_is_retain_billing(): bool
{
    $opts = wplpg_get_retention_options();
    return !empty($opts['retain_billing']);
}

function wplpg_is_retain_header_footer(): bool
{
    $opts = wplpg_get_retention_options();
    return !empty($opts['retain_header_footer']);
}

function wplpg_is_retain_policy(): bool
{
    $opts = wplpg_get_retention_options();
    return !empty($opts['retain_policy']);
}

/**
 * 别名函数兼容旧版。
 */
function wplpg_is_hide_details(): bool
{
    return wplpg_get_active_link_flag('hide_details', 1) === 1;
}

function wplpg_is_skip_validation(): bool
{
    return wplpg_get_active_link_flag('skip_validation', 1) === 1;
}

/**
 * 统一多层级容错读取付款链接数据。
 * 优先读取内存 Transient 缓存；如遇缓存重置、Redis 重启或易失性淘汰，
 * 自动降级从 MySQL wp_options 永久存储恢复，并重新写入缓存。
 *
 * @param string $token 24位Token
 * @return array|false 链接配置数组或 false
 */
function wplpg_get_link_data($token)
{
    $token = sanitize_key($token);
    if (strlen($token) !== 24) {
        return false;
    }

    // 1. 优先从内存 Transient 读取
    $data = get_transient('wplpg_short_' . $token);
    if (is_array($data) && !empty($data['product_id'])) {
        $expire_at = absint($data['expire_at'] ?? 0);
        if ($expire_at > 0 && time() > $expire_at) {
            delete_transient('wplpg_short_' . $token);
            delete_option('wplpg_link_' . $token);
            return false;
        }
        return $data;
    }

    // 2. 核心兜底：从数据库 wp_options 物理持久化存储读取
    $data = get_option('wplpg_link_' . $token);
    if (is_array($data) && !empty($data['product_id'])) {
        $expire_at = absint($data['expire_at'] ?? 0);
        if ($expire_at > 0 && time() > $expire_at) {
            delete_transient('wplpg_short_' . $token);
            delete_option('wplpg_link_' . $token);
            return false;
        }

        // 自动回写 Transient 加速后续访问
        $ttl = 0;
        if ($expire_at > 0) {
            $remaining = $expire_at - time();
            $ttl = $remaining > 0 ? min($remaining, 2592000) : 0;
        } else {
            $ttl = 2592000;
        }
        if ($ttl > 0) {
            set_transient('wplpg_short_' . $token, $data, $ttl);
        }
        return $data;
    }

    return false;
}

/**
 * 根据 Token 为购物车填充自定义商品与金额。
 * 严格时效保护：若链接超期，彻底拒绝加入购物车并清空会话。
 *
 * @param string $token 24位Token
 * @return bool|WP_Error
 */
function wplpg_populate_cart_from_token($token)
{
    $token = sanitize_key($token);
    if (strlen($token) !== 24) {
        return false;
    }

    $data = wplpg_get_link_data($token);

    if (!is_array($data)) {
        if (function_exists('WC') && WC()->cart) {
            WC()->cart->empty_cart();
        }
        return new WP_Error('not_found', __('该付款链接不存在或已超过有效时间失效。', 'woocommerce'));
    }

    // 严格校验有效期（到达即作废，禁止付款）
    $expire_at = absint($data['expire_at'] ?? 0);
    if ($expire_at > 0 && time() > $expire_at) {
        delete_transient('wplpg_short_' . $token);
        delete_option('wplpg_link_' . $token);
        if (function_exists('WC') && WC()->cart) {
            WC()->cart->empty_cart();
        }
        return new WP_Error('expired', __('该付款链接已超过设定的有效时间，已严格失效并关闭，禁止付款。', 'woocommerce'));
    }

    if (!function_exists('WC') || !did_action('woocommerce_init')) {
        return false;
    }

    // 确保 Session 初始化并下发 Cookie
    if (WC()->session) {
        if (!WC()->session->has_session()) {
            WC()->session->set_customer_session_cookie(true);
        }
    }

    if (function_exists('wc_load_cart') && !WC()->cart) {
        wc_load_cart();
    }

    if (!WC()->cart) {
        return false;
    }

    $product_id      = absint($data['product_id'] ?? 0);
    $amount          = (float) ($data['amount'] ?? 0);
    $currency        = wplpg_normalize_currency((string) ($data['currency'] ?? ''));
    $variation_id    = absint($data['variation_id'] ?? 0);
    $attributes      = isset($data['attributes']) && is_array($data['attributes']) ? $data['attributes'] : [];
    $skip_validation      = isset($data['skip_validation']) ? (int) $data['skip_validation'] : 1;
    $hide_details         = isset($data['hide_details']) ? (int) $data['hide_details'] : 1;
    $retain_products      = isset($data['retain_products']) ? (int) $data['retain_products'] : 0;
    $retain_billing       = isset($data['retain_billing']) ? (int) $data['retain_billing'] : 0;
    $retain_header_footer = isset($data['retain_header_footer']) ? (int) $data['retain_header_footer'] : 0;
    $retain_policy        = isset($data['retain_policy']) ? (int) $data['retain_policy'] : 0;

    $product = wc_get_product($product_id);
    if (!$product || !$product->is_purchasable() || !is_finite($amount) || $amount <= 0) {
        return new WP_Error('invalid_product', '商品不可购买或金额无效。');
    }

    if ($product->is_type('variable')) {
        $resolved = wplpg_resolve_variation_and_attributes($product_id, $variation_id, $attributes);
        $variation_id = $resolved['variation_id'];
        $attributes   = $resolved['attributes'];
        if (!$variation_id) {
            return new WP_Error('invalid_variation', '未找到可用的商品变体。');
        }
    } else {
        $variation_id = 0;
        $attributes = [];
    }

    // 检查购物车中是否已经有该 Token 对应的商品、金额与货币
    $already_in_cart = false;
    foreach (WC()->cart->get_cart() as $cart_item) {
        if (
            !empty($cart_item['wplpg_payment_link']) &&
            isset($cart_item['wplpg_token']) &&
            $cart_item['wplpg_token'] === $token &&
            absint($cart_item['product_id']) === $product_id &&
            absint($cart_item['variation_id']) === $variation_id &&
            isset($cart_item['custom_payment_amount']) &&
            (float) $cart_item['custom_payment_amount'] === $amount &&
            wplpg_normalize_currency((string) ($cart_item['wplpg_currency'] ?? '')) === $currency &&
            (int) ($cart_item['wplpg_hide_details'] ?? 1) === $hide_details &&
            (int) ($cart_item['wplpg_skip_validation'] ?? 1) === $skip_validation
        ) {
            $already_in_cart = true;
            break;
        }
    }

    if (!$already_in_cart) {
        WC()->cart->empty_cart();

        if (WC()->session) {
            WC()->session->set('custom_payment_amount', $amount);
            WC()->session->set('custom_payment_product', $product_id);
            WC()->session->set('wplpg_payment_link', true);
            WC()->session->set('wplpg_token', $token);
            WC()->session->set('wplpg_currency', $currency);
            WC()->session->set('wplpg_skip_validation', $skip_validation);
            WC()->session->set('wplpg_hide_details', $hide_details);
            WC()->session->set('wplpg_retain_products', $retain_products);
            WC()->session->set('wplpg_retain_billing', $retain_billing);
            WC()->session->set('wplpg_retain_header_footer', $retain_header_footer);
            WC()->session->set('wplpg_retain_policy', $retain_policy);
        }

        $cart_item_key = WC()->cart->add_to_cart(
            $product_id,
            1,
            $variation_id,
            $attributes,
            [
                'custom_payment_amount'       => $amount,
                'custom_payment_product'      => $product_id,
                'wplpg_payment_link'          => true,
                'wplpg_token'                 => $token,
                'wplpg_currency'              => $currency,
                'wplpg_skip_validation'       => $skip_validation,
                'wplpg_hide_details'          => $hide_details,
                'wplpg_retain_products'       => $retain_products,
                'wplpg_retain_billing'        => $retain_billing,
                'wplpg_retain_header_footer'  => $retain_header_footer,
                'wplpg_retain_policy'         => $retain_policy,
            ]
        );

        if (!$cart_item_key) {
            return false;
        }

        // 立即计算总价并主动写入 Session 与 Cookie
        WC()->cart->calculate_totals();
        WC()->cart->maybe_set_cart_cookies();

        if (WC()->session) {
            WC()->session->save_data();
        }
    } elseif (WC()->session) {
        WC()->session->set('wplpg_payment_link', true);
        WC()->session->set('wplpg_token', $token);
        WC()->session->set('wplpg_currency', $currency);
    }

    return true;
}

/**
 * 监听 URL 中携带的 wplpg_token 参数（兜底移动端 302 Cookie 丢失情况）。
 */
function wplpg_check_query_token(): void
{
    if (isset($_GET['wplpg_token'])) {
        wplpg_disable_page_cache(true);
        $token = sanitize_key((string) wp_unslash($_GET['wplpg_token']));
        $res = wplpg_populate_cart_from_token($token);
        if (is_wp_error($res)) {
            if (function_exists('wc_add_notice')) {
                wc_add_notice($res->get_error_message(), 'error');
            }
        }
    }
}
add_action('wp_loaded', 'wplpg_check_query_token', 20);

/**
 * 处理短链接访问。
 *
 * 匹配 24 位十六进制 Token。
 * 在限定时间内多次打开均一直有效并重置购物车为指定商品与金额。
 */
function wplpg_handle_short_link(): void
{
    if (!function_exists('wc_get_checkout_url')) {
        return;
    }

    $request_uri = isset($_SERVER['REQUEST_URI'])
        ? (string) wp_unslash($_SERVER['REQUEST_URI'])
        : '';

    $path = wp_parse_url($request_uri, PHP_URL_PATH);

    if (!is_string($path)) {
        return;
    }

    // 正则匹配结账短链接 slug 与 24 位 token
    if (!preg_match('/(?:^|\/)([^\/]+)-([a-f0-9]{24})\/?$/i', $path, $matches)) {
        return;
    }

    wplpg_disable_page_cache(true);
    $token = strtolower($matches[2]);
    $result = wplpg_populate_cart_from_token($token);

    if (is_wp_error($result)) {
        if (function_exists('wc_add_notice')) {
            wc_add_notice($result->get_error_message(), 'error');
        }
        wp_safe_redirect(wc_get_checkout_url());
        exit;
    }

    // 将 token 作为参数带到结账页面，确保移动端浏览器无论是否丢失 302 Cookie 都能精准还原购物车
    $checkout_url = add_query_arg('wplpg_token', $token, wc_get_checkout_url());
    wp_safe_redirect($checkout_url);
    exit;
}
add_action('template_redirect', 'wplpg_handle_short_link', 1);

/**
 * 移除 WooCommerce 默认的隐私政策输出动作，并在付款链接结账时禁用页面缓存
 */
add_action('wp', function (): void {
    $is_pure = wplpg_is_pure_checkout();
    if ($is_pure || wplpg_get_active_currency() !== '') {
        wplpg_disable_page_cache(true);
    }

    if ($is_pure && !wplpg_is_retain_policy()) {
        remove_action('woocommerce_checkout_terms_and_conditions', 'wc_checkout_privacy_policy_text', 20);
        remove_action('woocommerce_checkout_terms_and_conditions', 'wc_terms_and_conditions_page_content', 30);
    }
});

/**
 * 为 Body 添加专属 Class 方便全局定位
 */
add_filter('body_class', function ($classes) {
    if (wplpg_is_pure_checkout()) {
        $classes[] = 'wplpg-pure-checkout';
    }
    return $classes;
});

/**
 * 适用于任何 WordPress 主题/FSE 模板的纯净结账样式与脚本
 */
function wplpg_render_pure_checkout_assets(): void
{
    static $rendered = false;
    if ($rendered || !wplpg_is_pure_checkout()) {
        return;
    }
    $rendered = true;

    $retain_hf       = wplpg_is_retain_header_footer();
    $retain_policy   = wplpg_is_retain_policy();
    $retain_billing  = wplpg_is_retain_billing();
    $retain_products = wplpg_is_retain_products();
    ?>
    <style id="wplpg-universal-pure-checkout-style">
        <?php if (!$retain_hf): ?>
        /* 1. 隐藏所有主题的页首（Header、顶部栏、导航菜单、站点Logo、购物车图标、页面大标题等） */
        header,
        .site-header,
        #site-header,
        #masthead,
        .header-wrapper,
        .main-header,
        .top-bar,
        .header-container,
        header.wp-block-template-part,
        .wp-block-template-part header,
        .hostinger-ai-menu,
        .whb-header,
        .woodmart-header,
        .ast-site-header,
        .elementor-location-header,
        .entry-header,
        .page-header,
        .page-title,
        h1.entry-title,
        h1.wp-block-post-title,
        .woocommerce-checkout > h1 {
            display: none !important;
            visibility: hidden !important;
            height: 0 !important;
            margin: 0 !important;
            padding: 0 !important;
            overflow: hidden !important;
        }

        /* 2. 隐藏所有主题的页脚（Footer、版权区、社媒小部件等） */
        footer,
        .site-footer,
        #site-footer,
        #colophon,
        .footer-wrapper,
        .main-footer,
        .footer-container,
        footer.wp-block-template-part,
        .wp-block-template-part footer,
        .woodmart-footer,
        .ast-site-footer,
        .elementor-location-footer {
            display: none !important;
            visibility: hidden !important;
            height: 0 !important;
            margin: 0 !important;
            padding: 0 !important;
            overflow: hidden !important;
        }
        <?php endif; ?>

        <?php if (!$retain_policy): ?>
        /* 3. 隐藏隐私政策说明文本与服务条款文字 */
        .woocommerce-privacy-policy-text,
        .woocommerce-privacy-policy-text *,
        .woocommerce-terms-and-conditions-wrapper,
        .woocommerce-terms-and-conditions-wrapper *,
        .wc-terms-and-conditions,
        .woocommerce-privacy-policy-link,
        p.form-row.terms,
        .form-row.place-order .woocommerce-terms-and-conditions-wrapper {
            display: none !important;
            visibility: hidden !important;
            height: 0 !important;
            margin: 0 !important;
            padding: 0 !important;
            opacity: 0 !important;
            overflow: hidden !important;
        }
        <?php endif; ?>

        <?php if (!$retain_billing): ?>
        /* 4. 隐藏所有地址表单、账户选项、额外备注、登录与优惠券提示（兼容经典结账与区块结账） */
        #customer_details,
        .col2-set,
        .woocommerce-billing-fields,
        .woocommerce-shipping-fields,
        .woocommerce-additional-fields,
        .woocommerce-account-fields,
        .woocommerce-form-coupon-toggle,
        .woocommerce-form-login-toggle,
        .woodmart-checkout-steps,
        .checkout-steps-wrapper,
        .wc-block-checkout__billing-fields,
        .wc-block-checkout__shipping-fields,
        .wc-block-checkout__contact-fields,
        .wc-block-checkout__order-notes,
        .wc-block-checkout__create-account,
        .wp-block-woocommerce-checkout-contact-information-block,
        .wp-block-woocommerce-checkout-shipping-address-block,
        .wp-block-woocommerce-checkout-billing-address-block,
        .wp-block-woocommerce-checkout-shipping-methods-block,
        .wp-block-woocommerce-checkout-order-note-block {
            display: none !important;
            visibility: hidden !important;
            height: 0 !important;
            margin: 0 !important;
            padding: 0 !important;
            overflow: hidden !important;
        }
        <?php else: ?>
        /* 保留账单地址：仅隐藏配送地址、额外备注及优惠券折叠按钮 */
        .woocommerce-shipping-fields,
        .woocommerce-additional-fields,
        .woocommerce-account-fields,
        .woocommerce-form-coupon-toggle,
        .woocommerce-form-login-toggle,
        .woodmart-checkout-steps,
        .checkout-steps-wrapper,
        .wc-block-checkout__shipping-fields,
        .wc-block-checkout__order-notes,
        .wp-block-woocommerce-checkout-shipping-address-block,
        .wp-block-woocommerce-checkout-shipping-methods-block {
            display: none !important;
        }
        .col2-set .col-1 {
            float: none !important;
            width: 100% !important;
        }
        .col2-set .col-2 {
            display: none !important;
        }
        #customer_details {
            margin-bottom: 24px !important;
        }
        <?php endif; ?>

        <?php if (!$retain_products): ?>
        /* 5. 隐藏订单商品明细表、标题与冗余表格 */
        #order_review_heading,
        .woocommerce-checkout-review-order-table,
        .woocommerce-table--order-details,
        .checkout-order-review-table,
        form.woocommerce-checkout table.shop_table,
        .wp-block-woocommerce-checkout-order-summary-block .wc-block-components-order-summary,
        .wc-block-components-order-summary {
            display: none !important;
        }
        <?php else: ?>
        .woocommerce-checkout-review-order-table {
            margin-bottom: 20px !important;
            width: 100% !important;
        }
        <?php endif; ?>

        /* 6. 隐藏所有主题的残留悬浮组件（滚动置顶、移动端侧滑菜单、吸顶栏、主题移动端工具条等） */
        .scrollToTop,
        .mobile-nav,
        .wd-toolbar,
        .woodmart-toolbar,
        .wd-side-hidden,
        .woodmart-sticky-toolbar,
        .whb-clone,
        .ast-mobile-header-wrap,
        .elementor-menu-cart__container,
        .storefront-handheld-footer-bar {
            display: none !important;
            visibility: hidden !important;
            opacity: 0 !important;
            pointer-events: none !important;
        }

        /* 7. 纯支付模式全局页面容器居中美化（解决各类主题高度限制与左右挤压） */
        body {
            background-color: #f8fafc !important;
            margin: 0 !important;
            padding: 0 !important;
            min-height: 100vh !important;
            display: flex !important;
            flex-direction: column !important;
            justify-content: <?php echo ($retain_hf || $retain_billing) ? 'flex-start' : 'center'; ?> !important;
            align-items: center !important;
        }

        .wp-block-woocommerce-checkout,
        .wc-block-checkout {
            width: 100% !important;
            max-width: <?php echo $retain_billing ? '1000px' : '520px'; ?> !important;
            margin: 0 auto !important;
        }

        .wc-block-checkout .wc-block-checkout__sidebar {
            width: 100% !important;
            flex: 1 1 100% !important;
        }

        .website-wrapper,
        .wd-page-wrapper,
        .wp-site-blocks,
        .site-content,
        .main-page-wrapper,
        #main,
        .content-area,
        .content-layout-wrapper,
        main {
            display: flex !important;
            flex-direction: column !important;
            justify-content: center !important;
            align-items: center !important;
            width: 100% !important;
            max-width: 100% !important;
            margin: 0 auto !important;
            padding: 24px 16px !important;
            box-sizing: border-box !important;
            background: transparent !important;
            border: none !important;
        }

        .entry-content,
        .woocommerce {
            width: 100% !important;
            max-width: <?php echo $retain_billing ? '1000px' : '520px'; ?> !important;
            margin: 0 auto !important;
            padding: 0 !important;
            float: none !important;
            box-sizing: border-box !important;
        }

        /* 根除各主题表单自带的双列 Flex / Float 样式限制，解决卡片被压缩变窄问题 */
        form.woocommerce-checkout {
            display: flex !important;
            flex-direction: <?php echo $retain_billing ? 'row' : 'column'; ?> !important;
            flex-wrap: wrap !important;
            gap: 24px !important;
            width: 100% !important;
            max-width: <?php echo $retain_billing ? '1000px' : '520px'; ?> !important;
            margin: 0 auto !important;
            float: none !important;
            box-sizing: border-box !important;
        }

        form.woocommerce-checkout .checkout-order-review,
        form.woocommerce-checkout .woocommerce-checkout-review-order {
            width: 100% !important;
            max-width: 100% !important;
            flex: 1 1 100% !important;
            float: none !important;
            padding: 0 !important;
            margin: 0 !important;
            box-sizing: border-box !important;
        }

        <?php if ($retain_billing): ?>
        form.woocommerce-checkout #customer_details {
            flex: 1 1 480px !important;
            max-width: 100% !important;
        }
        form.woocommerce-checkout .checkout-order-review {
            flex: 1 1 420px !important;
            max-width: 100% !important;
        }
        <?php endif; ?>

        /* 订单审核与支付卡片精雕美化 */
        #order_review {
            width: 100% !important;
            max-width: 100% !important;
            float: none !important;
            border: 1px solid #e2e8f0 !important;
            border-radius: 16px !important;
            padding: 30px !important;
            background: #ffffff !important;
            box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.06), 0 8px 10px -6px rgba(15, 23, 42, 0.04) !important;
            box-sizing: border-box !important;
        }

        #payment {
            background: transparent !important;
            border: none !important;
            padding: 0 !important;
            margin: 0 !important;
        }

        #payment ul.payment_methods {
            border: none !important;
            padding: 0 !important;
            margin: 0 0 18px 0 !important;
        }

        #payment ul.payment_methods li {
            padding: 14px 16px !important;
            margin-bottom: 12px !important;
            border: 1.5px solid #e2e8f0 !important;
            border-radius: 12px !important;
            background: #ffffff !important;
            list-style: none !important;
            transition: all 0.2s ease !important;
            display: flex !important;
            flex-wrap: wrap !important;
            align-items: center !important;
            gap: 8px !important;
        }

        #payment ul.payment_methods li input[type="radio"] {
            margin: 0 6px 0 0 !important;
            transform: scale(1.1) !important;
            cursor: pointer !important;
        }

        #payment ul.payment_methods li label {
            font-size: 15px !important;
            font-weight: 600 !important;
            color: #1e293b !important;
            cursor: pointer !important;
            display: inline-flex !important;
            align-items: center !important;
            gap: 6px !important;
            margin: 0 !important;
        }

        #payment ul.payment_methods li:has(input:checked),
        #payment ul.payment_methods li.payment_method_handypaygateway,
        #payment ul.payment_methods li.is-selected {
            border-color: #2563eb !important;
            background: #f8faff !important;
            box-shadow: 0 0 0 1px #2563eb !important;
        }

        #payment div.payment_box {
            width: 100% !important;
            margin: 10px 0 0 0 !important;
            padding: 12px 14px !important;
            background: #f1f5f9 !important;
            border-radius: 8px !important;
            font-size: 13px !important;
            color: #475569 !important;
            line-height: 1.5 !important;
        }

        #payment div.payment_box::before {
            display: none !important;
        }

        /* 提交订单按钮全宽与交互质感 */
        #place_order {
            width: 100% !important;
            min-height: 50px !important;
            font-size: 16px !important;
            font-weight: 600 !important;
            letter-spacing: 0.3px !important;
            border-radius: 12px !important;
            margin-top: 10px !important;
            padding: 12px 20px !important;
            cursor: pointer !important;
            transition: all 0.2s ease !important;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.2) !important;
        }

        /* 顶部支付金额卡片（极具质感与跨端统一） */
        .wplpg-payment-amount-banner {
            background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%) !important;
            border: 1px solid #e2e8f0 !important;
            border-radius: 12px !important;
            padding: 18px 22px !important;
            margin-bottom: 24px !important;
            display: flex !important;
            justify-content: space-between !important;
            align-items: center !important;
            box-sizing: border-box !important;
        }

        .wplpg-payment-amount-banner .wplpg-banner-label {
            font-size: 15px !important;
            color: #64748b !important;
            font-weight: 600 !important;
            text-transform: uppercase !important;
            letter-spacing: 0.5px !important;
        }

        .wplpg-payment-amount-banner .wplpg-banner-amount {
            font-size: 26px !important;
            color: #0f172a !important;
            font-weight: 800 !important;
            line-height: 1 !important;
        }

        @media (max-width: 600px) {
            body {
                padding: 12px 8px !important;
            }
            .website-wrapper,
            .wd-page-wrapper,
            .wp-site-blocks,
            .site-content,
            #main {
                padding: 8px 4px !important;
            }
            #order_review {
                padding: 20px 16px !important;
                border-radius: 14px !important;
            }
            .wplpg-payment-amount-banner {
                padding: 14px 16px !important;
                margin-bottom: 18px !important;
            }
            .wplpg-payment-amount-banner .wplpg-banner-amount {
                font-size: 22px !important;
            }
            #payment ul.payment_methods li {
                padding: 12px 14px !important;
            }
        }
    </style>
    <script>
        (function() {
            function enforcePureCheckout() {
                var selectors = [];
                <?php if (!$retain_hf): ?>
                selectors.push('header', 'footer', '.site-header', '.site-footer', 'header.wp-block-template-part', 'footer.wp-block-template-part');
                <?php endif; ?>
                <?php if (!$retain_policy): ?>
                selectors.push('.woocommerce-privacy-policy-text', '.woocommerce-terms-and-conditions-wrapper');
                <?php endif; ?>
                <?php if (!$retain_billing): ?>
                selectors.push('#customer_details', '.woocommerce-billing-fields');
                <?php endif; ?>
                <?php if (!$retain_products): ?>
                selectors.push('.woocommerce-checkout-review-order-table', '#order_review_heading');
                <?php endif; ?>

                for (var i = 0; i < selectors.length; i++) {
                    var elements = document.querySelectorAll(selectors[i]);
                    for (var j = 0; j < elements.length; j++) {
                        elements[j].style.setProperty('display', 'none', 'important');
                    }
                }
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', enforcePureCheckout);
            } else {
                enforcePureCheckout();
            }
            // 兜底 AJAX 刷新结账区域与动态节点更新（MutationObserver + rAF 替代轮询）
            if (window.jQuery) {
                jQuery(document).ready(function($) {
                    $(document.body).on('updated_checkout', enforcePureCheckout);
                });
            }
            if (typeof MutationObserver === 'function' && document.body) {
                var rafPending = false;
                var observer = new MutationObserver(function() {
                    if (rafPending) {
                        return;
                    }
                    rafPending = true;
                    window.requestAnimationFrame(function() {
                        rafPending = false;
                        enforcePureCheckout();
                    });
                });
                observer.observe(document.body, { childList: true, subtree: true });
            }
        })();
    </script>
    <?php
}

add_action('wp_head', 'wplpg_render_pure_checkout_assets', 99999);
add_action('wp_footer', 'wplpg_render_pure_checkout_assets', 99999);
add_action('woocommerce_before_checkout_form', 'wplpg_render_pure_checkout_assets', 1);

/**
 * 在支付网关模块上方输出使用站点语言的“总额”卡片
 */
add_action('woocommerce_review_order_before_payment', function () {
    if (!wplpg_is_pure_checkout()) {
        return;
    }
    $total_html = (function_exists('WC') && WC()->cart) ? WC()->cart->get_total() : '';
    ?>
    <div class="wplpg-payment-amount-banner">
        <span class="wplpg-banner-label"><?php echo esc_html__('Total', 'woocommerce'); ?></span>
        <span class="wplpg-banner-amount"><?php echo wp_kses_post($total_html); ?></span>
    </div>
    <?php
}, 10);

/**
 * 【跳过订单验证核心逻辑】
 * 1. 结账表单字段非必填化
 */
function wplpg_make_checkout_fields_optional($fields)
{
    if (!wplpg_is_skip_validation()) {
        return $fields;
    }

    if (is_array($fields)) {
        foreach ($fields as $key => $field) {
            if (is_array($field)) {
                $fields[$key]['required'] = false;
            }
        }
    }

    return $fields;
}
add_filter('woocommerce_billing_fields', 'wplpg_make_checkout_fields_optional', 9999);
add_filter('woocommerce_shipping_fields', 'wplpg_make_checkout_fields_optional', 9999);

add_filter('woocommerce_checkout_fields', function ($fields) {
    if (!wplpg_is_skip_validation() || !is_array($fields)) {
        return $fields;
    }

    foreach (['billing', 'shipping', 'account', 'order'] as $section) {
        if (isset($fields[$section]) && is_array($fields[$section])) {
            foreach ($fields[$section] as $key => $field) {
                $fields[$section][$key]['required'] = false;
            }
        }
    }

    return $fields;
}, 9999);

/**
 * 2. 结账时严格校验付款链接时效，并可控放行非核心字段（严格禁止过期付款）
 */
add_action('woocommerce_after_checkout_validation', function ($data, $errors) {
    if (!is_wp_error($errors)) {
        return;
    }

    // 严密检查：购物车中的短链接是否已过期
    if (function_exists('WC') && WC()->cart) {
        foreach (WC()->cart->get_cart() as $cart_item) {
            if (!empty($cart_item['wplpg_payment_link']) && !empty($cart_item['wplpg_token'])) {
                $token = sanitize_key($cart_item['wplpg_token']);
                $link_data = wplpg_get_link_data($token);
                $is_expired = false;

                if (!is_array($link_data)) {
                    $is_expired = true;
                } else {
                    $expire_at = absint($link_data['expire_at'] ?? 0);
                    if ($expire_at > 0 && time() > $expire_at) {
                        $is_expired = true;
                        delete_transient('wplpg_short_' . $token);
                        delete_option('wplpg_link_' . $token);
                    }
                }

                if ($is_expired) {
                    $errors->add(
                        'wplpg_link_expired',
                        __('该付款链接已超过有效时间，已被系统自动关闭，无法提交付款。请联系客服重新获取有效链接。', 'woocommerce')
                    );
                    break;
                }
            }
        }
    }

    if (!wplpg_is_skip_validation()) {
        return;
    }

    $error_codes = $errors->get_error_codes();
    foreach ($error_codes as $code) {
        // 过滤掉所有地址、姓名、邮编、电话、国家、条款及隐私等报错，但【坚决保留】支付方式与过期阻断报错
        if ($code !== 'payment_method_required' && $code !== 'wplpg_link_expired') {
            $errors->remove($code);
        }
    }
}, 9999, 2);

/**
 * 3. 避免因无运费配置导致无法结账（标记为免配送）
 */
add_filter('woocommerce_cart_needs_shipping', function ($needs_shipping) {
    if (wplpg_is_skip_validation()) {
        return false;
    }
    return $needs_shipping;
}, 9999);

add_filter('woocommerce_cart_needs_shipping_address', function ($needs_shipping_address) {
    if (wplpg_is_skip_validation()) {
        return false;
    }
    return $needs_shipping_address;
}, 9999);

/**
 * 4. 允许访客免登录极速结算
 */
add_filter('woocommerce_checkout_must_be_logged_in', function ($must_be_logged_in) {
    if (wplpg_is_skip_validation()) {
        return false;
    }
    return $must_be_logged_in;
}, 9999);

/**
 * 提取客户端真实访问 IP（兼容 Cloudflare 与反向代理）
 */
function wplpg_get_client_ip()
{
    $headers = [
        'HTTP_CF_CONNECTING_IP',
        'HTTP_TRUE_CLIENT_IP',
        'HTTP_X_REAL_IP',
        'HTTP_X_FORWARDED_FOR',
        'REMOTE_ADDR'
    ];

    foreach ($headers as $header) {
        if (!empty($_SERVER[$header])) {
            $ip_list = explode(',', sanitize_text_field((string) wp_unslash($_SERVER[$header])));
            $ip = trim($ip_list[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }

    if (class_exists('WC_Geolocation')) {
        return (string) WC_Geolocation::get_ip_address();
    }

    return '';
}

/**
 * 智能探测买家地理位置（IP 归属国与地区）
 *
 * @return array<string, string>
 */
function wplpg_detect_customer_geo(): array
{
    // 1. Cloudflare 边缘节点国家代码
    if (!empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
        $cf_country = strtoupper(sanitize_text_field((string) wp_unslash($_SERVER['HTTP_CF_IPCOUNTRY'])));
        if (strlen($cf_country) === 2 && $cf_country !== 'XX' && $cf_country !== 'T1') {
            return ['country' => $cf_country, 'state' => '', 'city' => '', 'postcode' => ''];
        }
    }

    // 2. WooCommerce 原生 MaxMind GeoIP
    if (class_exists('WC_Geolocation')) {
        $ip = wplpg_get_client_ip();
        $geo = WC_Geolocation::geolocate_ip($ip, true, false);
        if (!empty($geo['country'])) {
            return [
                'country'  => strtoupper((string) $geo['country']),
                'state'    => !empty($geo['state']) ? (string) $geo['state'] : '',
                'city'     => !empty($geo['city']) ? (string) $geo['city'] : '',
                'postcode' => !empty($geo['postcode']) ? (string) $geo['postcode'] : '',
            ];
        }
    }

    // 3. 店铺基础国家兜底
    if (function_exists('WC') && WC() && WC()->countries instanceof WC_Countries) {
        $base_country = (string) WC()->countries->get_base_country();
        if ($base_country !== '') {
            return [
                'country'  => strtoupper($base_country),
                'state'    => (string) (WC()->countries->get_base_state() ?: ''),
                'city'     => (string) (WC()->countries->get_base_city() ?: ''),
                'postcode' => (string) (WC()->countries->get_base_postcode() ?: ''),
            ];
        }
    }

    return ['country' => 'US', 'state' => 'NY', 'city' => 'New York', 'postcode' => '10001'];
}

/**
 * 获取合规防风控真实格式地址模板（通过 AVS 与反欺诈校验）
 */
function wplpg_get_smart_billing_defaults($country = 'US')
{
    $country = strtoupper(trim($country));

    $presets = [
        'US' => [
            'first_name' => 'James',
            'last_name'  => 'Wilson',
            'address_1'  => '150 W 30th St',
            'city'       => 'New York',
            'state'      => 'NY',
            'postcode'   => '10001',
            'phone'      => '+1 212-555-0199',
        ],
        'GB' => [
            'first_name' => 'Oliver',
            'last_name'  => 'Smith',
            'address_1'  => '25 High Street',
            'city'       => 'London',
            'state'      => '',
            'postcode'   => 'EC1A 1BB',
            'phone'      => '+44 20 7946 0912',
        ],
        'CA' => [
            'first_name' => 'Liam',
            'last_name'  => 'Tremblay',
            'address_1'  => '200 Bay Street',
            'city'       => 'Toronto',
            'state'      => 'ON',
            'postcode'   => 'M5H 2N2',
            'phone'      => '+1 416-555-0143',
        ],
        'AU' => [
            'first_name' => 'Jack',
            'last_name'  => 'Taylor',
            'address_1'  => '100 George St',
            'city'       => 'Sydney',
            'state'      => 'NSW',
            'postcode'   => '2000',
            'phone'      => '+61 2 9250 5000',
        ],
        'DE' => [
            'first_name' => 'Maximilian',
            'last_name'  => 'Mueller',
            'address_1'  => 'Friedrichstrasse 45',
            'city'       => 'Berlin',
            'state'      => '',
            'postcode'   => '10115',
            'phone'      => '+49 30 1234567',
        ],
        'FR' => [
            'first_name' => 'Lucas',
            'last_name'  => 'Martin',
            'address_1'  => '10 Rue de Rivoli',
            'city'       => 'Paris',
            'state'      => '',
            'postcode'   => '75001',
            'phone'      => '+33 1 42 68 55 00',
        ],
        'SG' => [
            'first_name' => 'Lucas',
            'last_name'  => 'Tan',
            'address_1'  => '10 Collyer Quay',
            'city'       => 'Singapore',
            'state'      => '',
            'postcode'   => '049315',
            'phone'      => '+65 6737 4411',
        ],
    ];

    if (isset($presets[$country])) {
        return $presets[$country];
    }

    $names = [
        ['Alex', 'Miller'],
        ['David', 'Wilson'],
        ['Sarah', 'Johnson'],
        ['Michael', 'Brown'],
        ['Emma', 'Davis'],
        ['Daniel', 'White'],
    ];
    $chosen_name = $names[array_rand($names)];

    return [
        'first_name' => $chosen_name[0],
        'last_name'  => $chosen_name[1],
        'address_1'  => '100 Central Avenue',
        'city'       => 'Central City',
        'state'      => '',
        'postcode'   => '10001',
        'phone'      => '+1 212-555-0199',
    ];
}

/**
 * 动态生成合法站点域名邮箱（杜绝未解析的假域名触发风控）
 */
function wplpg_generate_smart_email(): string
{
    $host = '';
    if (function_exists('home_url')) {
        $parsed = wp_parse_url(home_url(), PHP_URL_HOST);
        $host = is_string($parsed) ? $parsed : '';
    }
    if ($host === '' && !empty($_SERVER['HTTP_HOST'])) {
        $host = (string) wp_unslash($_SERVER['HTTP_HOST']);
    }
    if ($host === '' && !empty($_SERVER['SERVER_NAME'])) {
        $host = (string) wp_unslash($_SERVER['SERVER_NAME']);
    }

    $host = (string) preg_replace('/^www\./i', '', trim(sanitize_text_field($host)));

    if ($host === '' || strpos($host, '.') === false) {
        $host = 'order-service.shop';
    }

    $prefix = 'client_' . wp_rand(10000, 99999);
    return $prefix . '@' . $host;
}

/**
 * 5. 创建订单时时效终极校验与智能合规兜底（严格防范超期付款）
 */
add_action('woocommerce_checkout_create_order', function ($order, $data) {
    if (!is_a($order, 'WC_Order')) {
        return;
    }

    // 终极拦截：若购物车或会话中的短链接已过期，坚决禁止生成订单
    if (function_exists('WC') && WC()->cart) {
        foreach (WC()->cart->get_cart() as $cart_item) {
            if (!empty($cart_item['wplpg_payment_link']) && !empty($cart_item['wplpg_token'])) {
                $token = sanitize_key((string) $cart_item['wplpg_token']);
                $link_data = wplpg_get_link_data($token);
                if (!is_array($link_data) || (absint($link_data['expire_at'] ?? 0) > 0 && time() > absint($link_data['expire_at']))) {
                    throw new Exception(__('该付款链接已超过有效时间，已被系统自动关闭，禁止创建订单。', 'woocommerce'));
                }
            }
        }
    }

    // 写入自定义结账货币到订单持久化存储（确保支付网关扣款与回调验签完全一致）
    $active_currency = wplpg_get_active_currency();
    if ($active_currency !== '') {
        $order->set_currency($active_currency);
        $order->update_meta_data('_wplpg_custom_currency', $active_currency);
    }

    if (!wplpg_is_skip_validation()) {
        return;
    }

    $geo = wplpg_detect_customer_geo();
    $country = !empty($geo['country']) ? $geo['country'] : 'US';
    $smart_defaults = wplpg_get_smart_billing_defaults($country);

    // 账单国家
    if (!$order->get_billing_country()) {
        $order->set_billing_country($country);
    }

    // 账单姓名
    if (!$order->get_billing_first_name()) {
        $order->set_billing_first_name($smart_defaults['first_name']);
    }
    if (!$order->get_billing_last_name()) {
        $order->set_billing_last_name($smart_defaults['last_name']);
    }

    // 账单邮箱（采用站点主域名合法后缀）
    if (!$order->get_billing_email()) {
        $order->set_billing_email(wplpg_generate_smart_email());
    }

    // 真实格式地址、城市、省份与邮编（通过 AVS 验证）
    if (!$order->get_billing_address_1()) {
        $order->set_billing_address_1($smart_defaults['address_1']);
    }
    if (!$order->get_billing_city()) {
        $city = !empty($geo['city']) ? $geo['city'] : $smart_defaults['city'];
        $order->set_billing_city($city);
    }
    if (!$order->get_billing_state() && !empty($smart_defaults['state'])) {
        $state = !empty($geo['state']) ? $geo['state'] : $smart_defaults['state'];
        $order->set_billing_state($state);
    }
    if (!$order->get_billing_postcode()) {
        $postcode = !empty($geo['postcode']) ? $geo['postcode'] : $smart_defaults['postcode'];
        $order->set_billing_postcode($postcode);
    }
    if (!$order->get_billing_phone()) {
        $order->set_billing_phone($smart_defaults['phone']);
    }

    // 注入买家真实访问 IP 与 User Agent，供支付网关做正常校验
    $client_ip = wplpg_get_client_ip();
    if ($client_ip && method_exists($order, 'set_customer_ip_address')) {
        $order->set_customer_ip_address($client_ip);
    }
    if (function_exists('wc_get_user_agent') && method_exists($order, 'set_customer_user_agent')) {
        $order->set_customer_user_agent(wc_get_user_agent());
    }
}, 10, 2);

/**
 * 获取随机可购买变体。
 */
function wplpg_get_random_variation_for_product($product_id)
{
    $product = wc_get_product($product_id);

    if (!$product || !$product->is_type('variable')) {
        return null;
    }

    $variation_ids = $product->get_children();
    if (empty($variation_ids)) {
        return null;
    }

    shuffle($variation_ids);

    foreach ($variation_ids as $variation_id) {
        $variation = wc_get_product($variation_id);

        if (
            !$variation ||
            !$variation->is_purchasable() ||
            !$variation->is_in_stock() ||
            (int) $variation->get_parent_id() !== (int) $product_id
        ) {
            continue;
        }

        $resolved = wplpg_resolve_variation_and_attributes($product_id, $variation_id);

        return [
            'product_id'      => absint($product_id),
            'variation_id'    => absint($variation_id),
            'attributes'      => $resolved['attributes'],
            'variation_label' => wp_strip_all_tags(
                wc_get_formatted_variation($variation, true)
            ),
        ];
    }

    // 兜底：若所有变体库存均为0，选取第一个变体并补齐属性
    $fallback_id = $variation_ids[0];
    $variation = wc_get_product($fallback_id);
    if ($variation && (int) $variation->get_parent_id() === (int) $product_id) {
        $resolved = wplpg_resolve_variation_and_attributes($product_id, $fallback_id);
        return [
            'product_id'      => absint($product_id),
            'variation_id'    => absint($fallback_id),
            'attributes'      => $resolved['attributes'],
            'variation_label' => wp_strip_all_tags(
                wc_get_formatted_variation($variation, true)
            ),
        ];
    }

    return null;
}

/**
 * AJAX：获取随机变体。
 */
function wplpg_ajax_get_variation()
{
    check_ajax_referer('wplpg_create_short_link', 'nonce');

    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error('没有权限。');
    }

    $product_id = absint($_POST['product_id'] ?? 0);
    $product = wc_get_product($product_id);

    if (!$product || !$product->is_purchasable()) {
        wp_send_json_error('商品不存在或不可购买。');
    }

    if (!$product->is_type('variable')) {
        wp_send_json_success([
            'product_id'      => $product_id,
            'variation_id'    => 0,
            'attributes'      => [],
            'variation_label' => '',
        ]);
    }

    $variation = wplpg_get_random_variation_for_product($product_id);

    if (!$variation) {
        wp_send_json_error('未找到可购买的商品变体。');
    }

    wp_send_json_success($variation);
}
add_action('wp_ajax_wplpg_get_variation', 'wplpg_ajax_get_variation');

/**
 * AJAX：生成短链接。
 */
function wplpg_ajax_create_short_link(): void
{
    check_ajax_referer('wplpg_create_short_link', 'nonce');

    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error('没有权限。');
    }

    $product_id = absint($_POST['product_id'] ?? 0);
    $raw_currency = isset($_POST['currency']) ? (string) wp_unslash($_POST['currency']) : '';
    $currency = wplpg_normalize_currency($raw_currency);
    if (trim($raw_currency) !== '' && $currency === '') {
        wp_send_json_error('所选结账货币代码无效。');
    }

    $amount = isset($_POST['amount'])
        ? (float) wc_format_decimal((string) wp_unslash($_POST['amount']), wplpg_get_currency_decimals($currency))
        : 0.0;
    $variation_id = absint($_POST['variation_id'] ?? 0);
    $expire_seconds = isset($_POST['expire_seconds']) ? (int) $_POST['expire_seconds'] : 86400;
    $skip_validation = isset($_POST['skip_validation']) ? (int) $_POST['skip_validation'] : 1;
    $hide_details = isset($_POST['hide_details']) ? (int) $_POST['hide_details'] : 1;

    $retain_products      = !empty($_POST['retain_products']) ? 1 : 0;
    $retain_billing       = !empty($_POST['retain_billing']) ? 1 : 0;
    $retain_header_footer = !empty($_POST['retain_header_footer']) ? 1 : 0;
    $retain_policy        = !empty($_POST['retain_policy']) ? 1 : 0;

    if ($hide_details && !$retain_billing) {
        $skip_validation = 1;
    }

    if (
        !$product_id ||
        !is_finite($amount) ||
        $amount <= 0
    ) {
        wp_send_json_error('产品 ID 或付款金额无效。');
    }

    $product = wc_get_product($product_id);

    if (!$product || !$product->is_purchasable()) {
        wp_send_json_error('商品不存在或不可购买。');
    }

    $attributes = [];

    if ($product->is_type('variable')) {
        $passed_attributes = isset($_POST['attributes']) ? json_decode((string) wp_unslash($_POST['attributes']), true) : [];
        $resolved = wplpg_resolve_variation_and_attributes($product_id, $variation_id, is_array($passed_attributes) ? $passed_attributes : []);
        $variation_id = $resolved['variation_id'];
        $attributes   = $resolved['attributes'];

        if (!$variation_id) {
            wp_send_json_error('未找到有效的商品变体。');
        }
    } else {
        $variation_id = 0;
        $attributes = [];
    }

    $link = wplpg_create_short_link(
        $product_id,
        $amount,
        $variation_id,
        $attributes,
        $expire_seconds,
        $skip_validation,
        $hide_details,
        $retain_products,
        $retain_billing,
        $retain_header_footer,
        $retain_policy,
        $currency
    );

    $expire_text = $expire_seconds > 0
        ? wp_date('Y-m-d H:i:s', time() + $expire_seconds) . '（' . wplpg_format_duration($expire_seconds) . '内有效，超时严格禁止付款）'
        : '永久有效';

    $store_currency = function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'USD';
    $currency_label = $currency !== ''
        ? $currency
        : ('跟随店铺默认 (' . $store_currency . ')');
    $formatted_amount = wc_format_decimal((string) $amount, wplpg_get_currency_decimals($currency));

    wp_send_json_success([
        'link'                 => $link,
        'product_name'         => wp_strip_all_tags($product->get_name()),
        'formatted_amount'     => $formatted_amount,
        'expire_text'          => $expire_text,
        'expire_secs'          => $expire_seconds,
        'currency'             => $currency,
        'currency_label'       => $currency_label,
        'skip_validation'      => $skip_validation,
        'hide_details'         => $hide_details,
        'retain_products'      => $retain_products,
        'retain_billing'       => $retain_billing,
        'retain_header_footer' => $retain_header_footer,
        'retain_policy'        => $retain_policy,
    ]);
}
add_action('wp_ajax_wplpg_create_short_link', 'wplpg_ajax_create_short_link');

/**
 * 保留旧版参数链接功能。
 */
add_action('wp_loaded', function (): void {
    if (!isset($_GET['add-to-cart'])) {
        return;
    }

    if (wplpg_is_payment_link_request()) {
        $currency = isset($_GET['currency'])
            ? wplpg_normalize_currency((string) wp_unslash($_GET['currency']))
            : '';

        wplpg_set_session(
            'custom_payment_amount',
            (float) wc_format_decimal((string) wp_unslash($_GET['amount']), wplpg_get_currency_decimals($currency))
        );

        wplpg_set_session(
            'custom_payment_product',
            absint($_GET['add-to-cart'])
        );

        wplpg_set_session('wplpg_payment_link', true);
        wplpg_set_session('wplpg_currency', $currency);
    } else {
        wplpg_unset_session('custom_payment_amount');
        wplpg_unset_session('custom_payment_product');
        wplpg_unset_session('wplpg_payment_link');
        wplpg_unset_session('wplpg_currency');
    }
});

/**
 * 保存旧版链接自定义金额。
 */
add_filter(
    'woocommerce_add_cart_item_data',
    function ($cart_item_data, $product_id) {
        if (!wplpg_is_payment_link_request()) {
            return $cart_item_data;
        }

        $requested_product_id = absint($_GET['add-to-cart']);
        $currency = isset($_GET['currency'])
            ? wplpg_normalize_currency((string) wp_unslash($_GET['currency']))
            : '';
        $amount = (float) wc_format_decimal((string) wp_unslash($_GET['amount']), wplpg_get_currency_decimals($currency));
        $product = wc_get_product($requested_product_id);

        if (
            !$product ||
            !$product->is_purchasable() ||
            $requested_product_id !== (int) $product_id ||
            !is_finite($amount) ||
            $amount <= 0
        ) {
            return $cart_item_data;
        }

        $cart_item_data['custom_payment_amount'] = $amount;
        $cart_item_data['custom_payment_product'] = $requested_product_id;
        $cart_item_data['wplpg_payment_link'] = true;
        $cart_item_data['wplpg_currency'] = $currency;

        return $cart_item_data;
    },
    10,
    2
);

/**
 * 从 Session 恢复购物车数据。
 */
add_filter(
    'woocommerce_get_cart_item_from_session',
    function ($cart_item, $values) {
        foreach (
            [
                'custom_payment_amount',
                'custom_payment_product',
                'wplpg_payment_link',
                'wplpg_token',
                'wplpg_currency',
                'wplpg_skip_validation',
                'wplpg_hide_details',
                'wplpg_retain_products',
                'wplpg_retain_billing',
                'wplpg_retain_header_footer',
                'wplpg_retain_policy',
            ] as $key
        ) {
            if (isset($values[$key])) {
                $cart_item[$key] = $values[$key];
            }
        }

        if (
            !empty($cart_item['wplpg_payment_link']) &&
            isset($cart_item['custom_payment_amount']) &&
            !empty($cart_item['data']) &&
            is_callable([$cart_item['data'], 'set_price'])
        ) {
            $amount = (float) $cart_item['custom_payment_amount'];
            $cart_item['data']->set_price($amount);
            if (is_callable([$cart_item['data'], 'update_meta_data'])) {
                $cart_item['data']->update_meta_data('_wplpg_locked_price', (string) $amount);
            }
        }

        return $cart_item;
    },
    99999,
    2
);

/**
 * 应用自定义价格并锁定内存商品单价（防止多币种插件二次汇率换算）。
 */
function wplpg_apply_custom_price(array $cart_item): array
{
    if (
        empty($cart_item['wplpg_payment_link']) ||
        empty($cart_item['data']) ||
        !isset($cart_item['custom_payment_amount'])
    ) {
        return $cart_item;
    }

    $amount = (float) $cart_item['custom_payment_amount'];

    if (
        $amount > 0 &&
        is_callable([$cart_item['data'], 'set_price'])
    ) {
        $cart_item['data']->set_price($amount);
        if (is_callable([$cart_item['data'], 'update_meta_data'])) {
            $cart_item['data']->update_meta_data('_wplpg_locked_price', (string) $amount);
        }
    }

    return $cart_item;
}

add_filter('woocommerce_add_cart_item', 'wplpg_apply_custom_price', 99999);
add_filter('woocommerce_cart_item_from_session', 'wplpg_apply_custom_price', 99999);

/**
 * 锁定付款链接购物车商品的内存价格，避免被 WOOCS/CURCY/WPML 等插件按汇率重复乘除。
 *
 * @param mixed      $price
 * @param WC_Product $product
 * @return mixed
 */
function wplpg_lock_custom_product_price($price, $product)
{
    if (is_object($product) && is_callable([$product, 'get_meta'])) {
        $locked = $product->get_meta('_wplpg_locked_price', true);
        if ($locked !== '' && is_numeric($locked) && (float) $locked > 0) {
            return (float) $locked;
        }
    }

    return $price;
}
add_filter('woocommerce_product_get_price', 'wplpg_lock_custom_product_price', PHP_INT_MAX, 2);
add_filter('woocommerce_product_variation_get_price', 'wplpg_lock_custom_product_price', PHP_INT_MAX, 2);

/**
 * 在安全的前台结账上下文中动态切换 WooCommerce 当前结账货币与小数位数。
 */
function wplpg_filter_checkout_currency(string $currency): string
{
    static $in_filter = false;
    if ($in_filter) {
        return $currency;
    }

    if (!wplpg_is_checkout_currency_context()) {
        return $currency;
    }

    $in_filter = true;
    try {
        $active_currency = wplpg_get_active_currency();
        return $active_currency !== '' ? $active_currency : $currency;
    } finally {
        $in_filter = false;
    }
}
add_filter('woocommerce_currency', 'wplpg_filter_checkout_currency', PHP_INT_MAX);

/**
 * 适配自定义货币的小数位数（支持 JPY/KRW 等零小数货币与 2/3 位小数货币）。
 *
 * @param int|string $decimals
 * @return int
 */
function wplpg_filter_price_decimals($decimals): int
{
    static $in_filter = false;
    if ($in_filter) {
        return absint($decimals);
    }

    if (!wplpg_is_checkout_currency_context()) {
        return absint($decimals);
    }

    $in_filter = true;
    try {
        $active_currency = wplpg_get_active_currency();
        if ($active_currency !== '') {
            return wplpg_get_currency_decimals($active_currency);
        }
        return absint($decimals);
    } finally {
        $in_filter = false;
    }
}
add_filter('wc_get_price_decimals', 'wplpg_filter_price_decimals', PHP_INT_MAX);

add_action('woocommerce_before_calculate_totals', function ($cart): void {
    if (is_admin() && !defined('DOING_AJAX')) {
        return;
    }

    $has_expired = false;
    foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
        if (!empty($cart_item['wplpg_payment_link']) && !empty($cart_item['wplpg_token'])) {
            $token = sanitize_key((string) $cart_item['wplpg_token']);
            $link_data = wplpg_get_link_data($token);
            if (!is_array($link_data) || (absint($link_data['expire_at'] ?? 0) > 0 && time() > absint($link_data['expire_at']))) {
                $has_expired = true;
                $cart->remove_cart_item($cart_item_key);
            }
        }
    }

    if ($has_expired) {
        $cart->empty_cart();
        wplpg_clear_session_state();
        if (function_exists('wc_add_notice')) {
            wc_add_notice(__('该付款链接已超过设定的有效时间，已严格失效并关闭，禁止支付。', 'woocommerce'), 'error');
        }
        return;
    }

    foreach ($cart->get_cart() as $cart_item) {
        wplpg_apply_custom_price($cart_item);
    }
}, PHP_INT_MAX);

/**
 * 正常购物加购非付款链接商品时，清理遗留的付款链接会话状态（若购物车中无付款链接商品）。
 */
add_action('woocommerce_add_to_cart', function ($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data): void {
    if (!empty($cart_item_data['wplpg_payment_link'])) {
        return;
    }

    if (!function_exists('WC') || !WC() || !WC()->cart) {
        return;
    }

    foreach (WC()->cart->get_cart() as $item) {
        if (!empty($item['wplpg_payment_link'])) {
            return;
        }
    }

    wplpg_clear_session_state();
}, 20, 6);

/**
 * 旧版付款链接清空原购物车。
 */
add_filter(
    'woocommerce_add_to_cart_validation',
    function ($passed, $product_id) {
        if (
            !wplpg_is_payment_link_request() ||
            !function_exists('WC') ||
            !WC()->cart
        ) {
            return $passed;
        }

        if (absint($_GET['add-to-cart']) !== (int) $product_id) {
            return $passed;
        }

        WC()->cart->empty_cart();

        return $passed;
    },
    10,
    2
);

add_action('woocommerce_cart_emptied', function (): void {
    wplpg_clear_session_state();
});

/**
 * 后台菜单。
 */
add_action('admin_menu', function (): void {
    add_menu_page(
        '生成付款链接',
        '生成付款链接',
        'manage_woocommerce',
        'generate-payment-link',
        'generate_payment_link_page',
        'dashicons-cart',
        56
    );
});

/**
 * 后台页面。
 */
function generate_payment_link_page(): void
{
    if (
        isset($_POST['wplpg_save_checkout_slug']) &&
        check_admin_referer('wplpg_save_checkout_slug')
    ) {
        $checkout_page_id = wc_get_page_id('checkout');
        $new_slug = sanitize_title(
            (string) wp_unslash($_POST['wplpg_checkout_slug'] ?? '')
        );


        if (
            $checkout_page_id > 0 &&
            $new_slug !== '' &&
            current_user_can('edit_post', $checkout_page_id)
        ) {
            $updated = wp_update_post(
                [
                    'ID'        => $checkout_page_id,
                    'post_name' => $new_slug,
                ],
                true
            );

            if (!is_wp_error($updated)) {
                flush_rewrite_rules(false);

                echo '<div class="notice notice-success is-dismissible"><p>' .
                    esc_html('Checkout 页面 Slug 已保存。') .
                    '</p></div>';
            } else {
                echo '<div class="notice notice-error is-dismissible"><p>' .
                    esc_html($updated->get_error_message()) .
                    '</p></div>';
            }
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>' .
                esc_html('Slug 无效，或未找到 Checkout 页面。') .
                '</p></div>';
        }
    }

    $checkout_page_id = wc_get_page_id('checkout');
    $checkout_slug = $checkout_page_id > 0
        ? (string) get_post_field('post_name', $checkout_page_id)
        : 'checkout';

    $checkout_url = wc_get_checkout_url();
    $store_currency = function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'USD';
    $all_currencies = wplpg_get_supported_currencies();
    $popular_currency_codes = ['USD', 'EUR', 'GBP', 'AUD', 'CAD', 'JPY', 'HKD', 'SGD', 'CNY', 'TWD'];
    $random_products = get_transient('wplpg_admin_product_pool');
    if (!is_array($random_products)) {
        $random_products = [];
        $products = wc_get_products([
            'status'  => 'publish',
            'limit'   => 100,
            'orderby' => 'date',
            'order'   => 'DESC',
        ]);

        foreach ($products as $product) {
            if ($product->is_purchasable()) {
                $random_products[] = [
                    'id'    => $product->get_id(),
                    'title' => wp_strip_all_tags($product->get_name()),
                ];
            }
        }
        set_transient('wplpg_admin_product_pool', $random_products, 5 * MINUTE_IN_SECONDS);
    }

    $ajax_url = admin_url('admin-ajax.php');
    $nonce = wp_create_nonce('wplpg_create_short_link');
?>

    <div class="wrap wplpg-admin">
        <h1>WooCommerce 一键付款链接生成器</h1>

        <div class="wplpg-grid">
            <section class="wplpg-card">
                <div class="wplpg-card-header">
                    <h2>生成付款链接</h2>
                    <p>输入商品 ID 和付款金额，生成隐藏参数的短链接。</p>
                </div>

                <div class="wplpg-card-body">
                    <form id="wplpg-form">
                        <div class="wplpg-field">
                            <label for="wplpg-product-id">产品 ID</label>
                            <div class="wplpg-input-group">
                                <input
                                    type="number"
                                    id="wplpg-product-id"
                                    min="1"
                                    placeholder="留空随机选择商品">
                                <button
                                    type="button"
                                    id="wplpg-random-product"
                                    class="button">
                                    随机商品
                                </button>
                            </div>
                            <p id="wplpg-product-label" class="wplpg-help"></p>
                        </div>

                        <div class="wplpg-field">
                            <label for="wplpg-amount">付款金额</label>
                            <input
                                type="number"
                                id="wplpg-amount"
                                min="0.01"
                                step="0.01"
                                required>
                        </div>

                        <div class="wplpg-field">
                            <label for="wplpg-currency">结账货币</label>
                            <select id="wplpg-currency">
                                <option value="">跟随店铺默认货币（<?php echo esc_html($store_currency); ?>）</option>
                                <?php if (!empty($all_currencies)): ?>
                                    <optgroup label="常用结账货币">
                                        <?php foreach ($popular_currency_codes as $code): ?>
                                            <?php if (isset($all_currencies[$code])): ?>
                                                <option value="<?php echo esc_attr($code); ?>">
                                                    <?php echo esc_html($code . ' - ' . wp_strip_all_tags((string) $all_currencies[$code])); ?>
                                                </option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </optgroup>
                                    <optgroup label="全部支持货币">
                                        <?php foreach ($all_currencies as $code => $name): ?>
                                            <option value="<?php echo esc_attr((string) $code); ?>">
                                                <?php echo esc_html((string) $code . ' - ' . wp_strip_all_tags((string) $name)); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endif; ?>
                            </select>
                            <p class="wplpg-help">
                                留空则跟随店铺默认货币；指定货币后，结账页面、订单记录及支付网关将直接按所选货币与金额结算（不做汇率换算），请确认已启用的支付网关支持该货币。
                            </p>
                        </div>

                        <div class="wplpg-field">
                            <label for="wplpg-expire-preset">短链接有效时间</label>
                            <select id="wplpg-expire-preset">
                                <option value="3600">1 小时</option>
                                <option value="21600">6 小时</option>
                                <option value="86400" selected>24 小时（1 天，默认推荐）</option>
                                <option value="259200">3 天</option>
                                <option value="604800">7 天</option>
                                <option value="2592000">30 天</option>
                                <option value="custom">自定义时长...</option>
                                <option value="0">永久有效（不限时）</option>
                            </select>
                            <div id="wplpg-custom-expire-wrap" style="margin-top: 10px; display: none;">
                                <div class="wplpg-input-group">
                                    <input type="number" id="wplpg-custom-expire-value" min="1" value="2" placeholder="数值">
                                    <select id="wplpg-custom-expire-unit">
                                        <option value="3600">小时</option>
                                        <option value="86400">天</option>
                                    </select>
                                </div>
                            </div>
                            <p class="wplpg-help" style="color: #b32d2e; font-size: 13px; line-height: 1.6; margin-top: 8px;">
                                <strong>【严格时效保护】</strong>：到达设定的有效时间后，系统将自动物理注销该短链接，并在全流程（打开链接、加入购物车、刷新页面、提交订单）强制阻断并严禁付款。
                            </p>
                        </div>

                        <div class="wplpg-field">
                            <label style="display: inline-flex; align-items: center; gap: 8px; cursor: pointer;">
                                <input type="checkbox" id="wplpg-hide-details" value="1" checked style="width: 18px; height: 18px; margin: 0;">
                                <span><strong>全主题通用纯净结账模式</strong>（自动精简干扰元素，呈现居中纯支付界面）</span>
                            </label>
                            <p class="wplpg-help">
                                适用于任何主题或 FSE 模板。默认隐藏全站头尾、地址与详情；您可通过下方选项自由勾选需要保留的内容。
                            </p>

                            <div id="wplpg-retention-options-wrap" style="margin-left: 26px; margin-top: 12px; padding: 14px 18px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px;">
                                <div style="margin-bottom: 10px; font-weight: 600; color: #1e293b; font-size: 13px;">
                                    可选保留结账页面内容（按需勾选保留，默认全隐藏）：
                                </div>
                                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px;">
                                    <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer;">
                                        <input type="checkbox" id="wplpg-retain-products" value="1" style="width: 16px; height: 16px; margin: 0;">
                                        <span>保留产品信息（明细表格）</span>
                                    </label>
                                    <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer;">
                                        <input type="checkbox" id="wplpg-retain-billing" value="1" style="width: 16px; height: 16px; margin: 0;">
                                        <span>保留账单地址（免必填）</span>
                                    </label>
                                    <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer;">
                                        <input type="checkbox" id="wplpg-retain-header-footer" value="1" style="width: 16px; height: 16px; margin: 0;">
                                        <span>保留页首与页脚</span>
                                    </label>
                                    <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer;">
                                        <input type="checkbox" id="wplpg-retain-policy" value="1" style="width: 16px; height: 16px; margin: 0;">
                                        <span>保留隐私政策与条款</span>
                                    </label>
                                </div>
                                <p class="wplpg-help" style="margin-top: 8px; margin-bottom: 0;">
                                    提示：若勾选“保留账单地址”，页面宽度将自适应扩展为 1000px，且客户仍可免必填快速提交。
                                </p>
                            </div>
                        </div>

                        <div class="wplpg-field">
                            <label style="display: inline-flex; align-items: center; gap: 8px; cursor: pointer;">
                                <input type="checkbox" id="wplpg-skip-validation" value="1" checked style="width: 18px; height: 18px; margin: 0;">
                                <span><strong>跳过订单验证</strong>（免填详细地址，支持极速结账与访客免登录）</span>
                            </label>
                            <p class="wplpg-help">
                                开启后，免除必填地址、电话、邮编与运费配送限制，直接提交付款。
                            </p>
                        </div>

                        <button
                            type="submit"
                            class="button button-primary button-large">
                            生成付款链接
                        </button>
                    </form>

                    <div id="wplpg-result" hidden></div>
                </div>
            </section>

            <aside class="wplpg-card">
                <div class="wplpg-card-header">
                    <h2>Checkout 页面设置</h2>
                    <p>此设置会直接修改 WooCommerce Checkout 页面。</p>
                </div>

                <div class="wplpg-card-body">
                    <form method="post">
                        <?php wp_nonce_field('wplpg_save_checkout_slug'); ?>

                        <div class="wplpg-field">
                            <label for="wplpg-checkout-slug">
                                Checkout 页面 Slug
                            </label>
                            <input
                                type="text"
                                id="wplpg-checkout-slug"
                                name="wplpg_checkout_slug"
                                value="<?php echo esc_attr($checkout_slug); ?>"
                                placeholder="checkout"
                                required>
                            <p class="wplpg-help">
                                例如：checkout-paypal
                            </p>
                        </div>

                        <button
                            type="submit"
                            name="wplpg_save_checkout_slug"
                            class="button">
                            保存 Checkout Slug
                        </button>
                    </form>

                    <div class="wplpg-info">
                        <strong>当前结账页面地址</strong>
                        <code><?php echo esc_html($checkout_url); ?></code>
                    </div>

                    <div class="wplpg-info">
                        <strong>短链接示例</strong>
                        <code>
                            <?php echo esc_html(
                                trailingslashit(home_url()) .
                                    $checkout_slug . '-随机Token/'
                            ); ?>
                        </code>
                    </div>
                </div>
            </aside>


        </div>
    </div>

    <style>
        .wplpg-admin {
            max-width: 1200px;
        }

        .wplpg-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.4fr) minmax(300px, 1fr);
            gap: 24px;
            margin-top: 20px;
        }

        .wplpg-card {
            overflow: hidden;
            background: #fff;
            border: 1px solid #dcdcde;
            border-radius: 8px;
            box-shadow: 0 1px 2px rgba(0, 0, 0, .04);
        }

        .wplpg-card-header {
            padding: 20px 24px;
            background: #f6f7f7;
            border-bottom: 1px solid #dcdcde;
        }

        .wplpg-card-header h2 {
            margin: 0 0 6px;
            font-size: 17px;
        }

        .wplpg-card-header p {
            margin: 0;
            color: #646970;
        }

        .wplpg-card-body {
            padding: 24px;
        }

        .wplpg-field {
            margin-bottom: 22px;
        }

        .wplpg-field label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
        }

        .wplpg-field input[type="text"],
        .wplpg-field input[type="number"],
        .wplpg-field select {
            width: 100%;
            max-width: 420px;
            min-height: 40px;
            box-sizing: border-box;
            border-radius: 4px;
        }

        .wplpg-input-group {
            display: flex;
            gap: 10px;
            align-items: center;
        }

        .wplpg-input-group input {
            flex: 1;
        }

        .wplpg-input-group select {
            width: auto;
            min-width: 100px;
        }

        .wplpg-help {
            min-height: 18px;
            margin: 7px 0 0;
            color: #646970;
            font-size: 13px;
        }

        #wplpg-result {
            margin-top: 24px;
            padding: 16px;
            word-break: break-word;
        }

        #wplpg-result a {
            display: inline-block;
            max-width: 100%;
            margin-top: 6px;
            word-break: break-all;
        }

        #wplpg-result button {
            margin-top: 8px;
        }

        .wplpg-info {
            margin-top: 24px;
            padding-top: 18px;
            border-top: 1px solid #dcdcde;
        }

        .wplpg-info strong {
            display: block;
            margin-bottom: 8px;
        }

        .wplpg-info code {
            display: block;
            padding: 10px;
            overflow-wrap: anywhere;
            background: #f6f7f7;
            border: 1px solid #dcdcde;
            border-radius: 4px;
        }

        @media (max-width: 800px) {
            .wplpg-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 520px) {

            .wplpg-card-body,
            .wplpg-card-header {
                padding: 18px;
            }

            .wplpg-input-group {
                display: block;
            }

            .wplpg-input-group input,
            .wplpg-input-group select,
            .wplpg-input-group button {
                width: 100%;
                max-width: none;
            }

            .wplpg-input-group button,
            .wplpg-input-group select {
                margin-top: 10px;
            }
        }
    </style>

    <script>
        (function() {
            const products = <?php echo wp_json_encode($random_products); ?>;
            const ajaxUrl = <?php echo wp_json_encode($ajax_url); ?>;
            const nonce = <?php echo wp_json_encode($nonce); ?>;
            const zeroDecimalCurrencies = <?php echo wp_json_encode(wplpg_get_zero_decimal_currencies()); ?>;

            const form = document.getElementById('wplpg-form');
            const productInput = document.getElementById('wplpg-product-id');
            const amountInput = document.getElementById('wplpg-amount');
            const currencySelect = document.getElementById('wplpg-currency');
            const expirePreset = document.getElementById('wplpg-expire-preset');

            if (currencySelect) {
                currencySelect.addEventListener('change', function() {
                    const selectedCurrency = (this.value || '').toUpperCase();
                    if (selectedCurrency && zeroDecimalCurrencies.indexOf(selectedCurrency) !== -1) {
                        amountInput.step = '1';
                        amountInput.min = '1';
                    } else {
                        amountInput.step = '0.01';
                        amountInput.min = '0.01';
                    }
                });
            }
            const customExpireWrap = document.getElementById('wplpg-custom-expire-wrap');
            const customExpireValue = document.getElementById('wplpg-custom-expire-value');
            const customExpireUnit = document.getElementById('wplpg-custom-expire-unit');
            const hideDetailsCheckbox = document.getElementById('wplpg-hide-details');
            const skipValidationCheckbox = document.getElementById('wplpg-skip-validation');
            const retentionOptionsWrap = document.getElementById('wplpg-retention-options-wrap');
            const retainProductsCheckbox = document.getElementById('wplpg-retain-products');
            const retainBillingCheckbox = document.getElementById('wplpg-retain-billing');
            const retainHeaderFooterCheckbox = document.getElementById('wplpg-retain-header-footer');
            const retainPolicyCheckbox = document.getElementById('wplpg-retain-policy');
            const productLabel = document.getElementById('wplpg-product-label');
            const result = document.getElementById('wplpg-result');

            if (hideDetailsCheckbox && retentionOptionsWrap) {
                hideDetailsCheckbox.addEventListener('change', function() {
                    retentionOptionsWrap.style.display = this.checked ? 'block' : 'none';
                });
            }

            function getExpireSeconds() {
                const preset = expirePreset.value;
                if (preset === 'custom') {
                    const val = parseInt(customExpireValue.value, 10) || 1;
                    const unit = parseInt(customExpireUnit.value, 10) || 3600;
                    return Math.max(60, val * unit);
                }
                return parseInt(preset, 10);
            }

            expirePreset.addEventListener('change', function() {
                if (this.value === 'custom') {
                    customExpireWrap.style.display = 'block';
                } else {
                    customExpireWrap.style.display = 'none';
                }
            });

            hideDetailsCheckbox.addEventListener('change', function() {
                if (this.checked) {
                    skipValidationCheckbox.checked = true;
                }
            });

            function showMessage(message, type) {
                result.hidden = false;
                result.className = 'notice notice-' + type + ' inline';
                result.textContent = message;
            }

            function chooseRandomProduct() {
                if (!products.length) {
                    showMessage('未找到可用商品。', 'error');
                    return false;
                }

                const item = products[
                    Math.floor(Math.random() * products.length)
                ];

                productInput.value = item.id;
                productLabel.textContent =
                    '当前商品：' + item.title + ' (#' + item.id + ')';

                return true;
            }

            function request(action, data) {
                data.action = action;
                data.nonce = nonce;

                return fetch(ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                    },
                    body: new URLSearchParams(data)
                }).then(function(response) {
                    return response.json();
                });
            }

            function copyText(text) {
                if (
                    navigator.clipboard &&
                    navigator.clipboard.writeText
                ) {
                    return navigator.clipboard.writeText(text);
                }

                const textarea = document.createElement('textarea');
                textarea.value = text;
                textarea.style.position = 'fixed';
                textarea.style.left = '-9999px';

                document.body.appendChild(textarea);
                textarea.select();
                document.execCommand('copy');
                textarea.remove();

                return Promise.resolve();
            }

            document
                .getElementById('wplpg-random-product')
                .addEventListener('click', function() {
                    chooseRandomProduct();
                    result.hidden = true;
                });

            form.addEventListener('submit', function(event) {
                event.preventDefault();

                if (!productInput.value && !chooseRandomProduct()) {
                    return;
                }

                const amount = amountInput.value.trim();
                const currency = currencySelect ? currencySelect.value.trim() : '';
                const expireSeconds = getExpireSeconds();
                const hideDetails = hideDetailsCheckbox.checked ? 1 : 0;
                const skipValidation = (skipValidationCheckbox.checked || (hideDetails && !(retainBillingCheckbox && retainBillingCheckbox.checked))) ? 1 : 0;
                const retainProducts = (hideDetails && retainProductsCheckbox && retainProductsCheckbox.checked) ? 1 : 0;
                const retainBilling = (hideDetails && retainBillingCheckbox && retainBillingCheckbox.checked) ? 1 : 0;
                const retainHeaderFooter = (hideDetails && retainHeaderFooterCheckbox && retainHeaderFooterCheckbox.checked) ? 1 : 0;
                const retainPolicy = (hideDetails && retainPolicyCheckbox && retainPolicyCheckbox.checked) ? 1 : 0;

                if (!amount || parseFloat(amount) <= 0) {
                    showMessage('请输入有效的付款金额。', 'error');
                    return;
                }

                request('wplpg_get_variation', {
                        product_id: productInput.value
                    })
                    .then(function(variationResponse) {
                        if (!variationResponse.success) {
                            throw new Error(
                                variationResponse.data || '获取商品信息失败。'
                            );
                        }

                        const variation = variationResponse.data;

                        return request('wplpg_create_short_link', {
                            product_id: productInput.value,
                            amount: amount,
                            currency: currency,
                            variation_id: variation.variation_id || 0,
                            attributes: JSON.stringify(
                                variation.attributes || {}
                            ),
                            expire_seconds: expireSeconds,
                            skip_validation: skipValidation,
                            hide_details: hideDetails,
                            retain_products: retainProducts,
                            retain_billing: retainBilling,
                            retain_header_footer: retainHeaderFooter,
                            retain_policy: retainPolicy
                        });
                    })
                    .then(function(response) {
                        if (!response.success) {
                            throw new Error(response.data || '生成链接失败。');
                        }

                        const link = response.data.link;
                        const productName = response.data.product_name || '';
                        const formattedAmount = response.data.formatted_amount || amount;
                        const expireText = response.data.expire_text || '';
                        const currencyLabel = response.data.currency_label || '';
                        const isHide = response.data.hide_details === 1;
                        const isSkip = response.data.skip_validation === 1;

                        result.hidden = false;
                        result.className = 'notice notice-success inline';
                        result.replaceChildren();

                        const paragraph = document.createElement('p');
                        paragraph.textContent = '付款链接：';

                        const anchor = document.createElement('a');
                        anchor.href = link;
                        anchor.target = '_blank';
                        anchor.rel = 'noopener noreferrer';
                        anchor.textContent = link;

                        paragraph.appendChild(document.createElement('br'));
                        paragraph.appendChild(anchor);
                        result.appendChild(paragraph);

                        const metaDiv = document.createElement('div');
                        metaDiv.style.marginTop = '8px';
                        metaDiv.style.fontSize = '13px';
                        metaDiv.style.color = '#50575e';

                        if (productName) {
                            const productP = document.createElement('p');
                            productP.style.margin = '4px 0';
                            productP.innerHTML = '<strong>关联商品：</strong>' + escapeHtml(productName) + '（实付：<strong>' + escapeHtml(formattedAmount) + '</strong>）';
                            metaDiv.appendChild(productP);
                        }

                        if (currencyLabel) {
                            const currencyP = document.createElement('p');
                            currencyP.style.margin = '4px 0';
                            currencyP.innerHTML = '<strong>结账货币：</strong><span style="color:#1d4ed8;font-weight:600;">' + escapeHtml(currencyLabel) + '</span>';
                            metaDiv.appendChild(currencyP);
                        }

                        if (expireText) {
                            const expireP = document.createElement('p');
                            expireP.style.margin = '4px 0';
                            expireP.innerHTML = '<strong>有效时间：</strong>' + escapeHtml(expireText);
                            metaDiv.appendChild(expireP);
                        }

                        const modeP = document.createElement('p');
                        modeP.style.margin = '4px 0';
                        let modeDesc = '标准结账界面';
                        if (isHide) {
                            const retainedList = [];
                            if (response.data.retain_products) retainedList.push('产品信息');
                            if (response.data.retain_billing) retainedList.push('账单地址');
                            if (response.data.retain_header_footer) retainedList.push('页首页脚');
                            if (response.data.retain_policy) retainedList.push('隐私政策');

                            if (retainedList.length > 0) {
                                modeDesc = '<span style="color:#008a20;font-weight:600;">纯净结账（已选择保留：' + escapeHtml(retainedList.join('、')) + '）</span>';
                            } else {
                                modeDesc = '<span style="color:#008a20;font-weight:600;">全主题纯净模式（全隐藏，仅展示支付模块）</span>';
                            }
                        }
                        modeP.innerHTML = '<strong>结账模式：</strong>' + modeDesc;
                        metaDiv.appendChild(modeP);

                        const skipP = document.createElement('p');
                        skipP.style.margin = '4px 0';
                        skipP.innerHTML = '<strong>订单验证：</strong>' + (isSkip ? '<span style="color:#008a20;font-weight:600;">已跳过（免填详细地址，支持极速结算）</span>' : '标准验证');
                        metaDiv.appendChild(skipP);

                        result.appendChild(metaDiv);

                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'button';
                        button.textContent = '复制链接';

                        const feedback = document.createElement('span');
                        feedback.style.marginLeft = '12px';

                        button.addEventListener('click', function() {
                            copyText(link).then(function() {
                                feedback.textContent = '已复制';
                            });
                        });

                        result.appendChild(button);
                        result.appendChild(feedback);
                    })
                    .catch(function(error) {
                        showMessage(
                            error.message || '生成付款链接失败。',
                            'error'
                        );
                    });
            });

            function escapeHtml(str) {
                const div = document.createElement('div');
                div.textContent = str;
                return div.innerHTML;
            }
        })();
    </script>
<?php
}
