<?php
/**
 * Plugin Name: Gemini Chatbot
 * Description: Chat widget powered by Gemini. Use shortcode [gemini_chat].
 * Version: 1.0
 */

if (!defined('ABSPATH')) exit;

// REST endpoint: /wp-json/gemini/v1/chat
add_action('rest_api_init', function () {
    register_rest_route('gemini/v1', '/chat', [
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => function (WP_REST_Request $req) {
            $session_id = sanitize_text_field($req->get_param('session_id'));
            $message    = sanitize_textarea_field($req->get_param('message'));

            if (!$session_id || !$message) {
                return new WP_REST_Response(['error' => 'Missing fields'], 400);
            }

            $res = wp_remote_post('http://chatbot:8000/chat', [
                'timeout' => 60,
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => wp_json_encode([
                    'session_id' => $session_id,
                    'message'    => $message,
                ]),
            ]);

            if (is_wp_error($res)) {
                return new WP_REST_Response(['error' => $res->get_error_message()], 502);
            }
            return new WP_REST_Response(
                json_decode(wp_remote_retrieve_body($res), true),
                wp_remote_retrieve_response_code($res)
            );
        },
    ]);
});

// Shortcode [gemini_chat]
add_shortcode('gemini_chat', function () {
    $endpoint = esc_url_raw(rest_url('gemini/v1/chat'));
    ob_start(); ?>
    <div id="gc-box" style="max-width:480px;border:1px solid #ddd;border-radius:8px;overflow:hidden;font-family:sans-serif">
        <div id="gc-log" style="height:320px;overflow-y:auto;padding:10px;background:#fafafa"></div>
        <div style="display:flex;border-top:1px solid #ddd">
            <input id="gc-input" type="text" placeholder="Type a message..."
                   style="flex:1;padding:10px;border:0;outline:none">
            <button id="gc-send" style="padding:10px 16px;border:0;background:#2563eb;color:#fff;cursor:pointer">Send</button>
        </div>
    </div>
    <script>
    (function () {
        const endpoint = <?php echo wp_json_encode($endpoint); ?>;
        let sid = localStorage.getItem('gc_sid');
        if (!sid) { sid = crypto.randomUUID(); localStorage.setItem('gc_sid', sid); }

        const log = document.getElementById('gc-log');
        const input = document.getElementById('gc-input');
        const btn = document.getElementById('gc-send');

        function add(who, text) {
            const d = document.createElement('div');
            d.style.margin = '6px 0';
            d.style.textAlign = who === 'You' ? 'right' : 'left';
            d.textContent = who + ': ' + text;   // textContent prevents XSS
            log.appendChild(d);
            log.scrollTop = log.scrollHeight;
        }

        async function send() {
            const msg = input.value.trim();
            if (!msg) return;
            input.value = '';
            add('You', msg);
            btn.disabled = true;
            try {
                const r = await fetch(endpoint, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({session_id: sid, message: msg})
                });
                const data = await r.json();
                add('Bot', data.reply || data.error || 'Error');
            } catch (e) {
                add('Bot', 'Network error');
            }
            btn.disabled = false;
            input.focus();
        }
        btn.addEventListener('click', send);
        input.addEventListener('keydown', e => { if (e.key === 'Enter') send(); });
    })();
    </script>
    <?php
    return ob_get_clean();
});