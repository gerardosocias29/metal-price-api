<?php
/**
 * Plugin Name: Metal Prices Fetcher
 * Description: Fetch metal prices from metalpriceapi.com nightly (midnight) and store into DB with logs. Manual trigger via admin, WP-CLI, or REST.
 * Version: 1.4
 * Author: (you)
 */

if ( ! defined('ABSPATH') ) exit;

class MP_Metal_Prices_Fetcher {

    private static $instance;
    private $table_prices;
    private $table_logs;
    // private $api_currencies = 'XAU,XPD,XPT,USDXAU,USDXPD,USDXPT';
    private $base_currency    = 'USD';

    public static function instance() {
        if ( ! self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function __construct() {
        global $wpdb;
        $this->table_prices = $wpdb->prefix . 'metal_prices';
        $this->table_logs   = $wpdb->prefix . 'metal_price_logs';

        register_activation_hook( __FILE__, array( $this, 'activate' ) );
        register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );

        add_action( 'mp_fetch_prices', array( $this, 'fetch_and_store' ), 10, 1 );

        add_action( 'admin_menu', array( $this, 'admin_menu' ) );
        add_action( 'admin_post_mp_manual_fetch', array( $this, 'handle_manual_fetch' ) );

        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

        // WP-CLI command
        if ( defined('WP_CLI') && WP_CLI ) {
            \WP_CLI::add_command( 'metalprices', function($args,$assoc_args){
                $ok = MP_Metal_Prices_Fetcher::instance()->fetch_and_store( array('source'=>'wpcli') );
                if ( $ok ) \WP_CLI::success('Fetch OK');
                else \WP_CLI::error('Fetch failed (check logs)');
            } );
        }
    }

    public function activate() {
        global $wpdb;
        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "
        CREATE TABLE {$this->table_prices} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            currency VARCHAR(10) NOT NULL,
            price DECIMAL(22,8) NOT NULL,
            base_currency VARCHAR(10) NOT NULL,
            fetched_at DATETIME NOT NULL,
            raw_json LONGTEXT,
            PRIMARY KEY (id)
        ) $charset_collate;
        
        CREATE TABLE {$this->table_logs} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            action VARCHAR(50) NOT NULL,
            message TEXT NOT NULL,
            run_at DATETIME NOT NULL,
            source VARCHAR(30) NOT NULL,
            PRIMARY KEY (id)
        ) $charset_collate;";

        dbDelta( $sql );

        if ( ! wp_next_scheduled( 'mp_fetch_prices' ) ) {
            if ( function_exists('wp_timezone') ) {
                $dt = new DateTime('tomorrow midnight', wp_timezone());
                $ts = $dt->getTimestamp();
            } else {
                $ts = strtotime('tomorrow midnight', current_time('timestamp'));
            }
            wp_schedule_event( $ts, 'daily', 'mp_fetch_prices' );
        }
    }

    public function deactivate() {
        wp_clear_scheduled_hook( 'mp_fetch_prices' );
    }

    public function fetch_and_store( $args = array() ) {
        if ( get_transient('mp_fetch_lock') ) {
            $this->log('lock', 'Fetch already running', $args['source'] ?? 'cron');
            return false;
        }
        set_transient('mp_fetch_lock', 1, 15 * MINUTE_IN_SECONDS);

        // Get API key (constant > option)
        $api_key = defined('METALPRICE_API_KEY') ? METALPRICE_API_KEY : get_option('mp_api_key', '');
        $api_currencies = get_option('mp_api_currencies', 'XAU,XPD,XPT');

        if ( empty($api_key) ) {
            $this->log('error', 'Missing API key.', $args['source'] ?? 'cron');
            delete_transient('mp_fetch_lock');
            return false;
        }

        $url = add_query_arg( array(
            'api_key'   => rawurlencode($api_key),
            'base'      => rawurlencode($this->base_currency),
            'currencies'=> rawurlencode($api_currencies)
        ), 'https://api.metalpriceapi.com/v1/latest' );

        $resp = wp_safe_remote_get( $url, array( 'timeout' => 20 ) );
        if ( is_wp_error( $resp ) ) {
            $this->log('error', 'HTTP error: '. $resp->get_error_message(), $args['source'] ?? 'cron');
            delete_transient('mp_fetch_lock');
            return false;
        }

        $code = wp_remote_retrieve_response_code( $resp );
        $body = wp_remote_retrieve_body( $resp );

        if ( intval($code) !== 200 ) {
            $this->log('error', "HTTP status $code", $args['source'] ?? 'cron');
            delete_transient('mp_fetch_lock');
            return false;
        }

        $json = json_decode( $body, true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            $this->log('error', 'JSON decode error: ' . json_last_error_msg(), $args['source'] ?? 'cron');
            delete_transient('mp_fetch_lock');
            return false;
        }

        $rates = array();
        if ( isset($json['rates']) && is_array($json['rates']) ) {
            foreach ( $json['rates'] as $k => $v ) {
                $rates[$k] = $v; // store every key/value
            }
        }

        if ( empty($rates) ) {
            $this->log('warning', 'No rate keys detected in API response.', $args['source'] ?? 'cron');
            delete_transient('mp_fetch_lock');
            return false;
        }

        global $wpdb;
        $now_mysql = current_time('mysql');

        $inserted = 0;
        foreach ( $rates as $currency => $price ) {
            if ( ! is_numeric($price) ) continue;
            $res = $wpdb->insert(
                $this->table_prices,
                array(
                    'currency'      => $currency,
                    'price'         => floatval($price),
                    'base_currency' => $this->base_currency,
                    'fetched_at'    => $now_mysql,
                    'raw_json'      => wp_json_encode($json),
                ),
                array( '%s','%f','%s','%s','%s' )
            );
            if ( $res !== false ) $inserted++;
        }

        $this->log('success', "Inserted {$inserted} rows", $args['source'] ?? 'cron');

        delete_transient('mp_fetch_lock');
        return true;
    }

    private function log( $action, $message, $source = 'cron' ) {
        global $wpdb;
        $wpdb->insert(
            $this->table_logs,
            array(
                'action'  => $action,
                'message' => is_string($message) ? $message : wp_json_encode($message),
                'run_at'  => current_time('mysql'),
                'source'  => $source,
            ),
            array( '%s','%s','%s','%s' )
        );
    }

    /* ---------- Admin UI ---------- */
    public function admin_menu() {
        add_management_page( 'Metal Prices', 'Metal Prices', 'manage_options', 'mp-metal-prices', array( $this, 'admin_page' ) );
        add_options_page( 'Metal Prices Settings', 'Metal Prices Settings', 'manage_options', 'mp-metal-prices-settings', array( $this, 'settings_page' ) );
    }

    public function admin_page() {
        if ( ! current_user_can('manage_options') ) wp_die('Nope');
        $msg = '';
        if ( isset($_GET['mp_fetch']) ) {
            $msg = $_GET['mp_fetch'] === 'success' ? '<div class="updated"><p>Fetch completed.</p></div>' : '<div class="error"><p>Fetch failed — check logs.</p></div>';
        }
        ?>
        <div class="wrap">
            <h1>Metal Prices</h1>
            <?php echo $msg; ?>
            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                <?php wp_nonce_field('mp_manual_fetch'); ?>
                <input type="hidden" name="action" value="mp_manual_fetch" />
                <input type="submit" class="button button-primary" value="Fetch Now (manual)" />
            </form>

            <h2>Last logs</h2>
            <?php
                global $wpdb;
                $logs = $wpdb->get_results( "SELECT * FROM {$this->table_logs} ORDER BY run_at DESC LIMIT 20" );
                if ( $logs ) {
                    echo '<table class="widefat"><thead><tr><th>run_at</th><th>source</th><th>action</th><th>message</th></tr></thead><tbody>';
                    foreach ( $logs as $l ) {
                        echo '<tr><td>'.esc_html($l->run_at).'</td><td>'.esc_html($l->source).'</td><td>'.esc_html($l->action).'</td><td><pre style="white-space:pre-wrap;">'.esc_html($l->message).'</pre></td></tr>';
                    }
                    echo '</tbody></table>';
                } else {
                    echo '<p>No logs yet.</p>';
                }
            ?>

            <h2>Recent Prices</h2>
            <?php
                $prices = $wpdb->get_results(
                    "SELECT p1.*
                    FROM {$this->table_prices} p1
                    INNER JOIN (
                        SELECT currency, MAX(fetched_at) as latest
                        FROM {$this->table_prices}
                        GROUP BY currency
                    ) p2 ON p1.currency = p2.currency AND p1.fetched_at = p2.latest
                    ORDER BY p1.currency ASC"
                );
                if ( $prices ) {
                    echo '<table class="widefat"><thead><tr><th>fetched_at</th><th>currency</th><th>price</th><th>base_currency</th></tr></thead><tbody>';
                    foreach ( $prices as $p ) {
                        echo '<tr><td>'.esc_html($p->fetched_at).'</td><td>'.esc_html($p->currency).'</td><td>'.esc_html($p->price).'</td><td>'.esc_html($p->base_currency).'</td></tr>';
                    }
                    echo '</tbody></table>';
                } else {
                    echo '<p>No prices yet.</p>';
                }
            ?>
        </div>
        <?php
    }

    public function handle_manual_fetch() {
        if ( ! current_user_can('manage_options') ) wp_die('Nope');
        check_admin_referer('mp_manual_fetch');
        $ok = $this->fetch_and_store( array('source'=>'manual') );
        $loc = add_query_arg( 'mp_fetch', $ok ? 'success' : 'fail', wp_get_referer() ?: admin_url('tools.php?page=mp-metal-prices') );
        wp_safe_redirect( $loc );
        exit;
    }

    public function settings_page() {
        if ( ! current_user_can('manage_options') ) wp_die('Nope');
        if ( isset($_POST['mp_api_key']) && check_admin_referer('mp_save_api_key') ) {
            update_option('mp_api_key', sanitize_text_field($_POST['mp_api_key']));
            if ( isset($_POST['mp_api_currencies']) ) {
                update_option('mp_api_currencies', sanitize_text_field($_POST['mp_api_currencies']));
            }
            echo '<div class="updated"><p>Settings saved.</p></div>';
        }
        $key = get_option('mp_api_key','');
        $currencies = get_option('mp_api_currencies','XAU,XPD,XPT');
        ?>
        <div class="wrap">
            <h1>Metal Prices Settings</h1>
            <form method="post">
                <?php wp_nonce_field('mp_save_api_key'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">API Key</th>
                        <td><input type="text" name="mp_api_key" value="<?php echo esc_attr($key); ?>" size="60" /></td>
                    </tr>
                    <tr>
                        <th scope="row">Currencies</th>
                        <td><input type="text" name="mp_api_currencies" value="<?php echo esc_attr($currencies); ?>" size="60" />
                            <p class="description">Comma-separated list, e.g., XAU,XPD,XPT</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Save API Key'); ?>
            </form>
        </div>
        <?php
    }

    public function register_rest_routes() {
        register_rest_route( 'mp/v1', '/fetch', array(
            'methods' => 'POST',
            'callback' => array( $this, 'rest_fetch_callback' ),
            'permission_callback' => function() { return current_user_can('manage_options'); }
        ));
    }

    public function rest_fetch_callback( $request ) {
        $ok = $this->fetch_and_store( array('source' => 'rest') );
        if ( $ok ) return rest_ensure_response( array('success' => true) );
        return new WP_Error('failed', 'Fetch failed', array('status'=>500));
    }
}

MP_Metal_Prices_Fetcher::instance();

// Dynamic metal shortcode with attribute
add_shortcode('metal', function($atts) {
    $atts = shortcode_atts([
        'currency' => ''
    ], $atts);

    $cur = strtoupper(trim($atts['currency']));
    if (!$cur) return 'No currency specified';

    global $wpdb;
    $table = $wpdb->prefix . 'metal_prices';

    // $debug = $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE currency = '{$cur}'");
    // return "DEBUG: Found rows = $debug";

    $price = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT price FROM {$table} WHERE currency = %s ORDER BY fetched_at DESC LIMIT 1",
            $cur
        )
    );

    if ($price === null) return "$cur: N/A";

    $labels = [
        'USDXAU' => 'Gold',
        'USDXPD' => 'Palladium',
        'USDXPT' => 'Platinum'
    ];
    $name = $labels[$cur] ?? $cur;

    return sprintf('%s: $%0.2f', $name, (float)$price);
});

add_shortcode('metal_debug', function($atts) {
    $atts = shortcode_atts(['currency' => ''], $atts);
    $cur = strtoupper(trim($atts['currency']));
    if (!$cur) return 'No currency specified';

    global $wpdb;
    $table = $wpdb->prefix . 'metal_prices';

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM {$table} WHERE currency = %s ORDER BY fetched_at DESC LIMIT 1",
            $cur
        )
    );

    if (!$rows) return "No rows found for $cur";

    $output = [];
    foreach ($rows as $r) {
        $output[] = "{$r->currency} fetched_at={$r->fetched_at} price={$r->price}";
    }

    return '<pre>' . implode("\n", $output) . '</pre>';
});