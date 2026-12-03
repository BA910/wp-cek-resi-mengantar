<?php
/**
 * Plugin Name: Cek Resi Mengantar
 * Description: Halaman cek resi publik dengan Mengantar Public API + Webhook HMAC Timeline via shortcode [cek_resi_mengantar].
 * Version: 1.2.8
 * Author: BA910 
 * Text Domain: mengantar-cek-resi
 */

if (!defined('ABSPATH')) {
    exit;
}

class Mengantar_Cek_Resi_Plugin {

    private $option_name = 'mengantar_tracker_settings';
    private $table_name;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'mengantar_tracking_logs';

        register_activation_hook(__FILE__, [$this, 'create_logs_table']);

        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);

        add_action('rest_api_init', [$this, 'register_webhook_route']);

        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_shortcode('cek_resi_mengantar', [$this, 'render_shortcode']);

        add_action('wp_ajax_cek_resi_mengantar', [$this, 'handle_ajax_tracking']);
        add_action('wp_ajax_nopriv_cek_resi_mengantar', [$this, 'handle_ajax_tracking']);
    }


    public function create_logs_table() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id VARCHAR(64) NOT NULL DEFAULT '',
            cnote_no VARCHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(100) NOT NULL DEFAULT '',
            description TEXT NULL,
            event_time DATETIME NOT NULL,
            raw_payload LONGTEXT NULL,
            PRIMARY KEY (id),
            KEY idx_cnote (cnote_no),
            KEY idx_order_id (order_id)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }


    public function register_webhook_route() {
        register_rest_route('mengantar/v1', '/webhook', [
            'methods'             => ['POST', 'GET'],
            'callback'            => [$this, 'handle_incoming_webhook'],
            'permission_callback' => '__return_true',
        ]);
    }


    public function handle_incoming_webhook(WP_REST_Request $request) {
        if ($request->get_method() === 'GET') {
            return new WP_REST_Response(['success' => true, 'message' => 'Mengantar webhook endpoint active'], 200);
        }

        $opts   = get_option($this->option_name, []);
        $secret = trim($opts['webhook_secret'] ?? '');

        $raw_body = $request->get_body();

        if ($secret !== '') {
            $timestamp = $request->get_header('x_timestamp') ?? ($_SERVER['HTTP_X_TIMESTAMP'] ?? '');
            $received  = $request->get_header('x_signature') ?? ($_SERVER['HTTP_X_SIGNATURE'] ?? '');

            if ($timestamp === '' || $received === '') {
                return new WP_REST_Response(['success' => false, 'message' => 'Missing signature headers'], 401);
            }

            $now_ms = round(microtime(true) * 1000);
            if (abs($now_ms - (int) $timestamp) > 5 * 60 * 1000) {
                return new WP_REST_Response(['success' => false, 'message' => 'Request timestamp expired'], 401);
            }

            $expected = hash_hmac('sha256', $timestamp . '.' . $raw_body, $secret);
            if (!hash_equals($expected, $received)) {
                return new WP_REST_Response(['success' => false, 'message' => 'Invalid webhook signature'], 401);
            }
        }

        $payload = json_decode($raw_body, true);
        if (empty($payload) || !is_array($payload)) {
            $payload = $request->get_body_params();
        }

        if (empty($payload)) {
            return new WP_REST_Response(['success' => false, 'message' => 'Empty payload'], 400);
        }

        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : $payload;

        $order_id = strtoupper(sanitize_text_field($data['ORDER_ID'] ?? $data['order_id'] ?? $data['orderId'] ?? ''));
        $cnote_no = strtoupper(sanitize_text_field($data['cnote_no'] ?? $data['awb'] ?? $data['waybill'] ?? ''));
        $status   = sanitize_text_field($data['status'] ?? $data['pod_status'] ?? 'UPDATE');
        $desc     = sanitize_textarea_field(
            $data['description'] ?? $data['note'] ?? $data['remarks'] ?? $data['last_status'] ?? $data['message'] ?? ''
        );

        if ($order_id === '' && $cnote_no === '') {
            return new WP_REST_Response(['success' => false, 'message' => 'Missing ORDER_ID or cnote_no'], 422);
        }

        $raw_time = $data['lastStatusChange'] ?? $data['updatedAt'] ?? '';
        try {
            if (!empty($raw_time)) {
                $dt = new DateTime($raw_time);
            } elseif (!empty($timestamp) && is_numeric($timestamp)) {
                $dt = new DateTime('@' . floor(((int) $timestamp) / 1000));
            } else {
                $dt = new DateTime('now', new DateTimeZone('UTC'));
            }
            $dt->setTimezone(new DateTimeZone('Asia/Jakarta'));
            $event_time = $dt->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            $event_time = current_time('mysql');
        }

        global $wpdb;

        $duplicate = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->table_name}
             WHERE ((cnote_no = %s AND cnote_no != '') OR (order_id = %s AND order_id != ''))
               AND status = %s
               AND description = %s
               AND event_time = %s
             LIMIT 1",
            $cnote_no,
            $order_id,
            $status,
            $desc,
            $event_time
        ));

        if (!$duplicate) {
            $wpdb->insert(
                $this->table_name,
                [
                    'order_id'    => $order_id,
                    'cnote_no'    => $cnote_no,
                    'status'      => $status,
                    'description' => $desc,
                    'event_time'  => $event_time,
                    'raw_payload' => $raw_body ?: wp_json_encode($payload),
                ],
                ['%s', '%s', '%s', '%s', '%s', '%s']
            );
        }

        return new WP_REST_Response(['success' => true], 200);
    }


    public function add_settings_page() {
        add_options_page(
            'Pengaturan Cek Resi Mengantar',
            'Cek Resi Mengantar',
            'manage_options',
            'mengantar-cek-resi',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings() {
        register_setting($this->option_name, $this->option_name, [
            'sanitize_callback' => [$this, 'sanitize_settings']
        ]);
    }

    public function sanitize_settings($input) {
        return [
            'api_key'        => sanitize_text_field($input['api_key'] ?? ''),
            'search_param'   => sanitize_key($input['search_param'] ?? 'search'),
            'webhook_secret' => sanitize_text_field($input['webhook_secret'] ?? ''),
            'sandbox'        => !empty($input['sandbox']) ? 1 : 0,
        ];
    }

    public function render_settings_page() {
        $opts = get_option($this->option_name, [
            'api_key'        => '',
            'search_param'   => 'search',
            'webhook_secret' => '',
            'sandbox'        => 0,
        ]);

        $webhook_url = rest_url('mengantar/v1/webhook');
        ?>
        <div class="wrap">
            <h1>Pengaturan Cek Resi Mengantar</h1>
            <p>Pasang shortcode <code>[cek_resi_mengantar]</code> di halaman WordPress Anda.</p>

            <form method="post" action="options.php">
                <?php settings_fields($this->option_name); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="mcr_api_key">Mengantar API Key</label></th>
                        <td>
                            <input type="password" id="mcr_api_key" name="<?php echo esc_attr($this->option_name); ?>[api_key]"
                                value="<?php echo esc_attr($opts['api_key']); ?>" class="regular-text" required>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="mcr_search_param">Parameter Query Pencarian</label></th>
                        <td>
                            <input type="text" id="mcr_search_param" name="<?php echo esc_attr($this->option_name); ?>[search_param]"
                                value="<?php echo esc_attr($opts['search_param'] ?: 'search'); ?>" class="small-text">
                            <p class="description">Default: <code>search</code> (sesuaikan dengan parameter filter pada endpoint <code>GET /order</code>).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">URL Webhook Anda</th>
                        <td>
                            <input type="text" readonly value="<?php echo esc_attr($webhook_url); ?>" class="large-text code" onclick="this.select();">
                            <p class="description">Salin dan tempel URL ini ke pengaturan Webhook di dashboard Mengantar Anda.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="mcr_webhook_secret">Webhook Secret Key</label></th>
                        <td>
                            <input type="password" id="mcr_webhook_secret" name="<?php echo esc_attr($this->option_name); ?>[webhook_secret]"
                                value="<?php echo esc_attr($opts['webhook_secret']); ?>" class="regular-text" placeholder="Tempel Webhook Secret dari Mengantar">
                            <p class="description">Digunakan untuk memverifikasi header <code>X-Signature</code> (HMAC-SHA256) &amp; <code>X-Timestamp</code> dari Mengantar.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Mode Sandbox</th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[sandbox]" value="1" <?php checked(1, $opts['sandbox']); ?>>
                                Gunakan server Sandbox (<code>sandbox.mengantar.com</code>)
                            </label>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Simpan Pengaturan'); ?>
            </form>
        </div>
        <?php
    }

    public function register_assets() {
        wp_register_style(
            'mengantar-tracker-css',
            plugin_dir_url(__FILE__) . 'assets/tracker.css',
            [],
            '1.2.0'
        );
    }


    public function render_shortcode($atts) {
        wp_enqueue_style('mengantar-tracker-css');

        $atts = shortcode_atts([
            'placeholder' => 'Masukkan No. Resi (AWB) atau Order ID...',
            'button_text' => 'Cek Resi',
        ], $atts);

        ob_start();
        ?>
        <div class="mcr-container">
            <form id="mcr-form" class="mcr-form">
                <input type="text" id="mcr-input" class="mcr-input"
                    placeholder="<?php echo esc_attr($atts['placeholder']); ?>" required>
                <button type="submit" id="mcr-btn" class="mcr-btn">
                    <?php echo esc_html($atts['button_text']); ?>
                </button>
            </form>
            <div id="mcr-result" class="mcr-result" aria-live="polite"></div>
        </div>

        <script>
        (function() {
            const form = document.getElementById('mcr-form');
            if (!form) return;

            const esc = (str) => String(str ?? '').replace(/[&<>"']/g, m => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
            }[m]));

            const getBadgeClass = (status) => {
                const s = String(status || '').toUpperCase();
                if (s.includes('DELIVERED') && !s.includes('UN')) return 'mcr-badge-success';
                if (s.includes('RTS') || s.includes('CANCEL') || s.includes('FAILED')) return 'mcr-badge-danger';
                return 'mcr-badge-info';
            };

            form.addEventListener('submit', async function(e) {
                e.preventDefault();
                const input = document.getElementById('mcr-input');
                const box = document.getElementById('mcr-result');
                const btn = document.getElementById('mcr-btn');
                const resi = input.value.trim();

                if (!resi) return;
                const defaultLabel = btn.textContent;
                btn.disabled = true;
                btn.textContent = 'Mencari...';
                box.innerHTML = '<div class="mcr-loading">Mengambil data pengiriman...</div>';

                const formData = new FormData();
                formData.append('action', 'cek_resi_mengantar');
                formData.append('nonce', '<?php echo esc_js(wp_create_nonce('mengantar_track_nonce')); ?>');
                formData.append('resi', resi);

                try {
                    const res = await fetch('<?php echo esc_url(admin_url('admin-ajax.php')); ?>', {
                        method: 'POST',
                        body: formData
                    });
                    const json = await res.json();

                    if (!json.success) {
                        box.innerHTML = `<div class="mcr-alert mcr-alert-error">${esc(json.data.message)}</div>`;
                    } else {
                        const d = json.data;
                        let timelineHtml = '';

                        if (Array.isArray(d.history) && d.history.length > 0) {
                            const items = d.history.map((item, idx) => `
                                <li class="mcr-tl-item ${idx === 0 ? 'mcr-tl-latest' : ''}">
                                    <span class="mcr-tl-dot"></span>
                                    <div class="mcr-tl-content">
                                        <div class="mcr-tl-time">${esc(item.time)}</div>
                                        <div class="mcr-tl-status">${esc(item.status)}</div>
                                        ${item.desc ? `<div class="mcr-tl-desc">${esc(item.desc)}</div>` : ''}
                                    </div>
                                </li>
                            `).join('');

                            timelineHtml = `
                                <div class="mcr-timeline-wrap">
                                    <div class="mcr-timeline-title">Riwayat Perjalanan Paket</div>
                                    <ul class="mcr-timeline">${items}</ul>
                                </div>
                            `;
                        }

                        box.innerHTML = `
                            <div class="mcr-card">
                                <div class="mcr-card-header">
                                    <div>
                                        <span class="mcr-label">Nomor Resi (AWB)</span>
                                        <div class="mcr-awb">${esc(d.cnote_no)}</div>
                                    </div>
                                    <span class="mcr-badge ${getBadgeClass(d.status)}">${esc(d.status)}</span>
                                </div>
                                <div class="mcr-grid">
                                    <div class="mcr-row">
                                        <span class="mcr-key">No. Order</span>
                                        <span class="mcr-val">${esc(d.order_id)}</span>
                                    </div>
                                    <div class="mcr-row">
                                        <span class="mcr-key">Kurir / Layanan</span>
                                        <span class="mcr-val">${esc(d.courier)} (${esc(d.service)})</span>
                                    </div>
                                    <div class="mcr-row">
                                        <span class="mcr-key">Penerima</span>
                                        <span class="mcr-val">${esc(d.receiver_name)}</span>
                                    </div>
                                    <div class="mcr-row">
                                        <span class="mcr-key">Tujuan</span>
                                        <span class="mcr-val">${esc(d.destination)}</span>
                                    </div>
                                    <div class="mcr-row">
                                        <span class="mcr-key">Update Terakhir</span>
                                        <span class="mcr-val">${esc(d.last_update)}</span>
                                    </div>
                                </div>
                                ${timelineHtml}
                            </div>
                        `;
                    }
                } catch (err) {
                    box.innerHTML = '<div class="mcr-alert mcr-alert-error">Terjadi kesalahan koneksi ke server.</div>';
                } finally {
                    btn.disabled = false;
                    btn.textContent = defaultLabel;
                }
            });
        })();
        </script>
        <?php
        return ob_get_clean();
    }


    public function handle_ajax_tracking() {
        check_ajax_referer('mengantar_track_nonce', 'nonce');

        $query_input = strtoupper(sanitize_text_field(wp_unslash($_POST['resi'] ?? '')));
        if (strlen($query_input) < 5) {
            wp_send_json_error(['message' => 'Nomor resi atau Order ID tidak valid.']);
        }

        $opts    = get_option($this->option_name, []);
        $api_key = trim($opts['api_key'] ?? '');

        if (empty($api_key)) {
            wp_send_json_error(['message' => 'API Key Mengantar belum dikonfigurasi oleh admin.']);
        }

        $base_url     = !empty($opts['sandbox']) ? 'https://sandbox.mengantar.com' : 'https://api-public.mengantar.com';
        $search_param = !empty($opts['search_param']) ? $opts['search_param'] : 'search';

        $url = add_query_arg(
            [$search_param => $query_input],
            "{$base_url}/api/public/{$api_key}/order"
        );

        $response = wp_remote_get($url, ['timeout' => 15]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => 'Gagal terhubung ke server ekspedisi.']);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code === 403) {
            wp_send_json_error(['message' => 'Akses API ditolak (403). Periksa izin API Key Anda.']);
        }

        $orders = $body['data'] ?? [];
        if (empty($body['success']) || !is_array($orders)) {
            wp_send_json_error(['message' => 'Data pengiriman tidak ditemukan.']);
        }

        $matched = null;
        foreach ($orders as $item) {
            $cnote = strtoupper($item['cnote_no'] ?? '');
            $oid   = strtoupper($item['ORDER_ID'] ?? '');
            if ($query_input === $cnote || $query_input === $oid) {
                $matched = $item;
                break;
            }
        }

        if (!$matched) {
            wp_send_json_error(['message' => 'Nomor resi tidak ditemukan. Pastikan penulisan sudah benar.']);
        }

        $cnote_clean = strtoupper($matched['cnote_no'] ?? '');
        $oid_clean   = strtoupper($matched['ORDER_ID'] ?? '');

        $raw_name    = trim($matched['RECEIVER_NAME'] ?? '');
        $masked_name = $raw_name !== ''
            ? mb_substr($raw_name, 0, 1) . str_repeat('*', max(3, mb_strlen($raw_name) - 1))
            : '-';

        $last_change = '-';
        if (!empty($matched['lastStatusChange'])) {
            try {
                $dt = new DateTime($matched['lastStatusChange']);
                $dt->setTimezone(new DateTimeZone('Asia/Jakarta'));
                $last_change = $dt->format('d M Y, H:i') . ' WIB';
            } catch (Exception $e) {
                $last_change = $matched['lastStatusChange'];
            }
        }

        global $wpdb;
        $logs = [];
        if ($cnote_clean !== '' || $oid_clean !== '') {
            $logs = $wpdb->get_results($wpdb->prepare(
                "SELECT status, description, event_time
                 FROM {$this->table_name}
                 WHERE (cnote_no = %s AND cnote_no != '')
                    OR (order_id = %s AND order_id != '')
                 ORDER BY event_time DESC, id DESC",
                $cnote_clean,
                $oid_clean
            ), ARRAY_A);
        }

        $history = [];
        foreach ($logs as $row) {
            $formatted_time = date_i18n('d M Y, H:i', strtotime($row['event_time'])) . ' WIB';
            $history[] = [
                'time'   => $formatted_time,
                'status' => $row['status'],
                'desc'   => $row['description'],
            ];
        }

        if (empty($history)) {
            if ($last_change !== '-') {
                $history[] = [
                    'time'   => $last_change,
                    'status' => $matched['status'] ?? 'DIPROSES',
                    'desc'   => 'Status pengiriman terkini.',
                ];
            }
            if (!empty($matched['createdAt'])) {
                try {
                    $dtCreated = new DateTime($matched['createdAt']);
                    $dtCreated->setTimezone(new DateTimeZone('Asia/Jakarta'));
                    $history[] = [
                        'time'   => $dtCreated->format('d M Y, H:i') . ' WIB',
                        'status' => 'ORDER DIBUAT',
                        'desc'   => 'Pesanan telah dibuat dan menunggu penjemputan kurir.',
                    ];
                } catch (Exception $e) {
                }
            }
        }

        $destination = trim(($matched['RECEIVER_CITY'] ?? '') . ', ' . ($matched['RECEIVER_REGION'] ?? ''), ', ');

        wp_send_json_success([
            'cnote_no'      => $cnote_clean !== '' ? $cnote_clean : '(Menunggu Resi)',
            'order_id'      => $oid_clean !== '' ? $oid_clean : '-',
            'courier'       => $matched['courier'] ?? '-',
            'service'       => $matched['SERVICE_CODE'] ?? '-',
            'status'        => $matched['status'] ?? '-',
            'receiver_name' => $masked_name,
            'destination'   => $destination ?: '-',
            'last_update'   => $last_change,
            'history'       => $history,
        ]);
    }
}

new Mengantar_Cek_Resi_Plugin();