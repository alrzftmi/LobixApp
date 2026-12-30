<?php
/**
 * Plugin Name: LOBIX Communication Hub API
 * Description: زیرساخت ارتباط نرم‌افزارهای اپراتوری لابیکس؛ پیام‌ها، اعلان‌ها، بروزرسانی‌ها و پشتیبانی.
 * Version: 1.3.0
 * Author: LOBIX
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('LOBIX_Communication_Hub_API')) {
final class LOBIX_Communication_Hub_API {
    const NS = 'lobix/communication/v1';
    const VERSION = '1.3.0';
    const SESSION_META_PREFIX = '_lbxop_session_';
    const LEGACY_SELECTOR_META = '_lbxop_token_selector';
    const LEGACY_HASH_META = '_lbxop_token_hash';
    const LEGACY_EXPIRES_META = '_lbxop_token_expires';
    const OWNER_META = '_lobix_gamenet_owner_user_id';

    private static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'lobix_' . $name;
    }

    public static function boot() {
        register_activation_hook(__FILE__, array(__CLASS__, 'activate'));
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('init', array(__CLASS__, 'maybe_upgrade'));
        add_action('admin_menu', array(__CLASS__, 'admin_menu'));
        add_action('admin_post_lobix_comm_publish_release', array(__CLASS__, 'handle_publish_release'));
        add_action('admin_post_lobix_comm_release_status', array(__CLASS__, 'handle_release_status'));
        add_action('admin_post_lobix_comm_save_message', array(__CLASS__, 'handle_save_message'));
        add_action('admin_post_lobix_comm_ticket_reply', array(__CLASS__, 'handle_ticket_reply'));
        add_action('admin_post_lobix_comm_ticket_status', array(__CLASS__, 'handle_ticket_status'));
    }

    public static function maybe_upgrade() {
        if (get_option('lobix_comm_hub_db_version') !== self::VERSION) {
            self::activate();
        }
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        $messages = self::table('comm_messages');
        $deliveries = self::table('comm_deliveries');
        $releases = self::table('comm_releases');
        $tickets = self::table('comm_tickets');
        $ticket_messages = self::table('comm_ticket_messages');
        $clients = self::table('comm_clients');

        dbDelta("CREATE TABLE {$messages} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            title varchar(190) NOT NULL DEFAULT '',
            message_type varchar(30) NOT NULL DEFAULT 'notice',
            priority varchar(20) NOT NULL DEFAULT 'normal',
            body longtext NULL,
            content_json longtext NULL,
            status varchar(20) NOT NULL DEFAULT 'draft',
            starts_at datetime NULL,
            expires_at datetime NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status_schedule (status, starts_at, expires_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$deliveries} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            message_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            delivered_at datetime NOT NULL,
            read_at datetime NULL,
            opened_at datetime NULL,
            clicked_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY message_product (message_id, product_id),
            KEY product_read (product_id, read_at),
            KEY message_id (message_id)
        ) {$charset};");

        dbDelta("CREATE TABLE {$releases} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            version varchar(40) NOT NULL,
            channel varchar(20) NOT NULL DEFAULT 'stable',
            mandatory tinyint(1) NOT NULL DEFAULT 0,
            min_version varchar(40) NOT NULL DEFAULT '0.0.0',
            title varchar(190) NOT NULL DEFAULT '',
            release_notes longtext NULL,
            download_url text NOT NULL,
            sha256 char(64) NOT NULL DEFAULT '',
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'draft',
            rollout_percent tinyint(3) unsigned NOT NULL DEFAULT 100,
            published_at datetime NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY channel_status (channel, status),
            KEY version (version)
        ) {$charset};");

        dbDelta("CREATE TABLE {$tickets} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            subject varchar(190) NOT NULL,
            category varchar(50) NOT NULL DEFAULT 'other',
            priority varchar(20) NOT NULL DEFAULT 'normal',
            status varchar(30) NOT NULL DEFAULT 'open',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY product_status (product_id, status),
            KEY updated_at (updated_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$clients} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            device_id varchar(100) NOT NULL,
            app_version varchar(40) NOT NULL DEFAULT '',
            channel varchar(20) NOT NULL DEFAULT 'stable',
            os_version varchar(100) NOT NULL DEFAULT '',
            last_seen datetime NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY product_device (product_id, device_id),
            KEY product_seen (product_id, last_seen),
            KEY app_version (app_version)
        ) {$charset};");

        dbDelta("CREATE TABLE {$ticket_messages} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_id bigint(20) unsigned NOT NULL,
            sender_type varchar(20) NOT NULL DEFAULT 'operator',
            sender_id bigint(20) unsigned NOT NULL DEFAULT 0,
            body longtext NOT NULL,
            attachment_url text NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY ticket_created (ticket_id, created_at)
        ) {$charset};");

        update_option('lobix_comm_hub_db_version', self::VERSION, false);
    }

    public static function register_routes() {
        $public = '__return_true';

        register_rest_route(self::NS, '/messages', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'get_messages'),
            'permission_callback' => $public,
        ));
        register_rest_route(self::NS, '/messages/(?P<id>\d+)/read', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'mark_message_read'),
            'permission_callback' => $public,
        ));
        register_rest_route(self::NS, '/messages/(?P<id>\d+)/event', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'message_event'),
            'permission_callback' => $public,
        ));
        register_rest_route(self::NS, '/client/heartbeat', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'client_heartbeat'),
            'permission_callback' => $public,
        ));
        // Backward-compatible alias used by the current WPF client.
        register_rest_route(self::NS, '/heartbeat', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'client_heartbeat'),
            'permission_callback' => $public,
        ));
        register_rest_route(self::NS, '/updates/check', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'check_update'),
            'permission_callback' => $public,
        ));
        register_rest_route(self::NS, '/updates/releases', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'get_releases'),
            'permission_callback' => $public,
        ));
        register_rest_route(self::NS, '/devices', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'get_devices'),
            'permission_callback' => $public,
        ));
        register_rest_route(self::NS, '/tickets', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_tickets'),
                'permission_callback' => $public,
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'create_ticket'),
                'permission_callback' => $public,
            ),
        ));
        register_rest_route(self::NS, '/tickets/(?P<id>\d+)/replies', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'reply_ticket'),
            'permission_callback' => $public,
        ));

        // Admin-only REST endpoints used by the dashboard and support management.
        register_rest_route(self::NS, '/admin/messages', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_create_message'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
        register_rest_route(self::NS, '/admin/releases', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_create_release'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
        register_rest_route(self::NS, '/admin/tickets', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'admin_get_tickets'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
        register_rest_route(self::NS, '/admin/tickets/(?P<id>\d+)/replies', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_reply_ticket'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
        register_rest_route(self::NS, '/admin/tickets/(?P<id>\d+)/status', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'admin_ticket_status'),
            'permission_callback' => array(__CLASS__, 'admin_permission'),
        ));
    }

    private static function response($data, $status = 200) {
        return new WP_REST_Response(array_merge(array('success' => true), $data), $status);
    }

    private static function error($code, $message, $status = 400) {
        return new WP_Error($code, $message, array('status' => $status));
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
            return false;
        }
        return trim($m[1]);
    }

    /**
     * Validate the same Bearer token issued by LOBIX Operator API 2.4.x.
     * Supports current multi-device sessions and legacy single-device tokens.
     */
    private static function authenticate($request) {
        $token = self::bearer_token($request);
        if (!$token || strpos($token, '.') === false) {
            return self::error('unauthorized', 'توکن معتبر نیست یا ارسال نشده است.', 401);
        }

        $parts = explode('.', $token, 2);
        $selector = sanitize_text_field($parts[0]);
        $secret = (string) $parts[1];
        if (!preg_match('/^[a-f0-9]{24}$/', $selector) || $secret === '') {
            return self::error('unauthorized', 'ساختار توکن معتبر نیست.', 401);
        }

        $session_key = self::SESSION_META_PREFIX . $selector;
        $users = get_users(array(
            'meta_key' => $session_key,
            'number' => 2,
            'count_total' => false,
            'fields' => 'all',
        ));

        if (count($users) === 1 && $users[0] instanceof WP_User) {
            $user = $users[0];
            $session = get_user_meta($user->ID, $session_key, true);
            if (
                !is_array($session) ||
                empty($session['token_hash']) ||
                empty($session['expires_at']) ||
                (int) $session['expires_at'] < time() ||
                !hash_equals((string) $session['token_hash'], hash('sha256', $secret))
            ) {
                return self::error('unauthorized', 'نشست این دستگاه معتبر نیست یا منقضی شده است.', 401);
            }
            if (!self::is_operator($user)) {
                return self::error('forbidden', 'این حساب دسترسی اپراتور ندارد.', 403);
            }
            $session['last_seen'] = time();
            update_user_meta($user->ID, $session_key, $session);
            return $user;
        }

        $legacy = get_users(array(
            'meta_key' => self::LEGACY_SELECTOR_META,
            'meta_value' => $selector,
            'number' => 2,
            'count_total' => false,
            'fields' => 'all',
        ));
        if (count($legacy) !== 1 || !$legacy[0] instanceof WP_User) {
            return self::error('unauthorized', 'توکن معتبر نیست یا منقضی شده است.', 401);
        }
        $user = $legacy[0];
        $expires = (int) get_user_meta($user->ID, self::LEGACY_EXPIRES_META, true);
        $hash = (string) get_user_meta($user->ID, self::LEGACY_HASH_META, true);
        if ($expires < time() || $hash === '' || !hash_equals($hash, hash('sha256', $secret))) {
            return self::error('unauthorized', 'توکن معتبر نیست یا منقضی شده است.', 401);
        }
        if (!self::is_operator($user)) {
            return self::error('forbidden', 'این حساب دسترسی اپراتور ندارد.', 403);
        }
        return $user;
    }

    private static function is_operator($user) {
        return $user instanceof WP_User &&
            (user_can($user, 'manage_options') || in_array('lobix_gamenet_owner', (array) $user->roles, true));
    }

    public static function admin_permission($request) {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return self::error('forbidden', 'دسترسی مدیریت لازم است.', 403);
        }
        return true;
    }

    private static function product_access($user, $product_id) {
        $product_id = absint($product_id);
        if (!$product_id || get_post_type($product_id) !== 'product') {
            return self::error('invalid_gamenet', 'شناسه گیم‌نت معتبر نیست.', 422);
        }
        if (user_can($user, 'manage_options')) {
            return true;
        }
        $owner_id = (int) get_post_meta($product_id, self::OWNER_META, true);
        return $owner_id === (int) $user->ID
            ? true
            : self::error('forbidden_gamenet', 'به این گیم‌نت دسترسی ندارید.', 403);
    }

    private static function request_product_id($request) {
        return absint($request->get_param('product_id'));
    }

    private static function now_mysql() {
        return current_time('mysql');
    }

    public static function admin_create_message($request) {
        global $wpdb;
        $title = sanitize_text_field((string) $request->get_param('title'));
        $type = sanitize_key((string) $request->get_param('message_type'));
        $priority = sanitize_key((string) $request->get_param('priority'));
        $body = wp_kses_post((string) $request->get_param('body'));
        $content = $request->get_param('content');
        $status = sanitize_key((string) $request->get_param('status'));
        $starts = sanitize_text_field((string) $request->get_param('starts_at'));
        $expires = sanitize_text_field((string) $request->get_param('expires_at'));
        $product_ids = $request->get_param('product_ids');

        if ($title === '' || !in_array($type, array('notice', 'alert', 'promotion', 'landing', 'system'), true)) {
            return self::error('invalid_message', 'عنوان یا نوع پیام معتبر نیست.', 422);
        }
        if (!in_array($priority, array('low', 'normal', 'high', 'critical'), true)) {
            $priority = 'normal';
        }
        if (!in_array($status, array('draft', 'published'), true)) {
            $status = 'draft';
        }
        if (!is_array($product_ids)) {
            $product_ids = array();
        }
        $product_ids = array_values(array_unique(array_filter(array_map('absint', $product_ids))));
        $audience_all = rest_sanitize_boolean($request->get_param('audience_all'));
        if ($audience_all) {
            $product_ids = get_posts(array(
                'post_type' => 'product',
                'post_status' => array('publish', 'draft', 'private', 'pending'),
                'numberposts' => -1,
                'fields' => 'ids',
            ));
        } elseif (!$product_ids) {
            return self::error('missing_recipients', 'شناسه گیم‌نت‌ها را ارسال کنید یا audience_all را صریحاً true قرار دهید.', 422);
        }
        $product_ids = array_values(array_filter($product_ids, function ($id) {
            return get_post_type($id) === 'product';
        }));
        if (!$product_ids) {
            return self::error('no_recipients', 'هیچ گیم‌نت معتبری برای دریافت پیام پیدا نشد.', 422);
        }

        $table = self::table('comm_messages');
        $inserted = $wpdb->insert($table, array(
            'title' => $title,
            'message_type' => $type,
            'priority' => $priority,
            'body' => $body,
            'content_json' => is_array($content) ? wp_json_encode($content, JSON_UNESCAPED_UNICODE) : '',
            'status' => $status,
            'starts_at' => $starts !== '' ? $starts : null,
            'expires_at' => $expires !== '' ? $expires : null,
            'created_by' => get_current_user_id(),
            'created_at' => self::now_mysql(),
            'updated_at' => self::now_mysql(),
        ));
        if (!$inserted) {
            return self::error('database_error', 'ذخیره پیام انجام نشد.', 500);
        }
        $message_id = (int) $wpdb->insert_id;
        $delivery_table = self::table('comm_deliveries');
        foreach ($product_ids as $product_id) {
            $wpdb->insert($delivery_table, array(
                'message_id' => $message_id,
                'product_id' => $product_id,
                'delivered_at' => self::now_mysql(),
            ));
        }

        return self::response(array(
            'message_id' => $message_id,
            'recipient_count' => count($product_ids),
            'status' => $status,
        ), 201);
    }

    public static function get_messages($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;

        $messages = self::table('comm_messages');
        $deliveries = self::table('comm_deliveries');
        $now = self::now_mysql();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.id, m.title, m.message_type, m.priority, m.body, m.content_json,
                    m.starts_at, m.expires_at, m.created_at, d.read_at, d.opened_at
             FROM {$deliveries} d
             INNER JOIN {$messages} m ON m.id = d.message_id
             WHERE d.product_id = %d AND m.status = 'published'
               AND (m.starts_at IS NULL OR m.starts_at = '' OR m.starts_at <= %s)
               AND (m.expires_at IS NULL OR m.expires_at = '' OR m.expires_at >= %s)
             ORDER BY m.created_at DESC LIMIT 200",
            $product_id, $now, $now
        ), ARRAY_A);

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['content'] = $row['content_json'] ? json_decode($row['content_json'], true) : null;
            unset($row['content_json']);
            $row['is_read'] = !empty($row['read_at']);
        }
        unset($row);
        return self::response(array('messages' => $rows, 'count' => count($rows), 'server_time' => current_time('c')));
    }

    public static function mark_message_read($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;
        $message_id = absint($request['id']);
        $table = self::table('comm_deliveries');
        $updated = $wpdb->update(
            $table,
            array('read_at' => self::now_mysql(), 'opened_at' => self::now_mysql()),
            array('message_id' => $message_id, 'product_id' => $product_id),
            array('%s', '%s'),
            array('%d', '%d')
        );
        if ($updated === false) return self::error('database_error', 'ثبت وضعیت پیام انجام نشد.', 500);
        return self::response(array('message_id' => $message_id, 'read' => $updated > 0));
    }

    public static function message_event($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;
        $event = sanitize_key((string) $request->get_param('event'));
        $column = $event === 'open' ? 'opened_at' : ($event === 'click' ? 'clicked_at' : '');
        if ($column === '') return self::error('invalid_event', 'نوع رویداد معتبر نیست.', 422);
        $table = self::table('comm_deliveries');
        $updated = $wpdb->update($table, array($column => self::now_mysql()), array(
            'message_id' => absint($request['id']),
            'product_id' => $product_id,
        ), array('%s'), array('%d', '%d'));
        if ($updated === false) return self::error('database_error', 'ثبت رویداد انجام نشد.', 500);
        return self::response(array('recorded' => $updated > 0, 'event' => $event));
    }

    public static function admin_create_release($request) {
        global $wpdb;
        $version = sanitize_text_field((string) $request->get_param('version'));
        $channel = sanitize_key((string) $request->get_param('channel'));
        $mandatory = rest_sanitize_boolean($request->get_param('mandatory')) ? 1 : 0;
        $min_version = sanitize_text_field((string) $request->get_param('min_version'));
        $title = sanitize_text_field((string) $request->get_param('title'));
        $notes = wp_kses_post((string) $request->get_param('release_notes'));
        $url = esc_url_raw((string) $request->get_param('download_url'));
        $sha = strtolower(sanitize_text_field((string) $request->get_param('sha256')));
        $size = absint($request->get_param('file_size'));
        $status = sanitize_key((string) $request->get_param('status'));
        $rollout = min(100, max(1, absint($request->get_param('rollout_percent') ?: 100)));

        if ($version === '' || !preg_match('/^[0-9]+(\.[0-9A-Za-z-]+){1,3}$/', $version)) {
            return self::error('invalid_version', 'شماره نسخه معتبر نیست.', 422);
        }
        if (!in_array($channel, array('stable', 'beta'), true)) $channel = 'stable';
        if (!in_array($status, array('draft', 'published', 'paused'), true)) $status = 'draft';
        if (!$url || !preg_match('#^https://#i', $url)) return self::error('invalid_download_url', 'لینک دانلود باید HTTPS باشد.', 422);
        if ($sha !== '' && !preg_match('/^[a-f0-9]{64}$/', $sha)) return self::error('invalid_sha256', 'هش SHA-256 معتبر نیست.', 422);

        $table = self::table('comm_releases');
        $ok = $wpdb->insert($table, array(
            'version' => $version,
            'channel' => $channel,
            'mandatory' => $mandatory,
            'min_version' => $min_version !== '' ? $min_version : '0.0.0',
            'title' => $title,
            'release_notes' => $notes,
            'download_url' => $url,
            'sha256' => $sha,
            'file_size' => $size,
            'status' => $status,
            'rollout_percent' => $rollout,
            'published_at' => $status === 'published' ? self::now_mysql() : null,
            'created_by' => get_current_user_id(),
            'created_at' => self::now_mysql(),
        ));
        if (!$ok) return self::error('database_error', 'ذخیره نسخه انجام نشد.', 500);
        return self::response(array('release_id' => (int) $wpdb->insert_id, 'version' => $version, 'status' => $status), 201);
    }

    public static function client_heartbeat($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;

        $device_id = sanitize_text_field((string) $request->get_param('device_id'));
        $app_version = sanitize_text_field((string) $request->get_param('app_version'));
        $channel = sanitize_key((string) $request->get_param('channel'));
        $os_version = sanitize_text_field((string) $request->get_param('os_version'));
        if ($device_id === '' || $app_version === '') {
            return self::error('missing_client_fields', 'شناسه دستگاه و نسخه نرم‌افزار الزامی است.', 422);
        }
        if (!in_array($channel, array('stable', 'beta'), true)) $channel = 'stable';
        $table = self::table('comm_clients');
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE product_id = %d AND device_id = %s LIMIT 1",
            $product_id, $device_id
        ));
        $data = array(
            'product_id' => $product_id,
            'device_id' => substr($device_id, 0, 100),
            'app_version' => substr($app_version, 0, 40),
            'channel' => $channel,
            'os_version' => substr($os_version, 0, 100),
            'last_seen' => self::now_mysql(),
        );
        if ($existing) {
            $wpdb->update($table, $data, array('id' => (int) $existing));
        } else {
            $data['created_at'] = self::now_mysql();
            $wpdb->insert($table, $data);
        }
        return self::response(array('registered' => true, 'product_id' => $product_id, 'server_time' => current_time('c')));
    }

    public static function check_update($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;

        $current = sanitize_text_field((string) $request->get_param('current_version'));
        $channel = sanitize_key((string) $request->get_param('channel'));
        if ($current === '') return self::error('missing_version', 'نسخه نصب‌شده ارسال نشده است.', 422);
        if (!in_array($channel, array('stable', 'beta'), true)) $channel = 'stable';

        $table = self::table('comm_releases');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE channel = %s AND status = 'published'
             ORDER BY published_at DESC, id DESC LIMIT 100",
            $channel
        ), ARRAY_A);
        usort($rows, function ($a, $b) {
            return version_compare((string) $b['version'], (string) $a['version']);
        });

        $chosen = null;
        foreach ($rows as $release) {
            if (version_compare($current, $release['version'], '<')) {
                $chosen = $release;
                break;
            }
        }
        if (!$chosen) return self::response(array('update_available' => false, 'current_version' => $current, 'channel' => $channel));

        $rollout = min(100, max(1, (int) $chosen['rollout_percent']));
        $bucket = (int) (sprintf('%u', crc32((int) $chosen['id'] . ':' . $product_id)) % 100);
        if ($rollout < 100 && $bucket >= $rollout) {
            return self::response(array(
                'update_available' => false,
                'rollout_pending' => true,
                'current_version' => $current,
                'channel' => $channel,
                'rollout_percent' => $rollout,
            ));
        }

        $release = array(
            'id' => (int) $chosen['id'],
            'version' => $chosen['version'],
            'title' => $chosen['title'],
            'mandatory' => (bool) $chosen['mandatory'],
            'min_version' => $chosen['min_version'],
            'release_notes' => $chosen['release_notes'],
            'download_url' => $chosen['download_url'],
            'sha256' => $chosen['sha256'],
            'file_size' => (int) $chosen['file_size'],
            'rollout_percent' => (int) $chosen['rollout_percent'],
            'channel' => $chosen['channel'],
        );
        $below_min = version_compare($current, $chosen['min_version'], '<');
        return self::response(array(
            'update_available' => true,
            'must_update' => (bool) $chosen['mandatory'] || $below_min,
            'current_version' => $current,
            'release' => $release,
            'server_time' => current_time('c'),
        ));
    }

    /**
     * Return published releases for the authenticated operator's own gamenet.
     * The client may use this endpoint for release history; update decisions
     * are still made by check_update().
     */
    public static function get_releases($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;

        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;

        $channel = sanitize_key((string) $request->get_param('channel'));
        if (!in_array($channel, array('stable', 'beta'), true)) $channel = 'stable';

        $table = self::table('comm_releases');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, version, channel, mandatory, min_version, title, release_notes,
                    download_url, sha256, file_size, rollout_percent, published_at
             FROM {$table}
             WHERE channel = %s AND status = 'published'
             ORDER BY published_at DESC, id DESC
             LIMIT 100",
            $channel
        ), ARRAY_A);

        $releases = array();
        foreach ($rows as $row) {
            $releases[] = array(
                'id' => (int) $row['id'],
                'version' => (string) $row['version'],
                'channel' => (string) $row['channel'],
                'mandatory' => (bool) $row['mandatory'],
                'min_version' => (string) $row['min_version'],
                'title' => (string) $row['title'],
                'release_notes' => (string) $row['release_notes'],
                'download_url' => (string) $row['download_url'],
                'sha256' => (string) $row['sha256'],
                'file_size' => (int) $row['file_size'],
                'rollout_percent' => (int) $row['rollout_percent'],
                'published_at' => (string) $row['published_at'],
            );
        }

        return self::response(array(
            'releases' => $releases,
            'count' => count($releases),
            'channel' => $channel,
        ));
    }

    /**
     * Return only devices belonging to the authenticated operator's gamenet.
     */
    public static function get_devices($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;

        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;

        $table = self::table('comm_clients');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, product_id, device_id, app_version, channel, os_version, last_seen, created_at
             FROM {$table}
             WHERE product_id = %d
             ORDER BY last_seen DESC
             LIMIT 300",
            $product_id
        ), ARRAY_A);

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['product_id'] = (int) $row['product_id'];
        }
        unset($row);

        return self::response(array(
            'devices' => $rows,
            'count' => count($rows),
            'product_id' => $product_id,
        ));
    }

    public static function create_ticket($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;

        $subject = sanitize_text_field((string) $request->get_param('subject'));
        $category = sanitize_key((string) $request->get_param('category'));
        $priority = sanitize_key((string) $request->get_param('priority'));
        $body = sanitize_textarea_field((string) $request->get_param('body'));
        if ($subject === '' || $body === '') return self::error('missing_ticket_fields', 'موضوع و متن درخواست الزامی است.', 422);
        if (!in_array($category, array('software', 'booking', 'account', 'payment', 'suggestion', 'other'), true)) $category = 'other';
        if (!in_array($priority, array('low', 'normal', 'high', 'critical'), true)) $priority = 'normal';

        $tickets = self::table('comm_tickets');
        $now = self::now_mysql();
        $ok = $wpdb->insert($tickets, array(
            'product_id' => $product_id,
            'user_id' => $user->ID,
            'subject' => $subject,
            'category' => $category,
            'priority' => $priority,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ));
        if (!$ok) return self::error('database_error', 'ثبت تیکت انجام نشد.', 500);
        $ticket_id = (int) $wpdb->insert_id;
        $wpdb->insert(self::table('comm_ticket_messages'), array(
            'ticket_id' => $ticket_id,
            'sender_type' => 'operator',
            'sender_id' => $user->ID,
            'body' => $body,
            'attachment_url' => '',
            'created_at' => $now,
        ));
        return self::response(array('ticket_id' => $ticket_id, 'status' => 'open'), 201);
    }

    public static function get_tickets($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;
        $tickets_table = self::table('comm_tickets');
        $messages_table = self::table('comm_ticket_messages');
        $tickets = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$tickets_table} WHERE product_id = %d ORDER BY updated_at DESC LIMIT 100",
            $product_id
        ), ARRAY_A);
        foreach ($tickets as &$ticket) {
            $ticket['id'] = (int) $ticket['id'];
            $ticket['messages'] = $wpdb->get_results($wpdb->prepare(
                "SELECT id, sender_type, sender_id, body, attachment_url, created_at
                 FROM {$messages_table} WHERE ticket_id = %d ORDER BY id ASC",
                $ticket['id']
            ), ARRAY_A);
        }
        unset($ticket);
        return self::response(array('tickets' => $tickets, 'count' => count($tickets)));
    }

    public static function reply_ticket($request) {
        global $wpdb;
        $user = self::authenticate($request);
        if (is_wp_error($user)) return $user;
        $ticket_id = absint($request['id']);
        $product_id = self::request_product_id($request);
        $access = self::product_access($user, $product_id);
        if (is_wp_error($access)) return $access;
        $tickets = self::table('comm_tickets');
        $ticket = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$tickets} WHERE id = %d AND product_id = %d",
            $ticket_id, $product_id
        ), ARRAY_A);
        if (!$ticket) return self::error('ticket_not_found', 'تیکت پیدا نشد.', 404);
        $body = sanitize_textarea_field((string) $request->get_param('body'));
        if ($body === '') return self::error('empty_reply', 'متن پاسخ خالی است.', 422);
        $now = self::now_mysql();
        $ok = $wpdb->insert(self::table('comm_ticket_messages'), array(
            'ticket_id' => $ticket_id,
            'sender_type' => 'operator',
            'sender_id' => $user->ID,
            'body' => $body,
            'attachment_url' => '',
            'created_at' => $now,
        ));
        if (!$ok) return self::error('database_error', 'ارسال پاسخ انجام نشد.', 500);
        $wpdb->update($tickets, array('status' => 'open', 'updated_at' => $now), array('id' => $ticket_id));
        return self::response(array('ticket_id' => $ticket_id, 'reply_id' => (int) $wpdb->insert_id));
    }

    public static function admin_get_tickets($request) {
        global $wpdb;
        $tickets_table = self::table('comm_tickets');
        $messages_table = self::table('comm_ticket_messages');
        $status = sanitize_key((string) $request->get_param('status'));
        $limit = min(200, max(1, absint($request->get_param('limit') ?: 100)));
        if (in_array($status, array('open', 'in_progress', 'waiting_operator', 'answered', 'closed'), true)) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$tickets_table} WHERE status = %s ORDER BY updated_at DESC LIMIT %d",
                $status, $limit
            ), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$tickets_table} ORDER BY updated_at DESC LIMIT %d",
                $limit
            ), ARRAY_A);
        }
        foreach ($rows as &$ticket) {
            $ticket['id'] = (int) $ticket['id'];
            $ticket['messages'] = $wpdb->get_results($wpdb->prepare(
                "SELECT id, sender_type, sender_id, body, attachment_url, created_at
                 FROM {$messages_table} WHERE ticket_id = %d ORDER BY id ASC",
                $ticket['id']
            ), ARRAY_A);
        }
        unset($ticket);
        return self::response(array('tickets' => $rows, 'count' => count($rows)));
    }

    public static function admin_reply_ticket($request) {
        global $wpdb;
        $ticket_id = absint($request['id']);
        $body = sanitize_textarea_field((string) $request->get_param('body'));
        if (!$ticket_id || $body === '') return self::error('invalid_reply', 'شناسه تیکت و متن پاسخ الزامی است.', 422);
        $tickets = self::table('comm_tickets');
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$tickets} WHERE id = %d", $ticket_id));
        if (!$exists) return self::error('ticket_not_found', 'تیکت پیدا نشد.', 404);
        $now = self::now_mysql();
        $ok = $wpdb->insert(self::table('comm_ticket_messages'), array(
            'ticket_id' => $ticket_id,
            'sender_type' => 'lobix',
            'sender_id' => get_current_user_id(),
            'body' => $body,
            'attachment_url' => '',
            'created_at' => $now,
        ));
        if (!$ok) return self::error('database_error', 'ثبت پاسخ پشتیبانی انجام نشد.', 500);
        $wpdb->update($tickets, array('status' => 'answered', 'updated_at' => $now), array('id' => $ticket_id));
        return self::response(array('ticket_id' => $ticket_id, 'reply_id' => (int) $wpdb->insert_id));
    }

    public static function admin_ticket_status($request) {
        global $wpdb;
        $ticket_id = absint($request['id']);
        $status = sanitize_key((string) $request->get_param('status'));
        if (!in_array($status, array('open', 'in_progress', 'waiting_operator', 'answered', 'closed'), true)) {
            return self::error('invalid_status', 'وضعیت تیکت معتبر نیست.', 422);
        }
        $updated = $wpdb->update(self::table('comm_tickets'), array(
            'status' => $status,
            'updated_at' => self::now_mysql(),
        ), array('id' => $ticket_id));
        if ($updated === false) return self::error('database_error', 'تغییر وضعیت تیکت انجام نشد.', 500);
        return self::response(array('ticket_id' => $ticket_id, 'status' => $status));
    }

    /**
     * WordPress dashboard UI for publishing and managing desktop application releases.
     */
    public static function admin_menu() {
        add_menu_page(
            'مرکز ارتباطات لابیکس',
            'مرکز ارتباطات لابیکس',
            'manage_options',
            'lobix-communication-hub',
            array(__CLASS__, 'render_admin_page'),
            'dashicons-megaphone',
            58
        );
    }

    private static function admin_page_url($args = array()) {
        return add_query_arg(
            array_merge(array('page' => 'lobix-communication-hub'), $args),
            admin_url('admin.php')
        );
    }

    private static function admin_redirect($section, $notice = '', $error = '') {
        $args = array('section' => $section);
        if ($notice !== '') $args['lobix_notice'] = $notice;
        if ($error !== '') $args['lobix_error'] = $error;
        wp_safe_redirect(self::admin_page_url($args));
        exit;
    }

    public static function handle_save_message() {
        if (!current_user_can('manage_options')) wp_die('دسترسی غیرمجاز است.');
        check_admin_referer('lobix_comm_save_message');

        global $wpdb;
        $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
        $type = sanitize_key(wp_unslash($_POST['message_type'] ?? 'notice'));
        $priority = sanitize_key(wp_unslash($_POST['priority'] ?? 'normal'));
        $body = wp_kses_post(wp_unslash($_POST['body'] ?? ''));
        $status = sanitize_key(wp_unslash($_POST['status'] ?? 'draft'));
        $starts_raw = sanitize_text_field(wp_unslash($_POST['starts_at'] ?? ''));
        $expires_raw = sanitize_text_field(wp_unslash($_POST['expires_at'] ?? ''));
        $starts_dt = $starts_raw !== '' ? date_create_from_format('Y-m-d\\TH:i', $starts_raw, wp_timezone()) : false;
        $expires_dt = $expires_raw !== '' ? date_create_from_format('Y-m-d\\TH:i', $expires_raw, wp_timezone()) : false;
        $starts = $starts_dt ? $starts_dt->format('Y-m-d H:i:s') : '';
        $expires = $expires_dt ? $expires_dt->format('Y-m-d H:i:s') : '';
        $all = !empty($_POST['audience_all']);
        $ids = isset($_POST['product_ids']) ? array_map('absint', (array) wp_unslash($_POST['product_ids'])) : array();
        $ids = array_values(array_unique(array_filter($ids)));

        if ($title === '' || trim(wp_strip_all_tags($body)) === '') {
            self::admin_redirect('messages', '', 'عنوان و متن پیام الزامی است.');
        }
        if (($starts_raw !== '' && !$starts_dt) || ($expires_raw !== '' && !$expires_dt)) {
            self::admin_redirect('messages', '', 'تاریخ شروع یا پایان نمایش معتبر نیست.');
        }
        if ($starts_dt && $expires_dt && $expires_dt < $starts_dt) {
            self::admin_redirect('messages', '', 'زمان پایان نمایش نمی‌تواند قبل از زمان شروع باشد.');
        }
        if (!in_array($type, array('notice','alert','promotion','landing','system'), true)) $type = 'notice';
        if (!in_array($priority, array('low','normal','high','critical'), true)) $priority = 'normal';
        if (!in_array($status, array('draft','published'), true)) $status = 'draft';

        if ($all) {
            $ids = get_posts(array(
                'post_type' => 'product',
                'post_status' => array('publish','private','draft','pending'),
                'numberposts' => -1,
                'fields' => 'ids',
            ));
        } else {
            $ids = array_values(array_filter($ids, function($id) {
                return get_post_type($id) === 'product';
            }));
        }
        if (!$ids) self::admin_redirect('messages', '', 'حداقل یک گیم‌نت انتخاب کنید یا ارسال به همه را فعال کنید.');

        $now = self::now_mysql();
        $ok = $wpdb->insert(self::table('comm_messages'), array(
            'title' => $title,
            'message_type' => $type,
            'priority' => $priority,
            'body' => $body,
            'content_json' => '',
            'status' => $status,
            'starts_at' => $starts !== '' ? $starts : null,
            'expires_at' => $expires !== '' ? $expires : null,
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'updated_at' => $now,
        ));
        if (!$ok) self::admin_redirect('messages', '', 'ذخیره پیام در پایگاه داده ناموفق بود.');

        $message_id = (int) $wpdb->insert_id;
        foreach ($ids as $product_id) {
            $wpdb->insert(self::table('comm_deliveries'), array(
                'message_id' => $message_id,
                'product_id' => $product_id,
                'delivered_at' => $now,
            ), array('%d','%d','%s'));
        }
        self::admin_redirect('messages', 'message_saved');
    }

    public static function handle_ticket_reply() {
        if (!current_user_can('manage_options')) wp_die('دسترسی غیرمجاز است.');
        $ticket_id = absint($_POST['ticket_id'] ?? 0);
        check_admin_referer('lobix_comm_ticket_reply_' . $ticket_id);
        $body = sanitize_textarea_field(wp_unslash($_POST['body'] ?? ''));
        if (!$ticket_id || $body === '') self::admin_redirect('support', '', 'متن پاسخ تیکت الزامی است.');

        global $wpdb;
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM " . self::table('comm_tickets') . " WHERE id=%d", $ticket_id));
        if (!$exists) self::admin_redirect('support', '', 'تیکت پیدا نشد.');
        $now = self::now_mysql();
        $ok = $wpdb->insert(self::table('comm_ticket_messages'), array(
            'ticket_id' => $ticket_id,
            'sender_type' => 'lobix',
            'sender_id' => get_current_user_id(),
            'body' => $body,
            'attachment_url' => '',
            'created_at' => $now,
        ));
        if (!$ok) self::admin_redirect('support', '', 'ثبت پاسخ انجام نشد.');
        $wpdb->update(self::table('comm_tickets'), array('status'=>'answered','updated_at'=>$now), array('id'=>$ticket_id));
        self::admin_redirect('support', 'ticket_replied');
    }

    public static function handle_ticket_status() {
        if (!current_user_can('manage_options')) wp_die('دسترسی غیرمجاز است.');
        $ticket_id = absint($_POST['ticket_id'] ?? 0);
        check_admin_referer('lobix_comm_ticket_status_' . $ticket_id);
        $status = sanitize_key(wp_unslash($_POST['status'] ?? ''));
        if (!$ticket_id || !in_array($status, array('open','in_progress','waiting_operator','answered','closed'), true)) {
            self::admin_redirect('support', '', 'وضعیت انتخاب‌شده معتبر نیست.');
        }
        global $wpdb;
        $ok = $wpdb->update(self::table('comm_tickets'), array(
            'status'=>$status, 'updated_at'=>self::now_mysql()
        ), array('id'=>$ticket_id));
        if ($ok === false) self::admin_redirect('support', '', 'تغییر وضعیت تیکت انجام نشد.');
        self::admin_redirect('support', 'ticket_status');
    }

    public static function handle_publish_release() {
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی غیرمجاز است.');
        }
        check_admin_referer('lobix_comm_publish_release');

        $version = sanitize_text_field(wp_unslash($_POST['version'] ?? ''));
        $channel = sanitize_key(wp_unslash($_POST['channel'] ?? 'stable'));
        $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
        $min_version = sanitize_text_field(wp_unslash($_POST['min_version'] ?? '0.0.0'));
        $release_notes = sanitize_textarea_field(wp_unslash($_POST['release_notes'] ?? ''));
        $mandatory = !empty($_POST['mandatory']) ? 1 : 0;
        $rollout = isset($_POST['rollout_percent']) ? absint($_POST['rollout_percent']) : 100;
        $status = sanitize_key(wp_unslash($_POST['status'] ?? 'published'));

        if ($version === '' || !preg_match('/^\d+(?:\.\d+){1,3}(?:[-+][0-9A-Za-z.-]+)?$/', $version)) {
            self::redirect_admin_error('شماره نسخه معتبر نیست. نمونه: 1.2.0');
        }
        if (!in_array($channel, array('stable', 'beta'), true)) {
            self::redirect_admin_error('کانال انتشار معتبر نیست.');
        }
        if (!in_array($status, array('draft', 'published'), true)) {
            $status = 'draft';
        }
        if ($min_version === '' || !preg_match('/^\d+(?:\.\d+){1,3}(?:[-+][0-9A-Za-z.-]+)?$/', $min_version)) {
            self::redirect_admin_error('حداقل نسخه معتبر نیست.');
        }
        if ($title === '') {
            $title = 'نسخه ' . $version;
        }
        $rollout = min(100, max(1, $rollout));

        if (empty($_FILES['release_file']) || !isset($_FILES['release_file']['error']) || (int) $_FILES['release_file']['error'] !== UPLOAD_ERR_OK) {
            self::redirect_admin_error('فایل ZIP آپدیت انتخاب نشده یا بارگذاری آن با خطا مواجه شده است.');
        }

        $file_name = sanitize_file_name((string) $_FILES['release_file']['name']);
        if (strtolower(pathinfo($file_name, PATHINFO_EXTENSION)) !== 'zip') {
            self::redirect_admin_error('فقط فایل ZIP قابل بارگذاری است.');
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $upload = wp_handle_upload($_FILES['release_file'], array(
            'test_form' => false,
            'mimes' => array('zip' => 'application/zip'),
        ));

        if (!is_array($upload) || !empty($upload['error']) || empty($upload['file']) || empty($upload['url'])) {
            $message = is_array($upload) && !empty($upload['error']) ? $upload['error'] : 'بارگذاری فایل ناموفق بود.';
            self::redirect_admin_error($message);
        }

        $real_path = $upload['file'];
        $zip_handle = is_file($real_path) ? @fopen($real_path, 'rb') : false;
        $zip_signature = $zip_handle ? fread($zip_handle, 4) : '';
        if ($zip_handle) fclose($zip_handle);
        if (!is_file($real_path) || strtolower(pathinfo($real_path, PATHINFO_EXTENSION)) !== 'zip' || !in_array($zip_signature, array("PK\x03\x04", "PK\x05\x06", "PK\x07\x08"), true)) {
            if (is_file($real_path)) {
                @unlink($real_path);
            }
            self::redirect_admin_error('فایل بارگذاری‌شده معتبر نیست.');
        }

        $sha256 = hash_file('sha256', $real_path);
        $file_size = filesize($real_path);
        if (!$sha256 || $file_size === false || $file_size <= 0) {
            @unlink($real_path);
            self::redirect_admin_error('محاسبه مشخصات فایل آپدیت انجام نشد.');
        }

        global $wpdb;
        $table = self::table('comm_releases');
        $now = self::now_mysql();

        // Avoid publishing two releases with the same version and channel.
        $existing_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE version = %s AND channel = %s LIMIT 1",
            $version,
            $channel
        ));

        $data = array(
            'version' => $version,
            'channel' => $channel,
            'mandatory' => $mandatory,
            'min_version' => $min_version,
            'title' => $title,
            'release_notes' => $release_notes,
            'download_url' => esc_url_raw($upload['url']),
            'sha256' => $sha256,
            'file_size' => (int) $file_size,
            'status' => $status,
            'rollout_percent' => $rollout,
            'published_at' => $status === 'published' ? $now : null,
            'created_by' => get_current_user_id(),
            'created_at' => $now,
        );

        if ($existing_id) {
            $ok = $wpdb->update($table, $data, array('id' => (int) $existing_id));
        } else {
            $ok = $wpdb->insert($table, $data);
        }

        if ($ok === false) {
            self::redirect_admin_error('ذخیره نسخه در پایگاه داده انجام نشد. فایل بارگذاری‌شده در رسانه‌ها باقی مانده است.');
        }

        wp_safe_redirect(self::admin_page_url(array(
            'lobix_notice' => 'release_saved',
            'release_version' => rawurlencode($version),
        )));
        exit;
    }

    public static function handle_release_status() {
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی غیرمجاز است.');
        }
        $release_id = isset($_POST['release_id']) ? absint($_POST['release_id']) : 0;
        check_admin_referer('lobix_comm_release_status_' . $release_id);

        $status = sanitize_key(wp_unslash($_POST['new_status'] ?? ''));
        if (!$release_id || !in_array($status, array('draft', 'published'), true)) {
            self::redirect_admin_error('درخواست تغییر وضعیت معتبر نیست.');
        }

        global $wpdb;
        $updated = $wpdb->update(
            self::table('comm_releases'),
            array(
                'status' => $status,
                'published_at' => $status === 'published' ? self::now_mysql() : null,
            ),
            array('id' => $release_id),
            array('%s', '%s'),
            array('%d')
        );

        if ($updated === false) {
            self::redirect_admin_error('تغییر وضعیت نسخه انجام نشد.');
        }

        wp_safe_redirect(self::admin_page_url(array('lobix_notice' => 'status_changed')));
        exit;
    }

    private static function redirect_admin_error($message) {
        wp_safe_redirect(self::admin_page_url(array('lobix_error' => rawurlencode($message))));
        exit;
    }

    public static function render_admin_page() {
        if (!current_user_can('manage_options')) wp_die('دسترسی غیرمجاز است.');
        global $wpdb;

        $section = sanitize_key(wp_unslash($_GET['section'] ?? 'overview'));
        $allowed = array('overview','messages','releases','support','devices');
        if (!in_array($section, $allowed, true)) $section = 'overview';

        $counts = array(
            'messages' => (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::table('comm_messages')),
            'releases' => (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::table('comm_releases')),
            'tickets_open' => (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::table('comm_tickets') . " WHERE status IN ('open','in_progress','waiting_operator')"),
            'devices' => (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::table('comm_clients')),
        );

        $tabs = array(
            'overview' => 'نمای کلی',
            'messages' => 'پیام‌ها و اطلاعیه‌ها',
            'releases' => 'نسخه‌ها و آپدیت‌ها',
            'support' => 'تیکت‌های پشتیبانی',
            'devices' => 'دستگاه‌های متصل',
        );

        echo '<div class="wrap lobix-hub" dir="rtl">';
        echo '<h1>مرکز ارتباطات لابیکس</h1>';
        echo '<p class="description">مدیریت یکپارچه پیام‌ها، انتشار نرم‌افزار، پشتیبانی و دستگاه‌های اپراتورها.</p>';

        if (!empty($_GET['lobix_error'])) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['lobix_error']))) . '</p></div>';
        }
        if (!empty($_GET['lobix_notice'])) {
            $notices = array(
                'release_saved'=>'نسخه با موفقیت ثبت شد.',
                'status_changed'=>'وضعیت انتشار تغییر کرد.',
                'message_saved'=>'پیام با موفقیت ثبت شد.',
                'ticket_replied'=>'پاسخ برای اپراتور ثبت شد.',
                'ticket_status'=>'وضعیت تیکت تغییر کرد.',
            );
            $key = sanitize_key(wp_unslash($_GET['lobix_notice']));
            if (isset($notices[$key])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($notices[$key]) . '</p></div>';
        }

        echo '<style>
        .lobix-hub{max-width:1450px}.lobix-tabs{display:flex;gap:7px;flex-wrap:wrap;margin:20px 0 16px}
        .lobix-tabs a{padding:10px 16px;background:#fff;border:1px solid #dcdcde;border-radius:7px;text-decoration:none;color:#242424}
        .lobix-tabs a.active{background:#1d2327;color:#fff;border-color:#1d2327}
        .lobix-panel{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:20px;margin:16px 0}
        .lobix-grid{display:grid;grid-template-columns:repeat(2,minmax(240px,1fr));gap:15px}
        .lobix-field label{display:block;font-weight:600;margin-bottom:6px}.lobix-field input[type=text],.lobix-field input[type=number],.lobix-field input[type=datetime-local],.lobix-field select,.lobix-field textarea{width:100%;max-width:none}
        .lobix-stats{display:grid;grid-template-columns:repeat(4,minmax(130px,1fr));gap:12px}
        .lobix-stat{padding:18px;border:1px solid #e0e0e0;border-radius:9px;background:#fff}.lobix-stat strong{display:block;font-size:25px;margin-top:8px}
        .lobix-table-wrap{overflow-x:auto}.lobix-hub table{min-width:720px}.lobix-hub code{direction:ltr;display:inline-block;overflow-wrap:anywhere;max-width:260px}
        .lobix-ticket{border:1px solid #ddd;border-radius:9px;padding:16px;margin:14px 0}.lobix-ticket-message{padding:10px 12px;background:#f6f7f7;border-radius:7px;margin:8px 0}
        .lobix-ticket-message.admin{background:#f0f6fc}.lobix-inline{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
        .lobix-muted{color:#646970;font-size:12px}.lobix-section-title{margin-top:0}
        @media(max-width:782px){.lobix-grid,.lobix-stats{grid-template-columns:1fr}}
        </style>';

        echo '<nav class="lobix-tabs">';
        foreach ($tabs as $key=>$label) {
            echo '<a class="' . ($section===$key?'active':'') . '" href="' . esc_url(self::admin_page_url(array('section'=>$key))) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';

        if ($section === 'overview') {
            echo '<div class="lobix-stats">';
            $stat_items = array(
                array('پیام‌ها و اطلاعیه‌ها',$counts['messages']),
                array('نسخه‌های ثبت‌شده',$counts['releases']),
                array('تیکت‌های باز',$counts['tickets_open']),
                array('دستگاه‌های شناخته‌شده',$counts['devices']),
            );
            foreach ($stat_items as $item) {
                echo '<div class="lobix-stat"><span>' . esc_html($item[0]) . '</span><strong>' . esc_html(number_format_i18n($item[1])) . '</strong></div>';
            }
            echo '</div><div class="lobix-panel"><h2 class="lobix-section-title">مدیریت ارتباط با اپراتورها</h2><p>از زبانه‌های بالا برای انتشار اطلاعیه، مدیریت نسخه‌های نرم‌افزار، پاسخ‌گویی به تیکت‌ها و مشاهده دستگاه‌های متصل استفاده کنید.</p><p class="lobix-muted">API فعلی نرم‌افزار در مسیر <code>' . esc_html(rest_url(self::NS . '/')) . '</code> حفظ شده است.</p></div>';
        }

        if ($section === 'messages') {
            $products = get_posts(array('post_type'=>'product','post_status'=>array('publish','private','draft'),'numberposts'=>-1,'orderby'=>'title','order'=>'ASC'));
            echo '<div class="lobix-panel"><h2 class="lobix-section-title">ایجاد پیام یا اطلاعیه جدید</h2>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="lobix_comm_save_message">';
            wp_nonce_field('lobix_comm_save_message');
            echo '<div class="lobix-grid">';
            echo '<div class="lobix-field"><label>عنوان پیام *</label><input type="text" name="title" required maxlength="190"></div>';
            echo '<div class="lobix-field"><label>نوع پیام</label><select name="message_type"><option value="notice">اطلاعیه</option><option value="alert">هشدار</option><option value="promotion">پیشنهاد ویژه</option><option value="landing">معرفی صفحه / کمپین</option><option value="system">پیام سیستمی</option></select></div>';
            echo '<div class="lobix-field"><label>اولویت</label><select name="priority"><option value="normal">عادی</option><option value="low">کم</option><option value="high">زیاد</option><option value="critical">بحرانی</option></select></div>';
            echo '<div class="lobix-field"><label>وضعیت انتشار</label><select name="status"><option value="published">انتشار</option><option value="draft">پیش‌نویس</option></select></div>';
            echo '<div class="lobix-field"><label>شروع نمایش (اختیاری)</label><input type="datetime-local" name="starts_at"></div>';
            echo '<div class="lobix-field"><label>پایان نمایش (اختیاری)</label><input type="datetime-local" name="expires_at"></div>';
            echo '<div class="lobix-field" style="grid-column:1/-1"><label>متن پیام *</label><textarea name="body" rows="5" required placeholder="متن اطلاعیه، توضیحات تخفیف یا لینک صفحه فرود را وارد کنید."></textarea></div>';
            echo '</div><hr><p><label><input type="checkbox" name="audience_all" value="1"> ارسال برای تمام گیم‌نت‌ها</label></p>';
            echo '<div class="lobix-field"><label>یا انتخاب گیم‌نت‌های دریافت‌کننده (برای انتخاب چندتایی Ctrl را نگه دارید)</label><select name="product_ids[]" multiple size="7" style="width:100%;max-width:600px">';
            foreach ($products as $product) echo '<option value="' . esc_attr((string)$product->ID) . '">' . esc_html($product->post_title . ' (#' . $product->ID . ')') . '</option>';
            echo '</select></div><p><button class="button button-primary button-hero" type="submit">ذخیره و ارسال پیام</button></p></form></div>';

            $messages = $wpdb->get_results("SELECT m.*, COUNT(d.id) AS recipients, SUM(d.read_at IS NOT NULL) AS reads FROM " . self::table('comm_messages') . " m LEFT JOIN " . self::table('comm_deliveries') . " d ON d.message_id=m.id GROUP BY m.id ORDER BY m.created_at DESC LIMIT 100", ARRAY_A);
            echo '<div class="lobix-panel"><h2>پیام‌های ثبت‌شده</h2><div class="lobix-table-wrap"><table class="widefat striped"><thead><tr><th>عنوان</th><th>نوع</th><th>وضعیت</th><th>دریافت‌کنندگان</th><th>خوانده‌شده</th><th>تاریخ</th></tr></thead><tbody>';
            if (!$messages) echo '<tr><td colspan="6">هنوز پیامی ثبت نشده است.</td></tr>';
            foreach ($messages as $m) {
                echo '<tr><td><strong>' . esc_html($m['title']) . '</strong><br><span class="lobix-muted">#' . (int)$m['id'] . '</span></td><td>' . esc_html($m['message_type']) . '</td><td>' . esc_html($m['status']) . '</td><td>' . (int)$m['recipients'] . '</td><td>' . (int)$m['reads'] . '</td><td>' . esc_html($m['created_at']) . '</td></tr>';
            }
            echo '</tbody></table></div></div>';
        }

        if ($section === 'releases') {
            $releases = $wpdb->get_results("SELECT * FROM " . self::table('comm_releases') . " ORDER BY created_at DESC LIMIT 200", ARRAY_A);
            echo '<div class="lobix-panel"><h2 class="lobix-section-title">بارگذاری و انتشار نسخه جدید</h2>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data"><input type="hidden" name="action" value="lobix_comm_publish_release">';
            wp_nonce_field('lobix_comm_publish_release');
            echo '<div class="lobix-grid">';
            echo '<div class="lobix-field"><label>شماره نسخه *</label><input type="text" name="version" required placeholder="مثلاً 1.2.0"></div>';
            echo '<div class="lobix-field"><label>کانال انتشار</label><select name="channel"><option value="stable">Stable - پایدار</option><option value="beta">Beta - آزمایشی</option></select></div>';
            echo '<div class="lobix-field"><label>عنوان نسخه</label><input type="text" name="title" placeholder="بهبود عملکرد و رفع خطاها"></div>';
            echo '<div class="lobix-field"><label>حداقل نسخه مجاز</label><input type="text" name="min_version" value="0.0.0" required></div>';
            echo '<div class="lobix-field"><label>درصد انتشار مرحله‌ای</label><input type="number" name="rollout_percent" min="1" max="100" value="100" required></div>';
            echo '<div class="lobix-field"><label>وضعیت اولیه</label><select name="status"><option value="published">انتشار فوری</option><option value="draft">ذخیره پیش‌نویس</option></select></div>';
            echo '<div class="lobix-field"><label>فایل ZIP برنامه *</label><input type="file" name="release_file" accept=".zip,application/zip" required><p class="lobix-muted">فایل ZIP کامل بسته انتشار را انتخاب کنید.</p></div>';
            echo '<div class="lobix-field"><label><input type="checkbox" name="mandatory" value="1"> این نسخه اجباری است</label></div>';
            echo '<div class="lobix-field" style="grid-column:1/-1"><label>توضیحات تغییرات</label><textarea name="release_notes" rows="5" placeholder="امکانات جدید، اصلاحات و تغییرات..."></textarea></div>';
            echo '</div><p><button class="button button-primary button-hero" type="submit">بارگذاری فایل و ثبت نسخه</button></p></form>';
            echo '<p class="lobix-muted">لینک دانلود، حجم فایل و SHA-256 پس از بارگذاری خودکار محاسبه و ثبت می‌شود. نصب خودکار در ویندوز همچنان به Updater داخل برنامه نیاز دارد.</p></div>';

            echo '<div class="lobix-panel"><h2>آرشیو نسخه‌ها</h2><div class="lobix-table-wrap"><table class="widefat striped"><thead><tr><th>نسخه</th><th>کانال</th><th>وضعیت</th><th>اجباری</th><th>درصد انتشار</th><th>فایل / SHA-256</th><th>عملیات</th></tr></thead><tbody>';
            if (!$releases) echo '<tr><td colspan="7">هنوز نسخه‌ای ثبت نشده است.</td></tr>';
            foreach ($releases as $r) {
                $id=(int)$r['id'];
                echo '<tr><td><strong>' . esc_html($r['version']) . '</strong><br>' . esc_html($r['title']) . '<br><span class="lobix-muted">حداقل: ' . esc_html($r['min_version']) . '</span></td>';
                echo '<td>' . esc_html(strtoupper($r['channel'])) . '</td><td>' . esc_html($r['status']) . '</td><td>' . ((int)$r['mandatory']?'بله':'خیر') . '</td><td>' . (int)$r['rollout_percent'] . '٪</td>';
                echo '<td><a href="' . esc_url($r['download_url']) . '" target="_blank" rel="noopener">دانلود فایل</a><br><code>' . esc_html($r['sha256']) . '</code><br><span class="lobix-muted">' . esc_html(size_format((int)$r['file_size'])) . '</span></td><td>';
                echo '<form class="lobix-inline" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="lobix_comm_release_status"><input type="hidden" name="release_id" value="' . $id . '">';
                wp_nonce_field('lobix_comm_release_status_' . $id);
                if ($r['status']==='published') echo '<input type="hidden" name="new_status" value="draft"><button class="button" type="submit">توقف انتشار</button>';
                else echo '<input type="hidden" name="new_status" value="published"><button class="button button-primary" type="submit">انتشار</button>';
                echo '</form></td></tr>';
            }
            echo '</tbody></table></div></div>';
        }

        if ($section === 'support') {
            $status_filter = sanitize_key(wp_unslash($_GET['ticket_status'] ?? ''));
            $valid_statuses = array('open','in_progress','waiting_operator','answered','closed');
            $where = in_array($status_filter,$valid_statuses,true) ? $wpdb->prepare(' WHERE status=%s ',$status_filter) : '';
            $tickets = $wpdb->get_results("SELECT * FROM " . self::table('comm_tickets') . $where . " ORDER BY updated_at DESC LIMIT 100", ARRAY_A);
            echo '<div class="lobix-panel"><h2 class="lobix-section-title">درخواست‌های پشتیبانی</h2><form method="get" class="lobix-inline"><input type="hidden" name="page" value="lobix-communication-hub"><input type="hidden" name="section" value="support"><label>فیلتر وضعیت</label><select name="ticket_status"><option value="">همه</option>';
            foreach ($valid_statuses as $st) echo '<option value="' . esc_attr($st) . '" ' . selected($status_filter,$st,false) . '>' . esc_html($st) . '</option>';
            echo '</select><button class="button">اعمال فیلتر</button></form>';
            if (!$tickets) echo '<p>تیکتی برای نمایش وجود ندارد.</p>';
            foreach ($tickets as $t) {
                $ticket_id=(int)$t['id'];
                $msgs=$wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::table('comm_ticket_messages') . " WHERE ticket_id=%d ORDER BY id ASC",$ticket_id),ARRAY_A);
                $product_name=get_the_title((int)$t['product_id']);
                echo '<div class="lobix-ticket"><div class="lobix-inline"><h3 style="margin:0">#' . $ticket_id . ' - ' . esc_html($t['subject']) . '</h3><span class="lobix-muted">' . esc_html($product_name ?: ('گیم‌نت #' . $t['product_id'])) . ' | ' . esc_html($t['created_at']) . '</span></div>';
                echo '<p>دسته: ' . esc_html($t['category']) . ' | اولویت: ' . esc_html($t['priority']) . ' | وضعیت: <strong>' . esc_html($t['status']) . '</strong></p>';
                foreach ($msgs as $msg) {
                    $is_admin = $msg['sender_type']==='lobix';
                    echo '<div class="lobix-ticket-message ' . ($is_admin?'admin':'') . '"><strong>' . ($is_admin?'پشتیبانی لابیکس':'اپراتور') . '</strong><div>' . nl2br(esc_html($msg['body'])) . '</div><span class="lobix-muted">' . esc_html($msg['created_at']) . '</span>';
                    if (!empty($msg['attachment_url'])) echo '<br><a href="' . esc_url($msg['attachment_url']) . '" target="_blank" rel="noopener">مشاهده پیوست</a>';
                    echo '</div>';
                }
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="lobix_comm_ticket_reply"><input type="hidden" name="ticket_id" value="' . $ticket_id . '">';
                wp_nonce_field('lobix_comm_ticket_reply_' . $ticket_id);
                echo '<textarea name="body" rows="3" required style="width:100%" placeholder="پاسخ پشتیبانی..."></textarea><p><button class="button button-primary" type="submit">ارسال پاسخ</button></p></form>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="lobix-inline"><input type="hidden" name="action" value="lobix_comm_ticket_status"><input type="hidden" name="ticket_id" value="' . $ticket_id . '">';
                wp_nonce_field('lobix_comm_ticket_status_' . $ticket_id);
                echo '<label>تغییر وضعیت</label><select name="status">';
                foreach ($valid_statuses as $st) echo '<option value="' . esc_attr($st) . '" ' . selected($t['status'],$st,false) . '>' . esc_html($st) . '</option>';
                echo '</select><button class="button" type="submit">ثبت وضعیت</button></form></div>';
            }
            echo '</div>';
        }

        if ($section === 'devices') {
            $devices = $wpdb->get_results("SELECT * FROM " . self::table('comm_clients') . " ORDER BY last_seen DESC LIMIT 300", ARRAY_A);
            echo '<div class="lobix-panel"><h2 class="lobix-section-title">دستگاه‌های شناخته‌شده نرم‌افزار اپراتوری</h2><div class="lobix-table-wrap"><table class="widefat striped"><thead><tr><th>گیم‌نت</th><th>شناسه دستگاه</th><th>نسخه برنامه</th><th>کانال</th><th>سیستم‌عامل</th><th>آخرین ارتباط</th></tr></thead><tbody>';
            if (!$devices) echo '<tr><td colspan="6">هنوز دستگاهی از طریق heartbeat ثبت نشده است.</td></tr>';
            foreach ($devices as $d) {
                $name=get_the_title((int)$d['product_id']);
                echo '<tr><td>' . esc_html($name ?: ('#'.$d['product_id'])) . '</td><td><code>' . esc_html($d['device_id']) . '</code></td><td>' . esc_html($d['app_version']) . '</td><td>' . esc_html($d['channel']) . '</td><td>' . esc_html($d['os_version']) . '</td><td>' . esc_html($d['last_seen']) . '</td></tr>';
            }
            echo '</tbody></table></div></div>';
        }

        echo '</div>';
    }

}

LOBIX_Communication_Hub_API::boot();
}
