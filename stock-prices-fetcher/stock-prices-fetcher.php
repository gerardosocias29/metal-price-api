<?php
/**
 * Plugin Name: Stock Prices Fetcher
 * Description: Fetch stock prices from Stockdio API nightly (midnight) and store into DB with logs. Manual trigger via admin, WP-CLI, or REST.
 * Version: 1.0
 * Author: (you)
 */

if ( ! defined('ABSPATH') ) exit;

class SP_Stock_Prices_Fetcher {

    private static $instance;
    private $table_prices;
    private $table_logs;

    public static function instance() {
        if ( ! self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function __construct() {
        global $wpdb;
        $this->table_prices = $wpdb->prefix . 'stock_prices';
        $this->table_logs   = $wpdb->prefix . 'stock_price_logs';

        register_activation_hook( __FILE__, array( $this, 'activate' ) );
        register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );

        add_action( 'sp_fetch_prices', array( $this, 'fetch_and_store' ), 10, 1 );

        add_action( 'admin_menu', array( $this, 'admin_menu' ) );
        add_action( 'admin_post_sp_manual_fetch', array( $this, 'handle_manual_fetch' ) );

        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

        // WP-CLI command
        if ( defined('WP_CLI') && WP_CLI ) {
            \WP_CLI::add_command( 'stockprices', function($args,$assoc_args){
                $ok = SP_Stock_Prices_Fetcher::instance()->fetch_and_store( array('source'=>'wpcli') );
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
            symbol VARCHAR(20) NOT NULL,
            exchange VARCHAR(20) NOT NULL,
            price DECIMAL(12,4) NOT NULL,
            change_percent DECIMAL(8,4) DEFAULT NULL,
            volume BIGINT DEFAULT NULL,
            fetched_at DATETIME NOT NULL,
            raw_json LONGTEXT,
            PRIMARY KEY (id),
            INDEX idx_symbol_exchange (symbol, exchange),
            INDEX idx_fetched_at (fetched_at)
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

        // Schedule daily fetch at midnight
        if ( ! wp_next_scheduled( 'sp_fetch_prices' ) ) {
            if ( function_exists('wp_timezone') ) {
                $dt = new DateTime('tomorrow midnight', wp_timezone());
                $ts = $dt->getTimestamp();
            } else {
                $ts = strtotime('tomorrow midnight', current_time('timestamp'));
            }
            wp_schedule_event( $ts, 'daily', 'sp_fetch_prices' );
        }
    }

    public function deactivate() {
        wp_clear_scheduled_hook( 'sp_fetch_prices' );
    }

    public function fetch_and_store( $args = array() ) {
        if ( get_transient('sp_fetch_lock') ) {
            $this->log('lock', 'Fetch already running', $args['source'] ?? 'cron');
            return false;
        }
        set_transient('sp_fetch_lock', 1, 15 * MINUTE_IN_SECONDS);

        // Get API key and symbols from settings
        $api_key = defined('STOCKDIO_API_KEY') ? STOCKDIO_API_KEY : get_option('sp_api_key', '');
        $stock_exchange = get_option('sp_stock_exchange', 'TSXV');
        $stock_symbols = get_option('sp_stock_symbols', 'HHH');

        if ( empty($api_key) ) {
            $this->log('error', 'Missing API key.', $args['source'] ?? 'cron');
            delete_transient('sp_fetch_lock');
            return false;
        }

        // Build the API URL similar to your JavaScript version
        $url = add_query_arg( array(
            'app-key'       => rawurlencode($api_key),
            'stockExchange' => rawurlencode($stock_exchange),
            'symbols'       => rawurlencode($stock_symbols)
        ), 'https://api.stockdio.com/data/financial/prices/v1/getlatestprices' );

        $resp = wp_safe_remote_get( $url, array( 'timeout' => 20 ) );
        if ( is_wp_error( $resp ) ) {
            $this->log('error', 'HTTP error: '. $resp->get_error_message(), $args['source'] ?? 'cron');
            delete_transient('sp_fetch_lock');
            return false;
        }

        $code = wp_remote_retrieve_response_code( $resp );
        $body = wp_remote_retrieve_body( $resp );

        if ( intval($code) !== 200 ) {
            $this->log('error', "HTTP status $code. Response: " . substr($body, 0, 500), $args['source'] ?? 'cron');
            delete_transient('sp_fetch_lock');
            return false;
        }

        $json = json_decode( $body, true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            $this->log('error', 'JSON decode error: ' . json_last_error_msg(), $args['source'] ?? 'cron');
            delete_transient('sp_fetch_lock');
            return false;
        }

        // Parse the Stockdio API response structure
        if ( !isset($json['data']['prices']['values']) || !is_array($json['data']['prices']['values']) ) {
            $this->log('warning', 'No price data found in API response.', $args['source'] ?? 'cron');
            delete_transient('sp_fetch_lock');
            return false;
        }

        global $wpdb;
        $now_mysql = current_time('mysql');
        $inserted = 0;

        // Process each stock in the response
        $symbols_array = array_map('trim', explode(',', $stock_symbols));
        
        foreach ( $json['data']['prices']['values'] as $index => $stock_data ) {
            if ( !is_array($stock_data) || count($stock_data) < 3 ) continue;
            
            // Based on your JS: price is the third element (index 2)
            $symbol = $symbols_array[$index] ?? 'UNKNOWN';
            $price = $stock_data[2] ?? null;
            
            if ( !is_numeric($price) ) continue;

            // Additional data if available
            $change_percent = isset($stock_data[4]) && is_numeric($stock_data[4]) ? $stock_data[4] : null;
            $volume = isset($stock_data[5]) && is_numeric($stock_data[5]) ? $stock_data[5] : null;

            $res = $wpdb->insert(
                $this->table_prices,
                array(
                    'symbol'         => $symbol,
                    'exchange'       => $stock_exchange,
                    'price'          => floatval($price),
                    'change_percent' => $change_percent ? floatval($change_percent) : null,
                    'volume'         => $volume ? intval($volume) : null,
                    'fetched_at'     => $now_mysql,
                    'raw_json'       => wp_json_encode($json),
                ),
                array( '%s','%s','%f','%f','%d','%s','%s' )
            );
            if ( $res !== false ) $inserted++;
        }

        $this->log('success', "Inserted {$inserted} stock price records", $args['source'] ?? 'cron');

        delete_transient('sp_fetch_lock');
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
        add_management_page( 'Stock Prices', 'Stock Prices', 'manage_options', 'sp-stock-prices', array( $this, 'admin_page' ) );
        add_options_page( 'Stock Prices Settings', 'Stock Prices Settings', 'manage_options', 'sp-stock-prices-settings', array( $this, 'settings_page' ) );
    }

    public function admin_page() {
        if ( ! current_user_can('manage_options') ) wp_die('Nope');
        $msg = '';
        if ( isset($_GET['sp_fetch']) ) {
            $msg = $_GET['sp_fetch'] === 'success' ? '<div class="updated"><p>Fetch completed.</p></div>' : '<div class="error"><p>Fetch failed — check logs.</p></div>';
        }
        ?>
        <div class="wrap">
            <h1>Stock Prices</h1>
            <?php echo $msg; ?>
            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
                <?php wp_nonce_field('sp_manual_fetch'); ?>
                <input type="hidden" name="action" value="sp_manual_fetch" />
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

            <h2>Recent Stock Prices</h2>
            <?php
                $prices = $wpdb->get_results(
                    "SELECT p1.*
                    FROM {$this->table_prices} p1
                    INNER JOIN (
                        SELECT symbol, exchange, MAX(fetched_at) as latest
                        FROM {$this->table_prices}
                        GROUP BY symbol, exchange
                    ) p2 ON p1.symbol = p2.symbol AND p1.exchange = p2.exchange AND p1.fetched_at = p2.latest
                    ORDER BY p1.symbol ASC"
                );
                if ( $prices ) {
                    echo '<table class="widefat"><thead><tr><th>fetched_at</th><th>exchange</th><th>symbol</th><th>price</th><th>change %</th><th>volume</th></tr></thead><tbody>';
                    foreach ( $prices as $p ) {
                        $change_display = $p->change_percent ? number_format($p->change_percent, 2) . '%' : 'N/A';
                        $volume_display = $p->volume ? number_format($p->volume) : 'N/A';
                        echo '<tr><td>'.esc_html($p->fetched_at).'</td><td>'.esc_html($p->exchange).'</td><td>'.esc_html($p->symbol).'</td><td>$'.esc_html(number_format($p->price, 2)).'</td><td>'.esc_html($change_display).'</td><td>'.esc_html($volume_display).'</td></tr>';
                    }
                    echo '</tbody></table>';
                } else {
                    echo '<p>No stock prices yet.</p>';
                }
            ?>
        </div>
        <?php
    }

    public function handle_manual_fetch() {
        if ( ! current_user_can('manage_options') ) wp_die('Nope');
        check_admin_referer('sp_manual_fetch');
        $ok = $this->fetch_and_store( array('source'=>'manual') );
        $loc = add_query_arg( 'sp_fetch', $ok ? 'success' : 'fail', wp_get_referer() ?: admin_url('tools.php?page=sp-stock-prices') );
        wp_safe_redirect( $loc );
        exit;
    }

    public function settings_page() {
        if ( ! current_user_can('manage_options') ) wp_die('Nope');
        if ( isset($_POST['sp_api_key']) && check_admin_referer('sp_save_settings') ) {
            update_option('sp_api_key', sanitize_text_field($_POST['sp_api_key']));
            update_option('sp_stock_exchange', sanitize_text_field($_POST['sp_stock_exchange']));
            update_option('sp_stock_symbols', sanitize_text_field($_POST['sp_stock_symbols']));
            echo '<div class="updated"><p>Settings saved.</p></div>';
        }
        $key = get_option('sp_api_key','');
        $exchange = get_option('sp_stock_exchange','TSXV');
        $symbols = get_option('sp_stock_symbols','HHH');
        ?>
        <div class="wrap">
            <h1>Stock Prices Settings</h1>
            <form method="post">
                <?php wp_nonce_field('sp_save_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">Stockdio API Key</th>
                        <td>
                            <input type="text" name="sp_api_key" value="<?php echo esc_attr($key); ?>" size="60" />
                            <p class="description">Your Stockdio API app-key</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Stock Exchange</th>
                        <td>
                            <input type="text" name="sp_stock_exchange" value="<?php echo esc_attr($exchange); ?>" size="20" />
                            <p class="description">e.g., TSXV, NYSE, NASDAQ</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Stock Symbols</th>
                        <td>
                            <input type="text" name="sp_stock_symbols" value="<?php echo esc_attr($symbols); ?>" size="60" />
                            <p class="description">Comma-separated list, e.g., HHH,AAPL,MSFT</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Save Settings'); ?>
            </form>
        </div>
        <?php
    }

    public function register_rest_routes() {
        register_rest_route( 'sp/v1', '/fetch', array(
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

SP_Stock_Prices_Fetcher::instance();

// Dynamic stock shortcode
add_shortcode('stock', function($atts) {
    $atts = shortcode_atts([
        'symbol' => '',
        'exchange' => 'TSXV'
    ], $atts);

    $symbol = strtoupper(trim($atts['symbol']));
    $exchange = strtoupper(trim($atts['exchange']));
    
    if (!$symbol) return 'No stock symbol specified';

    global $wpdb;
    $table = $wpdb->prefix . 'stock_prices';

    $stock_data = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT price, change_percent FROM {$table} WHERE symbol = %s AND exchange = %s ORDER BY fetched_at DESC LIMIT 1",
            $symbol, $exchange
        )
    );

    if (!$stock_data) return "{$exchange}: {$symbol} - N/A";

    $change_display = '';
    if ($stock_data->change_percent !== null) {
        $change_class = $stock_data->change_percent >= 0 ? 'positive' : 'negative';
        $change_display = sprintf(' <span class="%s">(%+.2f%%)</span>', $change_class, $stock_data->change_percent);
    }

    return sprintf('%s: %s $%.2f%s', $exchange, $symbol, (float)$stock_data->price, $change_display);
});

add_shortcode('stock_debug', function($atts) {
    $atts = shortcode_atts(['symbol' => '', 'exchange' => 'TSXV'], $atts);
    $symbol = strtoupper(trim($atts['symbol']));
    $exchange = strtoupper(trim($atts['exchange']));
    
    if (!$symbol) return 'No stock symbol specified';

    global $wpdb;
    $table = $wpdb->prefix . 'stock_prices';

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM {$table} WHERE symbol = %s AND exchange = %s ORDER BY fetched_at DESC LIMIT 3",
            $symbol, $exchange
        )
    );

    if (!$rows) return "No rows found for {$exchange}:{$symbol}";

    $output = [];
    foreach ($rows as $r) {
        $output[] = "{$r->exchange}:{$r->symbol} fetched_at={$r->fetched_at} price={$r->price} change={$r->change_percent}%";
    }

    return '<pre>' . implode("\n", $output) . '</pre>';
});
