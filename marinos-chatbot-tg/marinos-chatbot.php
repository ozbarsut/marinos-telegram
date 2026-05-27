<?php
/**
 * Plugin Name: Marinos Telegram
 * Plugin URI:  https://marinosajans.com.tr
 * Description: Website ziyaretçisi mesaj yazar → Telegram'a düşer → operatör cevaplar → widget'a yansır.
 * Version:     3.1.4
 * Author:      Marinos Ajans
 * Author URI:  https://marinosajans.com.tr
 * License:     GPL2
 * Text Domain: marinos-chatbot
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'MARINOS_TG_VERSION', '3.1.4' );
define( 'MARINOS_TG_PATH', plugin_dir_path( __FILE__ ) );
define( 'MARINOS_TG_URL',  plugin_dir_url( __FILE__ ) );

require_once MARINOS_TG_PATH . 'includes/class-admin.php';
require_once MARINOS_TG_PATH . 'includes/class-widget.php';
require_once MARINOS_TG_PATH . 'includes/class-api.php';
require_once MARINOS_TG_PATH . 'includes/class-webhook.php';
require_once MARINOS_TG_PATH . 'includes/class-logger.php';
require_once MARINOS_TG_PATH . 'includes/class-mailer.php';
require_once MARINOS_TG_PATH . 'includes/class-visitor.php';

// ─── Otomatik DB yükseltme (güncelleme sonrası tablo eksikse oluştur) ──────
add_action( 'plugins_loaded', 'marinos_tg_maybe_upgrade' );
function marinos_tg_maybe_upgrade() {
    if ( get_option( 'marinos_tg_db_version', '0' ) !== MARINOS_TG_VERSION ) {
        marinos_tg_activate();
        update_option( 'marinos_tg_db_version', MARINOS_TG_VERSION );
    }
}

function marinos_tg_init() {
    new Marinos_TG_Admin();
    new Marinos_TG_Widget();
    new Marinos_TG_Api();
    new Marinos_TG_Visitor();
}
add_action( 'plugins_loaded', 'marinos_tg_init' );

add_action( 'rest_api_init', function () {
    // Güncelleme sonrası tablo eksikse garantiye al
    if ( function_exists( 'marinos_tg_ensure_tables' ) ) {
        marinos_tg_ensure_tables();
    }

    register_rest_route( 'marinos-chatbot/v1', '/telegram', [
        'methods'             => 'POST',
        'callback'            => [ 'Marinos_TG_Webhook', 'handle' ],
        'permission_callback' => '__return_true',
    ] );
} );

add_action( 'marinos_tg_send_conversation_email', 'marinos_tg_send_scheduled_email', 10, 3 );
function marinos_tg_send_scheduled_email( $session_id, $page_url, $ip ) {
    if ( ! class_exists( 'Marinos_TG_Mailer' ) ) {
        require_once MARINOS_TG_PATH . 'includes/class-mailer.php';
        require_once MARINOS_TG_PATH . 'includes/class-logger.php';
    }
    ( new Marinos_TG_Mailer() )->notify( $session_id, $page_url, $ip );
}

register_activation_hook( __FILE__, 'marinos_tg_activate' );
function marinos_tg_activate() {
    marinos_tg_ensure_tables();
    // REST rotaları için rewrite cache'ini temizle
    flush_rewrite_rules();
}

// Tabloları her zaman güvenli şekilde oluşturmak için ayrı fonksiyon
function marinos_tg_ensure_tables() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    // Ziyaretçi mesaj logu
    dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}marinos_chatbot_logs (
        id           BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        session_id   VARCHAR(64)  NOT NULL,
        visitor_ip   VARCHAR(45)  NOT NULL DEFAULT '',
        visitor_page VARCHAR(255) NOT NULL DEFAULT '',
        role         VARCHAR(16)  NOT NULL,
        message      LONGTEXT     NOT NULL,
        created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY session_id (session_id)
    ) $charset;" );

    // Ziyaretçiden Telegram'a giden mesajlar (IP eşleştirme için)
    dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}marinos_tg_messages (
        id            BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        session_id    VARCHAR(128) NOT NULL,
        visitor_ip    VARCHAR(45)  NOT NULL DEFAULT '',
        visitor_msg   TEXT         NOT NULL,
        tg_message_id BIGINT(20)   NOT NULL DEFAULT 0,
        created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY   (id),
        KEY idx_session (session_id),
        KEY idx_ip      (visitor_ip)
    ) $charset;" );

    // Telegram'dan siteye gelen cevaplar (çoklu cevap desteği)
    dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}marinos_tg_replies (
        id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        session_id VARCHAR(128) NOT NULL,
        reply      TEXT         NOT NULL,
        created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_session (session_id)
    ) $charset;" );
}

// ─── Webhook olay log'u (son 50) — admin panelde gösterilir ────────────────
function marinos_tg_debug_log( $event, $detail = '', $payload = null ) {
    $log = get_option( 'marinos_tg_webhook_log', [] );
    if ( ! is_array( $log ) ) {
        $log = [];
    }

    array_unshift( $log, [
        'time'    => current_time( 'mysql' ),
        'event'   => (string) $event,
        'detail'  => (string) $detail,
        'payload' => $payload !== null ? wp_json_encode( $payload ) : '',
    ] );

    $log = array_slice( $log, 0, 50 );
    update_option( 'marinos_tg_webhook_log', $log, false );

    // PHP error log'una da düş (debug.log için, WP_DEBUG'dan bağımsız).
    error_log( '[Marinos TG] ' . $event . ( $detail ? ' — ' . $detail : '' ) );
}
