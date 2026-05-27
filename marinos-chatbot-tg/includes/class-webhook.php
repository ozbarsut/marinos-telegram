<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Marinos_TG_Webhook {

    public static function handle( WP_REST_Request $request ) {
        // ─── Debug: Telegram'dan gelen payload'u logla ───────────────────────
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( 'Marinos TG Webhook: ' . wp_json_encode( $request->get_json_params() ) );
        }

        // ─── Tabloyu garantiye al (güncelleme sonrası eksikse oluştur) ───────
        if ( function_exists( 'marinos_tg_ensure_tables' ) ) {
            marinos_tg_ensure_tables();
        }

        $body    = $request->get_json_params();
        $message = $body['message'] ?? null;

        if ( empty( $message ) || empty( $message['text'] ) ) {
            return new WP_REST_Response( 'ok', 200 );
        }

        $reply_text = trim( $message['text'] );

        // Bot komutlarını yoksay
        if ( strpos( $reply_text, '/' ) === 0 ) {
            return new WP_REST_Response( 'ok', 200 );
        }

        global $wpdb;
        $msg_table   = $wpdb->prefix . 'marinos_tg_messages';
        $reply_table = $wpdb->prefix . 'marinos_tg_replies';

        // Son 10 dakikadaki en güncel oturumu bul.
        // DATE_SUB bazı hosting konfigürasyonlarında sorun çıkardığı için
        // zaman damgası PHP tarafında hesaplanıp parametre olarak gönderilir.
        // current_time( 'timestamp' ) WordPress zaman dilimini kullanır;
        // tablo INSERT'lerinde de current_time( 'mysql' ) kullanıldığı için
        // bu karşılaştırma tutarlıdır.
        $ten_min_ago = date( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 10 * MINUTE_IN_SECONDS );

        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT session_id FROM $msg_table
             WHERE created_at > %s
             ORDER BY created_at DESC LIMIT 1",
            $ten_min_ago
        ) );

        if ( ! $row ) {
            $row = $wpdb->get_row(
                "SELECT session_id FROM $msg_table
                 ORDER BY created_at DESC LIMIT 1"
            );
        }

        if ( ! $row ) {
            // Hiç ziyaretçi mesajı yoksa cevabı görmezden gel
            return new WP_REST_Response( 'ok', 200 );
        }

        // Cevabı ilgili oturuma ekle (çoklu cevap desteği — her mesaj yeni satır)
        $wpdb->insert( $reply_table, [
            'session_id' => $row->session_id,
            'reply'      => $reply_text,
            'created_at' => current_time( 'mysql' ),
        ] );

        return new WP_REST_Response( 'ok', 200 );
    }
}
