<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Marinos_TG_Webhook {

    public static function handle( WP_REST_Request $request ) {
        $body = $request->get_json_params();

        // ─── Her gelen isteği logla — sebebi ne olursa olsun ────────────────
        marinos_tg_debug_log( 'webhook_received', '', $body );

        // ─── Tabloyu garantiye al (güncelleme sonrası eksikse oluştur) ──────
        if ( function_exists( 'marinos_tg_ensure_tables' ) ) {
            marinos_tg_ensure_tables();
        }

        // Hem normal mesaj hem de "channel_post" / "edited_message" türlerini değerlendir
        $message = $body['message']
                ?? $body['edited_message']
                ?? $body['channel_post']
                ?? $body['edited_channel_post']
                ?? null;

        if ( empty( $message ) ) {
            marinos_tg_debug_log( 'skip', 'message alanı yok (callback_query vs. olabilir)' );
            return new WP_REST_Response( 'ok', 200 );
        }

        if ( empty( $message['text'] ) ) {
            marinos_tg_debug_log( 'skip', 'mesaj boş veya text içermiyor (resim/sticker vs.)' );
            return new WP_REST_Response( 'ok', 200 );
        }

        $reply_text = trim( $message['text'] );

        // Bot komutlarını yoksay (/start, /help vs.)
        if ( strpos( $reply_text, '/' ) === 0 ) {
            marinos_tg_debug_log( 'skip', 'bot komutu yoksayıldı: ' . substr( $reply_text, 0, 32 ) );
            return new WP_REST_Response( 'ok', 200 );
        }

        global $wpdb;
        $msg_table   = $wpdb->prefix . 'marinos_tg_messages';
        $reply_table = $wpdb->prefix . 'marinos_tg_replies';

        // ─── Oturum eşleştirme ──────────────────────────────────────────────
        // 1) Operatör Telegram'ın "Reply" özelliğini kullandıysa, alıntılanan
        //    mesajdaki [XXXXXX] prefix'inden doğru session bulunabilir.
        // 2) Operatör mesajın içine [XXXXXX] yazdıysa onu da yakalarız.
        // 3) Hiçbiri yoksa son 10 dakikadaki en güncel oturuma yansıt.
        // 4) O da yoksa mutlak en son oturuma yansıt.
        $session_id = null;
        $matched_by = '';

        $quoted = $message['reply_to_message']['text'] ?? '';
        if ( $quoted && preg_match( '/\[([A-Z0-9]{4,8})\]/', $quoted, $m ) ) {
            $session_id = self::find_session_by_short( $m[1] );
            if ( $session_id ) $matched_by = 'reply_to_message [' . $m[1] . ']';
        }

        if ( ! $session_id && preg_match( '/\[([A-Z0-9]{4,8})\]/', $reply_text, $m ) ) {
            $session_id = self::find_session_by_short( $m[1] );
            if ( $session_id ) {
                $matched_by = 'inline prefix [' . $m[1] . ']';
                // Prefix'i kullanıcıya gösterilen cevaptan çıkar
                $reply_text = trim( preg_replace( '/\[' . preg_quote( $m[1], '/' ) . '\]\s*/', '', $reply_text, 1 ) );
            }
        }

        if ( ! $session_id ) {
            // current_time('timestamp') WordPress zaman dilimini kullanır;
            // tablo INSERT'lerinde de current_time('mysql') kullanıldığı için
            // bu karşılaştırma tutarlıdır. (DATE_SUB bazı hosting'lerde sorun.)
            $ten_min_ago = date( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 10 * MINUTE_IN_SECONDS );

            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT session_id FROM $msg_table
                 WHERE created_at > %s
                 ORDER BY created_at DESC LIMIT 1",
                $ten_min_ago
            ) );
            if ( $row ) {
                $session_id = $row->session_id;
                $matched_by = 'son 10 dakikadaki en güncel oturum';
            }
        }

        if ( ! $session_id ) {
            $row = $wpdb->get_row(
                "SELECT session_id FROM $msg_table ORDER BY created_at DESC LIMIT 1"
            );
            if ( $row ) {
                $session_id = $row->session_id;
                $matched_by = 'mutlak en son oturum';
            }
        }

        if ( ! $session_id ) {
            marinos_tg_debug_log( 'skip', 'hiç ziyaretçi mesajı yok, eşleşecek oturum bulunamadı' );
            return new WP_REST_Response( 'ok', 200 );
        }

        // ─── Cevabı kaydet ──────────────────────────────────────────────────
        $ok = $wpdb->insert( $reply_table, [
            'session_id' => $session_id,
            'reply'      => $reply_text,
            'created_at' => current_time( 'mysql' ),
        ] );

        if ( false === $ok ) {
            marinos_tg_debug_log( 'db_error', 'reply INSERT başarısız: ' . $wpdb->last_error );
        } else {
            marinos_tg_debug_log(
                'reply_saved',
                'session=' . substr( $session_id, 0, 18 ) . '… (' . $matched_by . ') reply_id=' . $wpdb->insert_id
            );
        }

        return new WP_REST_Response( 'ok', 200 );
    }

    // session_id formatı: mc_<12 char base36>_<timestamp>
    // Telegram'a gönderilen prefix: substr( session_id, 3, 6 ) → strtoupper
    // Yani 4. karakterden başlayan 6 karakter (1-tabanlı SUBSTRING için pozisyon 4)
    private static function find_session_by_short( $short ) {
        global $wpdb;
        $msg_table = $wpdb->prefix . 'marinos_tg_messages';
        $short     = strtoupper( $short );

        return $wpdb->get_var( $wpdb->prepare(
            "SELECT session_id FROM $msg_table
             WHERE UPPER( SUBSTRING( session_id, 4, 6 ) ) = %s
             ORDER BY created_at DESC LIMIT 1",
            $short
        ) );
    }
}
