<?php
namespace WPAgentBridge\Api;

if (!defined('ABSPATH')) {
    exit;
}

use WPAgentBridge\Change_Journal;
use WPAgentBridge\Payment_Logs;

/**
 * GET /guardian/snapshot
 * Single read-only, dated raw-figures snapshot for the nightly e-commerce sentinel.
 * The plugin never decides severity: every threshold lives on the caller side.
 */
class Guardian_Controller extends Rest_Controller {

    const CACHE_TTL      = 60;
    const LOG_SCAN_BYTES = 8388608; // 8 MB backward scan cap per log file
    const ALMA_MIN_TOTAL = 150;

    /**
     * Snapshot window start (UTC timestamp).
     *
     * @var int
     */
    private $since = 0;

    /**
     * Number of best sellers inspected for stock-outs.
     *
     * @var int
     */
    private $top = 10;

    /**
     * Review funnel 30-day window start (UTC timestamp).
     *
     * @var int
     */
    private $review_since = 0;

    /**
     * Registered gateways cache for this request.
     *
     * @var array|null
     */
    private $gateways = null;

    public function register_routes() {
        register_rest_route(self::NAMESPACE, '/guardian/snapshot', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [$this, 'get_snapshot'],
            'permission_callback' => function ($request) {
                return $this->check_access($request, 'guardian');
            },
            'args'                => [
                'since'        => [
                    'default'           => '',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'top'          => [
                    'default'           => 10,
                    'sanitize_callback' => 'absint',
                ],
                'review_since' => [
                    'default'           => '',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function get_snapshot(\WP_REST_Request $request) {
        $started = microtime(true);
        $now     = time();

        $since_param = (string) $request->get_param('since');
        $since_ts    = $since_param !== '' ? strtotime($since_param) : false;
        if ($since_ts === false) {
            $since_ts = $now - DAY_IN_SECONDS;
        }
        // Clamp to [now - 31 days, now] to keep every query bounded.
        $this->since = (int) min($now, max($now - 31 * DAY_IN_SECONDS, $since_ts));
        $this->top   = min(50, max(1, (int) ($request->get_param('top') ?: 10)));

        $default_review_since = $now - 30 * DAY_IN_SECONDS;
        $parsed_review_since  = $this->parse_review_since((string) $request->get_param('review_since'));
        if ($parsed_review_since !== false) {
            $this->review_since = (int) min($now, max($default_review_since, $parsed_review_since));
            if ($parsed_review_since <= $default_review_since) {
                $review_cache_part = 'clamped_30d';
            } elseif ($parsed_review_since >= $now) {
                $review_cache_part = 'clamped_now';
            } else {
                $review_cache_part = (string) $this->review_since;
            }
        } else {
            $this->review_since = $default_review_since;
            $review_cache_part  = '';
        }

        $cache_key = 'agent_bridge_guardian_' . md5($this->since . '|' . $this->top . '|' . $review_cache_part);
        $cached    = get_transient($cache_key);
        if (is_array($cached)) {
            $cached['meta']['cached'] = true;
            return $this->response($cached);
        }

        $sections = [
            'php'       => 'section_php',
            'cache'     => 'section_cache',
            'payments'  => 'section_payments',
            'orders'    => 'section_orders',
            'alma'      => 'section_alma',
            'stock'     => 'section_stock',
            'scheduler' => 'section_scheduler',
            'mail'      => 'section_mail',
            'feeds'     => 'section_feeds',
            'whatsapp'  => 'section_whatsapp',
            'reviews'   => 'section_reviews',
            'changes'   => 'section_changes',
        ];

        $data    = [];
        $timings = [];
        foreach ($sections as $key => $method) {
            $t0 = microtime(true);
            try {
                $data[$key] = $this->$method();
            } catch (\Throwable $e) {
                $data[$key] = ['error' => Change_Journal::scrub(mb_substr($e->getMessage(), 0, 300))];
            }
            $timings[$key] = (int) round((microtime(true) - $t0) * 1000);
        }

        $payload = array_merge([
            'meta' => [
                'plugin_version' => WOO_GET_DATA_AI_VERSION,
                'wp_version'     => get_bloginfo('version'),
                'wc_version'     => defined('WC_VERSION') ? WC_VERSION : null,
                'php_version'    => PHP_VERSION,
                'hpos_enabled'   => $this->is_hpos_enabled(),
                'site_timezone'  => wp_timezone_string(),
                'since'          => $this->iso($this->since),
                'review_since'   => $this->iso($this->review_since),
                'top'            => $this->top,
                'generated_at'   => $this->iso($now),
                'urls'           => $this->store_urls(),
                'wc_pages'       => $this->store_wc_pages(),
                'duration_ms'    => (int) round((microtime(true) - $started) * 1000),
                'timings'        => $timings,
                'cached'         => false,
            ],
        ], $data);

        set_transient($cache_key, $payload, self::CACHE_TTL);

        return $this->response($payload);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param int|null $ts
     * @return string|null
     */
    private function iso($ts) {
        return $ts ? gmdate('Y-m-d\TH:i:s\Z', (int) $ts) : null;
    }

    /**
     * Parse optional review_since parameter (YYYY-MM-DD in site timezone, or ISO 8601).
     *
     * @param string $raw
     * @return int|false
     */
    private function parse_review_since($raw) {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return false;
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T\s]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+\-]\d{2}:?\d{2})?)?$/i', $raw, $m)) {
            return false;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }
        try {
            $tz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
            $dt = new \DateTimeImmutable($raw, $tz);
            return $dt->getTimestamp();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Evaluate mixed constant/option booleans ('yes', 'true', '1', 1, true).
     *
     * @param mixed $val
     * @return bool
     */
    private function is_truthy($val) {
        if (is_bool($val)) {
            return $val;
        }
        if (is_int($val) || is_float($val)) {
            return (int) $val === 1;
        }
        if (is_string($val)) {
            return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    /**
     * @return bool
     */
    private function is_wc() {
        return class_exists('WooCommerce') && function_exists('wc_get_orders');
    }

    /**
     * @return bool
     */
    private function is_hpos_enabled() {
        if (class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && method_exists('\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled')) {
            return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        }
        return false;
    }

    /**
     * Localized storefront URLs so visitor probes never guess paths (e.g. /commande/, /tableau-de-bord/).
     *
     * @return array{cart: ?string, checkout: ?string, myaccount: ?string, shop: ?string}
     */
    private function store_urls() {
        return [
            'cart'      => function_exists('wc_get_page_permalink') ? (string) wc_get_page_permalink('cart') : (function_exists('wc_get_cart_url') ? (string) wc_get_cart_url() : null),
            'checkout'  => function_exists('wc_get_page_permalink') ? (string) wc_get_page_permalink('checkout') : (function_exists('wc_get_checkout_url') ? (string) wc_get_checkout_url() : null),
            'myaccount' => function_exists('wc_get_page_permalink') ? (string) wc_get_page_permalink('myaccount') : null,
            'shop'      => function_exists('wc_get_page_permalink') ? (string) wc_get_page_permalink('shop') : null,
        ];
    }

    /**
     * Normalized path slugs for core WooCommerce pages (cart, checkout, myaccount, shop).
     *
     * @return array{cart: ?string, checkout: ?string, myaccount: ?string, shop: ?string}
     */
    private function store_wc_pages() {
        $urls  = $this->store_urls();
        $pages = [];
        foreach ($urls as $key => $url) {
            if (!is_string($url) || $url === '') {
                $pages[$key] = null;
                continue;
            }
            $path = wp_parse_url($url, PHP_URL_PATH);
            $pages[$key] = (is_string($path) && $path !== '') ? '/' . trim($path, '/') . '/' : null;
        }
        return $pages;
    }

    /**
     * Count orders via the WooCommerce data store (HPOS & CPT compatible).
     *
     * @param array $args
     * @return int
     */
    private function count_orders(array $args) {
        $result = wc_get_orders(array_merge([
            'type'     => 'shop_order',
            'limit'    => 1,
            'paginate' => true,
            'return'   => 'ids',
        ], $args));
        return is_object($result) && isset($result->total) ? (int) $result->total : 0;
    }

    /**
     * Raw paid status slugs returned by wc_get_is_paid_statuses() (guaranteed sequential array),
     * falling back to ['processing', 'completed'] when unavailable.
     *
     * @return string[]
     */
    private function raw_paid_statuses() {
        if (function_exists('wc_get_is_paid_statuses')) {
            $dynamic = wc_get_is_paid_statuses();
            if (is_array($dynamic)) {
                $clean = [];
                foreach ($dynamic as $status) {
                    if (!is_scalar($status)) {
                        continue;
                    }
                    $val = trim((string) $status);
                    if ($val !== '') {
                        $clean[] = $val;
                    }
                }
                return array_values(array_unique($clean));
            }
        }
        return ['processing', 'completed'];
    }

    /**
     * Normalized paid order statuses (both with and without 'wc-' prefix),
     * merging core paid statuses with dynamic wc_get_is_paid_statuses().
     *
     * @param bool $include_on_hold Include 'on-hold' for wc_order_stats best-seller parity.
     * @return string[]
     */
    private function paid_order_statuses($include_on_hold = false) {
        $base = ['processing', 'completed'];
        if ($include_on_hold) {
            $base[] = 'on-hold';
        }
        $base = array_merge($base, $this->raw_paid_statuses());

        $statuses = [];
        foreach ($base as $status) {
            if (!is_scalar($status)) {
                continue;
            }
            $clean = strtolower((string) preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) preg_replace('/^wc-/i', '', trim((string) $status))));
            if ($clean === '') {
                continue;
            }
            $statuses[] = 'wc-' . $clean;
            $statuses[] = $clean;
        }

        return array_values(array_unique($statuses));
    }

    /**
     * @return array<string, array{id: string, title: string, enabled: bool}>
     */
    private function gateways() {
        if ($this->gateways === null) {
            $this->gateways = class_exists(Payment_Logs::class) ? Payment_Logs::get_registered_gateways() : [];
        }
        return $this->gateways;
    }

    /**
     * @param string $table
     * @return bool
     */
    private function table_exists($table) {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }

    /**
     * Turn an absolute path into a wp-content relative one.
     *
     * @param string $path
     * @return string
     */
    private function relative_path($path) {
        $path = str_replace('\\', '/', (string) $path);
        $content = str_replace('\\', '/', WP_CONTENT_DIR);
        $abs = str_replace('\\', '/', ABSPATH);
        $path = str_replace([$content, rtrim($abs, '/')], ['wp-content', ''], $path);
        return ltrim($path, '/');
    }

    // -------------------------------------------------------------------------
    // Sections
    // -------------------------------------------------------------------------

    /**
     * PHP fatals since `since`, debug.log size and display flags.
     *
     * @return array
     */
    private function section_php() {
        $debug_log = WP_CONTENT_DIR . '/debug.log';
        if (defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG) && WP_DEBUG_LOG !== '' && !in_array(strtolower(WP_DEBUG_LOG), ['1', 'true'], true)) {
            $debug_log = WP_DEBUG_LOG;
        } elseif (!file_exists($debug_log)) {
            $ini_log = (string) ini_get('error_log');
            if ($ini_log !== '' && @is_file($ini_log)) {
                $debug_log = $ini_log;
            }
        }

        $files = [];
        if (@is_file($debug_log) && is_readable($debug_log)) {
            $files[] = $debug_log;
        }

        $wc_dir = class_exists(Payment_Logs::class) ? Payment_Logs::get_wc_logs_dir() : '';
        if ($wc_dir && is_dir($wc_dir)) {
            foreach ((array) glob($wc_dir . 'fatal-errors-*.log') as $f) {
                if (is_readable($f) && filemtime($f) >= $this->since) {
                    $files[] = $f;
                }
            }
        }

        $fatals = [];
        $total  = 0;
        foreach ($files as $file) {
            $this->scan_backwards($file, function ($line, $ts) use (&$fatals, &$total) {
                if (preg_match('/(has no fatal errors|will not be checked for fatal errors|checking for fatal errors|no fatal errors)/i', $line)) {
                    return;
                }
                if (!preg_match('/(?:PHP\s+(?:Fatal|Parse|Core|Compile)\s+error|Uncaught\s+[A-Za-z0-9_\\\\]*(?:Error|Exception)\b|Allowed memory size of|Maximum execution time of)/i', $line)) {
                    return;
                }
                $total++;

                $src_file = '';
                $src_line = null;
                if (preg_match('/in\s+(\S+?)(?:\s+on line\s+|:)(\d+)(?:\s|$|\))/i', $line, $m)) {
                    $src_file = $this->relative_path($m[1]);
                    $src_line = (int) $m[2];
                }

                // Strip timestamp prefix and normalize volatile parts for a stable fingerprint.
                $message = preg_replace('/^(\[[^\]]+\]|\d{4}-\d{2}-\d{2}T\S+\s+[A-Z]+)\s*/', '', $line);
                $message = Change_Journal::scrub($message);
                $normalized = preg_replace('#(?:[A-Za-z]:)?[\\\\/][^\s:\'"()]+#', '<path>', $message);
                $normalized = preg_replace('/\b[0-9a-f]{8,}\b/i', '<hex>', $normalized);
                $normalized = preg_replace('/\d+/', '<n>', $normalized);
                $fp = sha1($src_file . ':' . $src_line . ':' . $normalized);

                if (!isset($fatals[$fp])) {
                    $fatals[$fp] = [
                        'fingerprint' => $fp,
                        'message'     => mb_substr(str_replace([WP_CONTENT_DIR, ABSPATH], ['wp-content', ''], $message), 0, 300),
                        'file'        => $src_file,
                        'line'        => $src_line,
                        'count'       => 0,
                        'first_seen'  => $this->iso($ts),
                        'last_seen'   => $this->iso($ts),
                    ];
                }
                $fatals[$fp]['count']++;
                // Backward scan: each new hit is older.
                $fatals[$fp]['first_seen'] = $this->iso($ts);
            });
        }

        usort($fatals, function ($a, $b) {
            return $b['count'] <=> $a['count'];
        });

        $ini_display = strtolower((string) ini_get('display_errors'));

        return [
            'fatals_since'       => $total,
            'fatals_top'         => array_slice(array_values($fatals), 0, 5),
            'debug_log_bytes'    => (@is_file($debug_log) ? (int) filesize($debug_log) : null),
            'wp_debug'           => (bool) (defined('WP_DEBUG') && WP_DEBUG),
            'wp_debug_log'       => (bool) (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG),
            'wp_debug_display'   => (bool) (defined('WP_DEBUG') && WP_DEBUG && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY)),
            'ini_display_errors' => in_array($ini_display, ['1', 'on', 'true', 'yes', 'stdout'], true),
        ];
    }

    /**
     * Rocket.net / WP Rocket / Elementor cache hygiene, bot ?add-to-cart flood & .htaccess timeout guard.
     * Zero extra HTTP request, bounded I/O, zero PII.
     *
     * @return array
     */
    private function section_cache() {
        $cdn_purge_everything = defined('CDN_HTML_PURGE_EVERYTHING') ? (bool) CDN_HTML_PURGE_EVERYTHING : null;

        $cdn_debug_logs = [];
        if (defined('WPMU_PLUGIN_DIR') && is_dir(WPMU_PLUGIN_DIR)) {
            foreach ((array) glob(WPMU_PLUGIN_DIR . '/cdn-cache-management-debug.log*') as $f) {
                if (is_file($f)) {
                    $cdn_debug_logs[] = basename($f);
                }
            }
        }

        $elementor_cache_disabled = false;
        if (has_filter('elementor/document/cache/is_cache_enabled')) {
            try {
                $elementor_cache_disabled = (apply_filters('elementor/document/cache/is_cache_enabled', true, null) === false);
            } catch (\Throwable $e) {
                $elementor_cache_disabled = false;
            }
        }

        $wpr_settings   = get_option('wp_rocket_settings', null);
        $manual_preload = is_array($wpr_settings) && isset($wpr_settings['manual_preload']) ? (bool) $wpr_settings['manual_preload'] : null;

        $published_products = null;
        if ($this->is_wc()) {
            $counts = wp_count_posts('product');
            $published_products = isset($counts->publish) ? (int) $counts->publish : 0;
        }

        // Bounded scan of wc-logs/wfbt-server-side-*.log over last 24h for bot GET ?add-to-cart flood.
        $wfbt_bot_atc_24h = 0;
        $wc_dir = class_exists(Payment_Logs::class) ? Payment_Logs::get_wc_logs_dir() : '';
        if ($wc_dir && is_dir($wc_dir)) {
            $cutoff_24h = time() - DAY_IN_SECONDS;
            $saved_since = $this->since;
            $this->since = $cutoff_24h;
            foreach ((array) glob($wc_dir . 'wfbt-server-side-*.log') as $f) {
                if (is_readable($f) && filemtime($f) >= $cutoff_24h) {
                    $this->scan_backwards($f, function ($line) use (&$wfbt_bot_atc_24h) {
                        if (stripos($line, 'reason: bot') !== false && stripos($line, 'get_atc=yes') !== false) {
                            $wfbt_bot_atc_24h++;
                        }
                    });
                }
            }
            $this->since = $saved_since;
        }

        // Inspect .htaccess for SetEnv noabort 1 + max_execution_time > 300 without frontend PHP ceiling.
        $ht_noabort = false;
        $ht_max_exec = null;
        $htaccess_path = ABSPATH . '.htaccess';
        if (@is_file($htaccess_path) && is_readable($htaccess_path)) {
            $ht_raw = @file_get_contents($htaccess_path, false, null, 0, 131072);
            if (is_string($ht_raw) && $ht_raw !== '') {
                $ht_noabort = (bool) preg_match('/^\s*SetEnv\s+noabort\s+1\b/im', $ht_raw);
                if (preg_match('/^\s*php_value\s+max_execution_time\s+(\d+)/im', $ht_raw, $m)) {
                    $ht_max_exec = (int) $m[1];
                }
            }
        }
        $has_frontend_time_limit = false;
        if (defined('WPMU_PLUGIN_DIR') && is_dir(WPMU_PLUGIN_DIR)) {
            foreach ((array) glob(WPMU_PLUGIN_DIR . '/*.php') as $mu_f) {
                if (!is_readable($mu_f)) {
                    continue;
                }
                $mu_raw = @file_get_contents($mu_f, false, null, 0, 65536);
                if (is_string($mu_raw) && stripos($mu_raw, 'set_time_limit(') !== false) {
                    $has_frontend_time_limit = true;
                    break;
                }
            }
        }

        return [
            'cdn_html_purge_everything'        => $cdn_purge_everything,
            'cdn_debug_logs'                   => $cdn_debug_logs,
            'elementor_document_cache_disabled' => $elementor_cache_disabled,
            'wp_rocket_manual_preload'         => $manual_preload,
            'published_products_count'         => $published_products,
            'wfbt_bot_atc_24h'                 => $wfbt_bot_atc_24h,
            'htaccess_noabort'                 => $ht_noabort,
            'htaccess_max_execution_time'      => $ht_max_exec,
            'has_frontend_time_limit'          => $has_frontend_time_limit,
        ];
    }

    /**
     * Read a log file from the end, calling $callback($line, $ts) for every
     * timestamped line newer than `since`. Stops at the first older line or the byte cap.
     *
     * @param string   $file
     * @param callable $callback
     */
    private function scan_backwards($file, callable $callback) {
        $handle = @fopen($file, 'rb');
        if (!$handle) {
            return;
        }

        fseek($handle, 0, SEEK_END);
        $pos     = ftell($handle);
        $scanned = 0;
        $carry   = '';

        while ($pos > 0 && $scanned < self::LOG_SCAN_BYTES) {
            $read = min($pos, 65536);
            $pos -= $read;
            $scanned += $read;
            fseek($handle, $pos, SEEK_SET);
            $chunk = fread($handle, $read);
            if ($chunk === false) {
                break;
            }

            $lines = explode("\n", str_replace("\r", '', $chunk . $carry));
            $carry = $pos > 0 ? array_shift($lines) : '';

            for ($i = count($lines) - 1; $i >= 0; $i--) {
                $line = trim($lines[$i]);
                if ($line === '') {
                    continue;
                }
                $ts = 0;
                if (preg_match('/^\[([^\]]+)\]/', $line, $m) || preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+\-]\d{2}:\d{2})?)/', $line, $m)) {
                    $ts = (int) strtotime($m[1]);
                }
                if ($ts <= 0) {
                    continue; // Stack trace / continuation lines carry no timestamp.
                }
                if ($ts < $this->since) {
                    fclose($handle);
                    return;
                }
                $callback($line, $ts);
            }
        }

        fclose($handle);
    }

    /**
     * Gateways, failed orders per gateway, payment log errors (declined vs technical).
     *
     * @return array
     */
    private function section_payments() {
        if (!$this->is_wc()) {
            return ['error' => 'woocommerce_not_active'];
        }

        $gateways = array_values($this->gateways());

        $failed = [];
        foreach ($gateways as $gw) {
            if (!$gw['enabled']) {
                continue;
            }
            $failed[$gw['id']] = $this->count_orders([
                'status'         => ['failed'],
                'payment_method' => $gw['id'],
                'date_created'   => '>=' . $this->since,
            ]);
        }

        $log_errors = [];
        $truncated  = false;
        if (class_exists(Payment_Logs::class)) {
            $files = Payment_Logs::resolve_target_files('all', '', 0, Payment_Logs::scan_wc_log_files(), gmdate('Y-m-d', $this->since));

            foreach ($files as $f) {
                if ((int) $f['mtime'] < $this->since) {
                    continue;
                }
                $slug = Payment_Logs::detect_gateway_from_handle($f['handle']);
                if (!isset($log_errors[$slug])) {
                    $log_errors[$slug] = ['declined' => 0, 'technical' => 0];
                }

                $res = Payment_Logs::search_log_file($f['path'], 500, '', 'all', '', $this->since);
                if (!empty($res['has_more'])) {
                    $truncated = true;
                }
                foreach ($res['entries'] as $entry) {
                    $text  = (string) ($entry['message'] ?? '') . ' ' . (is_string($entry['context'] ?? null) ? $entry['context'] : wp_json_encode($entry['context'] ?? ''));
                    $level = strtoupper((string) ($entry['level'] ?? ''));

                    if (preg_match('/(declin|refus|insufficient|insuffisant|do_not_honor|expired_card|incorrect_cvc|card_error|3d\s?s|3-d secure|authentication_required|authentication failed|scored_no|not_eligible)/i', $text)) {
                        $log_errors[$slug]['declined']++;
                    } elseif (in_array($level, ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'], true)
                        || preg_match('/(\bHTTP\/?\s?[45]\d{2}\b|\bstatus(?:_code)?["\s:=]+[45]\d{2}\b|timed?\s?out|cURL error|signature|exception|fatal)/i', $text)) {
                        $log_errors[$slug]['technical']++;
                    }
                }
            }
        }

        return [
            'gateways'                 => array_map(function ($gw) {
                return ['id' => $gw['id'], 'enabled' => (bool) $gw['enabled'], 'title' => $gw['title']];
            }, $gateways),
            'failed_orders_since'      => $failed,
            'payment_log_errors_since' => $log_errors,
            'payment_logs_truncated'   => $truncated,
        ];
    }

    /**
     * Paid volume and stuck order counters.
     *
     * @return array
     */
    private function section_orders() {
        if (!$this->is_wc()) {
            return ['error' => 'woocommerce_not_active'];
        }

        $now              = time();
        $paid_statuses    = $this->raw_paid_statuses();
        $paid_for_queries = $this->paid_order_statuses(false);

        $missing_paid = [];
        if (function_exists('wc_get_order_statuses')) {
            $paid_clean = array_map(function ($s) {
                return strtolower((string) preg_replace('/^wc-/i', '', trim((string) $s)));
            }, $paid_statuses);
            $logistics_re = '/^(?:preparation|en-preparation|relais-dispo|pret-retrait|ready-for-pickup|in-transit|shipped|partial-delivery|expedie|livraison(?:-en-cours)?|delivered|livre)$/i';
            foreach (array_keys((array) wc_get_order_statuses()) as $st_key) {
                $slug = strtolower((string) preg_replace('/^wc-/i', '', trim((string) $st_key)));
                if ($slug !== '' && preg_match($logistics_re, $slug) && !in_array($slug, $paid_clean, true)) {
                    $missing_paid[] = $slug;
                }
            }
        }

        $last_paid = null;
        $recent    = wc_get_orders([
            'type'    => 'shop_order',
            'status'  => $paid_for_queries,
            'limit'   => 5,
            'orderby' => 'date',
            'order'   => 'DESC',
        ]);
        foreach ((array) $recent as $order) {
            $paid = $order->get_date_paid();
            if ($paid && ($last_paid === null || $paid->getTimestamp() > $last_paid)) {
                $last_paid = $paid->getTimestamp();
            }
        }

        $processing_args = [
            'status'       => ['processing'],
            'date_created' => ($now - 90 * DAY_IN_SECONDS) . '...' . ($now - 72 * HOUR_IN_SECONDS),
        ];
        $oldest = wc_get_orders(array_merge($processing_args, [
            'type'    => 'shop_order',
            'limit'   => 5,
            'orderby' => 'date',
            'order'   => 'ASC',
        ]));

        return [
            'paid_since'            => $this->count_orders([
                'status'    => $paid_for_queries,
                'date_paid' => '>=' . $this->since,
            ]),
            'paid_statuses'         => $paid_statuses,
            'missing_paid_statuses' => array_values(array_unique($missing_paid)),
            'last_paid_order_at'    => $this->iso($last_paid),
            'pending_over_24h'    => $this->count_orders([
                'status'       => ['pending'],
                'date_created' => ($now - 30 * DAY_IN_SECONDS) . '...' . ($now - DAY_IN_SECONDS),
            ]),
            'on_hold_over_48h'    => $this->count_orders([
                'status'       => ['on-hold'],
                'date_created' => ($now - 90 * DAY_IN_SECONDS) . '...' . ($now - 48 * HOUR_IN_SECONDS),
            ]),
            'processing_over_72h' => [
                'count'  => $this->count_orders($processing_args),
                'oldest' => array_map(function ($order) use ($now) {
                    $created = $order->get_date_created();
                    return [
                        'id'        => $order->get_id(),
                        'age_hours' => $created ? (int) floor(($now - $created->getTimestamp()) / HOUR_IN_SECONDS) : null,
                        'amount'    => round((float) $order->get_total(), 2),
                        'gateway'   => $order->get_payment_method(),
                    ];
                }, (array) $oldest),
            ],
            'windows_days'        => ['pending' => 30, 'on_hold' => 90, 'processing' => 90],
        ];
    }

    /**
     * Alma health: plugin & shield integrity, order statuses, unrecovered high tickets.
     *
     * @return array|null
     */
    private function section_alma() {
        if (!$this->is_wc()) {
            return null;
        }

        $alma_ids = [];
        foreach ($this->gateways() as $gw) {
            if ($gw['enabled'] && strpos($gw['id'], 'alma') === 0) {
                $alma_ids[] = $gw['id'];
            }
        }
        if (empty($alma_ids)) {
            return null;
        }

        // Alma plugin version (direct header read, no get_plugins() scan).
        $plugin_version = null;
        $alma_dir       = WP_PLUGIN_DIR . '/alma-gateway-for-woocommerce';
        if (is_dir($alma_dir)) {
            $candidates = array_merge([$alma_dir . '/alma-gateway-for-woocommerce.php'], (array) glob($alma_dir . '/*.php'));
            foreach (array_unique($candidates) as $file) {
                if (!is_readable($file)) {
                    continue;
                }
                $headers = get_file_data($file, ['Name' => 'Plugin Name', 'Version' => 'Version']);
                if (!empty($headers['Name'])) {
                    $plugin_version = $headers['Version'] ?: null;
                    break;
                }
            }
        }

        $shield_file = WPMU_PLUGIN_DIR . '/soyoo-alma-reunion-shield.php';
        $shield      = ['present' => false, 'md5' => null, 'version' => null];
        if (is_readable($shield_file)) {
            $headers = get_file_data($shield_file, ['Version' => 'Version']);
            $shield  = [
                'present' => true,
                'md5'     => md5_file($shield_file),
                'version' => $headers['Version'] ?: null,
            ];
        }

        $statuses = function_exists('wc_get_order_statuses') ? array_keys(wc_get_order_statuses()) : 'any';
        $by_status = [];
        $candidates = [];
        foreach ($alma_ids as $gid) {
            $orders = wc_get_orders([
                'type'           => 'shop_order',
                'status'         => $statuses,
                'payment_method' => $gid,
                'date_created'   => '>=' . $this->since,
                'limit'          => 500,
            ]);
            foreach ((array) $orders as $order) {
                $status = $order->get_status();
                $by_status[$status] = ($by_status[$status] ?? 0) + 1;
                if (in_array($status, ['pending', 'failed', 'cancelled'], true) && (float) $order->get_total() >= self::ALMA_MIN_TOTAL && count($candidates) < 50) {
                    $candidates[] = $order;
                }
            }
        }

        $now              = time();
        $salt             = wp_salt('auth');
        $paid_for_queries = $this->paid_order_statuses(false);
        $unrecovered      = [];
        $recovered        = [];
        foreach ($candidates as $order) {
            $email   = strtolower(trim((string) $order->get_billing_email()));
            $created = $order->get_date_created();
            $created_ts = $created ? $created->getTimestamp() : $now;
            $hash    = $email !== '' ? substr(hash_hmac('sha256', $email, $salt), 0, 16) : null;

            $is_recovered = false;
            if ($email !== '') {
                $paid_ids = wc_get_orders([
                    'type'          => 'shop_order',
                    'status'        => $paid_for_queries,
                    'billing_email' => $email,
                    'date_paid'     => $created_ts . '...' . ($created_ts + 48 * HOUR_IN_SECONDS),
                    'exclude'       => [$order->get_id()],
                    'limit'         => 1,
                    'return'        => 'ids',
                ]);
                $is_recovered = !empty($paid_ids);
            }

            if ($is_recovered) {
                $recovered[$hash] = true;
                continue;
            }

            $unrecovered[] = [
                'order_id'      => $order->get_id(),
                'amount'        => round((float) $order->get_total(), 2),
                'gateway'       => $order->get_payment_method(),
                'status'        => $order->get_status(),
                'plan'          => $this->first_meta($order, ['_alma_selected_plan', 'alma_selected_plan', '_alma_plan_key', '_alma_installments_count']),
                'alma_state'    => $this->first_meta($order, ['_alma_payment_state', '_alma_state', 'alma_state']),
                'customer_hash' => $hash,
                'minutes_ago'   => (int) floor(($now - $created_ts) / MINUTE_IN_SECONDS),
                'window_open'   => ($now - $created_ts) < 48 * HOUR_IN_SECONDS,
            ];
        }

        return [
            'gateways'                => $alma_ids,
            'plugin_version'          => $plugin_version,
            'shield'                  => $shield,
            'orders_since'            => $by_status,
            'high_ticket_threshold'   => self::ALMA_MIN_TOTAL,
            'unrecovered_high_ticket' => $unrecovered,
            'recovered_count'         => count($recovered),
        ];
    }

    /**
     * @param \WC_Order $order
     * @param string[]  $keys
     * @return string|null
     */
    private function first_meta($order, array $keys) {
        foreach ($keys as $key) {
            $value = $order->get_meta($key, true);
            if ($value !== '' && $value !== null && is_scalar($value)) {
                return mb_substr((string) $value, 0, 60);
            }
        }
        return null;
    }

    /**
     * Best sellers (30 days) out of stock or on backorder, published zero-price products.
     *
     * @return array
     */
    private function section_stock() {
        if (!$this->is_wc()) {
            return ['error' => 'woocommerce_not_active'];
        }

        global $wpdb;
        $lookup = $wpdb->prefix . 'wc_order_product_lookup';
        $stats  = $wpdb->prefix . 'wc_order_stats';
        $meta   = $wpdb->prefix . 'wc_product_meta_lookup';

        $issues = [];
        if ($this->table_exists($lookup) && $this->table_exists($stats)) {
            // Same aggregation as /woocommerce/analytics/top-performers (net revenue, paid statuses).
            $paid_sql_statuses   = $this->paid_order_statuses(true);
            $status_placeholders = implode("','", array_map('esc_sql', $paid_sql_statuses));
            $rows = $wpdb->get_results($wpdb->prepare("
                SELECT l.product_id, COALESCE(SUM(l.product_qty), 0) AS units, COALESCE(SUM(l.product_net_revenue), 0) AS revenue
                FROM {$lookup} l
                INNER JOIN {$stats} s ON l.order_id = s.order_id
                WHERE s.date_created >= %s
                AND s.status IN ('{$status_placeholders}')
                GROUP BY l.product_id
                ORDER BY revenue DESC
                LIMIT %d
            ", gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS), $this->top), ARRAY_A);

            foreach ((array) $rows as $row) {
                $product = wc_get_product((int) $row['product_id']);
                if (!$product) {
                    continue;
                }
                $status = $product->get_stock_status();
                if (!in_array($status, ['outofstock', 'onbackorder'], true)) {
                    continue;
                }
                $issues[] = [
                    'id'                => $product->get_id(),
                    'name'              => $product->get_name(),
                    'units_sold_30d'    => (int) $row['units'],
                    'stock_status'      => $status,
                    'out_of_stock_since' => null, // Not tracked natively by WooCommerce.
                ];
            }
        }

        $zero_price = null;
        if ($this->table_exists($meta)) {
            $zero_price = (int) $wpdb->get_var("
                SELECT COUNT(*) FROM {$meta} m
                INNER JOIN {$wpdb->posts} p ON p.ID = m.product_id
                WHERE p.post_type = 'product' AND p.post_status = 'publish'
                AND COALESCE(m.max_price, 0) = 0
            ");
        }

        return [
            'top_sellers_unavailable'    => $issues,
            'published_zero_price_count' => $zero_price,
        ];
    }

    /**
     * Action Scheduler backlog/failures and WP-Cron lag.
     *
     * @return array
     */
    private function section_scheduler() {
        global $wpdb;
        $now   = time();
        $table = $wpdb->prefix . 'actionscheduler_actions';

        $past_due = null;
        $failed   = null;
        $top      = [];
        if ($this->table_exists($table)) {
            $past_due = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE status = 'pending' AND scheduled_date_gmt < %s",
                gmdate('Y-m-d H:i:s', $now - 30 * MINUTE_IN_SECONDS)
            ));

            $since_sql = gmdate('Y-m-d H:i:s', $this->since);
            $failed = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE status = 'failed' AND last_attempt_gmt >= %s",
                $since_sql
            ));

            if ($failed > 0) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT hook, COUNT(*) AS cnt FROM {$table} WHERE status = 'failed' AND last_attempt_gmt >= %s GROUP BY hook ORDER BY cnt DESC LIMIT 5",
                    $since_sql
                ), ARRAY_A);
                foreach ((array) $rows as $row) {
                    $top[] = ['hook' => $row['hook'], 'count' => (int) $row['cnt']];
                }
            }
        }

        $overdue = 0;
        $crons   = _get_cron_array();
        if (is_array($crons) && !empty($crons)) {
            $first = (int) min(array_keys($crons));
            if ($first < $now) {
                $overdue = (int) floor(($now - $first) / MINUTE_IN_SECONDS);
            }
        }

        return [
            'as_past_due_pending'         => $past_due,
            'as_failed_since'             => $failed,
            'as_failed_top_hooks'         => $top,
            'wp_cron_overdue_max_minutes' => $overdue,
            'disable_wp_cron'             => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
        ];
    }

    /**
     * wp_mail_failed events journaled since `since`.
     *
     * @return array
     */
    private function section_mail() {
        $log = get_option(Change_Journal::MAIL_OPTION, []);
        $log = is_array($log) ? $log : [];

        $since  = $this->since;
        $recent = array_values(array_filter($log, function ($e) use ($since) {
            return is_array($e) && !empty($e['at']) && strtotime($e['at']) >= $since;
        }));

        return [
            'wp_mail_failed_since' => count($recent),
            'recent'               => array_slice(array_reverse($recent), 0, 5),
        ];
    }

    /**
     * Meta catalog feed metadata and Meta CAPI delivery counters (no XML parsing).
     *
     * @return array
     */
    private function section_feeds() {
        $result = ['meta_catalog' => null, 'meta_capi' => null];

        if (class_exists('\SOYOO\MetaCatalog\Feed_Generator')) {
            $status   = get_option('woo_meta_catalog_feed_status', []);
            $status   = is_array($status) ? $status : [];
            $upload   = wp_upload_dir();
            $file     = trailingslashit($upload['basedir']) . 'feeds/meta-catalog.xml';
            $exists   = is_file($file);

            $result['meta_catalog'] = [[
                'url'        => !empty($status['canonical_url']) ? (string) $status['canonical_url'] : trailingslashit($upload['baseurl']) . 'feeds/meta-catalog.xml',
                'mtime'      => $exists ? $this->iso(filemtime($file)) : null,
                'size_bytes' => $exists ? (int) filesize($file) : null,
                'item_count' => isset($status['total_items']) && ($status['status'] ?? '') === 'completed' ? (int) $status['total_items'] : null,
                'status'     => isset($status['status']) ? (string) $status['status'] : null,
            ]];
        }

        if (defined('WFBT_VERSION') || class_exists('\WFBT\Core')) {
            global $wpdb;
            $table = $wpdb->prefix . 'actionscheduler_actions';
            if ($this->table_exists($table)) {
                $since_sql = gmdate('Y-m-d H:i:s', $this->since);
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT status, COUNT(*) AS cnt FROM {$table} WHERE hook = 'wfbt_send_capi_event' AND status IN ('complete', 'failed') AND last_attempt_gmt >= %s GROUP BY status",
                    $since_sql
                ), ARRAY_A);
                $counts = ['complete' => 0, 'failed' => 0];
                foreach ((array) $rows as $row) {
                    $counts[$row['status']] = (int) $row['cnt'];
                }
                $result['meta_capi'] = [
                    'capi_events_sent_since' => $counts['complete'],
                    'capi_errors_since'      => $counts['failed'],
                    'source'                 => 'action_scheduler:wfbt_send_capi_event',
                ];
            } else {
                $result['meta_capi'] = ['capi_events_sent_since' => null, 'capi_errors_since' => null];
            }
        }

        return $result;
    }

    /**
     * WhatsApp gateway health, banned unofficial connectors, 7-day counters & last scrubbed error.
     * Zero PII exposed.
     *
     * @return array
     */
    private function section_whatsapp() {
        global $wpdb;
        $now          = time();
        $since_7d_ts  = $now - 7 * DAY_IN_SECONDS;
        $since_7d_gmt = gmdate('Y-m-d H:i:s', $since_7d_ts);

        // 1. Active official WhatsApp bridge detection (SOYOO / Cloud API / ManyChat).
        $enabled = false;
        foreach (['CC_WHATSAPP_IS_ACTIVE', 'SOYOO_WA_MANYCHAT_ACTIVE', 'JN_WHATSAPP_IS_ACTIVE'] as $const_name) {
            if (defined($const_name) && $this->is_truthy(constant($const_name))) {
                $enabled = true;
                break;
            }
        }
        if (!$enabled) {
            foreach (['cdc_whatsapp_manychat_enabled', 'soyoo_whatsapp_manychat_enabled'] as $opt_name) {
                if ($this->is_truthy(get_option($opt_name, false))) {
                    $enabled = true;
                    break;
                }
            }
        }
        if (!$enabled) {
            $cloud_creds = get_option('_soyoo_alma_wa_cloud_credentials', []);
            if (is_string($cloud_creds) && $cloud_creds !== '') {
                $decoded_creds = json_decode($cloud_creds, true);
                if (is_array($decoded_creds)) {
                    $cloud_creds = $decoded_creds;
                }
            }
            if (is_array($cloud_creds)) {
                $wa_token = trim((string) ($cloud_creds['token'] ?? $cloud_creds['access_token'] ?? ''));
                $wa_phone = trim((string) ($cloud_creds['phone_id'] ?? $cloud_creds['phone_number_id'] ?? ''));
                if ($wa_token !== '' && $wa_phone !== '') {
                    $enabled = true;
                }
            }
        }

        // 2. Banned unofficial connectors (active plugins + active WPCode / Code Snippets).
        $banned = [];
        $active_plugins = (array) get_option('active_plugins', []);
        if (function_exists('is_multisite') && is_multisite()) {
            $active_plugins = array_merge($active_plugins, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        foreach (array_unique($active_plugins) as $plugin_file) {
            if (!is_string($plugin_file) || $plugin_file === '') {
                continue;
            }
            if (preg_match('/(?:wawp|ultramsg|wp-whatsapp-wawp)/i', $plugin_file)) {
                $banned[] = $plugin_file;
                continue;
            }
            $full_plugin_path = WP_PLUGIN_DIR . '/' . ltrim($plugin_file, '/');
            if (is_readable($full_plugin_path)) {
                $headers = get_file_data($full_plugin_path, ['Name' => 'Plugin Name']);
                if (!empty($headers['Name']) && preg_match('/(?:wawp|ultramsg|wp-whatsapp-wawp)/i', (string) $headers['Name'])) {
                    $banned[] = $plugin_file;
                }
            }
        }

        // Active WPCode snippets ('wpcode' CPT with post_status = 'publish').
        $wpcode_rows = $wpdb->get_results($wpdb->prepare("
            SELECT p.ID, p.post_content, pm.meta_key, pm.meta_value
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} pm
                ON pm.post_id = p.ID AND pm.meta_key IN ('_wpcode_snippet_code', 'wpcode_snippet_code')
            WHERE p.post_type = 'wpcode'
              AND p.post_status = 'publish'
              AND (
                  p.post_content LIKE %s OR p.post_content LIKE %s OR p.post_content LIKE %s
                  OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s
              )
            LIMIT 100
        ", '%wawp.net%', '%wawp.io%', '%ultramsg.com%', '%wawp.net%', '%wawp.io%', '%ultramsg.com%'), ARRAY_A);

        $wpcode_by_id = [];
        foreach ((array) $wpcode_rows as $row) {
            $sid = (int) ($row['ID'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            if (!isset($wpcode_by_id[$sid])) {
                $wpcode_by_id[$sid] = ['post_content' => (string) ($row['post_content'] ?? ''), 'meta' => []];
            }
            if (!empty($row['meta_key']) && isset($row['meta_value']) && $row['meta_value'] !== '') {
                $wpcode_by_id[$sid]['meta'][(string) $row['meta_key']] = (string) $row['meta_value'];
            }
        }
        foreach ($wpcode_by_id as $sid => $entry) {
            $code = $entry['meta']['_wpcode_snippet_code']
                ?? $entry['meta']['wpcode_snippet_code']
                ?? $entry['post_content'];
            $prov = $this->detect_banned_whatsapp_in_code($code);
            if ($prov !== null) {
                $banned[] = 'wpcode:#' . $sid . ' (' . $prov . ')';
            }
        }

        // Active Code Snippets rows ({$wpdb->prefix}snippets with active = 1).
        $snippets_table = $wpdb->prefix . 'snippets';
        if ($this->table_exists($snippets_table)) {
            $cs_rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, code FROM `{$snippets_table}` WHERE active = 1 AND (code LIKE %s OR code LIKE %s OR code LIKE %s) LIMIT 50",
                '%wawp.net%',
                '%wawp.io%',
                '%ultramsg.com%'
            ), ARRAY_A);
            foreach ((array) $cs_rows as $row) {
                $prov = $this->detect_banned_whatsapp_in_code((string) ($row['code'] ?? ''));
                if ($prov !== null) {
                    $banned[] = 'snippets:#' . (int) $row['id'] . ' (' . $prov . ')';
                }
            }
        }

        // 3. 7-day WooCommerce order notes counters + last scrubbed error.
        $notes_row = $wpdb->get_row($wpdb->prepare("
            SELECT
                COALESCE(SUM(CASE
                    WHEN comment_content LIKE %s
                      OR comment_content LIKE %s
                      OR comment_content LIKE %s
                    THEN 1 ELSE 0 END), 0) AS sent_7d,
                COALESCE(SUM(CASE
                    WHEN comment_content LIKE %s
                      OR (comment_content LIKE %s AND comment_content LIKE %s)
                    THEN 1 ELSE 0 END), 0) AS trial_skipped_7d,
                COALESCE(SUM(CASE
                    WHEN comment_content LIKE %s
                     AND comment_content NOT LIKE %s
                     AND comment_content NOT LIKE %s
                    THEN 1 ELSE 0 END), 0) AS failed_notes_7d
            FROM {$wpdb->comments}
            WHERE comment_type = 'order_note'
              AND comment_approved != 'trash'
              AND comment_date_gmt >= %s
        ",
            'Message WhatsApp envoyé%',
            '%Relance WhatsApp envoyée%',
            'WhatsApp CSAT envoyé%',
            '%Permission denied to import wa_id%',
            'WhatsApp non envoyé%',
            '%import wa_id%',
            'Erreur API WhatsApp%',
            '%Permission denied to import wa_id%',
            '%import wa_id%',
            $since_7d_gmt
        ), ARRAY_A);

        $sent_7d          = (int) ($notes_row['sent_7d'] ?? 0);
        $trial_skipped_7d = (int) ($notes_row['trial_skipped_7d'] ?? 0);
        $failed_notes_7d  = (int) ($notes_row['failed_notes_7d'] ?? 0);

        $last_error = null;
        if ($failed_notes_7d > 0) {
            $raw_last_error = $wpdb->get_var($wpdb->prepare("
                SELECT comment_content
                FROM {$wpdb->comments}
                WHERE comment_type = 'order_note'
                  AND comment_approved != 'trash'
                  AND comment_date_gmt >= %s
                  AND comment_content LIKE %s
                  AND comment_content NOT LIKE %s
                  AND comment_content NOT LIKE %s
                ORDER BY comment_date_gmt DESC, comment_ID DESC
                LIMIT 1
            ",
                $since_7d_gmt,
                'Erreur API WhatsApp%',
                '%Permission denied to import wa_id%',
                '%import wa_id%'
            ));
            if (is_string($raw_last_error) && trim($raw_last_error) !== '') {
                $clean_err = wp_strip_all_tags($raw_last_error);
                $clean_err = preg_replace('/\s+/u', ' ', (string) $clean_err);
                $clean_err = Change_Journal::scrub(trim((string) $clean_err));
                if (class_exists('\WPAgentBridge\Redaction')) {
                    $clean_err = \WPAgentBridge\Redaction::redact_string($clean_err, true);
                }
                $last_error = mb_substr($clean_err, 0, 160);
            }
        }

        // 4. Failed Action Scheduler jobs on 7d whose hook contains 'whatsapp' or 'wawp'.
        $as_failed_7d = 0;
        $as_table     = $wpdb->prefix . 'actionscheduler_actions';
        if ($this->table_exists($as_table)) {
            $as_failed_7d = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$as_table} WHERE status = 'failed' AND last_attempt_gmt >= %s AND (LOWER(hook) LIKE %s OR LOWER(hook) LIKE %s)",
                $since_7d_gmt,
                '%whatsapp%',
                '%wawp%'
            ));
        }

        // 5. Eligible paid/completed orders with a Réunion or France mobile phone over last 7 days.
        $triggers_7d = ($enabled && $this->is_wc()) ? $this->count_whatsapp_triggers_7d($since_7d_ts) : 0;

        return [
            'enabled'                => $enabled,
            'banned_connectors'      => array_values(array_unique($banned)),
            'sent_7d'                => $sent_7d,
            'trial_wa_id_skipped_7d' => $trial_skipped_7d,
            'failed_7d'              => $failed_notes_7d + $as_failed_7d,
            'triggers_7d'            => $triggers_7d,
            'last_error'             => $last_error,
        ];
    }

    /**
     * Detect an active call to wawp.net, wawp.io, or ultramsg.com in snippet code,
     * ignoring PHP comments, adapter function names, and snippets gated by *_WAWP_IS_ACTIVE = false.
     *
     * @param string $code
     * @return string|null 'wawp'|'ultramsg'|null
     */
    private function detect_banned_whatsapp_in_code($code) {
        $code = (string) $code;
        if ($code === '') {
            return null;
        }

        // Strip PHP comments via tokenizer so historical docblocks never trigger false positives.
        $clean = $code;
        if (function_exists('token_get_all')) {
            $wrapped = (strpos($code, '<?') === false) ? "<?php\n" . $code : $code;
            $tokens  = @token_get_all($wrapped);
            if (is_array($tokens)) {
                $buf = '';
                foreach ($tokens as $tok) {
                    if (is_array($tok)) {
                        if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) {
                            continue;
                        }
                        $buf .= $tok[1];
                    } else {
                        $buf .= $tok;
                    }
                }
                $clean = $buf;
            }
        }

        if (!preg_match('/\b(?:wawp\.(?:net|io)|ultramsg\.com)\b/i', $clean, $m)) {
            return null;
        }

        // Ignore if *_WAWP_IS_ACTIVE is explicitly defined to false in the snippet or runtime.
        if (preg_match('/define\s*\(\s*[\'"][A-Z0-9_]*WAWP_IS_ACTIVE[\'"]\s*,\s*(?:false|0|[\'"](?:false|0|no|off)[\'"])\s*\)/i', $clean)) {
            return null;
        }
        if (preg_match_all('/\b([A-Z0-9_]*WAWP_IS_ACTIVE)\b/', $clean, $cm)) {
            foreach (array_unique($cm[1]) as $const_name) {
                if (defined($const_name) && !$this->is_truthy(constant($const_name))) {
                    return null;
                }
            }
        }

        return stripos($m[0], 'ultramsg') !== false ? 'ultramsg' : 'wawp';
    }

    /**
     * Check whether a raw billing phone is an eligible Réunion (+262 692/693, 0692/0693)
     * or Metropolitan France (+33 6/7, 06/07) mobile number.
     *
     * @param string $raw_phone
     * @return bool
     */
    private function is_eligible_whatsapp_mobile($raw_phone) {
        $phone = preg_replace('/[\s\-\.\(\)\x{00A0}]+/u', '', (string) $raw_phone);
        if ($phone === null || $phone === '') {
            return false;
        }
        if (strpos($phone, '00') === 0) {
            $phone = '+' . substr($phone, 2);
        }
        $phone = (string) preg_replace('/^\+2620(69[23]\d{6})$/', '+262$1', $phone);
        $phone = (string) preg_replace('/^\+330([67]\d{8})$/', '+33$1', $phone);

        if (preg_match('/^\+?(?:26269[23]\d{6}|33[67]\d{8})$/', $phone)) {
            return true;
        }
        if (preg_match('/^0(?:69[23]\d{6}|[67]\d{8})$/', $phone)) {
            return true;
        }
        return false;
    }

    /**
     * Count orders that transitioned to a paid/completed status in the last 7 days
     * and carry an eligible billing mobile phone (HPOS & CPT compatible, memory-safe, zero PII).
     *
     * @param int $since_ts
     * @return int
     */
    private function count_whatsapp_triggers_7d($since_ts) {
        global $wpdb;
        $since_gmt         = gmdate('Y-m-d H:i:s', (int) $since_ts);
        $paid_statuses     = $this->paid_order_statuses(false);
        $status_sql_values = implode("','", array_map('esc_sql', $paid_statuses));

        if ($this->is_hpos_enabled()) {
            $orders_table = $wpdb->prefix . 'wc_orders';
            $addr_table   = $wpdb->prefix . 'wc_order_addresses';
            $op_table     = $wpdb->prefix . 'wc_order_operational_data';

            if ($this->table_exists($orders_table) && $this->table_exists($addr_table)) {
                if ($this->table_exists($op_table)) {
                    $rows = $wpdb->get_results($wpdb->prepare("
                        SELECT DISTINCT o.id, oa.phone
                        FROM {$orders_table} o
                        INNER JOIN {$addr_table} oa
                            ON oa.order_id = o.id AND oa.address_type = 'billing'
                        LEFT JOIN {$op_table} od
                            ON od.order_id = o.id
                        WHERE o.type = 'shop_order'
                          AND o.status IN ('{$status_sql_values}')
                          AND (o.date_updated_gmt >= %s OR o.date_created_gmt >= %s)
                          AND (
                              od.date_paid_gmt >= %s
                              OR od.date_completed_gmt >= %s
                              OR (od.date_paid_gmt IS NULL AND od.date_completed_gmt IS NULL AND o.date_created_gmt >= %s)
                          )
                          AND oa.phone IS NOT NULL
                          AND oa.phone != ''
                        LIMIT 5000
                    ", $since_gmt, $since_gmt, $since_gmt, $since_gmt, $since_gmt), ARRAY_A);
                } else {
                    $rows = $wpdb->get_results($wpdb->prepare("
                        SELECT DISTINCT o.id, oa.phone
                        FROM {$orders_table} o
                        INNER JOIN {$addr_table} oa
                            ON oa.order_id = o.id AND oa.address_type = 'billing'
                        WHERE o.type = 'shop_order'
                          AND o.status IN ('{$status_sql_values}')
                          AND o.date_created_gmt >= %s
                          AND oa.phone IS NOT NULL
                          AND oa.phone != ''
                        LIMIT 5000
                    ", $since_gmt), ARRAY_A);
                }

                $count = 0;
                foreach ((array) $rows as $row) {
                    if ($this->is_eligible_whatsapp_mobile((string) ($row['phone'] ?? ''))) {
                        $count++;
                    }
                }
                return $count;
            }
        }

        // Legacy CPT storage (wp_posts + wp_postmeta).
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT DISTINCT p.ID, p.post_date_gmt, pm_phone.meta_value AS phone, pm_paid.meta_value AS date_paid, pm_comp.meta_value AS date_completed
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm_phone
                ON pm_phone.post_id = p.ID AND pm_phone.meta_key = '_billing_phone' AND pm_phone.meta_value != ''
            LEFT JOIN {$wpdb->postmeta} pm_paid
                ON pm_paid.post_id = p.ID AND pm_paid.meta_key = '_date_paid'
            LEFT JOIN {$wpdb->postmeta} pm_comp
                ON pm_comp.post_id = p.ID AND pm_comp.meta_key = '_date_completed'
            WHERE p.post_type = 'shop_order'
              AND p.post_status IN ('{$status_sql_values}')
              AND (p.post_modified_gmt >= %s OR p.post_date_gmt >= %s)
            LIMIT 5000
        ", $since_gmt, $since_gmt), ARRAY_A);

        $count = 0;
        foreach ((array) $rows as $row) {
            $paid_raw = isset($row['date_paid']) ? trim((string) $row['date_paid']) : '';
            $comp_raw = isset($row['date_completed']) ? trim((string) $row['date_completed']) : '';
            $paid_ts  = $paid_raw !== '' ? (ctype_digit($paid_raw) ? (int) $paid_raw : (int) strtotime($paid_raw)) : 0;
            $comp_ts  = $comp_raw !== '' ? (ctype_digit($comp_raw) ? (int) $comp_raw : (int) strtotime($comp_raw)) : 0;
            $in_win   = ($paid_ts >= $since_ts)
                || ($comp_ts >= $since_ts)
                || ($paid_ts <= 0 && $comp_ts <= 0 && !empty($row['post_date_gmt']) && (int) strtotime($row['post_date_gmt'] . ' UTC') >= $since_ts);

            if ($in_win && $this->is_eligible_whatsapp_mobile((string) ($row['phone'] ?? ''))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Post-purchase product review funnel (30-day rolling window or `review_since` floor).
     * Dynamically discovers `{$wpdb->prefix}%_review_email_logs` tables; never targets CSAT Google Maps flows.
     * Zero PII exposed.
     *
     * @return array
     */
    private function section_reviews() {
        global $wpdb;

        $review_since_gmt   = gmdate('Y-m-d H:i:s', $this->review_since);
        $review_since_local = function_exists('wp_date')
            ? wp_date('Y-m-d H:i:s', $this->review_since)
            : get_date_from_gmt($review_since_gmt, 'Y-m-d H:i:s');

        $reviews_created_30d = (int) $wpdb->get_var($wpdb->prepare("
            SELECT COUNT(*)
            FROM {$wpdb->comments} c
            INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
            WHERE c.comment_type = 'review'
              AND p.post_type = 'product'
              AND c.comment_approved NOT IN ('trash', 'spam')
              AND c.comment_date_gmt >= %s
        ", $review_since_gmt));

        $like_pattern = $wpdb->esc_like($wpdb->prefix) . '%\_review\_email\_logs';
        $raw_tables   = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like_pattern));

        $valid_tables = [];
        foreach ($raw_tables as $tbl) {
            $tbl = (string) $tbl;
            if ($tbl !== '' && preg_match('/^[A-Za-z0-9_]+$/', $tbl)) {
                $valid_tables[] = $tbl;
            }
        }

        if (empty($valid_tables)) {
            return [
                'reminders_sent_30d'     => null,
                'reminders_email_30d'    => null,
                'reminders_whatsapp_30d' => null,
                'reviews_created_30d'    => $reviews_created_30d,
                'log_table'              => null,
            ];
        }

        $email_total = 0;
        $wa_total    = 0;
        $rel_tables  = [];

        foreach ($valid_tables as $tbl) {
            $cols_raw = (array) $wpdb->get_col("SHOW COLUMNS FROM `{$tbl}`", 0);
            $cols     = array_map('strtolower', array_map('strval', $cols_raw));
            $date_col = in_array('sent_at', $cols, true) ? 'sent_at' : (in_array('created_at', $cols, true) ? 'created_at' : null);
            if ($date_col === null) {
                continue;
            }

            $status_where = in_array('status', $cols, true) ? "AND status = 'sent'" : '';
            if (in_array('channel', $cols, true)) {
                $row = $wpdb->get_row($wpdb->prepare("
                    SELECT
                        COALESCE(SUM(CASE WHEN channel IS NULL OR channel = '' OR LOWER(channel) = 'email' THEN 1 ELSE 0 END), 0) AS email_cnt,
                        COALESCE(SUM(CASE WHEN LOWER(channel) = 'whatsapp' THEN 1 ELSE 0 END), 0) AS wa_cnt
                    FROM `{$tbl}`
                    WHERE `{$date_col}` >= %s {$status_where}
                ", $review_since_local), ARRAY_A);
            } else {
                $row = $wpdb->get_row($wpdb->prepare("
                    SELECT COUNT(*) AS email_cnt, 0 AS wa_cnt
                    FROM `{$tbl}`
                    WHERE `{$date_col}` >= %s {$status_where}
                ", $review_since_local), ARRAY_A);
            }

            $email_total += (int) ($row['email_cnt'] ?? 0);
            $wa_total    += (int) ($row['wa_cnt'] ?? 0);
            $rel_tables[] = (strpos($tbl, $wpdb->prefix) === 0) ? substr($tbl, strlen($wpdb->prefix)) : $tbl;
        }

        if (empty($rel_tables)) {
            return [
                'reminders_sent_30d'     => null,
                'reminders_email_30d'    => null,
                'reminders_whatsapp_30d' => null,
                'reviews_created_30d'    => $reviews_created_30d,
                'log_table'              => null,
            ];
        }

        return [
            'reminders_sent_30d'     => $email_total + $wa_total,
            'reminders_email_30d'    => $email_total,
            'reminders_whatsapp_30d' => $wa_total,
            'reviews_created_30d'    => $reviews_created_30d,
            'log_table'              => implode(',', $rel_tables),
        ];
    }

    /**
     * Change journal entries since `since`.
     *
     * @return array
     */
    private function section_changes() {
        return Change_Journal::get_since($this->since);
    }
}
