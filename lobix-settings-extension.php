<?php
/**
 * Plugin Name: LOBIX Settings API Extension
 * Description: Adds variation-price and date/time closure settings to the LOBIX Operator API without modifying API.php.
 * Version: 1.0.0
 * Author: LOBIX
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('LOBIX_Settings_API_Extension')) {
final class LOBIX_Settings_API_Extension {
    const NS = 'lobix/operator/v2';
    const CLOSURES_META = '_lobix_booking_closures_v1';

    public static function boot() {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'), 20);
        add_filter('rest_request_before_callbacks', array(__CLASS__, 'validate_operator_booking_request'), 20, 3);
        add_filter('rest_post_dispatch', array(__CLASS__, 'filter_operator_availability'), 20, 3);

        // The public booking form stores these values on WooCommerce cart/order items.
        add_filter('woocommerce_add_to_cart_validation', array(__CLASS__, 'validate_add_to_cart'), 20, 6);
        add_action('woocommerce_check_cart_items', array(__CLASS__, 'validate_cart_before_checkout'), 20);
    }

    public static function register_routes() {
        register_rest_route(self::NS, '/settings/prices', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_prices'),
                'permission_callback' => array(__CLASS__, 'authorize_request'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'save_price'),
                'permission_callback' => array(__CLASS__, 'authorize_request'),
            ),
        ));

        register_rest_route(self::NS, '/settings/closures', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_closures'),
                'permission_callback' => array(__CLASS__, 'authorize_request'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'save_closure'),
                'permission_callback' => array(__CLASS__, 'authorize_request'),
            ),
            array(
                'methods' => WP_REST_Server::DELETABLE,
                'callback' => array(__CLASS__, 'delete_closure'),
                'permission_callback' => array(__CLASS__, 'authorize_request'),
            ),
        ));

        register_rest_route(self::NS, '/settings/systems', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_systems'),
                'permission_callback' => array(__CLASS__, 'authorize_request'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'save_systems'),
                'permission_callback' => array(__CLASS__, 'authorize_request'),
            ),
        ));

        register_rest_route(self::NS, '/settings/systems/variations/create', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'create_system_variation'),
            'permission_callback' => array(__CLASS__, 'authorize_request'),
        ));

        register_rest_route(self::NS, '/settings/systems/games/create', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'create_game'),
            'permission_callback' => array(__CLASS__, 'authorize_request'),
        ));
    }

    private static function response_error($code, $message, $status = 400, $extra = array()) {
        return new WP_Error($code, $message, array_merge(array('status' => $status), $extra));
    }

    private static function bearer_token($request) {
        $header = $request->get_header('authorization');
        if (!$header && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $header = wp_unslash($_SERVER['HTTP_AUTHORIZATION']);
        }
        if (!$header && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $header = wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        }
        if (!is_string($header) || !preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
            return '';
        }
        return trim($m[1]);
    }

    /** Validate the same multi-device and legacy bearer tokens issued by API.php. */
    private static function authenticate($request) {
        $token = self::bearer_token($request);
        if ($token === '' || strpos($token, '.') === false) {
            return self::response_error('unauthorized', 'توکن معتبر نیست یا ارسال نشده است.', 401);
        }
        list($selector, $secret) = explode('.', $token, 2);
        $selector = sanitize_text_field($selector);
        if ($selector === '' || $secret === '') {
            return self::response_error('unauthorized', 'توکن معتبر نیست.', 401);
        }

        $session_key = '_lbxop_session_' . $selector;
        $users = get_users(array(
            'meta_key' => $session_key,
            'number' => 2,
            'count_total' => false,
            'fields' => 'all',
        ));
        if (count($users) === 1 && $users[0] instanceof WP_User) {
            $user = $users[0];
            $session = get_user_meta($user->ID, $session_key, true);
            if (!is_array($session) || empty($session['token_hash']) || empty($session['expires_at']) || (int) $session['expires_at'] < time() || !hash_equals((string) $session['token_hash'], hash('sha256', $secret))) {
                return self::response_error('unauthorized', 'نشست این دستگاه معتبر نیست یا منقضی شده است.', 401);
            }
            if (!self::is_operator($user)) {
                return self::response_error('forbidden', 'این حساب دسترسی اپراتور ندارد.', 403);
            }
            $session['last_seen'] = time();
            update_user_meta($user->ID, $session_key, $session);
            return $user;
        }

        // Backward compatibility with the legacy single-device token format.
        $legacy_users = get_users(array(
            'meta_key' => '_lbxop_token_selector',
            'meta_value' => $selector,
            'number' => 2,
            'count_total' => false,
            'fields' => 'all',
        ));
        if (count($legacy_users) !== 1 || !$legacy_users[0] instanceof WP_User) {
            return self::response_error('unauthorized', 'توکن معتبر نیست یا منقضی شده است.', 401);
        }
        $user = $legacy_users[0];
        $expires = (int) get_user_meta($user->ID, '_lbxop_token_expires', true);
        $stored_hash = (string) get_user_meta($user->ID, '_lbxop_token_hash', true);
        if ($expires < time() || $stored_hash === '' || !hash_equals($stored_hash, hash('sha256', $secret))) {
            return self::response_error('unauthorized', 'توکن معتبر نیست یا منقضی شده است.', 401);
        }
        if (!self::is_operator($user)) {
            return self::response_error('forbidden', 'این حساب دسترسی اپراتور ندارد.', 403);
        }
        return $user;
    }

    private static function is_operator($user) {
        return $user instanceof WP_User && (user_can($user, 'manage_options') || in_array('lobix_gamenet_owner', (array) $user->roles, true));
    }

    private static function product_access($user, $product_id) {
        $product_id = absint($product_id);
        if (!$product_id || get_post_type($product_id) !== 'product') {
            return self::response_error('invalid_gamenet', 'شناسه گیمنت معتبر نیست.', 422);
        }
        if (!$user instanceof WP_User || (!user_can($user, 'manage_options') && (int) get_post_meta($product_id, '_lobix_gamenet_owner_user_id', true) !== (int) $user->ID)) {
            return self::response_error('product_forbidden', 'به این گیمنت دسترسی ندارید.', 403);
        }
        $product = wc_get_product($product_id);
        if (!$product) {
            return self::response_error('product_not_found', 'گیمنت موردنظر پیدا نشد.', 404);
        }
        return $product;
    }

    public static function authorize_request($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = absint($request->get_param('product_id'));
        $product = self::product_access($user, $product_id);
        return is_wp_error($product) ? $product : true;
    }

    private static function json_ok($data = array()) {
        return new WP_REST_Response(array_merge(array('success' => true), $data), 200);
    }

    public static function get_prices($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        $items = array();
        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variation_id) {
                $variation = wc_get_product($variation_id);
                if (!$variation instanceof WC_Product_Variation) continue;
                $items[] = array(
                    'variation_id' => (int) $variation_id,
                    'name' => wc_get_formatted_variation($variation, true, false, false) ?: $variation->get_name(),
                    'price' => (string) $variation->get_price(),
                    'regular_price' => (string) $variation->get_regular_price(),
                    'sale_price' => (string) $variation->get_sale_price(),
                );
            }
        } else {
            $items[] = array(
                'variation_id' => 0,
                'name' => $product->get_name(),
                'price' => (string) $product->get_price(),
                'regular_price' => (string) $product->get_regular_price(),
                'sale_price' => (string) $product->get_sale_price(),
            );
        }
        return self::json_ok(array('product_id' => (int) $product->get_id(), 'prices' => $items, 'currency' => get_woocommerce_currency()));
    }

    public static function save_price($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        $variation_id = absint($request->get_param('variation_id'));
        $target = $variation_id ? wc_get_product($variation_id) : $product;
        if (!$target instanceof WC_Product || ($variation_id && (!$target instanceof WC_Product_Variation || (int) $target->get_parent_id() !== (int) $product->get_id()))) {
            return self::response_error('invalid_variation', 'نوع سیستم انتخاب‌شده متعلق به این گیمنت نیست.', 422);
        }
        if (!$request->has_param('regular_price')) {
            return self::response_error('missing_price', 'قیمت پایه ارسال نشده است.', 422);
        }
        $regular_raw = $request->get_param('regular_price');
        if (!is_numeric($regular_raw) || !is_finite((float) $regular_raw) || (float) $regular_raw < 0) {
            return self::response_error('invalid_price', 'قیمت پایه معتبر نیست.', 422);
        }
        $regular = wc_format_decimal($regular_raw);
        $sale_present = $request->has_param('sale_price');
        $sale_raw = $sale_present ? $request->get_param('sale_price') : $target->get_sale_price();
        if ($sale_raw !== '' && $sale_raw !== null && (!is_numeric($sale_raw) || !is_finite((float) $sale_raw) || (float) $sale_raw < 0)) {
            return self::response_error('invalid_sale_price', 'قیمت تخفیف‌خورده معتبر نیست.', 422);
        }
        $sale = ($sale_raw === '' || $sale_raw === null) ? '' : wc_format_decimal($sale_raw);
        if ($sale !== '' && (float) $sale >= (float) $regular) {
            return self::response_error('invalid_sale_price', 'قیمت تخفیف‌خورده باید کمتر از قیمت پایه باشد.', 422);
        }
        try {
            $target->set_regular_price($regular);
            $target->set_sale_price($sale);
            $target->save();
            if (function_exists('wc_delete_product_transients')) {
                wc_delete_product_transients($product->get_id());
                if ($variation_id) wc_delete_product_transients($variation_id);
            }
            return self::json_ok(array(
                'updated' => true,
                'product_id' => (int) $product->get_id(),
                'variation_id' => (int) $variation_id,
                'price' => (string) $target->get_price(),
                'regular_price' => (string) $target->get_regular_price(),
                'sale_price' => (string) $target->get_sale_price(),
            ));
        } catch (Throwable $e) {
            return self::response_error('price_save_failed', 'ذخیره قیمت انجام نشد.', 500);
        }
    }

    private static function clean_date($value) {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d') !== $value) return false;
        return $value;
    }

    private static function time_to_minute($value) {
        if (!is_string($value) || !preg_match('/^(\d{1,2}):(\d{2})$/', trim($value), $m)) return false;
        $h = (int) $m[1]; $min = (int) $m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59 || ($min % 15) !== 0) return false;
        return $h * 60 + $min;
    }

    private static function get_closure_list($product_id) {
        $items = get_post_meta($product_id, self::CLOSURES_META, true);
        return is_array($items) ? array_values($items) : array();
    }

    public static function get_closures($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        return self::json_ok(array('product_id' => (int) $product->get_id(), 'closures' => self::get_closure_list($product->get_id()), 'timezone' => wp_timezone_string()));
    }

    public static function save_closure($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        $date = self::clean_date($request->get_param('date'));
        if (!$date) return self::response_error('invalid_date', 'تاریخ تعطیلی باید با فرمت YYYY-MM-DD باشد.', 422);
        $all_day = filter_var($request->get_param('all_day'), FILTER_VALIDATE_BOOLEAN);
        $start = 0; $end = 1440;
        if (!$all_day) {
            $start = self::time_to_minute((string) $request->get_param('start_time'));
            $end = self::time_to_minute((string) $request->get_param('end_time'));
            if ($start === false || $end === false || $start === $end) {
                return self::response_error('invalid_closure_range', 'ساعت شروع و پایان باید معتبر و روی فاصله‌های ۱۵ دقیقه‌ای باشند.', 422);
            }
            if ($end < $start) $end += 1440;
        }
        $note = sanitize_text_field((string) $request->get_param('note'));
        if (function_exists('mb_substr')) $note = mb_substr($note, 0, 160);
        else $note = substr($note, 0, 160);
        $items = self::get_closure_list($product->get_id());
        $id = sanitize_text_field((string) $request->get_param('id'));
        if ($id === '') $id = 'cl_' . wp_generate_password(12, false, false);
        $entry = array('id' => $id, 'date' => $date, 'all_day' => (bool) $all_day, 'start_minute' => (int) $start, 'end_minute' => (int) $end, 'start_time' => $all_day ? '' : sprintf('%02d:%02d', (int) floor($start / 60), $start % 60), 'end_time' => $all_day ? '' : sprintf('%02d:%02d', (int) floor(($end % 1440) / 60), $end % 60), 'note' => $note);
        $found = false;
        foreach ($items as $index => $existing) {
            if (isset($existing['id']) && (string) $existing['id'] === $id) { $items[$index] = $entry; $found = true; break; }
        }
        if (!$found) $items[] = $entry;
        usort($items, function($a, $b) { return strcmp((string) $a['date'] . '|' . sprintf('%06d', (int) $a['start_minute']), (string) $b['date'] . '|' . sprintf('%06d', (int) $b['start_minute'])); });
        update_post_meta($product->get_id(), self::CLOSURES_META, array_values($items));
        clean_post_cache($product->get_id());
        return self::json_ok(array('saved' => true, 'closure' => $entry, 'closures' => array_values($items)));
    }

    public static function delete_closure($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        $id = sanitize_text_field((string) $request->get_param('id'));
        if ($id === '') return self::response_error('missing_closure_id', 'شناسه تعطیلی ارسال نشده است.', 422);
        $items = self::get_closure_list($product->get_id());
        $filtered = array_values(array_filter($items, function($item) use ($id) { return !isset($item['id']) || (string) $item['id'] !== $id; }));
        if (count($filtered) === count($items)) return self::response_error('closure_not_found', 'تعطیلی موردنظر پیدا نشد.', 404);
        update_post_meta($product->get_id(), self::CLOSURES_META, $filtered);
        clean_post_cache($product->get_id());
        return self::json_ok(array('deleted' => true, 'closures' => $filtered));
    }

    private static function require_system_catalog() {
        if (!function_exists('wc_get_product') ||
            !class_exists('WC_Product_Variation') ||
            !class_exists('LOBIX_Game_Systems_Manager')) {
            return self::response_error(
                'systems_plugin_unavailable',
                'افزونه مدیریت بازی‌ها و سیستم‌های لابیکس یا ووکامرس فعال نیست.',
                503
            );
        }
        return true;
    }

    private static function normalize_attribute_key($value) {
        $key = sanitize_title((string) $value);
        if (strpos($key, 'attribute_') === 0) {
            $key = substr($key, 10);
        }
        return $key;
    }

    private static function normalize_system_names($raw_names) {
        if (!is_array($raw_names)) {
            return self::response_error('invalid_system_names', 'فهرست نام سیستم‌ها معتبر نیست.', 422);
        }

        $names = array();
        $seen = array();
        foreach ($raw_names as $raw_name) {
            if (!is_scalar($raw_name)) {
                return self::response_error('invalid_system_name', 'نام یکی از سیستم‌ها معتبر نیست.', 422);
            }
            $name = sanitize_text_field(trim((string) $raw_name));
            if ($name === '') {
                return self::response_error('empty_system_name', 'نام سیستم نمی‌تواند خالی باشد.', 422);
            }
            if (function_exists('mb_substr')) {
                $name = mb_substr($name, 0, 64);
                $key = mb_strtolower($name, 'UTF-8');
            } else {
                $name = substr($name, 0, 64);
                $key = strtolower($name);
            }
            if (isset($seen[$key])) {
                return self::response_error('duplicate_system_name', 'نام سیستم‌ها نباید تکراری باشند.', 422);
            }
            $seen[$key] = true;
            $names[] = $name;
            if (count($names) > 100) {
                return self::response_error('too_many_systems', 'تعداد سیستم‌ها نمی‌تواند بیشتر از ۱۰۰ باشد.', 422);
            }
        }
        return $names;
    }

    private static function normalize_product_game_ids($product_id, $raw_ids) {
        if (!is_array($raw_ids)) {
            return self::response_error('invalid_game_ids', 'فهرست بازی‌های انتخاب‌شده معتبر نیست.', 422);
        }

        $allowed = get_post_meta($product_id, '_lobix_product_games_v2', true);
        $allowed = is_array($allowed) ? array_map('absint', $allowed) : array();
        $ids = array();
        foreach ($raw_ids as $raw_id) {
            $id = absint($raw_id);
            if (!$id) continue;
            if (!in_array($id, $allowed, true) ||
                get_post_type($id) !== 'lobix_game' ||
                get_post_status($id) !== 'publish') {
                return self::response_error('game_not_available', 'یکی از بازی‌ها به فهرست بازی‌های این گیمنت تعلق ندارد.', 422);
            }
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    /**
     * Adds a value to the selected WooCommerce product attribute and returns
     * the value expected by WC_Product_Variation::set_attributes().
     */
    private static function ensure_product_attribute_value($product, $attribute_key, $value) {
        $key = self::normalize_attribute_key($attribute_key);
        $attributes = $product->get_attributes();

        if ($key === '' || !isset($attributes[$key]) ||
            !$attributes[$key] instanceof WC_Product_Attribute) {
            return self::response_error('invalid_attribute', 'ویژگی انتخاب‌شده متعلق به این گیمنت نیست.', 422);
        }

        $attribute = $attributes[$key];
        if ($attribute->is_taxonomy()) {
            $taxonomy = $attribute->get_name();
            if (!taxonomy_exists($taxonomy)) {
                return self::response_error('invalid_attribute_taxonomy', 'ساختار ویژگی ووکامرس معتبر نیست.', 422);
            }

            $term = get_term_by('name', $value, $taxonomy);
            if (!$term) {
                $term = get_term_by('slug', sanitize_title($value), $taxonomy);
            }
            if (!$term) {
                $inserted = wp_insert_term($value, $taxonomy);
                if (is_wp_error($inserted)) {
                    if ($inserted->get_error_code() === 'term_exists') {
                        $term_id = absint($inserted->get_error_data());
                        $term = $term_id ? get_term($term_id, $taxonomy) : null;
                    }
                    if (!$term) {
                        return self::response_error('attribute_term_create_failed', 'مقدار جدید ویژگی ووکامرس ساخته نشد.', 500);
                    }
                } else {
                    $term = get_term(absint($inserted['term_id']), $taxonomy);
                }
            }
            if (!$term || is_wp_error($term)) {
                return self::response_error('attribute_term_invalid', 'مقدار ویژگی ووکامرس معتبر نیست.', 422);
            }

            $options = array_map('absint', (array) $attribute->get_options());
            if (!in_array((int) $term->term_id, $options, true)) {
                $options[] = (int) $term->term_id;
                $attribute->set_options(array_values(array_unique($options)));
                $attributes[$key] = $attribute;
                $product->set_attributes($attributes);
                $product->save();
            }
            return (string) $term->slug;
        }

        $options = array_map('strval', (array) $attribute->get_options());
        if (!in_array((string) $value, $options, true)) {
            $options[] = (string) $value;
            $attribute->set_options(array_values(array_unique($options)));
            $attributes[$key] = $attribute;
            $product->set_attributes($attributes);
            $product->save();
        }
        return (string) $value;
    }

    private static function variation_attribute_value($variation, $attribute_key) {
        $key = self::normalize_attribute_key($attribute_key);
        $attributes = $variation->get_attributes();
        if (array_key_exists($key, $attributes)) return (string) $attributes[$key];
        if (array_key_exists('attribute_' . $key, $attributes)) return (string) $attributes['attribute_' . $key];
        return '';
    }

    private static function variation_display_name($variation) {
        $attributes = $variation->get_attributes();
        if (empty($attributes)) return $variation->get_name();
        $key = array_key_first($attributes);
        $value = (string) $attributes[$key];
        if (taxonomy_exists($key)) {
            $term = get_term_by('slug', $value, $key);
            if ($term && !is_wp_error($term)) return (string) $term->name;
        }
        return $value !== '' ? $value : $variation->get_name();
    }

    private static function validate_variation_combination($product, $attribute_key, $attribute_value, $exclude_variation_id = 0) {
        $key = self::normalize_attribute_key($attribute_key);
        foreach ($product->get_children() as $child_id) {
            if ((int) $child_id === (int) $exclude_variation_id) continue;
            $child = wc_get_product($child_id);
            if (!$child instanceof WC_Product_Variation) continue;
            if (self::variation_attribute_value($child, $key) === (string) $attribute_value) {
                return self::response_error('duplicate_variation', 'این نوع سیستم قبلاً برای این گیمنت ساخته شده است.', 409);
            }
        }
        return true;
    }

    public static function get_systems($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        $available = self::require_system_catalog();
        if (is_wp_error($available)) return $available;

        $product_id = (int) $product->get_id();
        $configuration = LOBIX_Game_Systems_Manager::get_product_configuration($product_id);
        $variation_data = array();
        foreach ((array) ($configuration['variations'] ?? array()) as $item) {
            if (is_array($item) && !empty($item['variation_id'])) {
                $variation_data[(int) $item['variation_id']] = $item;
            }
        }

        $variations = array();
        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variation_id) {
                $variation = wc_get_product($variation_id);
                if (!$variation instanceof WC_Product_Variation) continue;
                $item = $variation_data[(int) $variation_id] ?? array();
                $attributes = array();
                foreach ($variation->get_attributes() as $key => $value) {
                    $key = self::normalize_attribute_key($key);
                    $display_value = (string) $value;
                    if (taxonomy_exists($key)) {
                        $term = get_term_by('slug', $display_value, $key);
                        if ($term && !is_wp_error($term)) $display_value = (string) $term->name;
                    }
                    $attributes[] = array('key' => $key, 'value' => $display_value);
                }
                $numbers = isset($item['numbers']) && is_array($item['numbers']) ? $item['numbers'] : array();
                $variations[] = array(
                    'variation_id' => (int) $variation_id,
                    'name' => self::variation_display_name($variation),
                    'count' => max(1, min(100, absint($item['count'] ?? 1))),
                    'attributes' => $attributes,
                    'system_names' => array_values(array_map('strval', $numbers)),
                    'game_ids' => array_values(array_map('absint', (array) ($item['game_ids'] ?? array()))),
                );
            }
        }

        $product_game_ids = get_post_meta($product_id, '_lobix_product_games_v2', true);
        $product_game_ids = is_array($product_game_ids) ? array_values(array_unique(array_map('absint', $product_game_ids))) : array();
        $games = array();
        foreach ($product_game_ids as $game_id) {
            $game = get_post($game_id);
            if (!$game || $game->post_type !== 'lobix_game' || $game->post_status !== 'publish') continue;
            $games[] = array('id' => (int) $game->ID, 'name' => (string) $game->post_title);
        }

        return self::json_ok(array(
            'product_id' => $product_id,
            'variations' => $variations,
            'games' => $games,
        ));
    }

    public static function save_systems($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        $available = self::require_system_catalog();
        if (is_wp_error($available)) return $available;

        $product_id = (int) $product->get_id();
        $variation_id = absint($request->get_param('variation_id'));
        $variation = wc_get_product($variation_id);
        if (!$variation instanceof WC_Product_Variation ||
            (int) $variation->get_parent_id() !== $product_id) {
            return self::response_error('invalid_variation', 'نوع سیستم انتخاب‌شده متعلق به این گیمنت نیست.', 422);
        }

        $count_raw = $request->get_param('count');
        if (!is_numeric($count_raw) || (int) $count_raw < 1 || (int) $count_raw > 100) {
            return self::response_error('invalid_system_count', 'تعداد سیستم باید بین ۱ تا ۱۰۰ باشد.', 422);
        }
        $count = (int) $count_raw;

        $names = self::normalize_system_names($request->get_param('system_names'));
        if (is_wp_error($names)) return $names;
        if (count($names) !== $count) {
            return self::response_error('system_count_mismatch', 'تعداد نام سیستم‌ها باید با تعداد سیستم‌ها برابر باشد.', 422);
        }

        $game_ids = self::normalize_product_game_ids($product_id, $request->get_param('game_ids'));
        if (is_wp_error($game_ids)) return $game_ids;

        $variation_name = sanitize_text_field(trim((string) $request->get_param('variation_name')));
        $attribute_key = self::normalize_attribute_key($request->get_param('attribute_key'));
        if ($variation_name !== '') {
            if ($attribute_key === '' || self::variation_attribute_value($variation, $attribute_key) === '') {
                return self::response_error('invalid_variation_attribute', 'ویژگی نوع سیستم برای تغییر نام مشخص نیست.', 422);
            }
            $new_value = self::ensure_product_attribute_value($product, $attribute_key, $variation_name);
            if (is_wp_error($new_value)) return $new_value;
            $duplicate = self::validate_variation_combination($product, $attribute_key, $new_value, $variation_id);
            if (is_wp_error($duplicate)) return $duplicate;
            $attributes = $variation->get_attributes();
            $attributes[$attribute_key] = $new_value;
            $variation->set_attributes($attributes);
            $variation->save();
        }

        update_post_meta($variation_id, '_lobix_system_count_v2', $count);
        update_post_meta($variation_id, '_lobix_system_numbers_v2', implode(',', $names));
        update_post_meta($variation_id, '_lobix_variation_games_v2', $game_ids);

        if (function_exists('wc_delete_product_transients')) {
            wc_delete_product_transients($product_id);
            wc_delete_product_transients($variation_id);
        }
        clean_post_cache($product_id);

        if (has_action('lobix_gsm_product_configuration_saved')) {
            $updated_configuration = LOBIX_Game_Systems_Manager::get_product_configuration($product_id);
            do_action('lobix_gsm_product_configuration_saved', $product_id, $updated_configuration);
        }

        return self::json_ok(array(
            'saved' => true,
            'product_id' => $product_id,
            'variation_id' => $variation_id,
            'count' => $count,
            'system_names' => $names,
            'game_ids' => $game_ids,
        ));
    }

    public static function create_system_variation($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        $available = self::require_system_catalog();
        if (is_wp_error($available)) return $available;
        if (!$product->is_type('variable')) {
            return self::response_error('variable_product_required', 'برای ساخت نوع سیستم جدید، محصول گیمنت باید متغیر باشد.', 422);
        }

        $product_id = (int) $product->get_id();
        $source_id = absint($request->get_param('source_variation_id'));
        $source = wc_get_product($source_id);
        if (!$source instanceof WC_Product_Variation ||
            (int) $source->get_parent_id() !== $product_id) {
            return self::response_error('invalid_source_variation', 'نوع سیستم مبنا متعلق به این گیمنت نیست.', 422);
        }

        $attribute_key = self::normalize_attribute_key($request->get_param('attribute_key'));
        $name = sanitize_text_field(trim((string) $request->get_param('name')));
        if ($attribute_key === '' || self::variation_attribute_value($source, $attribute_key) === '') {
            return self::response_error('invalid_variation_attribute', 'ویژگی نوع سیستم مبنا معتبر نیست.', 422);
        }
        if ($name === '') {
            return self::response_error('missing_variation_name', 'نام نوع سیستم جدید الزامی است.', 422);
        }
        $count_raw = $request->get_param('count');
        if (!is_numeric($count_raw) || (int) $count_raw < 1 || (int) $count_raw > 100) {
            return self::response_error('invalid_system_count', 'تعداد سیستم باید بین ۱ تا ۱۰۰ باشد.', 422);
        }
        $count = (int) $count_raw;

        $names = self::normalize_system_names($request->get_param('system_names'));
        if (is_wp_error($names)) return $names;
        if (count($names) !== $count) {
            return self::response_error('system_count_mismatch', 'تعداد نام سیستم‌ها باید با تعداد سیستم‌ها برابر باشد.', 422);
        }
        $game_ids = self::normalize_product_game_ids($product_id, $request->get_param('game_ids'));
        if (is_wp_error($game_ids)) return $game_ids;

        $attribute_value = self::ensure_product_attribute_value($product, $attribute_key, $name);
        if (is_wp_error($attribute_value)) return $attribute_value;
        $duplicate = self::validate_variation_combination($product, $attribute_key, $attribute_value);
        if (is_wp_error($duplicate)) return $duplicate;

        $attributes = $source->get_attributes();
        $attributes[$attribute_key] = $attribute_value;

        try {
            $variation = new WC_Product_Variation();
            $variation->set_parent_id($product_id);
            $variation->set_attributes($attributes);
            $variation->set_status('publish');
            $variation->set_regular_price((string) $source->get_regular_price());
            $variation->set_sale_price((string) $source->get_sale_price());
            $variation->set_virtual($source->get_virtual());
            $variation->set_downloadable($source->get_downloadable());
            $variation_id = $variation->save();
            if (!$variation_id) {
                return self::response_error('variation_create_failed', 'ساخت نوع سیستم جدید در ووکامرس انجام نشد.', 500);
            }
        } catch (Throwable $e) {
            return self::response_error('variation_create_failed', 'ساخت نوع سیستم جدید در ووکامرس انجام نشد.', 500);
        }

        update_post_meta($variation_id, '_lobix_system_count_v2', $count);
        update_post_meta($variation_id, '_lobix_system_numbers_v2', implode(',', $names));
        update_post_meta($variation_id, '_lobix_variation_games_v2', $game_ids);

        if (function_exists('wc_delete_product_transients')) {
            wc_delete_product_transients($product_id);
            wc_delete_product_transients($variation_id);
        }
        clean_post_cache($product_id);

        if (has_action('lobix_gsm_product_configuration_saved')) {
            $updated_configuration = LOBIX_Game_Systems_Manager::get_product_configuration($product_id);
            do_action('lobix_gsm_product_configuration_saved', $product_id, $updated_configuration);
        }

        return self::json_ok(array(
            'created' => true,
            'product_id' => $product_id,
            'variation_id' => (int) $variation_id,
            'name' => $name,
            'count' => $count,
            'system_names' => $names,
            'game_ids' => $game_ids,
        ));
    }

    public static function create_game($request) {
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product = self::product_access($user, $request->get_param('product_id'));
        if (is_wp_error($product)) return $product;
        $available = self::require_system_catalog();
        if (is_wp_error($available)) return $available;

        $name = sanitize_text_field(trim((string) $request->get_param('name')));
        if ($name === '') {
            return self::response_error('missing_game_name', 'نام بازی الزامی است.', 422);
        }
        if (function_exists('mb_substr')) $name = mb_substr($name, 0, 100);
        else $name = substr($name, 0, 100);

        $existing = get_posts(array(
            'post_type' => 'lobix_game',
            'post_status' => 'publish',
            'title' => $name,
            'numberposts' => 1,
            'suppress_filters' => true,
        ));
        if (!empty($existing)) {
            $game_id = (int) $existing[0]->ID;
            $created = false;
        } else {
            $game_id = wp_insert_post(array(
                'post_type' => 'lobix_game',
                'post_status' => 'publish',
                'post_title' => $name,
                'post_author' => (int) $user->ID,
            ), true);
            if (is_wp_error($game_id) || !$game_id) {
                return self::response_error('game_create_failed', 'ثبت بازی جدید انجام نشد.', 500);
            }
            $game_id = (int) $game_id;
            $created = true;
        }

        $game_ids = get_post_meta($product->get_id(), '_lobix_product_games_v2', true);
        $game_ids = is_array($game_ids) ? array_map('absint', $game_ids) : array();
        $game_ids[] = $game_id;
        update_post_meta($product->get_id(), '_lobix_product_games_v2', array_values(array_unique($game_ids)));
        clean_post_cache($product->get_id());

        return self::json_ok(array(
            'created' => $created,
            'product_id' => (int) $product->get_id(),
            'game' => array('id' => $game_id, 'name' => $name),
        ));
    }

    private static function booking_interval($product_id, $date, $start_time, $duration) {
        $date = self::clean_date((string) $date);
        if (!$date || !is_string($start_time) || !preg_match('/^(\d{1,2}):(\d{2})$/', $start_time, $m)) return false;
        $hour = (int) $m[1]; $minute = (int) $m[2];
        if ($hour > 23 || $minute > 59) return false;
        $start = $hour * 60 + $minute;
        $work_start = get_post_meta($product_id, '_gamenet_work_start', true);
        $work_end = get_post_meta($product_id, '_gamenet_work_end', true);
        $ws = self::time_to_minute((string) $work_start);
        $we = self::time_to_minute((string) $work_end);
        if ($ws !== false && $we !== false && $we < $ws && $start < $ws) $start += 1440;
        $duration = max(15, (int) $duration);
        return array('date' => $date, 'start' => $start, 'end' => $start + $duration);
    }

    private static function interval_is_closed($product_id, $date, $start_time, $duration) {
        $interval = self::booking_interval($product_id, $date, $start_time, $duration);
        if (!$interval) return false;
        foreach (self::get_closure_list($product_id) as $closure) {
            if (empty($closure['date']) || $closure['date'] !== $interval['date']) continue;
            $cs = isset($closure['start_minute']) ? (int) $closure['start_minute'] : 0;
            $ce = isset($closure['end_minute']) ? (int) $closure['end_minute'] : 1440;
            if (!empty($closure['all_day'])) { $cs = 0; $ce = 2880; }
            if ($interval['start'] < $ce && $interval['end'] > $cs) return true;
        }
        return false;
    }

    private static function request_duration($request) {
        $duration = $request->get_param('duration_minutes');
        if (!is_numeric($duration)) $duration = $request->get_param('minutes');
        if (is_numeric($duration)) return max(15, (int) $duration);
        $start = self::time_to_minute((string) $request->get_param('start_time'));
        $end = self::time_to_minute((string) $request->get_param('end_time'));
        if ($start !== false && $end !== false) { $d = $end - $start; return $d > 0 ? $d : $d + 1440; }
        $hours = $request->get_param('hours');
        return is_numeric($hours) ? max(15, (int) round((float) $hours * 60)) : 60;
    }

    public static function validate_operator_booking_request($response, $handler, $request) {
        $route = $request->get_route();
        if (!in_array($route, array('/lobix/operator/v2/booking/create', '/lobix/operator/v2/booking/update'), true)) return $response;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = absint($request->get_param('product_id'));
        $product = self::product_access($user, $product_id);
        if (is_wp_error($product)) return $product;
        $date = $request->get_param('date_iso');
        if (!$date) $date = $request->get_param('date');
        $start = $request->get_param('start_time');
        if (!$start) $start = $request->get_param('start_hour');
        // Update requests may omit unchanged booking fields; the original API resolves those from the saved booking.
        // Such partial updates are left to the original API rather than guessed here.
        if (!$date || !$start) return $response;
        $duration = self::request_duration($request);
        if (self::interval_is_closed($product_id, $date, (string) $start, $duration)) {
            return self::response_error('booking_time_closed', 'این تاریخ یا ساعت توسط مدیریت گیمنت تعطیل شده و امکان رزرو وجود ندارد.', 409);
        }
        return $response;
    }

    public static function filter_operator_availability($response, $server, $request) {
        if ($request->get_route() !== '/lobix/operator/v2/availability' || is_wp_error($response) || !$response instanceof WP_REST_Response) return $response;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $response;
        $product_id = absint($request->get_param('product_id'));
        $product = self::product_access($user, $product_id);
        if (is_wp_error($product)) return $response;
        $date = (string) $request->get_param('date_iso');
        if (!$date) $date = (string) $request->get_param('date');
        $data = $response->get_data();
        if (!is_array($data)) return $response;
        foreach (array('slots', 'hours') as $field) {
            if (empty($data[$field]) || !is_array($data[$field])) continue;
            foreach ($data[$field] as &$slot) {
                if (!is_array($slot)) continue;
                $time = isset($slot['time']) ? (string) $slot['time'] : (isset($slot['hour']) ? sprintf('%02d:00', (int) $slot['hour']) : '');
                $start_minute = self::time_to_minute($time);
                if ($start_minute === false) continue;
                $closed = self::interval_is_closed($product_id, $date, $time, isset($slot['start_minute']) && isset($slot['end_minute']) ? max(15, (int) $slot['end_minute'] - (int) $slot['start_minute']) : 15);
                if ($closed) { $slot['bookable'] = false; $slot['closed'] = true; }
            }
            unset($slot);
        }
        if (isset($data['availability']) && is_array($data['availability'])) {
            foreach (array('slots', 'hours') as $field) {
                if (empty($data['availability'][$field]) || !is_array($data['availability'][$field])) continue;
                foreach ($data['availability'][$field] as &$slot) {
                    if (!is_array($slot)) continue;
                    $time = isset($slot['time']) ? (string) $slot['time'] : (isset($slot['hour']) ? sprintf('%02d:00', (int) $slot['hour']) : '');
                    if ($time !== '' && self::interval_is_closed($product_id, $date, $time, isset($slot['start_minute'], $slot['end_minute']) ? max(15, (int) $slot['end_minute'] - (int) $slot['start_minute']) : 15)) { $slot['bookable'] = false; $slot['closed'] = true; }
                }
                unset($slot);
            }
        }
        $response->set_data($data);
        return $response;
    }

    private static function find_nested_value($data, $keys) {
        if (!is_array($data)) return null;
        foreach ($keys as $key) if (array_key_exists($key, $data) && $data[$key] !== '' && $data[$key] !== null) return $data[$key];
        foreach ($data as $value) { if (is_array($value)) { $found = self::find_nested_value($value, $keys); if ($found !== null) return $found; } }
        return null;
    }

    private static function validate_public_booking_data($product_id, $data) {
        $date = self::find_nested_value($data, array('_lx_date_iso', 'date_iso', 'booking_date', 'date'));
        $start = self::find_nested_value($data, array('_lx_start_time', 'start_time', 'booking_start'));
        $duration = self::find_nested_value($data, array('_lx_duration_minutes', 'duration_minutes', 'minutes'));
        if (!$date || !$start) return true; // Non-Lobix WooCommerce products are not affected.
        if (!$duration) {
            $hours = self::find_nested_value($data, array('_lx_hours', 'hours', 'duration'));
            $duration = is_numeric($hours) ? (int) round((float) $hours * 60) : 60;
        }
        return !self::interval_is_closed($product_id, (string) $date, (string) $start, max(15, (int) $duration));
    }

    public static function validate_add_to_cart($passed, $product_id, $quantity, $variation_id = 0, $variations = array(), $cart_item_data = array()) {
        if (!$passed || !is_array($cart_item_data) || !self::find_nested_value($cart_item_data, array('_lx_date_iso', 'date_iso', 'booking_date', 'date'))) return $passed;
        if (!self::validate_public_booking_data($product_id, $cart_item_data)) {
            wc_add_notice('این تاریخ یا ساعت توسط مدیریت گیمنت تعطیل شده و امکان رزرو وجود ندارد.', 'error');
            return false;
        }
        return $passed;
    }

    public static function validate_cart_before_checkout() {
        if (!function_exists('WC') || !WC()->cart) return;
        foreach (WC()->cart->get_cart() as $item) {
            $product_id = isset($item['product_id']) ? absint($item['product_id']) : 0;
            if (!$product_id || !self::find_nested_value($item, array('_lx_date_iso', 'date_iso', 'booking_date', 'date'))) continue;
            if (!self::validate_public_booking_data($product_id, $item)) {
                wc_add_notice('یکی از زمان‌های رزرو سبد خرید در این تاریخ/ساعت تعطیل شده است. لطفاً آن را حذف یا زمان دیگری انتخاب کنید.', 'error');
                break;
            }
        }
    }
}

LOBIX_Settings_API_Extension::boot();
}
