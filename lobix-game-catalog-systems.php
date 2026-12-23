
<?php
/**
 * Plugin Name: Lobix Game Catalog & Systems Manager
 * Description: Global game library and WooCommerce game/system configuration for LOBIX.
 * Version: 3.1.0
 * Author: Lobix
 * Requires Plugins: woocommerce
 * Text Domain: lobix-game-systems
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'LOBIX_Game_Systems_Manager' ) ) {

final class LOBIX_Game_Systems_Manager {

    const VERSION       = '3.1.0';
    const CPT           = 'lobix_game';
    const MENU_SLUG     = 'lobix-game-catalog';

    const PRODUCT_GAMES = '_lobix_product_games_v2';
    const VAR_GAMES     = '_lobix_variation_games_v2';
    const VAR_COUNT     = '_lobix_system_count_v2';
    const VAR_NUMBERS   = '_lobix_system_numbers_v2';

    const MAX_SYSTEMS   = 100;
    const NONCE_ACTION  = 'lobix_save_game_systems';
    const NONCE_NAME    = 'lobix_game_systems_nonce';

    public static function init() {

        add_action(
            'init',
            array( __CLASS__, 'register_game_cpt' ),
            5
        );

        add_action(
            'admin_menu',
            array( __CLASS__, 'register_admin_menu' ),
            20
        );

        add_action(
            'admin_head',
            array( __CLASS__, 'admin_styles' )
        );

        add_filter(
            'woocommerce_product_data_tabs',
            array( __CLASS__, 'product_tabs' )
        );

        add_action(
            'woocommerce_product_data_panels',
            array( __CLASS__, 'product_panels' )
        );

        add_action(
            'woocommerce_process_product_meta',
            array( __CLASS__, 'save_product_fields' ),
            90,
            1
        );

        add_action(
            'admin_notices',
            array( __CLASS__, 'woocommerce_notice' )
        );

        add_filter(
            'manage_' . self::CPT . '_posts_columns',
            array( __CLASS__, 'game_columns' )
        );

        add_action(
            'manage_' . self::CPT . '_posts_custom_column',
            array( __CLASS__, 'game_column_content' ),
            10,
            2
        );
    }

    /* ---------------------------------------------------------
     * GAME LIBRARY
     * --------------------------------------------------------- */

    public static function register_game_cpt() {

        $labels = array(
            'name'                  => 'کتابخانه بازی‌های لابیکس',
            'singular_name'         => 'بازی',
            'menu_name'             => 'بازی‌های لابیکس',
            'name_admin_bar'        => 'بازی',
            'add_new'               => 'افزودن بازی',
            'add_new_item'          => 'افزودن بازی جدید',
            'edit_item'             => 'ویرایش بازی',
            'new_item'              => 'بازی جدید',
            'view_item'             => 'مشاهده بازی',
            'search_items'          => 'جستجوی بازی‌ها',
            'not_found'             => 'بازی‌ای پیدا نشد',
            'not_found_in_trash'    => 'بازی‌ای در زباله‌دان نیست',
            'all_items'             => 'همه بازی‌ها',
            'featured_image'        => 'تصویر بازی',
            'set_featured_image'    => 'انتخاب تصویر بازی',
            'remove_featured_image' => 'حذف تصویر بازی',
            'use_featured_image'    => 'استفاده به‌عنوان تصویر بازی',
        );

        register_post_type(
            self::CPT,
            array(
                'labels'              => $labels,
                'public'              => false,
                'publicly_queryable'  => false,
                'exclude_from_search' => true,
                'show_ui'             => true,
                'show_in_menu'        => false,
                'show_in_admin_bar'   => true,
                'menu_position'       => 56,
                'menu_icon'           => 'dashicons-games',
                'supports'            => array( 'title', 'thumbnail' ),
                'has_archive'         => false,
                'rewrite'             => false,
                'query_var'           => false,
                'show_in_rest'        => false,
                'capability_type'     => 'post',
                'map_meta_cap'        => true,
            )
        );
    }

    public static function register_admin_menu() {

        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        add_menu_page(
            'کتابخانه بازی‌های لابیکس',
            'بازی‌های لابیکس',
            'manage_options',
            self::MENU_SLUG,
            array( __CLASS__, 'render_catalog_page' ),
            'dashicons-games',
            56
        );

        add_submenu_page(
            self::MENU_SLUG,
            'همه بازی‌ها',
            'همه بازی‌ها',
            'manage_options',
            self::MENU_SLUG,
            array( __CLASS__, 'render_catalog_page' )
        );

        add_submenu_page(
            self::MENU_SLUG,
            'افزودن بازی جدید',
            'افزودن بازی جدید',
            'manage_options',
            'lobix-game-add',
            array( __CLASS__, 'redirect_add_game' )
        );
    }

    public static function redirect_add_game() {

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die(
                esc_html__(
                    'شما اجازه انجام این کار را ندارید.',
                    'lobix-game-systems'
                )
            );
        }

        wp_safe_redirect(
            admin_url( 'post-new.php?post_type=' . self::CPT )
        );

        exit;
    }

    public static function render_catalog_page() {

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die(
                esc_html__(
                    'شما اجازه دسترسی به این صفحه را ندارید.',
                    'lobix-game-systems'
                )
            );
        }

        $games = get_posts(
            array(
                'post_type'       => self::CPT,
                'post_status'     => array(
                    'publish',
                    'draft',
                    'pending',
                    'private',
                ),
                'posts_per_page'  => 100,
                'orderby'         => 'title',
                'order'           => 'ASC',
                'suppress_filters' => true,
            )
        );

        $add_url = admin_url(
            'post-new.php?post_type=' . self::CPT
        );

        $list_url = admin_url(
            'edit.php?post_type=' . self::CPT
        );
        ?>

        <div class="wrap lobix-catalog-wrap" dir="rtl">

            <h1 class="wp-heading-inline">
                کتابخانه بازی‌های لابیکس
            </h1>

            <a
                class="page-title-action"
                href="<?php echo esc_url( $add_url ); ?>"
            >
                افزودن بازی جدید
            </a>

            <hr class="wp-header-end">

            <p>
                از این بخش بازی‌های مرکزی لابیکس را مدیریت کن.
                بازی باید منتشر شده باشد تا در ویرایش محصولات ووکامرس
                قابل انتخاب باشد.
            </p>

            <p>
                <a class="button" href="<?php echo esc_url( $list_url ); ?>">
                    باز کردن فهرست کامل و ابزارهای وردپرس
                </a>
            </p>

            <?php if ( empty( $games ) ) : ?>

                <div class="notice notice-info inline">
                    <p>
                        هنوز بازی‌ای ثبت نشده است.
                        برای شروع روی «افزودن بازی جدید» کلیک کن.
                    </p>
                </div>

            <?php else : ?>

                <table class="widefat striped lobix-games-table">

                    <thead>
                        <tr>
                            <th class="lobix-thumb-col">تصویر</th>
                            <th>نام بازی</th>
                            <th>وضعیت</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php
                    foreach ( $games as $game ) :

                        $edit_url = get_edit_post_link(
                            $game->ID,
                            'raw'
                        );

                        $status_labels = array(
                            'publish' => 'منتشرشده',
                            'draft'   => 'پیش‌نویس',
                            'pending' => 'در انتظار بررسی',
                            'private' => 'خصوصی',
                        );

                        $thumb = get_the_post_thumbnail(
                            $game->ID,
                            array( 52, 52 ),
                            array(
                                'style' => 'width:52px;height:52px;object-fit:cover;border-radius:5px;',
                            )
                        );
                        ?>

                        <tr>

                            <td>
                                <?php
                                echo $thumb
                                    ? wp_kses_post( $thumb )
                                    : '<span class="lobix-no-thumb dashicons dashicons-games"></span>';
                                ?>
                            </td>

                            <td>
                                <strong>
                                    <?php echo esc_html( get_the_title( $game ) ); ?>
                                </strong>
                            </td>

                            <td>
                                <?php
                                echo esc_html(
                                    isset( $status_labels[ $game->post_status ] )
                                        ? $status_labels[ $game->post_status ]
                                        : $game->post_status
                                );
                                ?>
                            </td>

                            <td>
                                <?php if ( $edit_url ) : ?>
                                    <a href="<?php echo esc_url( $edit_url ); ?>">
                                        ویرایش
                                    </a>
                                <?php endif; ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            <?php endif; ?>

        </div>

        <?php
    }

    /* ---------------------------------------------------------
     * ADMIN CSS
     *
     * The layout of the product panels intentionally follows
     * the original 2.4.0 interface.
     * --------------------------------------------------------- */

    public static function admin_styles() {

        if ( ! is_admin() ) {
            return;
        }

        $screen = function_exists( 'get_current_screen' )
            ? get_current_screen()
            : null;

        if ( ! $screen ) {
            return;
        }

        $is_product = (
            'product' === $screen->id ||
            'edit-product' === $screen->id
        );

        $is_catalog = (
            self::MENU_SLUG === $screen->id ||
            self::CPT === $screen->id ||
            'edit-' . self::CPT === $screen->id
        );

        if ( ! $is_product && ! $is_catalog ) {
            return;
        }

        ?>

        <style>

            .lobix-catalog-wrap {
                max-width: 1100px;
            }

            .lobix-games-table th,
            .lobix-games-table td {
                vertical-align: middle;
            }

            .lobix-thumb-col {
                width: 76px;
            }

            .lobix-no-thumb {
                display: inline-flex;
                width: 52px;
                height: 52px;
                align-items: center;
                justify-content: center;
                background: #f0f0f1;
                border-radius: 5px;
            }

            /*
             * WooCommerce tab geometry:
             * Keep the original panel structure and prevent
             * admin styles from collapsing the content.
             */

            #woocommerce-product-data .panel-wrap > #lobix_gamenet_games_panel,
            #woocommerce-product-data .panel-wrap > #lobix_gamenet_systems_panel,
            #woocommerce-product-data #lobix_gamenet_games_panel,
            #woocommerce-product-data #lobix_gamenet_systems_panel {

                direction: rtl !important;
                text-align: right !important;

                float: none !important;
                clear: both !important;

                position: relative !important;
                inset: auto !important;

                width: auto !important;
                max-width: 100% !important;
                min-width: 0 !important;

                margin: 0 !important;
                padding: 0 !important;

                box-sizing: border-box !important;
                overflow: visible !important;
            }

            #woocommerce-product-data #lobix_gamenet_games_panel *,
            #woocommerce-product-data #lobix_gamenet_systems_panel *,
            #woocommerce-product-data #lobix_gamenet_games_panel,
            #woocommerce-product-data #lobix_gamenet_systems_panel {

                box-sizing: border-box !important;
            }

            #woocommerce-product-data #lobix_gamenet_games_panel > .options_group,
            #woocommerce-product-data #lobix_gamenet_systems_panel > .options_group {

                display: block !important;

                float: none !important;

                width: auto !important;
                max-width: 100% !important;
                min-width: 0 !important;

                margin: 0 !important;
                padding: 16px !important;

                border: 0 !important;
                overflow: visible !important;

                box-sizing: border-box !important;
            }

            /* Variation cards */

            #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-variation-card {

                display: block !important;

                float: none !important;
                clear: both !important;

                position: relative !important;
                inset: auto !important;

                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;

                margin: 14px 0 !important;
                padding: 14px !important;

                overflow: hidden !important;

                direction: rtl !important;

                box-sizing: border-box !important;
            }

            /* System count and exact numbers */

            #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-system-fields {

                display: grid !important;

                grid-template-columns:
                    minmax(0, 1fr)
                    minmax(0, 1.5fr) !important;

                gap: 14px !important;

                align-items: start !important;

                direction: rtl !important;

                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;

                margin: 0 !important;

                box-sizing: border-box !important;
            }

            #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-field {

                display: block !important;

                float: none !important;
                clear: none !important;

                position: static !important;

                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;

                margin: 0 !important;
                padding: 0 !important;

                text-align: right !important;

                white-space: normal !important;
                overflow-wrap: anywhere !important;

                box-sizing: border-box !important;
            }

            #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-field input[type="number"],
            #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-field input[type="text"] {

                display: block !important;

                float: none !important;

                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;

                height: 38px !important;

                margin: 7px 0 0 !important;
                padding: 6px 10px !important;

                direction: ltr !important;
                text-align: right !important;

                box-sizing: border-box !important;
            }

            /* Game options */

            #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-game-options {

                display: flex !important;

                flex-wrap: wrap !important;

                align-items: stretch !important;

                gap: 8px !important;

                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;

                direction: rtl !important;

                box-sizing: border-box !important;
            }

            #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-game-option {

                display: inline-flex !important;

                float: none !important;

                align-items: center !important;

                gap: 7px !important;

                width: auto !important;
                max-width: 100% !important;
                min-width: 0 !important;

                margin: 0 !important;

                white-space: normal !important;
                overflow-wrap: anywhere !important;

                box-sizing: border-box !important;
            }

            #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-game-option input[type="checkbox"],
            #woocommerce-product-data #lobix_gamenet_games_panel .lobix-product-game input[type="checkbox"] {

                flex: 0 0 auto !important;

                width: auto !important;
                max-width: none !important;

                margin: 0 !important;
            }

            /* Product game selection */

            #woocommerce-product-data #lobix_gamenet_games_panel .lobix-product-games-grid {

                display: grid !important;

                grid-template-columns:
                    repeat(2, minmax(0, 1fr)) !important;

                gap: 10px !important;

                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;

                direction: rtl !important;

                box-sizing: border-box !important;
            }

            #woocommerce-product-data #lobix_gamenet_games_panel .lobix-product-game {

                display: flex !important;

                float: none !important;

                align-items: center !important;

                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;

                margin: 0 !important;

                white-space: normal !important;
                overflow-wrap: anywhere !important;

                box-sizing: border-box !important;
            }

            #woocommerce-product-data #lobix_gamenet_games_panel img,
            #woocommerce-product-data #lobix_gamenet_systems_panel img {

                max-width: 100%;
                height: auto;

                object-fit: cover;

                flex-shrink: 0;
            }

            @media (max-width: 1200px) {

                #woocommerce-product-data #lobix_gamenet_systems_panel .lobix-system-fields,
                #woocommerce-product-data #lobix_gamenet_games_panel .lobix-product-games-grid {

                    grid-template-columns:
                        minmax(0, 1fr) !important;
                }
            }

        </style>

        <?php
    }

    public static function woocommerce_notice() {

        if (
            ! current_user_can( 'manage_options' ) ||
            class_exists( 'WooCommerce' )
        ) {
            return;
        }

        echo '<div class="notice notice-error"><p>افزونه «مدیریت بازی‌ها و سیستم‌های لابیکس» برای نمایش تنظیمات محصول به ووکامرس نیاز دارد. لطفاً ووکامرس را فعال کن.</p></div>';
    }

    /* ---------------------------------------------------------
     * WOOCOMMERCE TABS
     * --------------------------------------------------------- */

    public static function product_tabs( $tabs ) {

        $tabs['lobix_gamenet_games'] = array(
            'label'    => 'بازی‌های گیمنت',
            'target'   => 'lobix_gamenet_games_panel',
            'class'    => array(
                'show_if_simple',
                'show_if_variable',
            ),
            'priority' => 76,
        );

        $tabs['lobix_gamenet_systems'] = array(
            'label'    => 'سیستم‌ها',
            'target'   => 'lobix_gamenet_systems_panel',
            'class'    => array(
                'show_if_variable',
                'show_if_simple',
            ),
            'priority' => 77,
        );

        return $tabs;
    }

    /* ---------------------------------------------------------
     * HELPERS
     * --------------------------------------------------------- */

    private static function get_games() {

        return get_posts(
            array(
                'post_type'        => self::CPT,
                'post_status'      => 'publish',
                'posts_per_page'   => -1,
                'orderby'          => 'title',
                'order'            => 'ASC',
                'suppress_filters' => true,
            )
        );
    }

    private static function normalize_game_ids( $ids, $published_only = true ) {

        if ( ! is_array( $ids ) ) {
            return array();
        }

        $normalized = array();

        foreach ( $ids as $raw_id ) {

            $game_id = absint( $raw_id );

            if ( ! $game_id ) {
                continue;
            }

            if ( self::CPT !== get_post_type( $game_id ) ) {
                continue;
            }

            if (
                $published_only &&
                'publish' !== get_post_status( $game_id )
            ) {
                continue;
            }

            $normalized[] = $game_id;
        }

        return array_values(
            array_unique( $normalized )
        );
    }

    /**
     * Parse system numbers without stripping line breaks before splitting.
     */
    private static function parse_system_numbers( $raw_numbers ) {

        if ( ! is_scalar( $raw_numbers ) ) {
            return array();
        }

        $raw_numbers = (string) $raw_numbers;

        if ( '' === trim( $raw_numbers ) ) {
            return array();
        }

        $parts = preg_split(
            '/[,،;؛\r\n]+/u',
            $raw_numbers
        );

        if ( ! is_array( $parts ) ) {
            return array();
        }

        $result = array();
        $seen   = array();

        foreach ( $parts as $part ) {

            $part = sanitize_text_field( trim( $part ) );

            if ( '' === $part ) {
                continue;
            }

            if ( strlen( $part ) > 64 ) {
                $part = substr( $part, 0, 64 );
            }

            $key = function_exists( 'mb_strtolower' )
                ? mb_strtolower( $part, 'UTF-8' )
                : strtolower( $part );

            if ( isset( $seen[ $key ] ) ) {
                continue;
            }

            $seen[ $key ] = true;
            $result[]     = $part;

            if ( count( $result ) >= self::MAX_SYSTEMS ) {
                break;
            }
        }

        return $result;
    }

    /**
     * Read the saved product configuration.
     *
     * This method is read-only and does not modify metadata.
     */
    public static function get_product_configuration( $product_id ) {

        $product_id = absint( $product_id );

        if (
            ! $product_id ||
            'product' !== get_post_type( $product_id )
        ) {
            return array();
        }

        $product_games = self::normalize_game_ids(
            get_post_meta(
                $product_id,
                self::PRODUCT_GAMES,
                true
            )
        );

        $configuration = array(
            'product_id'   => $product_id,
            'product_games' => $product_games,
            'variations'   => array(),
        );

        if ( ! function_exists( 'wc_get_product' ) ) {
            return $configuration;
        }

        $product = wc_get_product( $product_id );

        if ( ! $product || ! $product->is_type( 'variable' ) ) {
            return $configuration;
        }

        foreach ( $product->get_children() as $variation_id ) {

            $variation_id = absint( $variation_id );

            if (
                ! $variation_id ||
                'product_variation' !== get_post_type( $variation_id ) ||
                (int) wp_get_post_parent_id( $variation_id ) !== $product_id
            ) {
                continue;
            }

            $count = absint(
                get_post_meta(
                    $variation_id,
                    self::VAR_COUNT,
                    true
                )
            );

            $raw_numbers = get_post_meta(
                $variation_id,
                self::VAR_NUMBERS,
                true
            );

            $numbers = self::parse_system_numbers(
                $raw_numbers
            );

            if ( ! empty( $numbers ) ) {
                $count = count( $numbers );
            }

            if ( $count < 1 ) {
                $count = 1;
            }

            $count = min(
                self::MAX_SYSTEMS,
                $count
            );

            $game_ids = self::normalize_game_ids(
                get_post_meta(
                    $variation_id,
                    self::VAR_GAMES,
                    true
                )
            );

            $configuration['variations'][] = array(
                'variation_id' => $variation_id,
                'count'        => $count,
                'numbers'      => $numbers,
                'game_ids'     => $game_ids,
            );
        }

        return $configuration;
    }

    /* ---------------------------------------------------------
     * PRODUCT PANELS
     * --------------------------------------------------------- */

    public static function product_panels() {

        global $post;

        if (
            ! $post ||
            'product' !== $post->post_type ||
            ! function_exists( 'wc_get_product' )
        ) {
            return;
        }

        $all_games = self::get_games();

        $selected_games = self::normalize_game_ids(
            get_post_meta(
                $post->ID,
                self::PRODUCT_GAMES,
                true
            )
        );

        ?>

        <!-- PRODUCT GAMES PANEL -->

        <div
            id="lobix_gamenet_games_panel"
            class="panel woocommerce_options_panel hidden"
            dir="rtl"
        >

            <div class="options_group">

                <?php
                wp_nonce_field(
                    self::NONCE_ACTION,
                    self::NONCE_NAME
                );
                ?>

                <input
                    type="hidden"
                    name="lobix_product_games_present"
                    value="1"
                >

                <h3 style="margin-top:0;">
                    بازی‌هایی که این گیمنت دارد
                </h3>

                <p class="description">
                    بازی‌ها را ابتدا از منوی «بازی‌های لابیکس» در پنل
                    وردپرس ایجاد و منتشر کن؛ سپس بازی‌های موجود در این
                    گیمنت را اینجا انتخاب کن.
                </p>

                <?php if ( empty( $all_games ) ) : ?>

                    <p>
                        هنوز بازی منتشرشده‌ای در کتابخانه نیست.
                    </p>

                    <?php if ( current_user_can( 'manage_options' ) ) : ?>

                        <p>
                            <a
                                class="button button-primary"
                                href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . self::CPT ) ); ?>"
                            >
                                افزودن بازی جدید
                            </a>
                        </p>

                    <?php endif; ?>

                <?php else : ?>

                    <div class="lobix-product-games-grid">

                    <?php foreach ( $all_games as $game ) :

                        $image = get_the_post_thumbnail_url(
                            $game->ID,
                            'thumbnail'
                        );

                        ?>

                        <label
                            class="lobix-product-game"
                            style="display:flex;align-items:center;gap:10px;border:1px solid #dcdcde;border-radius:6px;background:#fff;padding:10px;min-height:70px;"
                        >

                            <input
                                type="checkbox"
                                name="lobix_product_games[]"
                                value="<?php echo esc_attr( $game->ID ); ?>"
                                <?php checked( in_array( (int) $game->ID, $selected_games, true ) ); ?>
                            >

                            <?php if ( $image ) : ?>

                                <img
                                    src="<?php echo esc_url( $image ); ?>"
                                    alt=""
                                    style="width:48px;height:48px;object-fit:cover;border-radius:4px;flex:0 0 48px;"
                                >

                            <?php else : ?>

                                <span
                                    class="lobix-no-thumb"
                                    style="width:48px;height:48px;flex:0 0 48px;"
                                >
                                    <span class="dashicons dashicons-games"></span>
                                </span>

                            <?php endif; ?>

                            <span style="font-weight:600;min-width:0;">
                                <?php echo esc_html( get_the_title( $game->ID ) ); ?>
                            </span>

                        </label>

                    <?php endforeach; ?>

                    </div>

                <?php endif; ?>

                <p
                    class="description"
                    style="margin-top:14px;"
                >
                    بعد از تغییر انتخاب‌ها، محصول را ذخیره یا به‌روزرسانی کن.
                </p>

            </div>

        </div>

        <!-- SYSTEMS PANEL -->

        <div
            id="lobix_gamenet_systems_panel"
            class="panel woocommerce_options_panel hidden"
            dir="rtl"
        >

            <div class="options_group">

                <h3 style="margin-top:0;">
                    شماره سیستم‌ها و بازی‌های هر متغیر
                </h3>

                <p class="description">
                    برای تنظیم جداگانه VIP، CIP و موارد مشابه،
                    محصول باید متغیر باشد. شماره‌ها را با ویرگول جدا کن؛
                    اگر شماره‌ها را وارد نکنی، از ۱ تا تعداد سیستم ساخته می‌شود.
                </p>

                <?php

                $product_obj = wc_get_product( $post->ID );

                if (
                    $product_obj &&
                    $product_obj->is_type( 'variable' )
                ) :

                    $variation_ids = $product_obj->get_children();

                    if ( empty( $variation_ids ) ) :

                        ?>

                        <p>
                            هنوز متغیری ساخته نشده است. در تب «ویژگی‌ها»
                            ویژگی نوع سیستم را برای متغیرها فعال کن و
                            سپس متغیرها را بساز.
                        </p>

                    <?php else :

                        foreach ( $variation_ids as $variation_id ) :

                            $variation_id = absint( $variation_id );

                            if (
                                ! $variation_id ||
                                'product_variation' !== get_post_type( $variation_id ) ||
                                (int) wp_get_post_parent_id( $variation_id ) !== (int) $post->ID
                            ) {
                                continue;
                            }

                            $variation = wc_get_product( $variation_id );

                            if ( ! $variation ) {
                                continue;
                            }

                            $attrs = wc_get_formatted_variation(
                                $variation,
                                true,
                                false,
                                true
                            );

                            if ( ! $attrs ) {
                                $attrs = $variation->get_name();
                            }

                            $count = get_post_meta(
                                $variation_id,
                                self::VAR_COUNT,
                                true
                            );

                            $numbers = get_post_meta(
                                $variation_id,
                                self::VAR_NUMBERS,
                                true
                            );

                            $chosen = self::normalize_game_ids(
                                get_post_meta(
                                    $variation_id,
                                    self::VAR_GAMES,
                                    true
                                )
                            );

                            if ( '' === $count || 0 === absint( $count ) ) {
                                $count = 1;
                            }

                            if ( ! is_string( $numbers ) ) {
                                $numbers = '';
                            }

                            /*
                             * Show both:
                             * 1. Games selected at product level.
                             * 2. Previously selected variation games.
                             *
                             * This prevents old variation selections from
                             * becoming invisible in the admin interface.
                             */

                            $available_game_ids = array_unique(
                                array_merge(
                                    $selected_games,
                                    $chosen
                                )
                            );

                            $available_games = array();

                            foreach ( $all_games as $game ) {

                                if (
                                    in_array(
                                        (int) $game->ID,
                                        $available_game_ids,
                                        true
                                    )
                                ) {
                                    $available_games[] = $game;
                                }
                            }

                            ?>

                            <section
                                class="lobix-variation-card"
                                style="border:1px solid #dcdcde;background:#fff;border-radius:7px;margin:14px 0;padding:14px;"
                            >

                                <input
                                    type="hidden"
                                    name="lobix_variation_present[<?php echo esc_attr( $variation_id ); ?>]"
                                    value="1"
                                >

                                <input
                                    type="hidden"
                                    name="lobix_variation_games_present[<?php echo esc_attr( $variation_id ); ?>]"
                                    value="1"
                                >

                                <h4
                                    style="margin:0 0 12px;font-size:14px;overflow-wrap:anywhere;"
                                >

                                    <?php
                                    echo wp_kses_post( $attrs );
                                    ?>

                                    <span
                                        style="color:#646970;font-weight:normal;"
                                    >
                                        (شناسه متغیر:
                                        <?php echo esc_html( $variation_id ); ?>)
                                    </span>

                                </h4>

                                <div class="lobix-system-fields">

                                    <label class="lobix-field">

                                        تعداد سیستم‌ها

                                        <input
                                            type="number"
                                            min="1"
                                            max="100"
                                            step="1"
                                            name="lobix_system_count[<?php echo esc_attr( $variation_id ); ?>]"
                                            value="<?php echo esc_attr( absint( $count ) ); ?>"
                                        >

                                    </label>

                                    <label class="lobix-field">

                                        شماره‌های دقیق سیستم (اختیاری)

                                        <input
                                            type="text"
                                            dir="auto"
                                            name="lobix_system_numbers[<?php echo esc_attr( $variation_id ); ?>]"
                                            value="<?php echo esc_attr( $numbers ); ?>"
                                            placeholder="مثلاً 1,2,3,VIP-1,VIP-2"
                                        >

                                        <span
                                            class="description"
                                            style="display:block;margin-top:5px;"
                                        >
                                            نمونه: 1, 2, 3 یا VIP-1, VIP-2.
                                            اگر این فیلد پر شود، تعداد سیستم‌ها
                                            با تعداد شماره‌های یکتا هماهنگ می‌شود.
                                        </span>

                                    </label>

                                </div>

                                <div style="margin-top:14px;min-width:0;">

                                    <strong>
                                        بازی‌های قابل اجرا روی این نوع سیستم
                                    </strong>

                                    <?php if ( empty( $available_games ) ) : ?>

                                        <p class="description">
                                            ابتدا در تب «بازی‌های گیمنت»
                                            بازی‌ها را انتخاب و محصول را ذخیره کن.
                                        </p>

                                    <?php else : ?>

                                        <div
                                            class="lobix-game-options"
                                            style="margin-top:8px;"
                                        >

                                        <?php foreach ( $available_games as $game ) :

                                            $image = get_the_post_thumbnail_url(
                                                $game->ID,
                                                'thumbnail'
                                            );

                                            $is_legacy = ! in_array(
                                                (int) $game->ID,
                                                $selected_games,
                                                true
                                            );

                                            ?>

                                            <label
                                                class="lobix-game-option"
                                                style="border:1px solid #dcdcde;border-radius:5px;background:#f6f7f7;padding:7px 9px;"
                                            >

                                                <input
                                                    type="checkbox"
                                                    name="lobix_variation_games[<?php echo esc_attr( $variation_id ); ?>][]"
                                                    value="<?php echo esc_attr( $game->ID ); ?>"
                                                    <?php checked( in_array( (int) $game->ID, $chosen, true ) ); ?>
                                                >

                                                <?php if ( $image ) : ?>

                                                    <img
                                                        src="<?php echo esc_url( $image ); ?>"
                                                        alt=""
                                                        style="width:30px;height:30px;object-fit:cover;border-radius:3px;flex:0 0 30px;"
                                                    >

                                                <?php endif; ?>

                                                <span>
                                                    <?php echo esc_html( get_the_title( $game->ID ) ); ?>

                                                    <?php if ( $is_legacy ) : ?>
                                                        <small style="color:#996800;">
                                                            (انتخاب قبلی)
                                                        </small>
                                                    <?php endif; ?>
                                                </span>

                                            </label>

                                        <?php endforeach; ?>

                                        </div>

                                    <?php endif; ?>

                                </div>

                            </section>

                        <?php endforeach; ?>

                    <?php endif; ?>

                <?php else : ?>

                    <p>
                        این محصول ساده است. برای تنظیم تعداد و شماره
                        سیستم‌ها به تفکیک VIP و CIP، نوع محصول را به
                        «محصول متغیر» تغییر بده و متغیرها را بساز.
                    </p>

                <?php endif; ?>

            </div>

        </div>

        <?php
    }

    /* ---------------------------------------------------------
     * SAVE PRODUCT FIELDS
     * --------------------------------------------------------- */

    public static function save_product_fields( $product_id ) {

        $product_id = absint( $product_id );

        if (
            ! $product_id ||
            'product' !== get_post_type( $product_id )
        ) {
            return;
        }

        if (
            ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ||
            ( defined( 'DOING_AJAX' ) && DOING_AJAX )
        ) {
            return;
        }

        if (
            wp_is_post_revision( $product_id ) ||
            wp_is_post_autosave( $product_id )
        ) {
            return;
        }

        if ( ! current_user_can( 'edit_post', $product_id ) ) {
            return;
        }

        /*
         * Our own nonce is required.
         */
        if (
            ! isset( $_POST[ self::NONCE_NAME ] ) ||
            ! is_scalar( $_POST[ self::NONCE_NAME ] )
        ) {
            return;
        }

        $nonce = sanitize_text_field(
            wp_unslash( $_POST[ self::NONCE_NAME ] )
        );

        if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
            return;
        }

        /*
         * WooCommerce's own product save nonce is also required.
         */
        if (
            ! isset( $_POST['woocommerce_meta_nonce'] ) ||
            ! is_scalar( $_POST['woocommerce_meta_nonce'] )
        ) {
            return;
        }

        $woo_nonce = sanitize_text_field(
            wp_unslash( $_POST['woocommerce_meta_nonce'] )
        );

        if (
            ! wp_verify_nonce(
                $woo_nonce,
                'woocommerce_save_data'
            )
        ) {
            return;
        }

        /*
         * Do not update product games unless the product games
         * panel was actually included in the submitted form.
         */
        if (
            isset( $_POST['lobix_product_games_present'] ) &&
            '1' === sanitize_text_field(
                wp_unslash( $_POST['lobix_product_games_present'] )
            )
        ) {

            $product_games = array();

            if (
                isset( $_POST['lobix_product_games'] ) &&
                is_array( $_POST['lobix_product_games'] )
            ) {

                foreach (
                    wp_unslash( $_POST['lobix_product_games'] )
                    as $raw_id
                ) {

                    $game_id = absint( $raw_id );

                    if (
                        $game_id &&
                        self::CPT === get_post_type( $game_id ) &&
                        'publish' === get_post_status( $game_id )
                    ) {
                        $product_games[] = $game_id;
                    }
                }
            }

            update_post_meta(
                $product_id,
                self::PRODUCT_GAMES,
                array_values(
                    array_unique( $product_games )
                )
            );
        }

        if ( ! function_exists( 'wc_get_product' ) ) {
            return;
        }

        $product = wc_get_product( $product_id );

        if ( ! $product || ! $product->is_type( 'variable' ) ) {
            return;
        }

        $children = $product->get_children();

        if ( empty( $children ) ) {
            return;
        }

        $saved_anything = false;

        foreach ( $children as $variation_id ) {

            $variation_id = absint( $variation_id );

            if (
                ! $variation_id ||
                'product_variation' !== get_post_type( $variation_id ) ||
                (int) wp_get_post_parent_id( $variation_id ) !== $product_id
            ) {
                continue;
            }

            if ( ! current_user_can( 'edit_post', $variation_id ) ) {
                continue;
            }

            /*
             * A variation must have its own presence marker.
             * Arbitrary posted variation IDs are never trusted.
             */
            if (
                ! isset( $_POST['lobix_variation_present'] ) ||
                ! is_array( $_POST['lobix_variation_present'] ) ||
                ! isset( $_POST['lobix_variation_present'][ $variation_id ] )
            ) {
                continue;
            }

            if (
                '1' !== sanitize_text_field(
                    wp_unslash(
                        $_POST['lobix_variation_present'][ $variation_id ]
                    )
                )
            ) {
                continue;
            }

            /*
             * COUNT:
             * Update only if this specific field was submitted.
             */
            if (
                isset( $_POST['lobix_system_count'] ) &&
                is_array( $_POST['lobix_system_count'] ) &&
                array_key_exists(
                    $variation_id,
                    $_POST['lobix_system_count']
                )
            ) {

                $count = absint(
                    wp_unslash(
                        $_POST['lobix_system_count'][ $variation_id ]
                    )
                );

                if ( $count < 1 ) {
                    $count = 1;
                }

                $count = min(
                    self::MAX_SYSTEMS,
                    $count
                );

                update_post_meta(
                    $variation_id,
                    self::VAR_COUNT,
                    $count
                );

                $saved_anything = true;
            }

            /*
             * NUMBERS:
             * Update only if this specific field was submitted.
             * An intentionally empty field clears the saved numbers.
             */
            if (
                isset( $_POST['lobix_system_numbers'] ) &&
                is_array( $_POST['lobix_system_numbers'] ) &&
                array_key_exists(
                    $variation_id,
                    $_POST['lobix_system_numbers']
                )
            ) {

                $raw_numbers = wp_unslash(
                    $_POST['lobix_system_numbers'][ $variation_id ]
                );

                $parsed_numbers = self::parse_system_numbers(
                    $raw_numbers
                );

                $numbers_string = implode(
                    ',',
                    $parsed_numbers
                );

                update_post_meta(
                    $variation_id,
                    self::VAR_NUMBERS,
                    $numbers_string
                );

                /*
                 * If exact system numbers are supplied,
                 * the count is synchronized with the unique numbers.
                 */
                if ( ! empty( $parsed_numbers ) ) {

                    update_post_meta(
                        $variation_id,
                        self::VAR_COUNT,
                        count( $parsed_numbers )
                    );
                }

                $saved_anything = true;
            }

            /*
             * VARIATION GAMES:
             * Only update when the explicit variation games marker
             * was submitted. Missing checkbox arrays mean an
             * intentional empty selection only in this case.
             */
            if (
                isset( $_POST['lobix_variation_games_present'] ) &&
                is_array( $_POST['lobix_variation_games_present'] ) &&
                isset( $_POST['lobix_variation_games_present'][ $variation_id ] ) &&
                '1' === sanitize_text_field(
                    wp_unslash(
                        $_POST['lobix_variation_games_present'][ $variation_id ]
                    )
                )
            ) {

                $selected = array();

                if (
                    isset( $_POST['lobix_variation_games'] ) &&
                    is_array( $_POST['lobix_variation_games'] ) &&
                    isset( $_POST['lobix_variation_games'][ $variation_id ] ) &&
                    is_array( $_POST['lobix_variation_games'][ $variation_id ] )
                ) {

                    foreach (
                        wp_unslash(
                            $_POST['lobix_variation_games'][ $variation_id ]
                        )
                        as $raw_id
                    ) {

                        $game_id = absint( $raw_id );

                        if (
                            ! $game_id ||
                            self::CPT !== get_post_type( $game_id ) ||
                            'publish' !== get_post_status( $game_id )
                        ) {
                            continue;
                        }

                        $selected[] = $game_id;
                    }
                }

                update_post_meta(
                    $variation_id,
                    self::VAR_GAMES,
                    array_values(
                        array_unique( $selected )
                    )
                );

                $saved_anything = true;
            }
        }

        /*
         * Integration point for the Operator API phase.
         * The hook is fired only after a valid, marked configuration save.
         */
        if (
            $saved_anything ||
            isset( $_POST['lobix_product_games_present'] )
        ) {

            $configuration = self::get_product_configuration(
                $product_id
            );

            do_action(
                'lobix_gsm_product_configuration_saved',
                $product_id,
                $configuration
            );
        }
    }

    /* ---------------------------------------------------------
     * GAME LIST COLUMNS
     * --------------------------------------------------------- */

    public static function game_columns( $columns ) {

        $new = array();

        foreach ( $columns as $key => $label ) {

            $new[ $key ] = $label;

            if ( 'title' === $key ) {
                $new['lobix_game_image'] = 'تصویر';
            }
        }

        if ( ! isset( $new['lobix_game_image'] ) ) {
            $new['lobix_game_image'] = 'تصویر';
        }

        return $new;
    }

    public static function game_column_content( $column, $post_id ) {

        if ( 'lobix_game_image' !== $column ) {
            return;
        }

        $image = get_the_post_thumbnail(
            $post_id,
            array( 56, 56 )
        );

        echo $image
            ? wp_kses_post( $image )
            : '—';
    }
}

add_action(
    'plugins_loaded',
    array( 'LOBIX_Game_Systems_Manager', 'init' ),
    20
);

}
