(function ($) {
    'use strict';

    var cfg            = window.marinosChatbot || {};
    var SK             = cfg.session_key || 'mc_session';  // localStorage anahtarı
    var isOpen         = false;
    var isWaiting      = false;
    var welcomed       = false;
    var inactivityTimer = null;
    var inactivityFired = false;
    var msgCount       = 0;

    // ─── Telegram Köprüsü — Polling ──────────────────────────────────────────
    var pollTimer     = null;
    var lastReplyId   = 0;
    var pollCount     = 0;
    var POLL_INTERVAL = 4000;  // 4 saniyede bir
    var POLL_TIMEOUT  = 900;   // 900 × 4s = 1 saat → sayfa açık kaldığı sürece sessizce dinler

    // =============================================
    // localStorage'dan oturumu yükle (sayfa sürekliliği)
    // =============================================
    function loadSession() {
        try {
            var raw = localStorage.getItem(SK);
            if (!raw) return null;
            var data = JSON.parse(raw);
            // 24 saatten eski ise temizle
            if (!data.ts || (Date.now() - data.ts) > 86400000) {
                localStorage.removeItem(SK);
                return null;
            }
            return data;
        } catch(e) { return null; }
    }

    function saveSession(sessionId, history, messages, lastReplyIdArg) {
        try {
            var stored = {
                sessionId: sessionId,
                history: history,
                messages: messages,
                ts: Date.now()
            };
            // lastReplyId: parametre verildiyse onu, yoksa mevcut global değeri sakla
            stored.lastReplyId = (typeof lastReplyIdArg !== 'undefined') ? lastReplyIdArg : lastReplyId;
            localStorage.setItem(SK, JSON.stringify(stored));
        } catch(e) {}
    }

    function clearSession() {
        try { localStorage.removeItem(SK); } catch(e) {}
    }

    // Oturumu yükle ya da yeni oluştur
    var saved     = loadSession();
    var sessionId = saved ? saved.sessionId : ('mc_' + Math.random().toString(36).substr(2,12) + '_' + Date.now());
    var history   = saved ? (saved.history || []) : [];
    var savedMsgs = saved ? (saved.messages || []) : [];
    // lastReplyId localStorage'dan restore edilir — sayfa yenilense bile çift cevap düşmesin
    lastReplyId   = saved ? (parseInt(saved.lastReplyId, 10) || 0) : 0;

    // =============================================
    // DOM
    // =============================================
    var $box      = $('#marinos-chat-box');
    var $messages = $('#mc-messages');
    var $input    = $('#mc-input');
    var $send     = $('#mc-send');
    var $waBar    = $('#mc-whatsapp-bar');
    var $minimize = $('#mc-minimize');
    var $pulseDot = $('#mc-pulse-dot');
    var $qrArea   = $('#mc-quick-replies');
    var $ctaBar   = $('#mc-cta-bar');

    // WhatsApp btn
    if (cfg.whatsapp && $('#mc-whatsapp-btn').length) {
        $('#mc-whatsapp-btn').attr('href', 'https://wa.me/' + cfg.whatsapp);
    }

    // CTA görünürlük başlangıç
    if ($ctaBar.length) {
        if ((cfg.cta_visibility || 'always') === 'always') {
            $ctaBar.show();
        } else {
            $ctaBar.hide();
        }
    }

    // =============================================
    // Önceki mesajları yeniden çiz
    // =============================================
    if (savedMsgs.length > 0) {
        welcomed = true;
        msgCount = savedMsgs.filter(function(m){ return m.role === 'user'; }).length;
        $.each(savedMsgs, function(i, m) {
            if (m.role === 'bot') {
                renderBotMsg(m.text);
            } else {
                renderUserMsg(m.text);
            }
        });
        // Önceki konuşma varsa chatı açık başlat
        openChat(true); // silent=true, yazıyor animasyonu olmasın
        // Ziyaretçi daha önce mesaj attıysa polling'i tekrar başlat —
        // sayfa yenilenince operatörün ara cevapları kaybolmasın diye.
        if (msgCount > 0) {
            startPolling();
        }
    } else if (cfg.auto_open === '1') {
        // Önceki konuşma yok, ayara göre otomatik aç
        var delay = (parseInt(cfg.greeting_delay) || 1) * 1000;
        setTimeout(function () { openChat(false); }, delay);
    }

    // =============================================
    // Açma / Kapama
    // =============================================
    function openChat(silent) {
        if (isOpen) return;
        isOpen = true;
        $box.removeClass('mc-hidden').addClass('mc-visible');
        $('#mc-icon-open, #mc-avatar-img-toggle').hide();
        $('#mc-icon-close, #mc-icon-close-img').show();
        $pulseDot.hide();

        if (!welcomed) {
            welcomed = true;
            if (silent) {
                // Sessiz açılış — önceki konuşma var
            } else {
                var dur = parseInt(cfg.typing_duration) || 1200;
                showTyping();
                setTimeout(function () {
                    removeTyping();
                    var welcomeText = cfg.welcome || 'Merhaba! Size nasıl yardımcı olabilirim?';
                    appendBotMessage(welcomeText);
                    renderQuickReplies();
                    if ($ctaBar.length && cfg.cta_visibility === 'after_first') {
                        $ctaBar.slideDown(300);
                    }
                    resetInactivityTimer();
                }, dur);
            }
        } else if (savedMsgs.length > 0) {
            renderQuickReplies();
        }

        setTimeout(function () { $input.focus(); }, 80);
    }

    function closeChat() {
        isOpen = false;
        $box.removeClass('mc-visible').addClass('mc-hidden');
        $('#mc-icon-open, #mc-avatar-img-toggle').show();
        $('#mc-icon-close, #mc-icon-close-img').hide();
        clearInactivityTimer();
    }

    $('#marinos-chat-toggle').on('click', function () {
        if (isOpen) closeChat(); else openChat(false);
    });
    $minimize.on('click', closeChat);

    // =============================================
    // Quick Replies
    // =============================================
    function renderQuickReplies() {
        if (!cfg.quick_replies || !cfg.quick_replies.length) return;
        $qrArea.empty();
        $.each(cfg.quick_replies, function(i, label) {
            if (!label) return;
            var $btn = $('<button class="mc-qr-btn"></button>').text(label);
            $btn.on('click', function() {
                if (label === '__whatsapp__' && cfg.whatsapp) {
                    window.open('https://wa.me/' + cfg.whatsapp, '_blank'); return;
                }
                if (label === '__phone__' && cfg.phone) {
                    window.location.href = 'tel:+' + cfg.phone; return;
                }
                $input.val(label);
                sendMessage();
                $qrArea.slideUp(200);
            });
            $qrArea.append($btn);
        });
        $qrArea.show();
    }

    // =============================================
    // İnaktivite
    // =============================================
    function resetInactivityTimer() {
        clearInactivityTimer();
        if (inactivityFired || msgCount === 0) return;
        inactivityTimer = setTimeout(function () {
            if (!isWaiting && isOpen && !inactivityFired) {
                inactivityFired = true;
                if ($ctaBar.length && cfg.cta_visibility === 'after_inactivity') {
                    $ctaBar.slideDown(300);
                }
            }
        }, 30000);
    }
    function clearInactivityTimer() {
        if (inactivityTimer) { clearTimeout(inactivityTimer); inactivityTimer = null; }
    }

    // =============================================
    // Input
    // =============================================
    $send.on('click', sendMessage);
    $input.on('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(); }
    });
    $input.on('input', function() {
        this.style.height = 'auto';
        this.style.height = Math.min(this.scrollHeight, 100) + 'px';
        resetInactivityTimer();
    });

    // =============================================
    // Gönder
    // =============================================
    function sendMessage() {
        var text = $.trim($input.val());
        if (!text || isWaiting) return;

        msgCount++;
        $qrArea.slideUp(200);
        appendUserMessage(text);
        history.push({ role: 'user', text: text });
        $input.val('').css('height', 'auto');
        $send.prop('disabled', true);
        isWaiting = true;
        clearInactivityTimer();
        showTyping();

        if ($ctaBar.length && cfg.cta_visibility === 'after_first' && msgCount === 1) {
            $ctaBar.slideDown(300);
        }

        $.ajax({
            url: cfg.ajax_url,
            method: 'POST',
            data: {
                action:     'marinos_chat',
                nonce:      cfg.nonce,
                message:    text,
                session_id: sessionId,
                page_url:   cfg.page_url,
            },
            success: function(res) {
                removeTyping();
                if (res.success) {
                    appendBotMessage(res.data.reply);
                    if (res.data.pending === true) {
                        stopPolling();
                        startPolling();
                    }
                } else {
                    appendBotMessage('Bir hata oluştu, lütfen tekrar deneyin.');
                }
            },
            error: function() {
                removeTyping();
                appendBotMessage('Bağlantı hatası oluştu.');
            },
            complete: function() {
                isWaiting = false;
                $send.prop('disabled', false);
                $input.focus();
                resetInactivityTimer();
            }
        });
    }

    // =============================================
    // Polling + Timeout + Chat Sıfırlama
    // =============================================
    function startPolling() {
        pollCount = 0;
        // Aynı anda iki interval kurmamak için garanti
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        pollTimer = setInterval(function () {
            pollCount++;

            // Çok uzun süre cevap gelmediyse sessizce polling'i durdur —
            // chat'i SIFIRLAMA, session korunsun. Ziyaretçi yeni mesaj
            // yazarsa polling tekrar başlar; sayfayı yenilerse yine başlar.
            // Müşteri hizmetlerinde operatör 1 dakikadan çok daha geç de cevaplayabilir.
            if (pollCount > POLL_TIMEOUT) {
                stopPolling();
                return;
            }

            $.ajax({
                url: cfg.ajax_url,
                method: 'POST',
                data: {
                    action:        'marinos_chat_poll',
                    nonce:         cfg.nonce,
                    session_id:    sessionId,
                    last_reply_id: lastReplyId,
                },
                success: function (res) {
                    if (res.success && res.data.reply) {
                        lastReplyId = res.data.last_reply_id || lastReplyId;
                        appendBotMessage(res.data.reply);
                        history.push({ role: 'model', text: res.data.reply });
                        // localStorage'a yeni lastReplyId'yi de yaz
                        saveSession(sessionId, history, savedMsgs, lastReplyId);
                        // Cevap geldi ama polling devam eder (çoklu cevap için)
                        // pollCount sıfırla — operatör yazmaya devam edebilir
                        pollCount = 0;
                        resetInactivityTimer();
                    }
                },
                error: function (xhr) {
                    // Nonce süresi dolduysa (403) sessizce başarısız olmak yerine polling'i durdur.
                    if (xhr && xhr.status === 403) {
                        stopPolling();
                    }
                }
            });
        }, POLL_INTERVAL);
    }

    function stopPolling() {
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        pollCount = 0;
    }

    function resetChat() {
        stopPolling();
        // Yeni oturum oluştur
        sessionId  = 'mc_' + Math.random().toString(36).substr(2,12) + '_' + Date.now();
        history    = [];
        savedMsgs  = [];
        lastReplyId = 0;
        msgCount   = 0;
        clearSession();
        // Chat ekranını temizle ve karşılama mesajını tekrar göster
        $messages.empty();
        welcomed = false;
        var delay = (parseInt(cfg.typing_duration) || 1200);
        showTyping();
        setTimeout(function () {
            removeTyping();
            var welcome = cfg.welcome || 'Merhaba! Size nasıl yardımcı olabilirim?';
            appendBotMessage(welcome);
            welcomed = true;
        }, delay);
    }

    // =============================================
    // Mesaj DOM + localStorage güncelleme
    // =============================================
    function appendBotMessage(text) {
        renderBotMsg(text);
        savedMsgs.push({ role: 'bot', text: text });
        saveSession(sessionId, history, savedMsgs);
        scrollBottom();
    }

    function appendUserMessage(text) {
        renderUserMsg(text);
        savedMsgs.push({ role: 'user', text: text });
        saveSession(sessionId, history, savedMsgs);
        scrollBottom();
    }

    function renderBotMsg(text) {
        var $msg = $('<div class="mc-msg bot"></div>');
        $msg.html(text.replace(/\n/g, '<br>'));
        $messages.append($msg);
    }

    function renderUserMsg(text) {
        var $msg = $('<div class="mc-msg user"></div>').text(text);
        $messages.append($msg);
    }

    function showTyping() {
        $messages.append('<div class="mc-typing" id="mc-typing-indicator"><span></span><span></span><span></span></div>');
        scrollBottom();
    }
    function removeTyping() { $('#mc-typing-indicator').remove(); }
    function scrollBottom() { $messages.scrollTop($messages[0].scrollHeight); }

})(jQuery);
