<?php

namespace TravelApp;

use WpApp\WpApp;
use WpApp\BaseApp;
use WpApp\BaseStorage;
use TravelApp\Parser\GenericParser;
use TravelApp\Parser\IcsParser;
use TravelApp\Parser\QuickPlanParser;

class App extends BaseApp {
    private const SHARE_PAGE_VERSION = '3';

    private static $instance = null;
    private $url_preview_service = null;
    private $date_label_format_cache = [];
    private $date_label_cache = [];
    private $wp_timezone = null;

    public static function get_instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function __construct() {
        self::$instance = $this;

        // See https://github.com/akirk/wp-app for documentation.
        $this->app = new WpApp( $this->get_template_dir(), $this->get_url_path(), [
            // Access control
            'require_login'      => true,
            'require_capability' => 'read',

            // Masterbar
            // 'show_masterbar_for_anonymous' => false,
            // 'show_wp_logo'                 => true,
            // 'show_site_name'               => true,
            // 'show_dark_mode_toggle'        => false,
            // 'clear_admin_bar'              => false,
            // 'add_app_node'                 => false,

            // App identity
            'app_name'   => 'Travel App',
            // 'launcher'   => true,
            'app_icon'            => 'dashicons-location-alt',
            'app_icon_background' => 'linear-gradient(135deg, #72aee6, #2271b1)',
            'app_icon_color'      => '#ffffff',
            'app_icon_shadow'     => true,
            // Owned content: REST reads are gated with the app's capability and
            // OpenStation keeps these menus out of its dock.
            'post_types' => [ 'travel_app_item', 'travel_app_journal' ],

            // Progressive Web App support
            'pwa'        => $this->get_pwa_config(),
        ] );

        add_filter( 'my_apps_upcoming_travel-app', [ $this, 'upcoming_events' ] );
        add_filter( 'my_apps_years_ago_today_travel-app', [ $this, 'years_ago_today' ], 10, 2 );
        add_filter( 'my_apps_widgets', [ $this, 'register_launcher_widgets' ] );
        add_filter( 'wp_app_init_travel-app', [ $this, 'register_themes' ] );
        add_action( 'wp_app_masterbar_styles', [ $this, 'print_masterbar_contrast_styles' ] );
        add_action( 'wp_app_load_theme_travel-app_default', [ $this, 'enqueue_command_ledger_assets' ] );
        add_action( 'wp_app_load_theme_travel-app_classic', [ $this, 'enqueue_assets' ] );
        add_action( 'init', [ $this, 'register_post_types' ] );
        add_action( 'init', [ $this, 'register_taxonomies' ] );
        add_action( 'admin_post_travel_app_import', [ $this, 'handle_import' ] );
        add_action( 'admin_post_travel_app_update_user_settings', [ $this, 'handle_update_user_settings' ] );
        add_action( 'admin_post_travel_app_update_trip', [ $this, 'handle_update_trip' ] );
        add_action( 'admin_post_travel_app_open_journal_entry', [ $this, 'handle_open_journal_entry' ] );
        add_action( 'admin_post_travel_app_prepare_journal_post', [ $this, 'handle_prepare_journal_post' ] );
        add_action( 'admin_post_travel_app_download_trip_html', [ $this, 'handle_download_trip_html' ] );
        add_action( 'wp_ajax_travel_app_generate_share_link', [ $this, 'handle_generate_share_link' ] );
        add_action( 'wp_ajax_travel_app_remove_share_link', [ $this, 'handle_remove_share_link' ] );
        add_action( 'wp_ajax_travel_app_clear_share_cache', [ $this, 'handle_clear_share_cache' ] );
        add_action( 'wp_ajax_travel_app_cache_geocode', [ $this, 'handle_cache_geocode' ] );
        add_action( 'admin_post_travel_app_delete', [ $this, 'handle_delete' ] );
        add_action( 'admin_post_travel_app_update_segment', [ $this, 'handle_update_segment' ] );
        add_action( 'admin_post_travel_app_add_segment', [ $this, 'handle_add_segment' ] );
        add_action( 'admin_post_travel_app_delete_segment', [ $this, 'handle_delete_segment' ] );
        add_action( 'admin_post_travel_app_upload_item_attachment', [ $this, 'handle_upload_item_attachment' ] );
        add_action( 'admin_post_travel_app_delete_item_attachment', [ $this, 'handle_delete_item_attachment' ] );
        // add_action( 'wp_dashboard_setup', [ $this, 'register_dashboard_widgets' ] );
        add_action( 'wp_abilities_api_categories_init', [ $this, 'register_ability_category' ] );
        add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
        add_filter( 'ai_assistant_ability_domains', [ $this, 'register_ai_assistant_ability_domains' ] );
        add_filter( 'ai_assistant_ability_instructions', [ $this, 'get_ai_assistant_ability_instructions' ], 10, 4 );
        add_filter( 'ai_assistant_welcome_tips', [ $this, 'register_ai_assistant_welcome_tips' ], 10, 2 );
        add_filter( 'map_meta_cap', [ $this, 'map_trip_meta_cap' ], 10, 4 );
        add_filter( 'wp_app_pwa_manifest_travel-app', [ $this, 'filter_pwa_manifest' ], 10, 2 );
        add_action( 'template_redirect', [ $this, 'maybe_handle_share_target' ], 0 );
        add_action( 'template_redirect', [ $this, 'maybe_render_user_calendar' ], 0 );
        add_action( 'template_redirect', [ $this, 'maybe_render_shared_calendar' ], 0 );
        add_action( 'template_redirect', [ $this, 'maybe_render_shared_timeline' ], 0 );
    }

    protected function get_url_path(): string {
        return 'travel-app';
    }

    protected function get_template_dir(): string {
        return TRAVEL_APP_PLUGIN_DIR . 'templates';
    }

    public function register_launcher_widgets( array $widgets ): array {
        if ( current_user_can( 'read' ) ) {
            $widgets['travel-upcoming'] = [
                'app'      => 'travel-app',
                'name'     => __( 'Upcoming trip', 'travel-app' ),
                'layout'   => 'feature',
                'callback' => [ $this, 'upcoming_trip_widget' ],
            ];
        }
        return $widgets;
    }

    private function upcoming_trips(): array {
        $today = current_time( 'Y-m-d' );
        $trips = array_filter( Trip::for_current_user(), static function( Trip $trip ) use ( $today ): bool {
            return $trip->starts_at >= $today;
        } );
        usort( $trips, static function( Trip $a, Trip $b ): int {
            return strcmp( $a->starts_at, $b->starts_at );
        } );
        return $trips;
    }

    public function upcoming_events( array $events ): array {
        if ( current_user_can( 'read' ) ) {
            foreach ( $this->upcoming_trips() as $trip ) {
                $events[] = [
                    'when'  => $trip->starts_at,
                    'title' => $trip->title,
                    'url'   => home_url( '/' . $this->get_url_path() . '/trip/' . $trip->id . '/' ),
                ];
            }
        }
        return $events;
    }

    /** Contribute dated locations from trips the current user can access. */
    public function years_ago_today( array $memories, \DateTimeImmutable $now ): array {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            return $memories;
        }

        $year = (int) $now->format( 'Y' );
        $month = (int) $now->format( 'm' );
        $day = (int) $now->format( 'd' );
        $seen = [];
        foreach ( Trip::for_current_user() as $trip ) {
            foreach ( ItineraryItem::get_for_trip( $trip->id, null, false ) as $item ) {
                $start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $item->date, $now->getTimezone() );
                if ( ! $start || $start->format( 'Y-m-d' ) !== $item->date || (int) $start->format( 'Y' ) >= $year ) {
                    continue;
                }
                // Only lodging implies presence throughout a date range. Transport
                // contributes its departure and arrival locations on those dates.
                $end = 'lodging' === $item->type && '' !== $item->end_date ? $item->end_date : $item->date;
                $locations = [];
                for ( $past_year = (int) $start->format( 'Y' ); $past_year < $year; ++$past_year ) {
                    if ( ! checkdate( $month, $day, $past_year ) ) {
                        continue;
                    }
                    $date = sprintf( '%04d-%02d-%02d', $past_year, $month, $day );
                    if ( $item->date <= $date && $date <= $end && '' !== trim( $item->location ) ) {
                        $locations[] = [ $date, $item->location ];
                    }
                }
                $arrival = '' !== $item->end_date ? $item->end_date : $item->date;
                if ( '' !== trim( $item->end_location ) && substr( $arrival, 5 ) === $now->format( 'm-d' )
                    && $arrival < $now->format( 'Y-01-01' ) ) {
                    $locations[] = [ $arrival, $item->end_location ];
                }
                foreach ( $locations as [ $date, $location ] ) {
                    $key = $trip->id . '|' . $date . '|' . $location;
                    if ( isset( $seen[ $key ] ) ) {
                        continue;
                    }
                    $seen[ $key ] = true;
                    $memories[] = [
                        'when'  => $date,
                        /* translators: 1: Location, 2: Trip title. */
                        'title' => sprintf( __( '%1$s · %2$s', 'travel-app' ), $location, $trip->title ),
                        'url'   => $item->app_url,
                    ];
                }
            }
        }
        return $memories;
    }

    public function upcoming_trip_widget(): array {
        $next = $this->upcoming_trips()[0] ?? null;
        if ( ! $next ) {
            return [
                'title' => __( 'No upcoming trips', 'travel-app' ),
                'text'  => __( 'Plan your next trip', 'travel-app' ),
                'url'   => home_url( '/' . $this->get_url_path() . '/#import-trip-heading' ),
            ];
        }

        $items = [];
        foreach ( ItineraryItem::get_for_trip( $next->id, null, false ) as $item ) {
            if ( '' !== $item->title ) {
                $items[] = [ 'title' => $item->title, 'url' => $item->app_url ];
            }
            if ( count( $items ) === 2 ) {
                break;
            }
        }
        $dates = [ 'starts_at' => $next->starts_at, 'ends_at' => $next->ends_at ];
        return [
            'title' => $next->title,
            'url'   => home_url( '/' . $this->get_url_path() . '/trip/' . $next->id . '/' ),
            'text'  => implode( ' · ', $this->get_trip_summary_parts( $dates ) ),
            'items' => $items,
        ];
    }

    public function register_themes( WpApp $app ): WpApp {
        $app->register_theme(
            'default',
            __( 'Command Ledger', 'travel-app' ),
            TRAVEL_APP_PLUGIN_DIR . 'themes/command-ledger/templates'
        );
        $app->register_theme(
            'classic',
            __( 'Classic', 'travel-app' ),
            $this->get_template_dir()
        );

        return $app;
    }

    public function get_route_param( string $key, string $default = '' ): string {
        global $wp_app_route;

        if ( isset( $wp_app_route['params'][ $key ] ) && is_scalar( $wp_app_route['params'][ $key ] ) ) {
            return sanitize_text_field( (string) $wp_app_route['params'][ $key ] );
        }

        $value = get_query_var( $key, $default );

        return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : $default;
    }

    public function get_query_arg_absint( string $key, int $default = 0 ): int {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query state used for notices and routing.
        return isset( $_GET[ $key ] ) ? absint( $_GET[ $key ] ) : $default;
    }

    public function get_query_arg_key( string $key, string $default = '' ): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query state used for notices and routing.
        return isset( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : $default;
    }

    public function get_query_arg_text( string $key, string $default = '' ): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query state used for notices and routing.
        return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default;
    }

    public function has_query_arg( string $key ): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query state used for notices and routing.
        return isset( $_GET[ $key ] );
    }

    private function render_template( string $template, array $context = [] ): void {
        if ( 1 !== preg_match( '/\A[a-z0-9_-]+\.php\z/i', $template ) ) {
            wp_die(
                esc_html__( 'Template not found.', 'travel-app' ),
                esc_html__( 'Template not found', 'travel-app' ),
                [ 'response' => 500 ]
            );
        }

        $template_file = $this->app->router()->locate_template( $template );
        if ( ! is_readable( $template_file ) ) {
            wp_die(
                esc_html__( 'Template not found.', 'travel-app' ),
                esc_html__( 'Template not found', 'travel-app' ),
                [ 'response' => 500 ]
            );
        }

        $travel_app_template_context = $context;
        include $template_file;
    }

    private function get_pwa_config(): array {
        $asset_base_url = TRAVEL_APP_PLUGIN_URL . 'assets/';
        $asset_path = (string) wp_parse_url( $asset_base_url, PHP_URL_PATH );
        $upload_dir = wp_upload_dir();
        $upload_path = ! empty( $upload_dir['baseurl'] ) ? (string) wp_parse_url( (string) $upload_dir['baseurl'], PHP_URL_PATH ) : '';

        return [
            'name'                             => 'Travel Timeline',
            'short_name'                       => 'Timeline',
            'manifest_path'                    => 'manifest.webmanifest',
            'service_worker_path'              => 'service-worker.js',
            'scope'                            => home_url( '/' ),
            'service_worker_allowed'           => '/',
            'background_color'                 => '#f6f7f7',
            'theme_color'                      => '#2271b1',
            'icons'                            => [
                [
                    'src'   => TRAVEL_APP_PLUGIN_URL . 'assets/icon.svg',
                    'sizes' => 'any',
                    'type'  => 'image/svg+xml',
                ],
            ],
            'precache'                         => [
                TRAVEL_APP_PLUGIN_URL . 'assets/css/index.css',
                TRAVEL_APP_PLUGIN_URL . 'assets/css/trip.css',
                TRAVEL_APP_PLUGIN_URL . 'assets/js/index.js',
                TRAVEL_APP_PLUGIN_URL . 'assets/js/trip.js',
                TRAVEL_APP_PLUGIN_URL . 'assets/js/timeline-time.js',
                TRAVEL_APP_PLUGIN_URL . 'assets/js/offline-sync.js',
            ],
            'cache_name'                       => 'travel-app-v9',
            'cache_prefix'                     => 'travel-app-',
            'cacheable_paths'                  => array_values( array_filter( [
                $asset_path,
                $upload_path,
            ] ) ),
            'cache_message_type'               => 'travel-app-cache-url',
            'cache_status_message_type'        => 'travel-app-cache-status',
            'version_message_type'             => 'travel-app-version',
            'sync_tag'                         => 'travel-app-sync',
            'sync_message_type'                => 'travel-app-sync',
            'client_cache_selector'            => '[data-offline-cache-url]',
            'client_cache_url_attribute'       => 'data-offline-cache-url',
            'client_cache_available_attribute' => 'data-offline-available',
            'client_cache_status_event'        => 'travel-app-cache-status',
            'client_version_event'             => 'travel-app-version',
            'client_sync_event'                => 'travel-app-sync',
            'head_tags'                        => false,
        ];
    }

    public function enqueue_assets(): void {
        $this->enqueue_shared_assets( 'assets', 'travel-app' );
    }

    public function enqueue_command_ledger_assets(): void {
        $this->enqueue_shared_assets( 'themes/command-ledger/assets', 'travel-app-command-ledger' );
        $this->enqueue_command_ledger_template_assets( 'map', false, '', [], 'global' );
        add_action( 'wp_app_head', [ $this, 'print_command_ledger_palette_styles' ] );
    }

    /**
     * Print the Command Ledger signal tokens derived from the admin color scheme.
     */
    public function print_command_ledger_palette_styles(): void {
        $css = $this->get_command_ledger_palette_css();
        if ( '' === $css ) {
            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Computed hex colors and fixed selectors.
        echo '<style id="travel-app-command-ledger-palette">' . "\n" . $css . '</style>' . "\n";
    }

    /**
     * Build Command Ledger signal tokens from the admin primary color.
     *
     * The admin primary is kept as the signal fill, while the text drawn on it
     * and the signal used as text on light and dark ledger surfaces are pushed
     * until they reach WCAG AA contrast. The light and dark surface lists must
     * match the palettes in the Command Ledger stylesheets.
     *
     * @return string CSS custom properties block.
     */
    public function get_command_ledger_palette_css(): string {
        $signal = $this->normalize_hex_color( $this->get_theme_color() );
        if ( '' === $signal ) {
            return '';
        }

        $light_surfaces = [ '#e9ece7', '#f7f8f5', '#ffffff', '#e4ece6' ];
        $dark_surfaces  = [ '#0b1117', '#141d25', '#1b2630', '#1a2a26', '#101820', '#070b0f' ];

        $on_signal = $this->get_contrast_ratio( '#101820', $signal ) >= $this->get_contrast_ratio( '#ffffff', $signal ) ? '#101820' : '#ffffff';
        // Mid-tone primaries (e.g. the "Light" scheme orange) pass with neither label, so shift the fill instead.
        $signal    = $this->get_contrast_adjusted_color( $signal, [ $on_signal ] );
        // Hover and pressed fills move away from the label so it stays readable.
        $away      = '#101820' === $on_signal ? '#ffffff' : '#000000';
        $hover     = $this->mix_hex_colors( $signal, $away, 0.14 );
        $active    = $this->mix_hex_colors( $signal, $away, 0.26 );

        $tokens = [
            '--ledger-signal'            => $signal,
            '--ledger-signal-hover'      => $hover,
            '--ledger-signal-active'     => $active,
            '--ledger-on-signal'         => $this->get_contrast_adjusted_color( $on_signal, [ $signal, $hover, $active ] ),
            '--ledger-signal-ink-light'  => $this->get_contrast_adjusted_color( $signal, $light_surfaces ),
            '--ledger-signal-ink-dark'   => $this->get_contrast_adjusted_color( $signal, $dark_surfaces ),
        ];

        // html:root outranks the stylesheet defaults regardless of print order.
        $css = "html:root {\n";
        foreach ( $tokens as $property => $value ) {
            $css .= "\t{$property}: {$value};\n";
        }

        return $css . "}\n";
    }

    private function enqueue_shared_assets( string $asset_root, string $handle_prefix ): void {
        $asset_root = trim( $asset_root, '/' );

        // Register only on Travel App's scoped hooks, outside the dashboard.
        $scope = $this->get_url_path();

        wp_app_enqueue_script(
            $handle_prefix . '-timeline-time',
            TRAVEL_APP_PLUGIN_URL . 'assets/js/timeline-time.js',
            [],
            TRAVEL_APP_VERSION,
            true,
            $scope
        );

        wp_app_add_inline_script(
            $handle_prefix . '-offline-sync-data',
            'window.travelAppPwa=' . wp_json_encode( [
                'messages' => [
                    'offlineQueued' => __( 'Saved offline. Changes will sync when you are back online.', 'travel-app' ),
                    'syncing'       => __( 'Syncing offline changes...', 'travel-app' ),
                    'synced'        => __( 'Offline changes synced.', 'travel-app' ),
                    'syncFailed'    => __( 'Some offline changes could not sync yet.', 'travel-app' ),
                ],
            ] ) . ';',
            true,
            $scope
        );

        wp_app_enqueue_script(
            $handle_prefix . '-offline-sync',
            TRAVEL_APP_PLUGIN_URL . 'assets/js/offline-sync.js',
            [],
            TRAVEL_APP_VERSION,
            true,
            $scope
        );
    }

    public function get_route_map_html( array $trip_data, bool $is_shared_map, string $share_mode, string $back_url, bool $is_embedded_map = false ): string {
        $travel_app = $this;
        ob_start();
        require TRAVEL_APP_PLUGIN_DIR . 'templates/partials/route-map.php';
        return (string) ob_get_clean();
    }

    public function get_asset_url( string $path ): string {
        return TRAVEL_APP_PLUGIN_URL . 'assets/' . ltrim( $path, '/' );
    }

    public function enqueue_template_assets( string $template, bool $script = false, string $data_object = '', array $data = [], string $scope = '' ): void {
        $this->enqueue_template_assets_from( $template, 'assets', 'travel-app', $script, $data_object, $data, $scope );
    }

    public function enqueue_command_ledger_template_assets( string $template, bool $script = false, string $data_object = '', array $data = [], string $scope = '' ): void {
        $this->enqueue_template_assets_from( $template, 'themes/command-ledger/assets', 'travel-app-command-ledger', $script, $data_object, $data, $scope );
    }

    private function enqueue_template_assets_from( string $template, string $asset_root, string $handle_prefix, bool $script, string $data_object, array $data, string $scope ): void {
        $template = sanitize_key( $template );
        $asset_root = trim( $asset_root, '/' );
        if ( '' !== $data_object && 1 !== preg_match( '/\A[A-Za-z_$][A-Za-z0-9_$]*\z/', $data_object ) ) {
            $data_object = '';
        }

        $scope = '' !== $scope ? $scope : $this->get_url_path();
        $style_path = 'css/' . $template . '.css';

        wp_app_enqueue_style(
            $handle_prefix . '-' . $template,
            TRAVEL_APP_PLUGIN_URL . $asset_root . '/' . $style_path,
            [],
            TRAVEL_APP_VERSION,
            $scope
        );

        if ( '' !== $data_object ) {
            wp_app_add_inline_script(
                $handle_prefix . '-' . $template . '-data',
                'window.' . $data_object . '=' . wp_json_encode( $data ) . ';',
                true,
                $scope
            );
        }

        if ( $script ) {
            $script_path = 'js/' . $template . '.js';
            $script_asset_root = file_exists( TRAVEL_APP_PLUGIN_DIR . $asset_root . '/' . $script_path ) ? $asset_root : 'assets';
            wp_app_enqueue_script(
                $handle_prefix . '-' . $template,
                TRAVEL_APP_PLUGIN_URL . $script_asset_root . '/' . $script_path,
                [],
                TRAVEL_APP_VERSION,
                true,
                $scope
            );
        }
    }

    public function get_manifest_url( int $trip_id = 0, string $share_token = '' ): string {
        $args = [];
        if ( $trip_id > 0 ) {
            $args['trip_id'] = $trip_id;
        }
        if ( '' !== $share_token ) {
            $args['token'] = $share_token;
        }

        return $this->app->get_pwa_manifest_url( $args );
    }

    /**
     * Get the primary color of the current user's WordPress admin color scheme.
     *
     * Falls back to the default admin scheme blue.
     *
     * @return string Hex color value.
     */
    public function get_theme_color(): string {
        if ( function_exists( 'wp_app_get_admin_color_scheme' ) ) {
            $scheme = wp_app_get_admin_color_scheme();
            if ( ! empty( $scheme['colors'][2] ) && is_string( $scheme['colors'][2] ) ) {
                return $scheme['colors'][2];
            }
        }

        return '#2271b1';
    }

    /**
     * Keep the app admin bar readable on every admin color scheme.
     *
     * Core's admin bar stylesheet assumes a dark bar with light text while the
     * app paints the bar background with the scheme's base color, so schemes
     * such as "Light" end up with unreadable combinations. Recompute readable
     * text and highlight tones against the actual scheme backgrounds and emit
     * them inside the masterbar style block.
     */
    public function print_masterbar_contrast_styles(): void {
        if ( ! function_exists( 'wp_app_get_admin_color_scheme' ) ) {
            return;
        }

        $scheme = wp_app_get_admin_color_scheme();
        $colors = isset( $scheme['colors'] ) && is_array( $scheme['colors'] ) ? array_values( $scheme['colors'] ) : [];
        $icons  = isset( $scheme['icon_colors'] ) && is_array( $scheme['icon_colors'] ) ? $scheme['icon_colors'] : [];
        if ( empty( $colors ) ) {
            return;
        }

        $background = (string) $colors[0];
        $subtle     = isset( $colors[1] ) ? (string) $colors[1] : $background;
        $highlight  = isset( $colors[3] ) ? (string) $colors[3] : (string) ( $icons['focus'] ?? '#72aee6' );
        $text       = $this->get_contrast_adjusted_color( (string) ( $icons['current'] ?? '#f0f0f1' ), [ $background ] );
        $sub_text   = $this->get_contrast_adjusted_color( $text, [ $subtle ] );
        $highlight  = $this->get_contrast_adjusted_color( $highlight, [ $background, $subtle ] );
        $icon_color = 'color-mix(in srgb, ' . $text . ' 65%, transparent)';

        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Values are computed hex colors and fixed selectors.
        echo ":root, body.wp-app-body {\n";
        echo "\t--wp-app-masterbar-text: {$text};\n";
        echo "\t--wp-app-masterbar-highlight: {$highlight};\n";
        echo "}\n";
        echo "#wpadminbar,\n#wpadminbar .ab-empty-item,\n#wpadminbar a.ab-item,\n#wpadminbar > #wp-toolbar span.ab-label,\n#wpadminbar > #wp-toolbar span.noticon {\n\tcolor: {$text};\n}\n";
        echo "#wpadminbar #adminbarsearch:before,\n#wpadminbar .ab-icon:before,\n#wpadminbar .ab-item:before {\n\tcolor: {$icon_color};\n}\n";
        echo "#wpadminbar .ab-submenu .ab-item,\n#wpadminbar .quicklinks .menupop ul li a,\n#wpadminbar .quicklinks .menupop ul li a strong,\n#wpadminbar .quicklinks .menupop.hover ul li a {\n\tcolor: {$sub_text};\n}\n";
        echo "#wpadminbar li:hover .ab-icon:before,\n#wpadminbar li.hover .ab-icon:before,\n#wpadminbar li .ab-item:focus .ab-icon:before,\n#wpadminbar li:hover .ab-item:before,\n#wpadminbar li.hover .ab-item:before,\n#wpadminbar:not(.mobile) > #wp-toolbar li:hover span.ab-label,\n#wpadminbar:not(.mobile) > #wp-toolbar a:focus span.ab-label,\n#wpadminbar li.hover span.ab-label {\n\tcolor: {$highlight};\n}\n";
        // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Adjust a color toward white or black until it has enough contrast against
     * every provided background, keeping the original color when it already
     * passes.
     *
     * @param string $color       Hex color to verify.
     * @param array  $backgrounds Hex colors the text will sit on.
     * @param float  $min_ratio   Minimum WCAG contrast ratio to reach.
     * @return string Hex color with sufficient contrast.
     */
    private function get_contrast_adjusted_color( string $color, array $backgrounds, float $min_ratio = 4.5 ): string {
        $color = $this->normalize_hex_color( $color );
        if ( '' === $color ) {
            $color = '#f0f0f1';
        }

        $backgrounds = array_values( array_filter( array_map( [ $this, 'normalize_hex_color' ], $backgrounds ) ) );
        if ( empty( $backgrounds ) ) {
            return $color;
        }

        if ( $this->get_min_contrast_ratio( $color, $backgrounds ) >= $min_ratio ) {
            return $color;
        }

        // Move toward white or black, whichever direction gains contrast first.
        $targets = [ '#ffffff', '#000000' ];
        if ( $this->get_min_contrast_ratio( '#000000', $backgrounds ) > $this->get_min_contrast_ratio( '#ffffff', $backgrounds ) ) {
            $targets = array_reverse( $targets );
        }

        $best = $color;
        foreach ( $targets as $target ) {
            $candidate = $color;
            for ( $i = 0; $i < 12; $i++ ) {
                $candidate = $this->mix_hex_colors( $candidate, $target, 0.15 );
                if ( $this->get_min_contrast_ratio( $candidate, $backgrounds ) >= $min_ratio ) {
                    return $candidate;
                }
                if ( $this->get_min_contrast_ratio( $candidate, $backgrounds ) > $this->get_min_contrast_ratio( $best, $backgrounds ) ) {
                    $best = $candidate;
                }
            }

            // The pure target closes each direction and can pass on its own.
            if ( $this->get_min_contrast_ratio( $target, $backgrounds ) >= $min_ratio ) {
                return $target;
            }
            if ( $this->get_min_contrast_ratio( $target, $backgrounds ) > $this->get_min_contrast_ratio( $best, $backgrounds ) ) {
                $best = $target;
            }
        }

        return $best;
    }

    /**
     * Get the lowest WCAG contrast ratio between a color and a set of backgrounds.
     *
     * @param string $color       Hex color.
     * @param array  $backgrounds Hex background colors.
     * @return float Contrast ratio.
     */
    private function get_min_contrast_ratio( string $color, array $backgrounds ): float {
        $ratio = PHP_FLOAT_MAX;
        foreach ( $backgrounds as $background ) {
            $ratio = min( $ratio, $this->get_contrast_ratio( $color, (string) $background ) );
        }

        return PHP_FLOAT_MAX === $ratio ? 0.0 : $ratio;
    }

    /**
     * Get the WCAG contrast ratio between two hex colors.
     *
     * @param string $color_a Hex color.
     * @param string $color_b Hex color.
     * @return float Contrast ratio (1-21).
     */
    private function get_contrast_ratio( string $color_a, string $color_b ): float {
        $lighter = max( $this->get_relative_luminance( $color_a ), $this->get_relative_luminance( $color_b ) );
        $darker  = min( $this->get_relative_luminance( $color_a ), $this->get_relative_luminance( $color_b ) );

        return ( $lighter + 0.05 ) / ( $darker + 0.05 );
    }

    /**
     * Get the relative luminance of a hex color.
     *
     * @param string $color Hex color.
     * @return float Relative luminance.
     */
    private function get_relative_luminance( string $color ): float {
        $hex = $this->normalize_hex_color( $color );
        if ( '' === $hex ) {
            return 0.0;
        }

        $channels = [];
        foreach ( [ 'r', 'g', 'b' ] as $index => $channel ) {
            $value = hexdec( substr( $hex, 1 + ( $index * 2 ), 2 ) ) / 255;
            $channels[ $channel ] = $value <= 0.04045 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 );
        }

        return ( 0.2126 * $channels['r'] ) + ( 0.7152 * $channels['g'] ) + ( 0.0722 * $channels['b'] );
    }

    /**
     * Mix two hex colors together.
     *
     * @param string $color_a Hex color.
     * @param string $color_b Hex color.
     * @param float  $weight  Weight of the second color (0-1).
     * @return string Mixed hex color.
     */
    private function mix_hex_colors( string $color_a, string $color_b, float $weight ): string {
        $a = $this->normalize_hex_color( $color_a );
        $b = $this->normalize_hex_color( $color_b );
        if ( '' === $a ) {
            return $b;
        }
        if ( '' === $b ) {
            return $a;
        }

        $mixed = '#';
        foreach ( [ 1, 3, 5 ] as $offset ) {
            $channel_a = hexdec( substr( $a, $offset, 2 ) );
            $channel_b = hexdec( substr( $b, $offset, 2 ) );
            $mixed    .= str_pad( dechex( (int) round( ( $channel_a * ( 1 - $weight ) ) + ( $channel_b * $weight ) ) ), 2, '0', STR_PAD_LEFT );
        }

        return $mixed;
    }

    /**
     * Normalize a hex color to the #rrggbb form.
     *
     * @param string $color Hex color, with 3 or 6 digits.
     * @return string Normalized color or empty string when invalid.
     */
    private function normalize_hex_color( string $color ): string {
        $color = trim( $color );
        if ( '' === $color ) {
            return '';
        }

        if ( '#' !== $color[0] ) {
            $color = '#' . $color;
        }

        if ( 4 === strlen( $color ) ) {
            $color = '#' . $color[1] . $color[1] . $color[2] . $color[2] . $color[3] . $color[3];
        }

        return 1 === preg_match( '/\A#[0-9a-fA-F]{6}\z/', $color ) ? strtolower( $color ) : '';
    }

    public function filter_pwa_manifest( array $manifest, array $config ): array {
        $trip_id = $this->get_query_arg_absint( 'trip_id' );
        $token = $this->get_query_arg_text( 'token' );
        $manifest['name'] = __( 'Travel Timeline', 'travel-app' );
        $manifest['short_name'] = __( 'Timeline', 'travel-app' );
        $manifest['start_url'] = home_url( '/' . $this->get_url_path() . '/' );
        $manifest['scope'] = home_url( '/' );
        // Match the browser UI to the user's WordPress admin color scheme.
        $manifest['theme_color'] = $this->get_theme_color();
        $manifest['background_color'] = '#f6f7f7';
        // Lets Android/Chromium users share an email body or a calendar file
        // straight into the import form from the OS share sheet.
        $manifest['share_target'] = [
            'action'  => $this->get_share_target_url(),
            'method'  => 'POST',
            'enctype' => 'multipart/form-data',
            'params'  => [
                'title' => 'title',
                'text'  => 'text',
                'url'   => 'url',
                'files' => [
                    [
                        'name'   => 'files[]',
                        'accept' => [ 'text/calendar', 'text/plain', '.ics', '.txt' ],
                    ],
                ],
            ],
        ];

        if ( $trip_id > 0 ) {
            $trip = Trip::get( $trip_id );
            if ( $trip ) {
                $manifest['name'] = $trip->title;
                $manifest['short_name'] = $this->get_manifest_short_name( $trip->title );
                $manifest['start_url'] = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' );
                if ( '' !== $token ) {
                    $manifest['start_url'] = add_query_arg(
                        [
                            'token' => $token,
                            'v'     => self::SHARE_PAGE_VERSION,
                        ],
                        home_url( '/' . $this->get_url_path() . '/share/' . $trip_id . '/' )
                    );
                }
            }
        }

        return $manifest;
    }

    private function get_manifest_short_name( string $name ): string {
        $name = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $name ) ) );
        if ( '' === $name ) {
            return __( 'Timeline', 'travel-app' );
        }

        if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
            return mb_strlen( $name ) > 12 ? rtrim( mb_substr( $name, 0, 12 ) ) : $name;
        }

        return strlen( $name ) > 12 ? rtrim( substr( $name, 0, 12 ) ) : $name;
    }

    public function get_error_notice_message( string $error_code, string $fallback = '' ): string {
        $error_code = sanitize_key( $error_code );
        if ( '' === $error_code ) {
            return '' !== $fallback ? $fallback : __( 'The requested change could not be saved.', 'travel-app' );
        }

        $messages = [
            'attachment_delete_failed' => __( 'The attachment could not be deleted.', 'travel-app' ),
            'attachment_missing'       => __( 'Choose a file to upload.', 'travel-app' ),
            'attachment_not_found'     => __( 'This attachment could not be found.', 'travel-app' ),
            'attachment_too_large'     => __( 'Attachments must be 15 MB or smaller.', 'travel-app' ),
            'attachment_upload_failed' => __( 'The attachment could not be uploaded.', 'travel-app' ),
            'delete_failed'            => __( 'The travel plan could not be deleted.', 'travel-app' ),
            'delete_forbidden'         => __( 'This travel plan cannot be deleted.', 'travel-app' ),
            'edit_forbidden'           => __( 'This travel plan cannot be edited.', 'travel-app' ),
            'empty'                    => __( 'Paste itinerary text or upload a file to import.', 'travel-app' ),
            'share_unsupported_file'   => __( 'Only calendar (.ics) and plain text files can be shared into Travel App.', 'travel-app' ),
            'empty_title'              => __( 'Travel plan title cannot be empty.', 'travel-app' ),
            'invalid_trip_owner'       => __( 'You cannot create travel plans for that user.', 'travel-app' ),
            'missing_itinerary_text'   => __( 'Paste itinerary text to import.', 'travel-app' ),
            'quick_plan_invalid'       => __( 'Review the parsed fields and choose where to save the item.', 'travel-app' ),
            'segment_delete_failed'    => __( 'This itinerary item could not be deleted.', 'travel-app' ),
            'segment_not_found'        => __( 'This itinerary item could not be found.', 'travel-app' ),
            'journal_create_failed'     => __( 'The journal entry could not be created.', 'travel-app' ),
            'journal_disabled'          => __( 'Travel journaling is disabled for this travel plan.', 'travel-app' ),
            'journal_invalid_date'      => __( 'Choose a valid day for the journal entry.', 'travel-app' ),
            'journal_not_found'         => __( 'This journal entry could not be found.', 'travel-app' ),
            'journal_post_failed'       => __( 'The journal post draft could not be prepared.', 'travel-app' ),
            'trip_not_found'           => __( 'This travel plan could not be found.', 'travel-app' ),
            'upload_failed'            => __( 'The itinerary file could not be uploaded.', 'travel-app' ),
            'upload_invalid'           => __( 'The itinerary file upload was invalid.', 'travel-app' ),
            'upload_read_failed'       => __( 'The itinerary file could not be read.', 'travel-app' ),
            'upload_too_large'         => __( 'The itinerary file is too large.', 'travel-app' ),
        ];

        if ( isset( $messages[ $error_code ] ) ) {
            return $messages[ $error_code ];
        }

        if ( '' === $fallback ) {
            $fallback = __( 'The requested change could not be saved.', 'travel-app' );
        }

        return sprintf(
            /* translators: 1: generic error notice, 2: technical error code. */
            __( '%1$s Error code: %2$s.', 'travel-app' ),
            $fallback,
            $error_code
        );
    }

    public function is_demo_mode_enabled(): bool {
        $enabled = ( defined( 'TRAVEL_APP_DEMO_MODE' ) && TRAVEL_APP_DEMO_MODE )
            || ( defined( 'TRAVELER_DEMO_MODE' ) && TRAVELER_DEMO_MODE );

        return (bool) apply_filters( 'travel_app_demo_mode_enabled', $enabled );
    }

    /**
     * Build a Mask Private Data marker attribute, e.g. ' data-place-42-location'.
     *
     * The key should start with the database ID of the record the value belongs to, so the
     * same value keeps the same replacement across pages. Pass an empty key for values
     * rendered client-side, where the mask falls back to data-private-value instead.
     */
    public static function mask_attr( string $type, string $key = '' ): string {
        $type = sanitize_key( $type );
        if ( '' === $type ) {
            return '';
        }

        $key = trim( strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]+/', '-', $key ) ), '-' );

        return ' data-' . $type . ( '' !== $key ? '-' . $key : '' );
    }

    public function is_playground(): bool {
        return function_exists( __NAMESPACE__ . '\is_playground' ) && is_playground();
    }

    private function get_url_preview_service(): UrlPreviewService {
        if ( null === $this->url_preview_service ) {
            $this->url_preview_service = new UrlPreviewService();
        }

        return $this->url_preview_service;
    }

    protected function setup_database(): void {
    }

    protected function setup_routes(): void {
        $this->app->route( 'trip/{id}', 'trip.php' );
        $this->app->route( 'trip/{id}/map', 'map.php' );
        $this->app->route( 'settings', 'settings.php' );
    }

    protected function setup_menu(): void {
        foreach ( $this->get_masterbar_trips() as $current_trip ) {
            $this->app->add_menu_item(
                'trip-' . $current_trip->id,
                $this->get_masterbar_trip_label( $current_trip ),
                home_url( '/' . $this->get_url_path() . '/trip/' . $current_trip->id . '/' )
            );
        }

        $this->app->add_menu_item( 'settings', __( 'Settings', 'travel-app' ), home_url( '/' . $this->get_url_path() . '/settings/' ) );
    }

    public function user_shows_share_credit( int $user_id ): bool {
        return $user_id > 0 && '1' === get_user_meta( $user_id, '_travel_app_show_share_credit', true );
    }

    public function get_upcoming_trip_order(): string {
        return 'asc' === get_user_meta( get_current_user_id(), '_travel_app_upcoming_trip_order', true ) ? 'asc' : 'desc';
    }

    public function get_menu_preferences(): array {
        $saved = get_user_meta( get_current_user_id(), '_travel_app_menu_preferences', true );
        return array_merge( [
            'active' => true,
            'last' => false,
            'upcoming' => false,
            'format' => 'title_dates',
        ], is_array( $saved ) ? $saved : [] );
    }

    private function get_masterbar_trips(): array {
        if ( ! is_user_logged_in() ) {
            return [];
        }

        $preferences = $this->get_menu_preferences();
        $today = current_time( 'Y-m-d' );
        $selected = [];
        $last_trip = null;
        foreach ( Trip::for_current_user() as $trip ) {
            if ( '' === $trip->starts_at ) {
                continue;
            }
            if ( $trip->starts_at > $today ) {
                if ( $preferences['upcoming'] ) {
                    $selected[] = $trip;
                }
            } elseif ( '' === $trip->ends_at || $trip->ends_at >= $today ) {
                if ( $preferences['active'] ) {
                    $selected[] = $trip;
                }
            } elseif ( null === $last_trip || $trip->ends_at > $last_trip->ends_at || ( $trip->ends_at === $last_trip->ends_at && $trip->starts_at > $last_trip->starts_at ) ) {
                $last_trip = $trip;
            }
        }
        if ( $preferences['last'] && $last_trip ) {
            $selected[] = $last_trip;
        }
        usort( $selected, static function( Trip $a, Trip $b ): int {
            return strcmp( $a->starts_at, $b->starts_at ) ?: strcmp( $a->title, $b->title );
        } );
        return $selected;
    }

    private function get_masterbar_trip_label( Trip $trip ): string {
        $title = '' !== trim( $trip->title ) ? $trip->title : __( 'Travel Plan', 'travel-app' );
        $format = $this->get_menu_preferences()['format'];
        if ( 'title' === $format || '' === $trip->starts_at ) {
            return $title;
        }

        $start = new \DateTimeImmutable( $trip->starts_at );
        $date = wp_date( 'M j', $start->getTimestamp() );
        if ( '' !== $trip->ends_at && $trip->ends_at !== $trip->starts_at ) {
            $end = new \DateTimeImmutable( $trip->ends_at );
            $end_format = $start->format( 'Y-m' ) === $end->format( 'Y-m' ) ? 'j' : 'M j';
            $date .= '-' . wp_date( $end_format, $end->getTimestamp() );
        }

        return 'dates_title' === $format ? $date . ' ' . $title : $title . ' ' . $date;
    }

    public function register_post_types(): void {
        $translate_labels = did_action( 'init' );

        register_post_type( 'travel_app_item', [
            'labels'       => [
                'name'          => $translate_labels ? __( 'Itinerary Items', 'travel-app' ) : 'Itinerary Items',
                'singular_name' => $translate_labels ? __( 'Itinerary Item', 'travel-app' ) : 'Itinerary Item',
            ],
            'public'       => false,
            'show_ui'      => true,
            'show_in_rest' => true,
            'supports'     => [ 'title', 'editor', 'author' ],
            'map_meta_cap' => true,
        ] );

        register_post_type( 'travel_app_journal', [
            'labels'       => [
                'name'                     => $translate_labels ? __( 'Travel Journals', 'travel-app' ) : 'Travel Journals',
                'singular_name'            => $translate_labels ? __( 'Travel Journal', 'travel-app' ) : 'Travel Journal',
                'edit_item'                => $translate_labels ? __( 'Edit Travel Journal', 'travel-app' ) : 'Edit Travel Journal',
                'publish_item'             => $translate_labels ? __( 'Save Journal', 'travel-app' ) : 'Save Journal',
                'item_published'           => $translate_labels ? __( 'Journal saved.', 'travel-app' ) : 'Journal saved.',
                'item_published_privately' => $translate_labels ? __( 'Journal saved privately.', 'travel-app' ) : 'Journal saved privately.',
                'item_updated'             => $translate_labels ? __( 'Journal updated.', 'travel-app' ) : 'Journal updated.',
            ],
            'public'       => false,
            'show_ui'      => true,
            'show_in_rest' => true,
            'supports'     => [ 'title', 'editor', 'author', 'revisions' ],
            'map_meta_cap' => true,
        ] );
    }

    public static function require_login_for_rest( $result, $server, $request ) {
        if ( is_user_logged_in() ) {
            return $result;
        }

        if ( 0 === strpos( $request->get_route(), '/wp/v2/travel_app_trip' ) ) {
            return new \WP_Error(
                'rest_login_required',
                __( 'Authentication is required to read this data.', 'travel-app' ),
                [ 'status' => rest_authorization_required_code() ]
            );
        }

        return $result;
    }

    public function register_taxonomies(): void {
        $translate_labels = did_action( 'init' );

        // travel_app_trip is show_in_rest (needed for the editor), so core would
        // serve trip names to anonymous callers over /wp/v2/travel_app_trip.
        // Gate it via wp-app's Access: single-trip reads are checked as
        // read_travel_app_trip WITH the trip id, so map_trip_meta_cap (owner,
        // editor, or valid share token) applies to REST too; the listing needs a
        // coarse cap (login). Older wp-app without Access -> request filter.
        $rest_gate = class_exists( '\\WpApp\\Rest\\Access' );
        if ( ! $rest_gate ) {
            add_filter( 'rest_pre_dispatch', [ __CLASS__, 'require_login_for_rest' ], 10, 3 );
        }

        register_taxonomy( 'travel_app_trip', 'travel_app_item', [
            'labels'            => [
                'name'          => $translate_labels ? __( 'Travel Plans', 'travel-app' ) : 'Travel Plans',
                'singular_name' => $translate_labels ? __( 'Travel Plan', 'travel-app' ) : 'Travel Plan',
            ],
            'public'            => false,
            'hierarchical'      => false,
            'show_ui'           => true,
            'show_in_rest'      => true,
            'rest_controller_class' => $rest_gate ? \WpApp\Rest\Access::protect_taxonomy( 'travel_app_trip', 'read_travel_app_trip', 'read' ) : null,
            'show_admin_column' => true,
        ] );
    }

    public function map_trip_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
        if ( ! in_array( $cap, [ 'read_travel_app_trip', 'edit_travel_app_trip', 'delete_travel_app_trip' ], true ) ) {
            return $caps;
        }

        $trip_id = isset( $args[0] ) ? absint( $args[0] ) : 0;
        if ( $trip_id <= 0 ) {
            return [ 'do_not_allow' ];
        }

        $trip = Trip::get( $trip_id );
        if ( ! $trip ) {
            return [ 'do_not_allow' ];
        }

        if ( 'read_travel_app_trip' === $cap && $this->request_has_trip_share_token( $trip_id ) ) {
            return [ 'exist' ];
        }

        if ( $trip->owner_id() === $user_id ) {
            return [ 'read' ];
        }

        if ( in_array( $cap, [ 'read_travel_app_trip', 'edit_travel_app_trip' ], true ) && $this->is_trip_editor( $trip_id, $user_id ) ) {
            return [ 'read' ];
        }

        if ( in_array( $cap, [ 'read_travel_app_trip', 'edit_travel_app_trip' ], true ) && $this->user_can_edit_trips_for_owner( $user_id, $trip->owner_id() ) ) {
            return [ 'read' ];
        }

        return [ 'do_not_allow' ];
    }

    public function get_delegation_capability_options(): array {
        return [
            'read'              => __( 'Any logged-in user', 'travel-app' ),
            'edit_posts'        => __( 'Contributors and above', 'travel-app' ),
            'publish_posts'     => __( 'Authors and above', 'travel-app' ),
            'edit_others_posts' => __( 'Editors and above', 'travel-app' ),
            'manage_options'    => __( 'Administrators only', 'travel-app' ),
        ];
    }

    private function normalize_delegation_capability( string $capability, string $fallback = 'read' ): string {
        $capability = sanitize_key( $capability );
        $options = $this->get_delegation_capability_options();

        return isset( $options[ $capability ] ) ? $capability : $fallback;
    }

    public function get_delegated_trip_creation_capability( int $owner_user_id ): string {
        return $this->normalize_delegation_capability(
            (string) get_user_meta( $owner_user_id, '_travel_app_delegated_trip_creation_capability', true ),
            'edit_others_posts'
        );
    }

    public function get_global_trip_editor_capability( int $owner_user_id ): string {
        $capability = sanitize_key( (string) get_user_meta( $owner_user_id, '_travel_app_global_trip_editor_capability', true ) );

        if ( 'none' === $capability || '' === $capability ) {
            return 'none';
        }

        return $this->normalize_delegation_capability( $capability, 'none' );
    }

    private function user_has_delegation_capability( int $actor_user_id, string $capability ): bool {
        return $actor_user_id > 0 && 'none' !== $capability && user_can( $actor_user_id, $capability );
    }

    public function user_allows_delegated_trip_creation( int $owner_user_id, ?int $actor_user_id = null ): bool {
        if ( $owner_user_id <= 0 || '1' !== (string) get_user_meta( $owner_user_id, '_travel_app_allow_delegated_trip_creation', true ) ) {
            return false;
        }

        if ( null === $actor_user_id ) {
            return true;
        }

        return $this->user_has_delegation_capability( $actor_user_id, $this->get_delegated_trip_creation_capability( $owner_user_id ) );
    }

    public function user_can_edit_trips_for_owner( int $actor_user_id, int $owner_user_id ): bool {
        if ( $actor_user_id <= 0 || $owner_user_id <= 0 || $actor_user_id === $owner_user_id ) {
            return false;
        }

        return $this->user_has_delegation_capability( $actor_user_id, $this->get_global_trip_editor_capability( $owner_user_id ) );
    }

    public function get_global_editor_owner_ids_for_user( ?int $actor_user_id = null ): array {
        $actor_user_id = $actor_user_id ?? get_current_user_id();
        if ( $actor_user_id <= 0 ) {
            return [];
        }

        if ( isset( $GLOBALS['wpdb'] ) ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight indexed usermeta check avoids WP_User_Query overhead when no users enable global trip editing.
            $candidate_owner_ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_travel_app_global_trip_editor_capability' AND meta_value != 'none' AND user_id != %d",
                    $actor_user_id
                )
            );
        } else {
            $candidate_owner_ids = get_users( [
                'fields'       => 'ids',
                'exclude'      => [ $actor_user_id ],
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Global trip editor delegation is stored in user meta and filtered here to avoid scanning every user on the site.
                'meta_key'     => '_travel_app_global_trip_editor_capability',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Excludes users who disabled global trip editing.
                'meta_value'   => 'none',
                'meta_compare' => '!=',
            ] );
        }

        $owner_ids = [];
        foreach ( (array) $candidate_owner_ids as $owner_user_id ) {
            $owner_user_id = (int) $owner_user_id;
            if ( $this->user_can_edit_trips_for_owner( $actor_user_id, $owner_user_id ) ) {
                $owner_ids[] = $owner_user_id;
            }
        }

        return array_values( array_unique( $owner_ids ) );
    }

    public function get_delegated_trip_owner_options( ?int $actor_user_id = null ): array {
        $actor_user_id = $actor_user_id ?? get_current_user_id();
        if ( $actor_user_id <= 0 ) {
            return [];
        }

        $options = [];
        $actor = get_user_by( 'id', $actor_user_id );
        if ( $actor ) {
            $options[] = $actor;
        }

        if ( isset( $GLOBALS['wpdb'] ) ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight indexed usermeta check avoids WP_User_Query overhead when no users allow delegated trip creation.
            $delegating_ids = array_values( array_filter( array_map( 'intval', (array) $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_travel_app_allow_delegated_trip_creation' AND meta_value = '1' AND user_id != %d",
                    $actor_user_id
                )
            ) ) ) );
            if ( empty( $delegating_ids ) ) {
                return $options;
            }
            $delegating_users = get_users( [
                'fields'  => 'all',
                'include' => $delegating_ids,
                'orderby' => 'display_name',
                'order'   => 'ASC',
            ] );
        } else {
            $delegating_users = get_users( [
                'fields'     => 'all',
                'exclude'    => [ $actor_user_id ],
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- User delegation is stored in user meta and filtered here to avoid scanning every user on normal imports.
                'meta_key'   => '_travel_app_allow_delegated_trip_creation',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See meta_key note above; this is a small settings lookup for eligible delegation owners.
                'meta_value' => '1',
                'orderby'    => 'display_name',
                'order'      => 'ASC',
            ] );
        }

        foreach ( $delegating_users as $user ) {
            if ( $user instanceof \WP_User && $this->user_allows_delegated_trip_creation( (int) $user->ID, $actor_user_id ) ) {
                $options[] = $user;
            }
        }

        return $options;
    }

    private function resolve_import_owner_id(): int {
        $actor_user_id = get_current_user_id();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called after travel_app_import nonce verification.
        $owner_user_id = isset( $_POST['travel_app_owner_user_id'] ) ? absint( $_POST['travel_app_owner_user_id'] ) : $actor_user_id;

        if ( $owner_user_id === $actor_user_id ) {
            return $actor_user_id;
        }

        return $this->user_allows_delegated_trip_creation( $owner_user_id, $actor_user_id ) ? $owner_user_id : 0;
    }

    public function get_trip_editor_ids( int $trip_id ): array {
        $raw_ids = get_term_meta( $trip_id, '_travel_app_editor_user_ids', false );
        if ( 1 === count( $raw_ids ) && is_array( $raw_ids[0] ) ) {
            $raw_ids = $raw_ids[0];
        }

        $ids = array_filter( array_map( 'absint', (array) $raw_ids ) );
        $owner_id = Trip::get_owner_id( $trip_id );

        return array_values( array_diff( array_unique( $ids ), [ $owner_id ] ) );
    }

    public function is_trip_editor( int $trip_id, int $user_id ): bool {
        return $user_id > 0 && in_array( $user_id, $this->get_trip_editor_ids( $trip_id ), true );
    }

    public function current_user_can_manage_trip_editors( int $trip_id ): bool {
        return get_current_user_id() > 0 && Trip::get_owner_id( $trip_id ) === get_current_user_id();
    }

    public function get_trip_editor_candidates( int $trip_id ): array {
        $owner_id = Trip::get_owner_id( $trip_id );
        if ( $owner_id <= 0 ) {
            return [];
        }

        return get_users( [
            'fields'  => 'all',
            'exclude' => [ $owner_id ],
            'orderby' => 'display_name',
            'order'   => 'ASC',
        ] );
    }

    public function get_trip_traveller_label( array $trip_data ): string {
        $owner_id = absint( $trip_data['owner_id'] ?? 0 );
        if ( $owner_id <= 0 || $owner_id === get_current_user_id() ) {
            return '';
        }

        $display_name = trim( (string) ( $trip_data['owner_name'] ?? '' ) );
        if ( '' === $display_name ) {
            $owner = get_user_by( 'id', $owner_id );
            $display_name = $owner ? trim( (string) $owner->display_name ) : '';
        }

        return sprintf(
            /* translators: %s: travel plan owner display name. */
            __( 'Traveller: %s', 'travel-app' ),
            '' !== $display_name ? $display_name : __( 'another user', 'travel-app' )
        );
    }

    private function update_trip_editors( int $trip_id, array $editor_ids ) {
        if ( ! $this->current_user_can_manage_trip_editors( $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        $owner_id = Trip::get_owner_id( $trip_id );
        $editor_ids = array_values( array_diff( array_unique( array_filter( array_map( 'absint', $editor_ids ) ) ), [ $owner_id ] ) );

        delete_term_meta( $trip_id, '_travel_app_editor_user_ids' );
        foreach ( $editor_ids as $editor_id ) {
            if ( get_user_by( 'id', $editor_id ) ) {
                add_term_meta( $trip_id, '_travel_app_editor_user_ids', $editor_id, false );
            }
        }

        return true;
    }

    private function request_has_trip_share_token( int $trip_id ): bool {
        $shared_trip_id = $this->get_requested_shared_trip_id();
        if ( $shared_trip_id !== $trip_id ) {
            return false;
        }

        $token = $this->get_query_arg_text( 'token' );

        return '' !== $this->get_trip_share_mode_by_token( $trip_id, $token );
    }

    private function get_requested_shared_trip_id(): int {
        $request_path = (string) get_query_var( 'wp_app_request', '' );
        return 1 === preg_match( '#\Ashare/([0-9]+)/?\z#', $request_path, $matches ) ? absint( $matches[1] ) : 0;
    }

    public function register_dashboard_widgets(): void {
        /*
         * Register dashboard widgets here. This method runs on
         * wp_dashboard_setup.
         *
         * wp_add_dashboard_widget(
         *     'travel_app_dashboard',
         *     'Travel App',
         *     [ $this, 'render_dashboard_widget' ]
         * );
         */
    }

    public function render_dashboard_widget(): void {
        /*
         * echo esc_html__( 'Add your dashboard summary here.', 'travel-app' );
         */
    }

    public function register_ability_category(): void {
        if ( ! function_exists( 'wp_register_ability_category' ) ) {
            return;
        }

        wp_register_ability_category( 'travel-app', [
            'label'       => __( 'Travel App', 'travel-app' ),
            'description' => __( 'Abilities for managing pasted travel itineraries.', 'travel-app' ),
        ] );
    }

    public function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }

        wp_register_ability( 'travel-app/list-trips', [
            'label'               => __( 'List Travel Plans', 'travel-app' ),
            'description'         => 'Lists your trips with IDs, dates, and segment counts. Defaults to current and upcoming, soonest first.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'status' => [
                        'type'        => 'string',
                        'enum'        => [ 'all', 'current', 'upcoming', 'current-or-upcoming', 'past' ],
                        'default'     => 'current-or-upcoming',
                        'description' => 'Relative to today (site timezone). Current includes both boundary days; upcoming starts later. All includes undated trips.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'trips' => [
                        'type'  => 'array',
                        'items' => [
                            'type'       => 'object',
                            'properties' => [
                                'id'           => [ 'type' => 'integer', 'description' => 'Use with travel-app/get-trip.' ],
                                'title'        => [ 'type' => 'string' ],
                                'starts_at'    => [ 'type' => 'string' ],
                                'ends_at'      => [ 'type' => 'string' ],
                                'is_active'    => [ 'type' => 'boolean' ],
                                'segment_count'=> [ 'type' => 'integer' ],
                            ],
                        ],
                    ],
                ],
            ],
            'execute_callback'    => [ $this, 'list_ability_items' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'For next trip use upcoming; for trips today use current. Summarize briefly; use IDs for details.',
                    'readonly'     => true,
                    'destructive'  => false,
                    'idempotent'   => true,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/import-itinerary', [
            'label'               => __( 'Import Pasted Itinerary', 'travel-app' ),
            'description'         => 'Parses pasted booking confirmation text or itinerary email text and saves it as a structured travel plan for the current user.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'itinerary_text' => [
                        'type'        => 'string',
                        'description' => 'Raw copied itinerary, booking confirmation, reservation email, or travel plan text.',
                    ],
                ],
                'required'             => [ 'itinerary_text' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'id'             => [ 'type' => 'integer' ],
                    'title'          => [ 'type' => 'string' ],
                    'starts_at'      => [ 'type' => 'string' ],
                    'ends_at'        => [ 'type' => 'string' ],
                    'segment_count'  => [ 'type' => 'integer' ],
                    'segments'       => ItineraryItem::array_schema(),
                    'parser'         => [ 'type' => 'string' ],
                    'parser_error'   => Trip::parser_error_schema(),
                    'missing_fields' => Trip::missing_fields_schema(),
                    'url'            => [ 'type' => 'string' ],
                    'share_urls'     => Trip::share_urls_schema(),
                ],
            ],
            'execute_callback'    => [ $this, 'import_ability_itinerary' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'After importing, summarize the created travel plan and include the app URL for review. If missing_fields or parser_error is present, report which fields were not filled and why.',
                    'readonly'     => false,
                    'destructive'  => false,
                    'idempotent'   => false,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/create-travel-plan', [
            'label'               => __( 'Create Travel Plan', 'travel-app' ),
            'description'         => 'Creates a new, empty travel plan for the current user from a title and optional dates, without parsing any itinerary text. Add itinerary items afterwards with travel-app/add-itinerary-item.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'title'     => [
                        'type'        => 'string',
                        'description' => 'Travel plan title, for example the destination or occasion.',
                    ],
                    'starts_at' => [
                        'type'        => 'string',
                        'description' => 'Optional first day of the trip as YYYY-MM-DD.',
                    ],
                    'ends_at'   => [
                        'type'        => 'string',
                        'description' => 'Optional last day of the trip as YYYY-MM-DD. Defaults to starts_at when omitted.',
                    ],
                ],
                'required'             => [ 'title' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'created' => [ 'type' => 'boolean' ],
                    'trip'    => Trip::schema(),
                ],
            ],
            'execute_callback'    => [ $this, 'create_ability_trip' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Use this when the user wants a new trip but has no booking text to import. Do not invent dates; leave them out unless the user gave them. Return the Travel App URL afterwards.',
                    'readonly'     => false,
                    'destructive'  => false,
                    'idempotent'   => false,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/get-trip', [
            'label'               => __( 'Get Travel Plan', 'travel-app' ),
            'description'         => 'Returns full details for one saved travel plan owned by the current user, including itinerary items, attachments, existing share links, and app URLs.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'id' => [
                        'type'        => 'integer',
                        'description' => 'Travel plan ID from travel-app/list-trips.',
                    ],
                ],
                'required'             => [ 'id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'id'            => [ 'type' => 'integer' ],
                    'title'         => [ 'type' => 'string' ],
                    'starts_at'     => [ 'type' => 'string' ],
                    'ends_at'       => [ 'type' => 'string' ],
                    'segment_count' => [ 'type' => 'integer' ],
                    'segments'      => ItineraryItem::array_schema(),
                    'url'           => [ 'type' => 'string' ],
                    'share_urls'    => Trip::share_urls_schema(),
                    'parser'        => [ 'type' => 'string' ],
                    'parser_error'  => Trip::parser_error_schema(),
                    'missing_fields' => Trip::missing_fields_schema(),
                ],
            ],
            'execute_callback'    => [ $this, 'get_ability_trip' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Use this before editing or deleting itinerary items so item IDs and current values are known. When summarizing, group items by date and call out missing dates, times, or locations.',
                    'readonly'     => true,
                    'destructive'  => false,
                    'idempotent'   => true,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/get-itinerary-item', [
            'label'               => __( 'Get Itinerary Item', 'travel-app' ),
            'description'         => 'Returns one structured itinerary item owned by the current user, including item URLs, attachments, and fields useful for cross-app handoff.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'trip_id' => [
                        'type'        => 'integer',
                        'description' => 'Travel plan ID from travel-app/list-trips or travel-app/get-trip.',
                    ],
                    'item_id' => [
                        'type'        => 'integer',
                        'description' => 'Itinerary item ID from the trip segments returned by travel-app/get-trip.',
                    ],
                ],
                'required'             => [ 'trip_id', 'item_id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'trip_id' => [ 'type' => 'integer' ],
                    'item'    => ItineraryItem::schema(),
                ],
            ],
            'execute_callback'    => [ $this, 'get_ability_segment' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Use this when the user refers to one itinerary item and another app needs its structured fields. For flights, map title to flight-log/save-flight flightnr, location to from, end_location to to, and date/time to date.',
                    'readonly'     => true,
                    'destructive'  => false,
                    'idempotent'   => true,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/review-trip-fields', [
            'label'               => __( 'Review Missing Itinerary Fields', 'travel-app' ),
            'description'         => 'Reports blank itinerary fields for a saved travel plan, including parser error details when available.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'id' => [
                        'type'        => 'integer',
                        'description' => 'Travel plan ID from travel-app/list-trips or travel-app/get-trip.',
                    ],
                ],
                'required'             => [ 'id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'id'             => [ 'type' => 'integer' ],
                    'title'          => [ 'type' => 'string' ],
                    'parser'         => [ 'type' => 'string' ],
                    'parser_error'   => Trip::parser_error_schema(),
                    'missing_fields' => Trip::missing_fields_schema(),
                    'url'            => [ 'type' => 'string' ],
                ],
            ],
            'execute_callback'    => [ $this, 'review_ability_trip_fields' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Report each missing field with the itinerary item it belongs to and the reason returned by the ability. Include the Travel App URL for review.',
                    'readonly'     => true,
                    'destructive'  => false,
                    'idempotent'   => true,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/update-travel-plan', [
            'label'               => __( 'Rename Travel Plan', 'travel-app' ),
            'description'         => 'Renames one travel plan owned by the current user.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'id'    => [
                        'type'        => 'integer',
                        'description' => 'Travel plan ID from travel-app/list-trips.',
                    ],
                    'title' => [
                        'type'        => 'string',
                        'description' => 'New travel plan title.',
                    ],
                ],
                'required'             => [ 'id', 'title' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'updated' => [ 'type' => 'boolean' ],
                    'trip'    => Trip::schema(),
                ],
            ],
            'execute_callback'    => [ $this, 'update_ability_trip' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Use this when the user asks to rename or retitle a travel plan. Return the updated Travel App link.',
                    'readonly'     => false,
                    'destructive'  => false,
                    'idempotent'   => true,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/add-itinerary-item', [
            'label'               => __( 'Add Itinerary Item', 'travel-app' ),
            'description'         => 'Adds a flight, lodging, train, car, activity, or other itinerary item to an existing travel plan owned by the current user.',
            'category'            => 'travel-app',
            'input_schema'        => $this->get_itinerary_item_ability_input_schema( true ),
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'added'   => [ 'type' => 'boolean' ],
                    'item_id' => [ 'type' => 'integer' ],
                    'item'    => ItineraryItem::schema(),
                    'trip'    => Trip::schema(),
                    'url'     => [ 'type' => 'string' ],
                ],
            ],
            'execute_callback'    => [ $this, 'add_ability_segment' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Use this for adding one new reservation or plan to an existing trip. If the target trip is ambiguous, list or get trips first and ask the user to choose.',
                    'readonly'     => false,
                    'destructive'  => false,
                    'idempotent'   => false,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/update-itinerary-item', [
            'label'               => __( 'Update Itinerary Item', 'travel-app' ),
            'description'         => 'Updates selected fields on one itinerary item owned by the current user. Omitted item fields keep their existing values.',
            'category'            => 'travel-app',
            'input_schema'        => $this->get_itinerary_item_ability_input_schema( false ),
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'updated' => [ 'type' => 'boolean' ],
                    'item_id' => [ 'type' => 'integer' ],
                    'item'    => ItineraryItem::schema(),
                    'trip'    => Trip::schema(),
                    'url'     => [ 'type' => 'string' ],
                ],
            ],
            'execute_callback'    => [ $this, 'update_ability_segment' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Call travel-app/get-trip first unless the item ID and existing item values are already known. Preserve fields the user did not ask to change.',
                    'readonly'     => false,
                    'destructive'  => false,
                    'idempotent'   => true,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/delete-itinerary-item', [
            'label'               => __( 'Delete Itinerary Item', 'travel-app' ),
            'description'         => 'Moves one itinerary item owned by the current user to the trash.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'trip_id' => [
                        'type'        => 'integer',
                        'description' => 'Travel plan ID from travel-app/list-trips or travel-app/get-trip.',
                    ],
                    'item_id' => [
                        'type'        => 'integer',
                        'description' => 'Itinerary item ID from the trip segments returned by travel-app/get-trip.',
                    ],
                ],
                'required'             => [ 'trip_id', 'item_id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'deleted' => [ 'type' => 'boolean' ],
                    'item_id' => [ 'type' => 'integer' ],
                    'trip'    => Trip::schema(),
                ],
            ],
            'execute_callback'    => [ $this, 'delete_ability_segment' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Confirm the exact itinerary item before deleting when the request is ambiguous. Use get-trip first to map user-visible item descriptions to item IDs.',
                    'readonly'     => false,
                    'destructive'  => true,
                    'idempotent'   => false,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/create-share-link', [
            'label'               => __( 'Create Travel Plan Share Link', 'travel-app' ),
            'description'         => 'Creates or returns an existing read-only timeline share link for one travel plan owned by the current user.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'id'   => [
                        'type'        => 'integer',
                        'description' => 'Travel plan ID from travel-app/list-trips.',
                    ],
                    'mode' => [
                        'type'        => 'string',
                        'enum'        => [ 'fellow', 'public' ],
                        'description' => 'Use fellow for private sharing with travel companions, public for a more public read-only link.',
                        'default'     => 'fellow',
                    ],
                ],
                'required'             => [ 'id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'id'   => [ 'type' => 'integer' ],
                    'mode' => [ 'type' => 'string' ],
                    'url'  => [ 'type' => 'string' ],
                ],
            ],
            'execute_callback'    => [ $this, 'create_ability_share_link' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Use this when the user asks to share a trip or create a read-only timeline link. Tell the user it is read-only.',
                    'readonly'     => false,
                    'destructive'  => false,
                    'idempotent'   => true,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/remove-share-link', [
            'label'               => __( 'Remove Travel Plan Share Link', 'travel-app' ),
            'description'         => 'Removes a read-only share link for one travel plan owned by the current user.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'id'   => [
                        'type'        => 'integer',
                        'description' => 'Travel plan ID from travel-app/list-trips.',
                    ],
                    'mode' => [
                        'type'        => 'string',
                        'enum'        => [ 'fellow', 'public' ],
                        'description' => 'Which share link to remove.',
                        'default'     => 'fellow',
                    ],
                ],
                'required'             => [ 'id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'removed' => [ 'type' => 'boolean' ],
                    'id'      => [ 'type' => 'integer' ],
                    'mode'    => [ 'type' => 'string' ],
                ],
            ],
            'execute_callback'    => [ $this, 'remove_ability_share_link' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Confirm the exact travel plan and share mode before removing a link when the request is ambiguous.',
                    'readonly'     => false,
                    'destructive'  => true,
                    'idempotent'   => false,
                ],
            ],
        ] );

        wp_register_ability( 'travel-app/delete-travel-plan', [
            'label'               => __( 'Delete Travel Plan', 'travel-app' ),
            'description'         => 'Deletes one saved travel plan owned by the current user and moves its itinerary items to the trash.',
            'category'            => 'travel-app',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'id' => [
                        'type'        => 'integer',
                        'description' => 'Travel plan ID from travel-app/list-trips.',
                    ],
                ],
                'required'             => [ 'id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'deleted' => [ 'type' => 'boolean' ],
                    'id'      => [ 'type' => 'integer' ],
                ],
            ],
            'execute_callback'    => [ $this, 'delete_ability_trip' ],
            'permission_callback' => function() {
                return current_user_can( 'read' );
            },
            'meta'                => [
                'annotations' => [
                    'instructions' => 'Confirm the exact travel plan with the user before deleting when the request is ambiguous.',
                    'readonly'     => false,
                    'destructive'  => true,
                    'idempotent'   => false,
                ],
            ],
        ] );
    }

    public function list_ability_items( $input ): array {
        $status = is_array( $input ) && isset( $input['status'] ) ? (string) $input['status'] : 'current-or-upcoming';
        $today = current_time( 'Y-m-d' );
        $trips = array_map( static function( Trip $trip ): array {
            return $trip->to_summary_array();
        }, Trip::for_current_user() );

        $trips = array_values( array_filter( $trips, static function( array $trip ) use ( $status, $today ): bool {
            return Trip::matches_status( $trip, $status, $today );
        } ) );
        if ( in_array( $status, [ 'upcoming', 'current-or-upcoming' ], true ) ) {
            usort( $trips, static function( array $a, array $b ): int {
                return strcmp( $a['starts_at'], $b['starts_at'] );
            } );
        }

        return [
            'trips' => $trips,
        ];
    }

    private function get_itinerary_item_ability_input_schema( bool $creating ): array {
        $schema = [
            'type'                 => 'object',
            'properties'           => [
                'trip_id' => [
                    'type'        => 'integer',
                    'description' => 'Travel plan ID from travel-app/list-trips or travel-app/get-trip.',
                ],
                'segment' => ItineraryItem::input_schema(),
            ],
            'required'             => [ 'trip_id', 'segment' ],
            'additionalProperties' => false,
        ];

        if ( ! $creating ) {
            $schema['properties']['item_id'] = [
                'type'        => 'integer',
                'description' => 'Itinerary item ID from the trip segments returned by travel-app/get-trip.',
            ];
            $schema['required'] = [ 'trip_id', 'item_id', 'segment' ];
        }

        return $schema;
    }

    public function register_ai_assistant_ability_domains( array $domains ): array {
        $domains['travel-app'] = 'Travel App, itinerary, travel plans, trips, trip timeline, flights, lodging, hotels, trains, rental cars, activities, booking confirmations, reservations, travel organizer, share trip';
        return $domains;
    }

    public function get_ai_assistant_ability_instructions( string $instructions, string $ability_id, $args, $result ): string {
        if ( 'travel-app/import-itinerary' === $ability_id && ! empty( $result['id'] ) ) {
            $instructions = 'Tell the user the travel plan was saved. Summarize title, dates, and travel segments, then link to the Travel App URL if present. If missing_fields or parser_error is present, report which fields were not filled and why.';
        } elseif ( 'travel-app/create-travel-plan' === $ability_id && ! empty( $result['trip']['url'] ) ) {
            $instructions = 'Tell the user the empty travel plan was created, include the Travel App URL, and offer to add itinerary items to it.';
        } elseif ( in_array( $ability_id, [ 'travel-app/add-itinerary-item', 'travel-app/update-itinerary-item', 'travel-app/delete-itinerary-item', 'travel-app/update-travel-plan' ], true ) && ! empty( $result['trip']['url'] ) ) {
            $instructions = 'Tell the user what changed and include the Travel App URL for review.';
        } elseif ( 'travel-app/create-share-link' === $ability_id && ! empty( $result['url'] ) ) {
            $instructions = 'Tell the user the read-only travel timeline share link is ready and include the URL.';
        } elseif ( 'travel-app/get-trip' === $ability_id && ! empty( $result['id'] ) ) {
            $instructions = 'Summarize the travel plan by date. Use missing_fields and parser_error to mention which itinerary fields are blank and why.';
        } elseif ( 'travel-app/review-trip-fields' === $ability_id && ! empty( $result['id'] ) ) {
            $instructions = 'Report each missing itinerary field with the item it belongs to and the reason returned by the ability. If no missing fields are returned, say the saved fields look complete.';
        }

        return $instructions;
    }

    public function register_ai_assistant_welcome_tips( array $tips, array $context ): array {
        $tips['travel-app'] = [
            __( 'Paste a booking confirmation and ask me to add it to Travel App.', 'travel-app' ),
            __( 'Ask me to summarize, update, or share one of your saved travel plans.', 'travel-app' ),
        ];

        return $tips;
    }

    public function import_ability_itinerary( $input ) {
        $input = is_array( $input ) ? $input : [];
        $text  = isset( $input['itinerary_text'] ) ? (string) $input['itinerary_text'] : '';

        if ( '' === trim( $text ) ) {
            return new \WP_Error( 'missing_itinerary_text', __( 'Paste itinerary text to import.', 'travel-app' ) );
        }

        $parsed = $this->parse_itinerary_text( $text );
        $trip_id = $this->save_trip( $parsed, $text );

        if ( is_wp_error( $trip_id ) ) {
            return $trip_id;
        }

        $trip = Trip::from_term( $trip_id );
        return $trip ? $trip->to_ability_array( [ $this, 'get_trip_share_url' ] ) : [];
    }

    public function create_ability_trip( $input ) {
        $input = is_array( $input ) ? $input : [];
        $title = sanitize_text_field( isset( $input['title'] ) ? (string) $input['title'] : '' );

        if ( '' === $title ) {
            return new \WP_Error( 'missing_title', __( 'Enter a title for the travel plan.', 'travel-app' ) );
        }

        $dates = [];
        foreach ( [ 'starts_at', 'ends_at' ] as $key ) {
            $value = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
            if ( '' !== $value && ! $this->is_valid_ability_date( $value ) ) {
                return new \WP_Error( 'invalid_date', __( 'Dates must be given as YYYY-MM-DD.', 'travel-app' ) );
            }
            $dates[ $key ] = $value;
        }

        if ( '' === $dates['ends_at'] ) {
            $dates['ends_at'] = $dates['starts_at'];
        }

        if ( '' === $dates['starts_at'] && '' !== $dates['ends_at'] ) {
            $dates['starts_at'] = $dates['ends_at'];
        }

        if ( $dates['ends_at'] < $dates['starts_at'] ) {
            return new \WP_Error( 'invalid_date_range', __( 'The end date must not be before the start date.', 'travel-app' ) );
        }

        $trip_id = $this->save_trip( [
            'title'        => $title,
            'starts_at'    => $dates['starts_at'],
            'ends_at'      => $dates['ends_at'],
            'segments'     => [],
            'parser'       => 'manual',
            'parser_error' => [],
        ], '' );

        if ( is_wp_error( $trip_id ) ) {
            return $trip_id;
        }

        return [
            'created' => true,
            'trip'    => ( $trip = Trip::from_term( $trip_id ) ) ? $trip->to_ability_array( [ $this, 'get_trip_share_url' ] ) : [],
        ];
    }

    private function is_valid_ability_date( string $value ): bool {
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
            return false;
        }

        return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
    }

    public function get_ability_trip( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
        $term = Trip::get( $trip_id );

        if ( ! $term || ! current_user_can( 'read_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'trip_not_found', __( 'This travel plan could not be found.', 'travel-app' ) );
        }

        return $term->to_ability_array( [ $this, 'get_trip_share_url' ] );
    }

    public function get_ability_segment( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['trip_id'] ) ? absint( $input['trip_id'] ) : 0;
        $item_id = isset( $input['item_id'] ) ? absint( $input['item_id'] ) : 0;
        $item = ItineraryItem::get_user_item( $trip_id, $item_id );
        $segment = $item ? $item->to_array() : null;

        if ( ! $segment ) {
            return new \WP_Error( 'segment_not_found', __( 'This itinerary item could not be found.', 'travel-app' ) );
        }

        return [
            'trip_id' => $trip_id,
            'item'    => $segment,
        ];
    }

    public function review_ability_trip_fields( $input ) {
        $trip = $this->get_ability_trip( $input );
        if ( is_wp_error( $trip ) ) {
            return $trip;
        }

        return [
            'id'             => (int) ( $trip['id'] ?? 0 ),
            'title'          => (string) ( $trip['title'] ?? '' ),
            'parser'         => (string) ( $trip['parser'] ?? '' ),
            'parser_error'   => isset( $trip['parser_error'] ) && is_array( $trip['parser_error'] ) ? $trip['parser_error'] : [],
            'missing_fields' => isset( $trip['missing_fields'] ) && is_array( $trip['missing_fields'] ) ? $trip['missing_fields'] : [],
            'url'            => (string) ( $trip['url'] ?? '' ),
        ];
    }

    public function update_ability_trip( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
        $title = isset( $input['title'] ) ? (string) $input['title'] : '';
        $updated = $this->update_user_trip_title( $trip_id, $title );

        if ( is_wp_error( $updated ) ) {
            return $updated;
        }

        return [
            'updated' => true,
            'trip'    => ( $trip = Trip::from_term( $trip_id ) ) ? $trip->to_ability_array( [ $this, 'get_trip_share_url' ] ) : [],
        ];
    }

    public function add_ability_segment( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['trip_id'] ) ? absint( $input['trip_id'] ) : 0;
        $segment = isset( $input['segment'] ) && is_array( $input['segment'] ) ? $input['segment'] : [];
        $item_id = $this->add_user_trip_segment( $trip_id, $segment );

        if ( is_wp_error( $item_id ) ) {
            return $item_id;
        }

        return [
            'added'   => true,
            'item_id' => (int) $item_id,
            'item'    => ( $item = ItineraryItem::get_user_item( $trip_id, (int) $item_id ) ) ? $item->to_array() : [],
            'trip'    => ( $trip = Trip::from_term( $trip_id ) ) ? $trip->to_ability_array( [ $this, 'get_trip_share_url' ] ) : [],
            'url'     => home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/#segment-' . (int) $item_id ),
        ];
    }

    public function update_ability_segment( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['trip_id'] ) ? absint( $input['trip_id'] ) : 0;
        $item_id = isset( $input['item_id'] ) ? absint( $input['item_id'] ) : 0;
        $current_item = ItineraryItem::get_user_item( $trip_id, $item_id );
        $current = $current_item ? $current_item->to_array() : null;

        if ( ! $current ) {
            return new \WP_Error( 'segment_not_found', __( 'This itinerary item could not be found.', 'travel-app' ) );
        }

        $changes = isset( $input['segment'] ) && is_array( $input['segment'] ) ? $input['segment'] : [];
        $segment = array_merge( $current, $changes );
        $updated = $this->update_user_trip_segment( $trip_id, $item_id, $segment );

        if ( is_wp_error( $updated ) ) {
            return $updated;
        }

        return [
            'updated' => true,
            'item_id' => $item_id,
            'item'    => ( $item = ItineraryItem::get_user_item( $trip_id, $item_id ) ) ? $item->to_array() : [],
            'trip'    => ( $trip = Trip::from_term( $trip_id ) ) ? $trip->to_ability_array( [ $this, 'get_trip_share_url' ] ) : [],
            'url'     => home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/#segment-' . $item_id ),
        ];
    }

    public function delete_ability_segment( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['trip_id'] ) ? absint( $input['trip_id'] ) : 0;
        $item_id = isset( $input['item_id'] ) ? absint( $input['item_id'] ) : 0;
        $deleted = $this->delete_user_trip_segment( $trip_id, $item_id );

        if ( is_wp_error( $deleted ) ) {
            return $deleted;
        }

        return [
            'deleted' => true,
            'item_id' => $item_id,
            'trip'    => ( $trip = Trip::from_term( $trip_id ) ) ? $trip->to_ability_array( [ $this, 'get_trip_share_url' ] ) : [],
        ];
    }

    public function create_ability_share_link( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
        $mode = isset( $input['mode'] ) ? (string) $input['mode'] : 'fellow';
        $token = $this->create_trip_share_token( $trip_id, $mode );

        if ( '' === $token ) {
            return new \WP_Error( 'share_forbidden', __( 'This travel plan cannot be shared.', 'travel-app' ) );
        }

        $mode = $this->normalize_share_mode( $mode );

        return [
            'id'   => $trip_id,
            'mode' => $mode,
            'url'  => $this->get_trip_share_url( $trip_id, $mode ),
        ];
    }

    public function remove_ability_share_link( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
        $mode = isset( $input['mode'] ) ? (string) $input['mode'] : 'fellow';

        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'share_forbidden', __( 'This travel plan cannot be updated.', 'travel-app' ) );
        }

        $mode = $this->normalize_share_mode( $mode );
        delete_term_meta( $trip_id, $this->get_trip_share_token_meta_key( $mode ) );

        return [
            'removed' => true,
            'id'      => $trip_id,
            'mode'    => $mode,
        ];
    }

    public function delete_ability_trip( $input ) {
        $input = is_array( $input ) ? $input : [];
        $trip_id = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
        $deleted = $this->delete_user_trip( $trip_id );

        if ( is_wp_error( $deleted ) ) {
            return $deleted;
        }

        return [
            'deleted' => true,
            'id'      => $trip_id,
        ];
    }

    public function handle_import(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to import travel plans.', 'travel-app' ), 403 );
        }

        check_admin_referer( 'travel_app_import' );

        $import_trip_id = isset( $_POST['import_trip_id'] ) ? absint( $_POST['import_trip_id'] ) : 0;
        $redirect = $import_trip_id
            ? home_url( '/' . $this->get_url_path() . '/trip/' . $import_trip_id . '/' )
            : home_url( '/' . $this->get_url_path() . '/' );
        if ( $import_trip_id && ! current_user_can( 'edit_travel_app_trip', $import_trip_id ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', 'edit_forbidden', home_url( '/' . $this->get_url_path() . '/' ) ) );
            exit;
        }

        $owner_user_id = $import_trip_id ? Trip::get_owner_id( $import_trip_id ) : $this->resolve_import_owner_id();
        if ( $owner_user_id <= 0 ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', 'invalid_trip_owner', $redirect ) );
            exit;
        }

        $draft_key = isset( $_POST['quick_plan_draft'] ) ? sanitize_key( wp_unslash( $_POST['quick_plan_draft'] ) ) : '';
        if ( '' !== $draft_key ) {
            $target = isset( $_POST['quick_plan_target'] ) ? sanitize_text_field( wp_unslash( $_POST['quick_plan_target'] ) ) : '';
            $this->save_quick_plan_draft_submission( $draft_key, $target, $redirect, $owner_user_id );
        }

        $text = isset( $_POST['itinerary_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['itinerary_text'] ) ) : '';
        $file_text = $this->get_uploaded_itinerary_text();
        if ( is_wp_error( $file_text ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', rawurlencode( $file_text->get_error_code() ), $redirect ) );
            exit;
        }

        if ( '' !== trim( $file_text ) ) {
            $text = '' !== trim( $text ) ? $text . "\n\n" . $file_text : $file_text;
        }

        if ( '' === trim( $text ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', 'empty', $redirect ) );
            exit;
        }

        $parsed = $this->parse_itinerary_text( $text );

        if ( $import_trip_id ) {
            $segment = 1 === count( $parsed['segments'] ?? [] ) ? ( $parsed['segments'][0] ?? [] ) : [];
            if ( empty( $segment ) || empty( $segment['date'] ) ) {
                wp_safe_redirect( add_query_arg( 'travel_app_error', 'quick_plan_invalid', $redirect ) );
                exit;
            }

            $draft_key = $this->store_quick_plan_draft( [
                'text'       => sanitize_text_field( wp_unslash( $text ) ),
                'segment'    => $segment,
                'matches'    => [],
                'trip_title' => $this->get_quick_plan_trip_title( $segment ),
                'parser'     => (string) ( $parsed['parser'] ?? 'fallback' ),
                'parser_error' => $parsed['parser_error'] ?? [],
                'target_trip_id' => $import_trip_id,
            ] );

            wp_safe_redirect( add_query_arg( 'quick_plan_draft', rawurlencode( $draft_key ), $redirect ) );
            exit;
        }

        if ( '' === trim( $file_text ) && 1 === count( $parsed['segments'] ?? [] ) ) {
            $segment = $parsed['segments'][0] ?? [];

            if ( '' !== $segment['date'] ) {
                $matches = $this->find_quick_plan_trip_matches( $segment, $text );
                if ( ! empty( $matches ) ) {
                    $draft_key = $this->store_quick_plan_draft( [
                        'text'       => sanitize_text_field( wp_unslash( $text ) ),
                        'segment'    => $segment,
                        'matches'    => $matches,
                        'trip_title' => $this->get_quick_plan_trip_title( $segment ),
                        'parser'     => (string) ( $parsed['parser'] ?? 'fallback' ),
                        'parser_error' => $parsed['parser_error'] ?? [],
                    ] );

                    wp_safe_redirect( add_query_arg( 'quick_plan_draft', rawurlencode( $draft_key ), $redirect ) );
                    exit;
                }

                if ( 'quick-plan' === (string) ( $parsed['parser'] ?? '' ) ) {
                    $trip_id = $this->save_trip( $parsed, $text, $owner_user_id );

                    if ( is_wp_error( $trip_id ) ) {
                        wp_safe_redirect( add_query_arg( 'travel_app_error', rawurlencode( $trip_id->get_error_code() ), $redirect ) );
                        exit;
                    }

                    wp_safe_redirect( add_query_arg( 'imported', rawurlencode( (string) $trip_id ), $redirect ) );
                    exit;
                }
            }
        }
        $trip_id = $this->save_trip( $parsed, $text, $owner_user_id );

        if ( is_wp_error( $trip_id ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', rawurlencode( $trip_id->get_error_code() ), $redirect ) );
            exit;
        }

        wp_safe_redirect( add_query_arg( 'imported', rawurlencode( (string) $trip_id ), $redirect ) );
        exit;
    }

    public function handle_update_user_settings(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to update Travel App settings.', 'travel-app' ), 403 );
        }

        check_admin_referer( 'travel_app_update_user_settings' );

        update_user_meta(
            get_current_user_id(),
            '_travel_app_show_share_credit',
            isset( $_POST['show_share_credit'] ) && '1' === $_POST['show_share_credit'] ? '1' : '0'
        );

        update_user_meta(
            get_current_user_id(),
            '_travel_app_upcoming_trip_order',
            isset( $_POST['upcoming_trip_order'] ) && 'asc' === $_POST['upcoming_trip_order'] ? 'asc' : 'desc'
        );

        $menu_format = isset( $_POST['menu_title_format'] ) ? sanitize_key( wp_unslash( $_POST['menu_title_format'] ) ) : 'title_dates';
        update_user_meta( get_current_user_id(), '_travel_app_menu_preferences', [
            'active' => isset( $_POST['menu_active_trips'] ),
            'last' => isset( $_POST['menu_last_trip'] ),
            'upcoming' => isset( $_POST['menu_upcoming_trips'] ),
            'format' => in_array( $menu_format, [ 'title', 'title_dates', 'dates_title' ], true ) ? $menu_format : 'title_dates',
        ] );

        update_user_meta(
            get_current_user_id(),
            '_travel_app_allow_delegated_trip_creation',
            isset( $_POST['allow_delegated_trip_creation'] ) ? '1' : '0'
        );
        update_user_meta(
            get_current_user_id(),
            '_travel_app_delegated_trip_creation_capability',
            $this->normalize_delegation_capability(
                isset( $_POST['delegated_trip_creation_capability'] ) ? sanitize_key( wp_unslash( $_POST['delegated_trip_creation_capability'] ) ) : 'edit_others_posts',
                'edit_others_posts'
            )
        );
        update_user_meta(
            get_current_user_id(),
            '_travel_app_global_trip_editor_capability',
            $this->normalize_delegation_capability(
                isset( $_POST['global_trip_editor_capability'] ) ? sanitize_key( wp_unslash( $_POST['global_trip_editor_capability'] ) ) : 'none',
                'none'
            )
        );

        $redirect = wp_get_referer();
        if ( ! $redirect ) {
            $redirect = home_url( '/' . $this->get_url_path() . '/settings/' );
        }

        wp_safe_redirect( add_query_arg( 'settings_updated', '1', $redirect ) );
        exit;
    }

    private function save_quick_plan_draft_submission( string $draft_key, string $target, string $redirect, int $owner_user_id ): void {
        $draft = $this->get_quick_plan_draft( $draft_key );
        if ( empty( $draft ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', 'quick_plan_invalid', $redirect ) );
            exit;
        }

        $segment = ItineraryItem::from_request();
        if ( empty( $segment ) || empty( $segment['date'] ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', 'quick_plan_invalid', $redirect ) );
            exit;
        }

        if ( 'existing' === $target ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called after travel_app_import nonce verification.
            $target = isset( $_POST['quick_plan_existing_trip'] ) ? (string) absint( $_POST['quick_plan_existing_trip'] ) : '';
            if ( '' === $target || '0' === $target ) {
                wp_safe_redirect( add_query_arg( 'travel_app_error', 'quick_plan_invalid', $redirect ) );
                exit;
            }
        }

        if ( 'new' === $target || '' === $target ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called after travel_app_import nonce verification.
            $trip_title = isset( $_POST['quick_plan_trip_title'] ) ? sanitize_text_field( wp_unslash( $_POST['quick_plan_trip_title'] ) ) : '';
            $trip_id = $this->save_trip( [
                'title'     => '' !== trim( $trip_title ) ? $trip_title : $this->get_quick_plan_trip_title( $segment ),
                'starts_at' => (string) $segment['date'],
                'ends_at'   => (string) ( $segment['end_date'] ?: $segment['date'] ),
                'segments'  => [ $segment ],
                'parser'    => sanitize_key( (string) ( $draft['parser'] ?? 'quick-plan' ) ),
            ], (string) ( $draft['text'] ?? '' ), $owner_user_id );
            $item_id = 0;
        } else {
            $trip_id = absint( $target );
            $item_id = $this->add_user_trip_segment( $trip_id, $segment );
        }

        if ( '' !== $draft_key ) {
            delete_transient( $this->get_quick_plan_transient_name( $draft_key ) );
        }

        if ( is_wp_error( $trip_id ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', rawurlencode( $trip_id->get_error_code() ), $redirect ) );
            exit;
        }

        if ( is_wp_error( $item_id ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', rawurlencode( $item_id->get_error_code() ), $redirect ) );
            exit;
        }

        $trip_url = home_url( '/' . $this->get_url_path() . '/trip/' . absint( $trip_id ) . '/' );
        if ( $item_id ) {
            $trip_url = add_query_arg( 'updated', rawurlencode( (string) $item_id ), $trip_url ) . '#segment-' . $item_id;
        } else {
            $trip_url = add_query_arg( 'imported', rawurlencode( (string) $trip_id ), $trip_url );
        }

        wp_safe_redirect( $trip_url );
        exit;
    }

    public function handle_delete(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to delete travel plans.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        check_admin_referer( 'travel_app_delete_' . $trip_id );

        $redirect = home_url( '/' . $this->get_url_path() . '/' );
        $deleted = $this->delete_user_trip( $trip_id );

        if ( is_wp_error( $deleted ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', rawurlencode( $deleted->get_error_code() ), $redirect ) );
            exit;
        }

        wp_safe_redirect( add_query_arg( 'deleted', rawurlencode( (string) $trip_id ), $redirect ) );
        exit;
    }

    public function maybe_render_shared_timeline(): void {
        $trip_id = $this->get_requested_shared_trip_id();
        $token = $this->get_query_arg_text( 'token' );

        if ( $trip_id <= 0 || '' === $token ) {
            return;
        }

        // Logged-in editors bypass the page cache. Visiting the shared page also
        // expires its anonymous copies, including all tokens and theme variants.
        if ( is_user_logged_in() && current_user_can( 'edit_travel_app_trip', $trip_id ) && '' !== $this->get_trip_share_mode_by_token( $trip_id, $token ) ) {
            $this->clear_trip_share_cache( $trip_id );
        }

        nocache_headers();

        if ( 'map' === $this->get_query_arg_text( 'view' ) ) {
            $mode = $this->get_trip_share_mode_by_token( $trip_id, $token );
            if ( '' === $mode ) {
                wp_die( esc_html__( 'This travel plan could not be found.', 'travel-app' ), '', [ 'response' => 404 ] );
            }
            $this->render_template( 'map.php', [
                'trip_id' => $trip_id,
                'share_token' => $token,
                'share_mode' => $mode,
                'is_shared_map' => true,
                'is_embedded_map' => '1' === $this->get_query_arg_text( 'embed' ),
            ] );
            exit;
        }

        $this->render_shared_trip( $trip_id, $token, $this->get_trip_share_mode_by_token( $trip_id, $token ) );
        exit;
    }

    private function render_shared_trip( int $trip_id, string $token, string $mode ): void {
        // Shared routes render before the theme hooks and have no app asset scope.
        wp_app_enqueue_script(
            'travel-app-shared-timeline-time',
            $this->get_asset_url( 'js/timeline-time.js' ),
            [],
            TRAVEL_APP_VERSION,
            true,
            'global'
        );

        $this->render_template(
            'trip.php',
            [
                'trip_id'             => $trip_id,
                'share_token'         => $token,
                'is_shared_timeline'  => true,
                'share_mode'          => $mode,
            ]
        );
    }

    public function maybe_render_shared_calendar(): void {
        $trip_id = $this->get_query_arg_absint( 'travel_app_calendar' );
        $token = $this->get_query_arg_text( 'travel_app_token' );

        if ( $trip_id <= 0 || '' === $token ) {
            return;
        }

        $mode = $this->get_trip_share_mode_by_token( $trip_id, $token );
        if ( '' === $mode ) {
            wp_die(
                esc_html__( 'This calendar could not be found.', 'travel-app' ),
                esc_html__( 'Calendar not found', 'travel-app' ),
                [ 'response' => 404 ]
            );
        }

        $trip = Trip::get( $trip_id );
        if ( ! $trip ) {
            wp_die(
                esc_html__( 'This travel plan could not be found.', 'travel-app' ),
                esc_html__( 'Travel plan not found', 'travel-app' ),
                [ 'response' => 404 ]
            );
        }

        $ics = $this->render_trip_ics( $trip_id, $mode );
        $filename = sanitize_title( $trip->title );
        if ( '' === $filename ) {
            $filename = 'travel-plan-' . $trip_id;
        }
        if ( 'public' === $mode ) {
            $filename .= '-public';
        }

        nocache_headers();
        header( 'Content-Type: text/calendar; charset=utf-8' );
        header( 'Content-Disposition: inline; filename="' . $filename . '.ics"' );
        header( 'Content-Length: ' . strlen( $ics ) );

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A complete iCalendar document; every field in it went through escape_ics_text().
        echo $ics;
        exit;
    }

    public function get_share_target_url(): string {
        return add_query_arg( 'travel_app_share_target', '1', home_url( '/' . $this->get_url_path() . '/' ) );
    }

    /**
     * Receives a Web Share Target POST from the installed PWA, stashes the
     * shared text in a short-lived transient and redirects to the import form
     * so the user can review it before importing with the usual nonce check.
     */
    public function maybe_handle_share_target(): void {
        if ( ! $this->has_query_arg( 'travel_app_share_target' ) ) {
            return;
        }

        $index_url = home_url( '/' . $this->get_url_path() . '/' );

        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_safe_redirect( wp_login_url( $index_url ) );
            exit;
        }

        $request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        if ( 'POST' !== strtoupper( $request_method ) ) {
            wp_safe_redirect( $index_url );
            exit;
        }

        // The share sheet cannot carry a nonce; nothing is saved here, the
        // text is only prefilled into the form the user still has to submit.
        $fields = [];
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Web Share Target has no nonce; this only creates a short-lived prefill.
        foreach ( [ 'title', 'text', 'url' ] as $field ) {
            // Share targets cannot include a nonce; no trip is saved until the user submits the import form.
            $fields[ $field ] = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] )
                ? sanitize_textarea_field( wp_unslash( $_POST[ $field ] ) ) : '';
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $unsupported_file = false;
        $contents = [];
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload metadata is validated by read_uploaded_text_file().
        foreach ( ShareTarget::normalize_files( isset( $_FILES['files'] ) && is_array( $_FILES['files'] ) ? $_FILES['files'] : null ) as $file ) {
            if ( ! ShareTarget::is_text_file( $file ) ) {
                $unsupported_file = true;
                continue;
            }
            $file_text = $this->read_uploaded_text_file( $file );
            if ( ! is_wp_error( $file_text ) ) {
                $contents[] = sanitize_textarea_field( $file_text );
            }
        }

        $text = ShareTarget::build_text( $fields, $contents );
        if ( '' === $text ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', $unsupported_file ? 'share_unsupported_file' : 'empty', $index_url ) );
            exit;
        }

        $key = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : wp_generate_password( 20, false, false );
        set_transient( $this->get_share_target_transient_name( $key ), $text, 15 * MINUTE_IN_SECONDS );

        wp_safe_redirect( add_query_arg( 'shared_draft', rawurlencode( $key ), $index_url ) );
        exit;
    }

    /**
     * Returns and forgets the text a share target request stored for the current user.
     */
    public function take_share_target_text( string $key ): string {
        $key = sanitize_key( $key );
        if ( '' === $key ) {
            return '';
        }

        $name = $this->get_share_target_transient_name( $key );
        $text = get_transient( $name );
        delete_transient( $name );

        return is_string( $text ) ? $text : '';
    }

    private function get_share_target_transient_name( string $key ): string {
        return 'travel_app_shared_' . get_current_user_id() . '_' . sanitize_key( $key );
    }

    public function maybe_render_user_calendar(): void {
        $user_id = $this->get_query_arg_absint( 'travel_app_trips_calendar' );
        $token = $this->get_query_arg_text( 'travel_app_token' );

        if ( $user_id <= 0 || '' === $token ) {
            return;
        }

        if ( ! $this->user_calendar_token_matches( $user_id, $token ) ) {
            wp_die(
                esc_html__( 'This calendar could not be found.', 'travel-app' ),
                esc_html__( 'Calendar not found', 'travel-app' ),
                [ 'response' => 404 ]
            );
        }

        $user = get_user_by( 'id', $user_id );
        $display_name = $user ? trim( (string) $user->display_name ) : '';
        $calendar_name = '' !== $display_name
            ? sprintf(
                /* translators: %s: user display name. */
                __( '%s Travel Plans', 'travel-app' ),
                $display_name
            )
            : __( 'Travel Plans', 'travel-app' );
        $ics = $this->render_user_trips_ics( $user_id, $calendar_name );

        nocache_headers();
        header( 'Content-Type: text/calendar; charset=utf-8' );
        header( 'Content-Disposition: inline; filename="travel-plans.ics"' );
        header( 'Content-Length: ' . strlen( $ics ) );

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A complete iCalendar document; every field in it went through escape_ics_text().
        echo $ics;
        exit;
    }

    public function handle_update_trip(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to edit travel plans.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        check_admin_referer( 'travel_app_update_trip_' . $trip_id );

        $redirect = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' );
        $title = isset( $_POST['trip_title'] ) ? sanitize_text_field( wp_unslash( $_POST['trip_title'] ) ) : '';
        $updated = $this->update_user_trip_title( $trip_id, $title );

        if ( ! is_wp_error( $updated ) && isset( $_POST['trip_show_now_next_present'] ) ) {
            $updated = $this->update_user_trip_now_next_visibility( $trip_id, isset( $_POST['trip_show_now_next'] ) );
        }

        if ( ! is_wp_error( $updated ) && isset( $_POST['trip_journal_enabled_present'] ) ) {
            $updated = $this->update_user_trip_journal_visibility( $trip_id, isset( $_POST['trip_journal_enabled'] ) );
        }

        if ( ! is_wp_error( $updated ) && isset( $_POST['trip_journal_publishing_defaults_present'] ) ) {
            $category_id = isset( $_POST['trip_journal_category_id'] ) ? absint( $_POST['trip_journal_category_id'] ) : 0;
            $tags = isset( $_POST['trip_journal_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['trip_journal_tags'] ) ) : '';
            $updated = $this->update_user_trip_journal_publishing_defaults( $trip_id, $category_id, $tags );
        }

        if ( ! is_wp_error( $updated ) && isset( $_POST['trip_editors_present'] ) ) {
            $editor_ids = isset( $_POST['trip_editor_ids'] ) && is_array( $_POST['trip_editor_ids'] )
                ? array_map( 'absint', wp_unslash( $_POST['trip_editor_ids'] ) )
                : [];
            $updated = $this->update_trip_editors( $trip_id, $editor_ids );
        }

        if ( is_wp_error( $updated ) ) {
            $redirect = add_query_arg( 'travel_app_error', rawurlencode( $updated->get_error_code() ), $redirect );
        } else {
            $redirect = add_query_arg( 'trip_updated', rawurlencode( (string) $trip_id ), $redirect );
        }

        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_open_journal_entry(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to edit travel journals.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        check_admin_referer( 'travel_app_open_journal_entry_' . $trip_id );

        $date = isset( $_POST['journal_date'] ) ? sanitize_text_field( wp_unslash( $_POST['journal_date'] ) ) : '';
        $redirect = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' );
        $journal_id = $this->get_or_create_journal_entry( $trip_id, $date );

        if ( is_wp_error( $journal_id ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', rawurlencode( $journal_id->get_error_code() ), $redirect ) );
            exit;
        }

        $edit_link = get_edit_post_link( (int) $journal_id, 'raw' );
        if ( ! $edit_link ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', 'journal_create_failed', $redirect ) );
            exit;
        }

        wp_safe_redirect( $edit_link );
        exit;
    }

    public function get_journal_entries_for_trip( int $trip_id ): array {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return [];
        }

        $entries = [];
        $journal_ids = get_posts( [
            'post_type'              => 'travel_app_journal',
            'post_status'            => [ 'draft', 'private', 'publish', 'future', 'pending' ],
            'author'                 => get_current_user_id(),
            'fields'                 => 'ids',
            'posts_per_page'         => -1,
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Journal entries are related to trips through post meta so they remain normal WordPress posts.
            'meta_key'               => '_travel_app_trip_id',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The matching meta value is required to load entries for a single trip.
            'meta_value'             => (string) $trip_id,
        ] );

        if ( ! empty( $journal_ids ) && function_exists( 'update_meta_cache' ) ) {
            update_meta_cache( 'post', array_map( 'intval', $journal_ids ) );
        }

        foreach ( $journal_ids as $journal_id ) {
            $date = (string) get_post_meta( (int) $journal_id, '_travel_app_date', true );
            if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
                continue;
            }

            $post_id = absint( get_post_meta( (int) $journal_id, '_travel_app_published_post_id', true ) );

            $entries[ $date ] = [
                'id'      => (int) $journal_id,
                'post_id' => $post_id,
            ];
        }

        return $entries;
    }

    public function handle_prepare_journal_post(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to prepare travel journal posts.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        $journal_id = isset( $_POST['journal_id'] ) ? absint( $_POST['journal_id'] ) : 0;
        check_admin_referer( 'travel_app_prepare_journal_post_' . $trip_id . '_' . $journal_id );

        $redirect = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' );
        $post_id = $this->prepare_journal_post_draft( $trip_id, $journal_id );

        if ( is_wp_error( $post_id ) ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', rawurlencode( $post_id->get_error_code() ), $redirect ) );
            exit;
        }

        $edit_link = get_edit_post_link( (int) $post_id, 'raw' );
        if ( ! $edit_link ) {
            wp_safe_redirect( add_query_arg( 'travel_app_error', 'journal_post_failed', $redirect ) );
            exit;
        }

        wp_safe_redirect( $edit_link );
        exit;
    }

    public function handle_download_trip_html(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to download travel plans.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_GET['trip_id'] ) ? absint( $_GET['trip_id'] ) : 0;
        check_admin_referer( 'travel_app_download_trip_html_' . $trip_id );

        $trip = Trip::get( $trip_id );
        if ( ! $trip || ! current_user_can( 'read_travel_app_trip', $trip_id ) ) {
            wp_die(
                esc_html__( 'This travel plan could not be found.', 'travel-app' ),
                esc_html__( 'Travel plan not found', 'travel-app' ),
                [ 'response' => 404 ]
            );
        }

        $mode = isset( $_GET['share_mode'] ) ? sanitize_key( wp_unslash( $_GET['share_mode'] ) ) : 'fellow';
        $mode = $this->normalize_share_mode( $mode );
        $html = $this->render_static_trip_html( $trip_id, $mode );
        $filename = sanitize_title( $trip->title );
        if ( '' === $filename ) {
            $filename = 'travel-plan-' . $trip_id;
        }
        if ( 'public' === $mode ) {
            $filename .= '-public';
        }

        nocache_headers();
        header( 'Content-Type: text/html; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '.html"' );
        header( 'Content-Length: ' . strlen( $html ) );

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A complete HTML document rendered by the trip template, which escapes at each point of output.
        echo $html;
        exit;
    }

    public function handle_generate_share_link(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_send_json_error( [ 'message' => __( 'You must be logged in to share travel plans.', 'travel-app' ) ], 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        $mode = isset( $_POST['share_mode'] ) ? sanitize_key( wp_unslash( $_POST['share_mode'] ) ) : 'fellow';
        check_ajax_referer( 'travel_app_share_link_' . $trip_id, 'nonce' );

        if ( '' === $this->create_trip_share_token( $trip_id, $mode ) ) {
            wp_send_json_error( [ 'message' => __( 'This travel plan cannot be shared.', 'travel-app' ) ], 404 );
        }

        wp_send_json_success( [
            'mode'         => $this->normalize_share_mode( $mode ),
            'url'          => $this->get_trip_share_url( $trip_id, $mode ),
            'calendar_url' => $this->get_trip_calendar_url( $trip_id, $mode ),
            'message'      => __( 'Read-only timeline share link generated.', 'travel-app' ),
        ] );
    }

    public function handle_remove_share_link(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_send_json_error( [ 'message' => __( 'You must be logged in to update travel plan sharing.', 'travel-app' ) ], 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        $mode = isset( $_POST['share_mode'] ) ? sanitize_key( wp_unslash( $_POST['share_mode'] ) ) : 'fellow';
        check_ajax_referer( 'travel_app_share_link_' . $trip_id, 'nonce' );

        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            wp_send_json_error( [ 'message' => __( 'This travel plan cannot be updated.', 'travel-app' ) ], 404 );
        }

        delete_term_meta( $trip_id, $this->get_trip_share_token_meta_key( $mode ) );

        wp_send_json_success( [
            'mode'         => $this->normalize_share_mode( $mode ),
            'url'          => '',
            'calendar_url' => '',
            'message'      => __( 'Read-only timeline share link removed.', 'travel-app' ),
        ] );
    }

    /**
     * Stores map lookup results on the matching itinerary endpoints, so the next
     * visit - on any device - can draw the map without geocoding again.
     */
    public function handle_cache_geocode(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_send_json_error( [ 'message' => __( 'You must be logged in to store map coordinates.', 'travel-app' ) ], 403 );
        }

        check_ajax_referer( 'travel_app_geocode', 'nonce' );

        $raw_payload = isset( $_POST['locations'] ) ? sanitize_textarea_field( wp_unslash( $_POST['locations'] ) ) : '';
        $payload = $this->sanitize_geocode_payload_json( $raw_payload );
        if ( ! is_array( $payload ) ) {
            wp_send_json_error( [ 'message' => __( 'No coordinates were submitted.', 'travel-app' ) ], 400 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            wp_send_json_error( [ 'message' => __( 'You cannot edit this trip.', 'travel-app' ) ], 403 );
        }

        foreach ( ItineraryItem::get_for_trip( $trip_id, null, false ) as $item ) {
            GeocodeCache::remember_item( $item, $payload );
        }
        $this->clear_trip_share_cache( $trip_id );

        wp_send_json_success();
    }

    private function sanitize_geocode_payload_json( string $raw_payload ): ?array {
        if ( '' === $raw_payload || strlen( $raw_payload ) > 200000 ) {
            return null;
        }

        $payload = json_decode( $raw_payload, true );
        if ( ! is_array( $payload ) ) {
            return null;
        }

        $clean = [];
        foreach ( $payload as $location => $candidates ) {
            $location = sanitize_text_field( (string) $location );
            if ( '' === $location || ! is_array( $candidates ) ) {
                continue;
            }

            $clean[ $location ] = GeocodeCache::sanitize_candidates( $candidates );
        }

        return $clean;
    }

    private function clear_trip_share_cache( int $trip_id ): void {
        if ( $trip_id <= 0 || ! function_exists( 'get_supercache_dir' ) || ! function_exists( 'prune_super_cache' ) ) {
            return;
        }

        // Query-string pages are stored together under the trip's share path.
        // Purge this directory rather than flushing the site's entire cache.
        $path = '/' . $this->get_url_path() . '/share/' . $trip_id . '/';
        if ( function_exists( 'wpsc_normalize_uri_case' ) ) {
            $path = wpsc_normalize_uri_case( $path );
        }
        prune_super_cache( untrailingslashit( get_supercache_dir() ) . $path, true );
    }

    public function handle_clear_share_cache(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_send_json_error( [ 'message' => __( 'You must be logged in to refresh shared travel plans.', 'travel-app' ) ], 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        check_ajax_referer( 'travel_app_share_link_' . $trip_id, 'nonce' );

        if ( ! current_user_can( 'read_travel_app_trip', $trip_id ) ) {
            wp_send_json_error( [ 'message' => __( 'This travel plan cannot be refreshed.', 'travel-app' ) ], 404 );
        }

        $this->clear_trip_share_cache( $trip_id );

        wp_send_json_success( [
            'urls'    => [
                'fellow' => $this->get_trip_share_url( $trip_id, 'fellow' ),
                'public' => $this->get_trip_share_url( $trip_id, 'public' ),
            ],
            'calendar_urls' => [
                'fellow' => $this->get_trip_calendar_url( $trip_id, 'fellow' ),
                'public' => $this->get_trip_calendar_url( $trip_id, 'public' ),
            ],
            'message' => __( 'Read-only timeline cache refreshed.', 'travel-app' ),
        ] );
    }

    public function handle_update_segment(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to edit itinerary items.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        $index = isset( $_POST['segment_index'] ) ? absint( $_POST['segment_index'] ) : 0;
        check_admin_referer( 'travel_app_update_segment_' . $trip_id . '_' . $index );

        $redirect = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' ) . '#segment-' . $index;
        $segment = ItineraryItem::from_request();

        $updated = $this->update_user_trip_segment( $trip_id, $index, $segment );
        if ( is_wp_error( $updated ) ) {
            $redirect = add_query_arg( 'travel_app_error', rawurlencode( $updated->get_error_code() ), $redirect );
        } else {
            $redirect = add_query_arg(
                'updated',
                rawurlencode( (string) $index ),
                home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' )
            ) . '#segment-' . $index;
        }

        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_add_segment(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to add itinerary items.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        check_admin_referer( 'travel_app_add_segment_' . $trip_id );

        $segment = ItineraryItem::from_request();
        $added_item_id = $this->add_user_trip_segment( $trip_id, $segment );
        $redirect = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' );

        if ( is_wp_error( $added_item_id ) ) {
            $redirect = add_query_arg( 'travel_app_error', rawurlencode( $added_item_id->get_error_code() ), $redirect );
        } else {
            $redirect = add_query_arg( 'updated', rawurlencode( (string) $added_item_id ), $redirect . '#segment-' . $added_item_id );
        }

        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_delete_segment(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to delete itinerary items.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        $index = isset( $_POST['segment_index'] ) ? absint( $_POST['segment_index'] ) : 0;
        check_admin_referer( 'travel_app_delete_segment_' . $trip_id . '_' . $index );

        $deleted = $this->delete_user_trip_segment( $trip_id, $index );
        $redirect = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' );

        if ( is_wp_error( $deleted ) ) {
            $redirect = add_query_arg( 'travel_app_error', rawurlencode( $deleted->get_error_code() ), $redirect );
        } else {
            $redirect = add_query_arg( 'item_deleted', rawurlencode( (string) $index ), $redirect );
        }

        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_upload_item_attachment(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to upload itinerary item attachments.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        $index = isset( $_POST['segment_index'] ) ? absint( $_POST['segment_index'] ) : 0;
        check_admin_referer( 'travel_app_upload_item_attachment_' . $trip_id . '_' . $index );

        $redirect = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' ) . '#segment-' . $index;
        $uploaded = $this->upload_user_trip_item_attachments( $trip_id, $index );

        if ( is_wp_error( $uploaded ) ) {
            $redirect = add_query_arg( 'travel_app_error', rawurlencode( $uploaded->get_error_code() ), $redirect );
        } else {
            $redirect = add_query_arg( 'attachment_uploaded', rawurlencode( (string) $uploaded ), $redirect );
        }

        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_delete_item_attachment(): void {
        if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to delete itinerary item attachments.', 'travel-app' ), 403 );
        }

        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        $index = isset( $_POST['segment_index'] ) ? absint( $_POST['segment_index'] ) : 0;
        $attachment_id = isset( $_POST['attachment_id'] ) ? absint( $_POST['attachment_id'] ) : 0;
        check_admin_referer( 'travel_app_delete_item_attachment_' . $trip_id . '_' . $index . '_' . $attachment_id );

        $redirect = home_url( '/' . $this->get_url_path() . '/trip/' . $trip_id . '/' ) . '#segment-' . $index;
        $deleted = $this->delete_user_trip_item_attachment( $trip_id, $index, $attachment_id );

        if ( is_wp_error( $deleted ) ) {
            $redirect = add_query_arg( 'travel_app_error', rawurlencode( $deleted->get_error_code() ), $redirect );
        } else {
            $redirect = add_query_arg( 'attachment_deleted', rawurlencode( (string) $attachment_id ), $redirect );
        }

        wp_safe_redirect( $redirect );
        exit;
    }

    private function delete_user_trip( int $trip_id ) {
        $term = Trip::get( $trip_id );

        if ( ! $term || ! current_user_can( 'delete_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'delete_forbidden', __( 'This travel plan cannot be deleted.', 'travel-app' ) );
        }

        foreach ( ItineraryItem::get_for_trip( $trip_id ) as $item ) {
            wp_trash_post( $item->id );
        }

        foreach ( $this->get_journal_entry_ids_for_trip( $trip_id ) as $journal_id ) {
            wp_trash_post( $journal_id );
        }

        $deleted = wp_delete_term( $trip_id, 'travel_app_trip' );
        if ( ! $deleted || is_wp_error( $deleted ) ) {
            return new \WP_Error( 'delete_failed', __( 'The travel plan could not be deleted.', 'travel-app' ) );
        }

        return true;
    }

    private function get_journal_entry_ids_for_trip( int $trip_id ): array {
        return array_map( 'intval', get_posts( [
            'post_type'      => 'travel_app_journal',
            'post_status'    => 'any',
            'fields'         => 'ids',
            'posts_per_page' => -1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Journal entries are related to trips through post meta so they remain normal WordPress posts.
            'meta_key'       => '_travel_app_trip_id',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The matching meta value is required to load entries for a single trip.
            'meta_value'     => (string) $trip_id,
        ] ) );
    }

    private function update_user_trip_now_next_visibility( int $trip_id, bool $show_now_next ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        update_term_meta( $trip_id, '_travel_app_show_now_next', $show_now_next ? '1' : '0' );
        return true;
    }

    private function update_user_trip_journal_visibility( int $trip_id, bool $journal_enabled ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        update_term_meta( $trip_id, '_travel_app_journal_enabled', $journal_enabled ? '1' : '0' );
        return true;
    }

    private function update_user_trip_journal_publishing_defaults( int $trip_id, int $category_id, string $tags ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        if ( $category_id > 0 && ! term_exists( $category_id, 'category' ) ) {
            $category_id = 0;
        }

        update_term_meta( $trip_id, '_travel_app_journal_category_id', $category_id );
        update_term_meta( $trip_id, '_travel_app_journal_tags', $this->normalize_journal_tag_list( $tags ) );

        return true;
    }

    private function prepare_journal_post_draft( int $trip_id, int $journal_id ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        $journal = get_post( $journal_id );
        if ( ! $journal || 'travel_app_journal' !== $journal->post_type || (int) $journal->post_author !== get_current_user_id() ) {
            return new \WP_Error( 'journal_not_found', __( 'This journal entry could not be found.', 'travel-app' ) );
        }

        if ( $trip_id !== absint( get_post_meta( $journal_id, '_travel_app_trip_id', true ) ) ) {
            return new \WP_Error( 'journal_not_found', __( 'This journal entry could not be found.', 'travel-app' ) );
        }

        if ( ! current_user_can( 'edit_posts' ) ) {
            return new \WP_Error( 'journal_post_failed', __( 'The journal post draft could not be prepared.', 'travel-app' ) );
        }

        $post_id = absint( get_post_meta( $journal_id, '_travel_app_published_post_id', true ) );
        $existing_post = $post_id > 0 ? get_post( $post_id ) : null;
        if ( ! $existing_post || 'post' !== $existing_post->post_type || (int) $existing_post->post_author !== get_current_user_id() ) {
            $post_id = 0;
        } elseif ( ! current_user_can( 'edit_post', $post_id ) ) {
            return new \WP_Error( 'journal_post_failed', __( 'The journal post draft could not be prepared.', 'travel-app' ) );
        } elseif ( 'trash' === $existing_post->post_status ) {
            $untrashed_post = wp_untrash_post( $post_id );
            if ( ! $untrashed_post ) {
                return new \WP_Error( 'journal_post_failed', __( 'The journal post draft could not be prepared.', 'travel-app' ) );
            }
        }

        $post_data = [
            'post_type'    => 'post',
            'post_author'  => get_current_user_id(),
            'post_title'   => $journal->post_title,
            'post_content' => $journal->post_content,
        ];

        if ( $post_id > 0 ) {
            $post_data['ID'] = $post_id;
            $updated_post_id = wp_update_post( $post_data, true );
        } else {
            $post_data['post_status'] = 'draft';
            $updated_post_id = wp_insert_post( $post_data, true );
        }

        if ( is_wp_error( $updated_post_id ) || ! $updated_post_id ) {
            return new \WP_Error( 'journal_post_failed', __( 'The journal post draft could not be prepared.', 'travel-app' ) );
        }

        $post_id = (int) $updated_post_id;
        $date = (string) get_post_meta( $journal_id, '_travel_app_date', true );
        $category_id = absint( get_term_meta( $trip_id, '_travel_app_journal_category_id', true ) );
        if ( $category_id > 0 && term_exists( $category_id, 'category' ) ) {
            wp_set_post_categories( $post_id, [ $category_id ], true );
        }

        $tags = (string) get_term_meta( $trip_id, '_travel_app_journal_tags', true );
        if ( '' !== $tags ) {
            wp_set_post_tags( $post_id, $tags, true );
        }

        update_post_meta( $journal_id, '_travel_app_published_post_id', $post_id );
        update_post_meta( $post_id, '_travel_app_source_journal_id', $journal_id );
        update_post_meta( $post_id, '_travel_app_trip_id', $trip_id );
        update_post_meta( $post_id, '_travel_app_date', $date );

        return $post_id;
    }

    private function get_or_create_journal_entry( int $trip_id, string $date ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        if ( '1' !== (string) get_term_meta( $trip_id, '_travel_app_journal_enabled', true ) ) {
            return new \WP_Error( 'journal_disabled', __( 'Travel journaling is disabled for this travel plan.', 'travel-app' ) );
        }

        if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return new \WP_Error( 'journal_invalid_date', __( 'Choose a valid day for the journal entry.', 'travel-app' ) );
        }

        $existing = get_posts( [
            'post_type'      => 'travel_app_journal',
            'post_status'    => [ 'draft', 'private', 'publish', 'future', 'pending' ],
            'author'         => get_current_user_id(),
            'fields'         => 'ids',
            'posts_per_page' => 1,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Journal entries are related to trips through post meta and date through post meta.
            'meta_query'     => [
                [
                    'key'   => '_travel_app_trip_id',
                    'value' => (string) $trip_id,
                ],
                [
                    'key'   => '_travel_app_date',
                    'value' => $date,
                ],
            ],
        ] );

        if ( ! empty( $existing ) ) {
            return (int) $existing[0];
        }

        $trip = Trip::get( $trip_id );
        if ( ! $trip ) {
            return new \WP_Error( 'trip_not_found', __( 'This travel plan could not be found.', 'travel-app' ) );
        }

        $journal_id = wp_insert_post( [
            'post_type'    => 'travel_app_journal',
            'post_status'  => 'draft',
            'post_author'  => get_current_user_id(),
            'post_title'   => sprintf(
                /* translators: 1: trip title, 2: journal date. */
                __( '%1$s Journal: %2$s', 'travel-app' ),
                $trip->title,
                $this->format_date_label( $date )
            ),
            'post_content' => $this->build_journal_entry_content( $trip_id, $date ),
        ], true );

        if ( is_wp_error( $journal_id ) ) {
            return new \WP_Error( 'journal_create_failed', __( 'The journal entry could not be created.', 'travel-app' ) );
        }

        update_post_meta( (int) $journal_id, '_travel_app_trip_id', $trip_id );
        update_post_meta( (int) $journal_id, '_travel_app_date', $date );

        return (int) $journal_id;
    }

    private function build_journal_entry_content( int $trip_id, string $date ): string {
        $segments = array_map( static function( ItineraryItem $item ): array {
            return $item->to_array();
        }, ItineraryItem::get_for_trip( $trip_id ) );
        $timeline_segments = LodgingCoverage::timeline_segments( $segments );
        $blocks = [];

        foreach ( $timeline_segments as $segment ) {
            if ( $date !== (string) ( $segment['date'] ?? '' ) ) {
                continue;
            }

            $title = trim( implode( ' ', array_filter( [
                (string) ( $segment['time'] ?? '' ),
                (string) ( $segment['title'] ?? '' ),
            ] ) ) );

            if ( '' === $title ) {
                $title = __( 'Untitled item', 'travel-app' );
            }

            $blocks[] = '<!-- wp:heading {"level":2} -->' . "\n"
                . '<h2>' . esc_html( $title ) . '</h2>' . "\n"
                . '<!-- /wp:heading -->';
        }

        if ( empty( $blocks ) ) {
            $blocks[] = '<!-- wp:paragraph -->' . "\n"
                . '<p>' . esc_html__( 'Journal notes for this day.', 'travel-app' ) . '</p>' . "\n"
                . '<!-- /wp:paragraph -->';
        }

        return implode( "\n\n", $blocks );
    }

    private function normalize_journal_tag_list( string $tags ): string {
        $tag_names = array_filter(
            array_map(
                static function( string $tag ): string {
                    return sanitize_text_field( trim( $tag ) );
                },
                explode( ',', $tags )
            ),
            static function( string $tag ): bool {
                return '' !== $tag;
            }
        );

        return implode( ', ', array_unique( $tag_names ) );
    }

    private function update_user_trip_title( int $trip_id, string $title ) {
        if ( '' === trim( $title ) ) {
            return new \WP_Error( 'empty_title', __( 'Travel plan title cannot be empty.', 'travel-app' ) );
        }

        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        $updated = wp_update_term( $trip_id, 'travel_app_trip', [
            'name' => $title,
        ] );

        if ( is_wp_error( $updated ) ) {
            return $updated;
        }

        return true;
    }

    private function update_user_trip_segment( int $trip_id, int $index, array $segment ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        $item = ItineraryItem::get_user_item( $trip_id, $index );
        if ( ! $item ) {
            return new \WP_Error( 'segment_not_found', __( 'This itinerary item could not be found.', 'travel-app' ) );
        }

        $segment = ItineraryItem::normalize( $segment );
        $updated = wp_update_post( [
            'ID'           => $item->id,
            'post_title'   => $segment['title'] ?: __( 'Untitled item', 'travel-app' ),
            'post_content' => $segment['details'],
        ], true );

        if ( is_wp_error( $updated ) ) {
            return $updated;
        }

        $this->update_item_meta( $item->id, $segment );
        $this->update_trip_bounds_from_items( $trip_id );
        return true;
    }

    private function add_user_trip_segment( int $trip_id, array $segment ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        $item_id = $this->create_trip_item( $trip_id, $segment );
        if ( is_wp_error( $item_id ) ) {
            return $item_id;
        }

        $this->update_trip_bounds_from_items( $trip_id );
        return $item_id;
    }

    private function delete_user_trip_segment( int $trip_id, int $index ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        $item = ItineraryItem::get_user_item( $trip_id, $index );
        if ( ! $item ) {
            return new \WP_Error( 'segment_not_found', __( 'This itinerary item could not be found.', 'travel-app' ) );
        }

        $deleted = wp_trash_post( $item->id );
        if ( ! $deleted ) {
            return new \WP_Error( 'segment_delete_failed', __( 'This itinerary item could not be deleted.', 'travel-app' ) );
        }

        $this->update_trip_bounds_from_items( $trip_id );
        return true;
    }

    private function upload_user_trip_item_attachments( int $trip_id, int $index ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        $item = ItineraryItem::get_user_item( $trip_id, $index );
        if ( ! $item ) {
            return new \WP_Error( 'segment_not_found', __( 'This itinerary item could not be found.', 'travel-app' ) );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called after travel_app_upload_item_attachment nonce verification.
        if ( empty( $_FILES['item_attachment'] ) || ! is_array( $_FILES['item_attachment'] ) ) {
            return new \WP_Error( 'attachment_missing', __( 'Choose a file to upload.', 'travel-app' ) );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- File array is validated by WordPress media handling below.
        $files = $this->normalize_uploaded_files( $_FILES['item_attachment'] );
        if ( empty( $files ) ) {
            return new \WP_Error( 'attachment_missing', __( 'Choose a file to upload.', 'travel-app' ) );
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $uploaded = 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserved so media_handle_sideload() receives the original upload structure.
        $original_file = $_FILES['item_attachment'];

        foreach ( $files as $file ) {
            $error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
            if ( UPLOAD_ERR_NO_FILE === $error ) {
                continue;
            }

            if ( UPLOAD_ERR_OK !== $error ) {
                $_FILES['item_attachment'] = $original_file;
                return new \WP_Error( 'attachment_upload_failed', __( 'The attachment could not be uploaded.', 'travel-app' ) );
            }

            $size = isset( $file['size'] ) ? (int) $file['size'] : 0;
            if ( $size > 15 * 1024 * 1024 ) {
                $_FILES['item_attachment'] = $original_file;
                return new \WP_Error( 'attachment_too_large', __( 'Attachments must be 15 MB or smaller.', 'travel-app' ) );
            }

            $_FILES['item_attachment'] = $file;
            $attachment_id = media_handle_upload( 'item_attachment', $item->id );

            if ( is_wp_error( $attachment_id ) ) {
                $_FILES['item_attachment'] = $original_file;
                return $attachment_id;
            }

            wp_update_post( [
                'ID'          => (int) $attachment_id,
                'post_author' => get_current_user_id(),
            ] );
            $uploaded++;
        }

        $_FILES['item_attachment'] = $original_file;

        if ( 0 === $uploaded ) {
            return new \WP_Error( 'attachment_missing', __( 'Choose a file to upload.', 'travel-app' ) );
        }

        return $uploaded;
    }

    private function delete_user_trip_item_attachment( int $trip_id, int $index, int $attachment_id ) {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return new \WP_Error( 'edit_forbidden', __( 'This travel plan cannot be edited.', 'travel-app' ) );
        }

        $attachment = ItineraryItem::get_user_attachment( $trip_id, $index, $attachment_id );
        if ( ! $attachment ) {
            return new \WP_Error( 'attachment_not_found', __( 'This attachment could not be found.', 'travel-app' ) );
        }

        $deleted = wp_delete_attachment( $attachment->ID );
        if ( ! $deleted ) {
            return new \WP_Error( 'attachment_delete_failed', __( 'This attachment could not be deleted.', 'travel-app' ) );
        }

        return true;
    }

    private function normalize_uploaded_files( array $file ): array {
        if ( ! isset( $file['name'] ) || ! is_array( $file['name'] ) ) {
            return [ $file ];
        }

        $files = [];
        foreach ( array_keys( $file['name'] ) as $index ) {
            $files[] = [
                'name'     => $file['name'][ $index ] ?? '',
                'type'     => $file['type'][ $index ] ?? '',
                'tmp_name' => $file['tmp_name'][ $index ] ?? '',
                'error'    => $file['error'][ $index ] ?? UPLOAD_ERR_NO_FILE,
                'size'     => $file['size'][ $index ] ?? 0,
            ];
        }

        return $files;
    }

    private function update_trip_bounds_from_items( int $trip_id ): void {
        $dates = [];
        foreach ( ItineraryItem::get_for_trip( $trip_id, null, false ) as $item ) {
            if ( '' !== $item->date ) {
                $dates[] = $item->date;
            }
            if ( '' !== $item->end_date ) {
                $dates[] = $item->end_date;
            }
        }

        sort( $dates );
        update_term_meta( $trip_id, '_travel_app_starts_at', $dates[0] ?? '' );
        update_term_meta( $trip_id, '_travel_app_ends_at', $dates ? end( $dates ) : '' );
    }

    private function get_uploaded_itinerary_text() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called after travel_app_import nonce verification.
        if ( empty( $_FILES['itinerary_file'] ) || ! is_array( $_FILES['itinerary_file'] ) ) {
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- File contents are type-checked and sanitized by read_uploaded_text_file().
        return $this->read_uploaded_text_file( $_FILES['itinerary_file'] );
    }

    /**
     * Reads one entry of $_FILES as text.
     *
     * @return string|\WP_Error Empty string when no file was sent.
     */
    private function read_uploaded_text_file( array $file ) {
        $error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

        if ( UPLOAD_ERR_NO_FILE === $error ) {
            return '';
        }

        if ( UPLOAD_ERR_OK !== $error ) {
            return new \WP_Error( 'upload_failed', __( 'The itinerary file could not be uploaded.', 'travel-app' ) );
        }

        $tmp_name = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
        if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
            return new \WP_Error( 'upload_invalid', __( 'The itinerary file upload was invalid.', 'travel-app' ) );
        }

        $size = isset( $file['size'] ) && is_numeric( $file['size'] ) ? (int) $file['size'] : 0;
        $actual_size = filesize( $tmp_name );
        if ( $size > 2 * 1024 * 1024 || false === $actual_size || $actual_size > 2 * 1024 * 1024 ) {
            return new \WP_Error( 'upload_too_large', __( 'The itinerary file is too large.', 'travel-app' ) );
        }

        $name = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';
        $extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
        if ( ! in_array( $extension, [ 'ics', 'txt', 'ical', 'ifb', 'icalendar' ], true ) ) {
            return new \WP_Error( 'upload_invalid', __( 'The itinerary file upload was invalid.', 'travel-app' ) );
        }

        $contents = file_get_contents( $tmp_name );
        if ( false === $contents ) {
            return new \WP_Error( 'upload_read_failed', __( 'The itinerary file could not be read.', 'travel-app' ) );
        }

        return sanitize_textarea_field( $contents );
    }

    public function get_trip_share_url( int $trip_id, string $mode = 'fellow' ): string {
        $token = $this->get_trip_share_token( $trip_id, $mode );
        if ( '' === $token ) {
            return '';
        }

        return add_query_arg(
            [
                'token' => $token,
                'v'     => self::SHARE_PAGE_VERSION,
                'wp_app_theme' => $this->app->get_selected_theme(),
            ],
            home_url( '/' . $this->get_url_path() . '/share/' . $trip_id . '/' )
        );
    }

    public function get_trip_calendar_url( int $trip_id, string $mode = 'fellow' ): string {
        $token = $this->get_trip_share_token( $trip_id, $mode );
        if ( '' === $token ) {
            return '';
        }

        return add_query_arg(
            [
                'travel_app_calendar' => $trip_id,
                'travel_app_token'    => $token,
            ],
            home_url( '/' )
        );
    }

    public function get_user_calendar_url( int $user_id = 0, bool $create = false ): string {
        $user_id = $user_id > 0 ? $user_id : get_current_user_id();
        if ( $user_id <= 0 || get_current_user_id() !== $user_id ) {
            return '';
        }

        $token = $this->get_user_calendar_token( $user_id );
        if ( '' === $token && $create ) {
            $token = $this->create_user_calendar_token( $user_id );
        }
        if ( '' === $token ) {
            return '';
        }

        return add_query_arg(
            [
                'travel_app_trips_calendar' => $user_id,
                'travel_app_token'          => $token,
            ],
            home_url( '/' )
        );
    }

    public function get_trip_share_mode_by_token( int $trip_id, string $token ): string {
        if ( ! Trip::get( $trip_id ) || '' === $token ) {
            return '';
        }

        foreach ( [ 'fellow', 'public' ] as $mode ) {
            $stored_token = (string) get_term_meta( $trip_id, $this->get_trip_share_token_meta_key( $mode ), true );
            if ( '' !== $stored_token && hash_equals( $stored_token, $token ) ) {
                return $mode;
            }
        }

        return '';
    }

    public function get_trip_html_download_url( int $trip_id, string $mode = 'fellow' ): string {
        if ( $trip_id <= 0 ) {
            return '';
        }

        $mode = $this->normalize_share_mode( $mode );

        return wp_nonce_url(
            admin_url( 'admin-post.php?action=travel_app_download_trip_html&trip_id=' . $trip_id . '&share_mode=' . $mode ),
            'travel_app_download_trip_html_' . $trip_id
        );
    }

    private function render_static_trip_html( int $trip_id, string $mode = 'fellow' ): string {
        $inline_style = function( string $tag, string $handle, string $url, string $media ): string {
            return $this->inline_download_asset( $tag, $url, false, $handle, $media );
        };
        $inline_script = function( string $tag, string $handle, string $url ): string {
            return $this->inline_download_asset( $tag, $url, true, $handle );
        };
        add_filter( 'style_loader_tag', $inline_style, 10, 4 );
        add_filter( 'script_loader_tag', $inline_script, 10, 3 );
        ob_start();
        try {
            // Use the shared view without creating or enabling a share token.
            $this->render_shared_trip( $trip_id, '', $this->normalize_share_mode( $mode ) );
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            remove_filter( 'style_loader_tag', $inline_style, 10 );
            remove_filter( 'script_loader_tag', $inline_script, 10 );
        }
    }

    private function inline_download_asset( string $tag, string $url, bool $script, string $handle, string $media = 'all' ): string {
        $path = (string) wp_parse_url( $url, PHP_URL_PATH );
        $base = (string) wp_parse_url( TRAVEL_APP_PLUGIN_URL, PHP_URL_PATH );
        if ( 0 !== strpos( $path, $base ) ) {
            return $tag;
        }
        $root = realpath( TRAVEL_APP_PLUGIN_DIR );
        $file = realpath( TRAVEL_APP_PLUGIN_DIR . substr( $path, strlen( $base ) ) );
        if ( false === $root || false === $file || 0 !== strpos( $file, $root . DIRECTORY_SEPARATOR ) || ! is_readable( $file ) ) {
            return $tag;
        }
        $contents = file_get_contents( $file );
        if ( false === $contents ) {
            return $tag;
        }
        if ( $script ) {
            return wp_get_inline_script_tag( $contents, [ 'id' => $handle . '-js' ] );
        }
        return '<style id="' . esc_attr( $handle . '-css' ) . '" media="' . esc_attr( $media ) . '">' . $contents . '</style>';
    }

    private function render_trip_ics( int $trip_id, string $mode = 'fellow' ): string {
        $trip = Trip::get( $trip_id );
        if ( ! $trip ) {
            return '';
        }

        $mode = $this->normalize_share_mode( $mode );
        $segments_user_id = Trip::get_owner_id( $trip_id );
        $trip_data = $trip->with_segments_user_id( $segments_user_id )->to_array( true, false, false );
        $calendar_name = (string) ( $trip_data['title'] ?? __( 'Travel Plan', 'travel-app' ) );

        return $this->render_trips_ics( [ $trip_data ], $calendar_name, $mode, false );
    }

    private function render_user_trips_ics( int $user_id, string $calendar_name ): string {
        $trip_objects = Trip::for_user( $user_id );
        $trip_ids = [];
        $tt_id_to_trip_id = [];
        foreach ( $trip_objects as $trip ) {
            $trip_ids[] = $trip->id;
            $tt_id = $trip->term_taxonomy_id();
            if ( $tt_id > 0 ) {
                $tt_id_to_trip_id[ $tt_id ] = $trip->id;
            }
        }
        $items_by_trip = ItineraryItem::get_for_trips( $trip_ids, false, false, $tt_id_to_trip_id );

        $trips = [];
        foreach ( $trip_objects as $trip ) {
            $segments = array_map( static function( ItineraryItem $item ): array {
                return $item->to_array();
            }, $items_by_trip[ $trip->id ] ?? [] );
            $trips[] = [
                'id'       => $trip->id,
                'title'    => $trip->title,
                'segments' => $segments,
            ];
        }

        return $this->render_trips_ics( $trips, $calendar_name, 'fellow', true );
    }

    private function render_trips_ics( array $trips, string $calendar_name, string $mode = 'fellow', bool $include_trip_title = false ): string {
        $mode = $this->normalize_share_mode( $mode );
        $is_fellow_share = 'fellow' === $mode;
        $trip_url_prefix = home_url( '/travel-app/trip/' );
        $dtstamp_line = 'DTSTAMP:' . gmdate( 'Ymd\THis\Z' );
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Travel App//Travel App//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . $this->escape_ics_text( '' !== trim( $calendar_name ) ? $calendar_name : __( 'Travel Plans', 'travel-app' ) ),
        ];

        foreach ( $trips as $trip_data ) {
            if ( ! is_array( $trip_data ) ) {
                continue;
            }

            $trip_id = absint( $trip_data['id'] ?? 0 );
            $trip_title = trim( (string) ( $trip_data['title'] ?? '' ) );
            foreach ( (array) ( $trip_data['segments'] ?? [] ) as $segment ) {
                if ( ! is_array( $segment ) || '' === (string) ( $segment['date'] ?? '' ) ) {
                    continue;
                }

                $event_times = $this->get_segment_ics_times( $segment );
                if ( empty( $event_times ) ) {
                    continue;
                }

                $uid_source = $trip_url_prefix . $trip_id . '/#segment-' . (int) ( $segment['id'] ?? 0 );
                $include_location = $is_fellow_share || $this->is_transport_segment( $segment );
                $description_parts = $is_fellow_share ? array_filter( [
                    (string) ( $segment['details'] ?? '' ),
                    (string) ( $segment['url'] ?? '' ),
                ] ) : [];
                $location = $include_location ? trim( (string) ( $segment['location'] ?? '' ) ) : '';
                $end_location = $include_location ? trim( (string) ( $segment['end_location'] ?? '' ) ) : '';
                if ( '' !== $end_location && '' !== $location ) {
                    $location .= ' - ' . $end_location;
                } elseif ( '' !== $end_location ) {
                    $location = $end_location;
                }

                $summary = (string) ( $segment['title'] ?? __( 'Untitled item', 'travel-app' ) );
                if ( $include_trip_title && '' !== $trip_title ) {
                    $summary = $trip_title . ': ' . $summary;
                }

                $lines[] = 'BEGIN:VEVENT';
                $lines[] = 'UID:' . md5( $uid_source ) . '@travel-app';
                $lines[] = $dtstamp_line;
                $lines[] = 'SUMMARY:' . $this->escape_ics_text( $summary );
                foreach ( $event_times as $event_time_line ) {
                    $lines[] = $event_time_line;
                }
                if ( '' !== $location ) {
                    $lines[] = 'LOCATION:' . $this->escape_ics_text( $location );
                }
                if ( ! empty( $description_parts ) ) {
                    $lines[] = 'DESCRIPTION:' . $this->escape_ics_text( implode( "\n\n", $description_parts ) );
                }
                if ( $is_fellow_share && '' !== (string) ( $segment['url'] ?? '' ) ) {
                    $lines[] = 'URL:' . $this->escape_ics_text( (string) $segment['url'] );
                }
                $lines[] = 'END:VEVENT';
            }
        }

        $lines[] = 'END:VCALENDAR';

        return implode( "\r\n", array_map( [ $this, 'fold_ics_line' ], $lines ) ) . "\r\n";
    }

    private function get_segment_ics_times( array $segment ): array {
        $starts_at_utc = (string) ( $segment['starts_at_utc'] ?? '' );
        $ends_at_utc = (string) ( $segment['ends_at_utc'] ?? '' );
        if ( '' !== $starts_at_utc ) {
            $starts = strtotime( $starts_at_utc );
            $ends = '' !== $ends_at_utc ? strtotime( $ends_at_utc ) : false;
            if ( false === $starts ) {
                return [];
            }

            $lines = [ 'DTSTART:' . gmdate( 'Ymd\THis\Z', $starts ) ];
            if ( false !== $ends && $ends > $starts ) {
                $lines[] = 'DTEND:' . gmdate( 'Ymd\THis\Z', $ends );
            }

            return $lines;
        }

        $date = (string) ( $segment['date'] ?? '' );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return [];
        }

        $time = (string) ( $segment['time'] ?? '' );
        $end_date = (string) ( $segment['end_date'] ?? '' );
        $end_time = (string) ( $segment['end_time'] ?? '' );
        if ( preg_match( '/^\d{2}:\d{2}$/', $time ) ) {
            $timezone = $this->normalize_ics_timezone( (string) ( $segment['timezone'] ?? '' ) );
            $start_value = str_replace( [ '-', ':' ], '', $date . 'T' . $time . '00' );
            $lines = [ ( '' !== $timezone ? 'DTSTART;TZID=' . $timezone . ':' : 'DTSTART:' ) . $start_value ];

            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) && preg_match( '/^\d{2}:\d{2}$/', $end_time ) ) {
                $end_value = str_replace( [ '-', ':' ], '', $end_date . 'T' . $end_time . '00' );
                $lines[] = ( '' !== $timezone ? 'DTEND;TZID=' . $timezone . ':' : 'DTEND:' ) . $end_value;
            } elseif ( preg_match( '/^\d{2}:\d{2}$/', $end_time ) ) {
                $end_value = str_replace( [ '-', ':' ], '', $date . 'T' . $end_time . '00' );
                $lines[] = ( '' !== $timezone ? 'DTEND;TZID=' . $timezone . ':' : 'DTEND:' ) . $end_value;
            }

            return $lines;
        }

        $start_date = date_create_immutable( $date );
        if ( ! $start_date ) {
            return [];
        }

        $end_date_object = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) ? date_create_immutable( $end_date ) : null;
        if ( ! $end_date_object || $end_date_object <= $start_date ) {
            $end_date_object = $start_date->modify( '+1 day' );
        } elseif ( 'lodging' !== (string) ( $segment['type'] ?? '' ) ) {
            $end_date_object = $end_date_object->modify( '+1 day' );
        }

        return [
            'DTSTART;VALUE=DATE:' . $start_date->format( 'Ymd' ),
            'DTEND;VALUE=DATE:' . $end_date_object->format( 'Ymd' ),
        ];
    }

    private function normalize_ics_timezone( string $timezone ): string {
        $timezone = trim( $timezone );

        return preg_match( '/^[A-Za-z0-9_+\-\/]+$/', $timezone ) ? $timezone : '';
    }

    private function is_transport_segment( array $segment ): bool {
        $type = (string) ( $segment['type'] ?? '' );
        if ( in_array( $type, [ 'flight', 'train' ], true ) ) {
            return true;
        }

        return 1 === preg_match( '/\bbus(?:ses|es)?\b/i', (string) ( $segment['title'] ?? '' ) . ' ' . (string) ( $segment['details'] ?? '' ) );
    }

    private function escape_ics_text( string $text ): string {
        $text = str_replace( [ "\\", "\r\n", "\r", "\n", ';', ',' ], [ '\\\\', '\n', '\n', '\n', '\;', '\,' ], $text );

        return $text;
    }

    private function fold_ics_line( string $line ): string {
        if ( strlen( $line ) <= 75 ) {
            return $line;
        }

        $characters = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );
        if ( ! is_array( $characters ) ) {
            return rtrim( chunk_split( $line, 75, "\r\n " ), "\r\n " );
        }

        $folded_lines = [];
        $current_line = '';
        foreach ( $characters as $character ) {
            if ( strlen( $current_line . $character ) > 75 && '' !== $current_line ) {
                $folded_lines[] = $current_line;
                $current_line = $character;
                continue;
            }

            $current_line .= $character;
        }

        if ( '' !== $current_line ) {
            $folded_lines[] = $current_line;
        }

        return implode( "\r\n ", $folded_lines );
    }

    public function get_quick_plan_draft( string $draft_key ): array {
        if ( '' === $draft_key || ! is_user_logged_in() ) {
            return [];
        }

        $draft = get_transient( $this->get_quick_plan_transient_name( $draft_key ) );
        return is_array( $draft ) ? $draft : [];
    }

    private function get_trip_share_token( int $trip_id, string $mode = 'fellow' ): string {
        if ( ! current_user_can( 'read_travel_app_trip', $trip_id ) ) {
            return '';
        }

        return (string) get_term_meta( $trip_id, $this->get_trip_share_token_meta_key( $mode ), true );
    }

    private function create_trip_share_token( int $trip_id, string $mode = 'fellow' ): string {
        if ( ! current_user_can( 'edit_travel_app_trip', $trip_id ) ) {
            return '';
        }

        $mode = $this->normalize_share_mode( $mode );
        $token = (string) get_term_meta( $trip_id, $this->get_trip_share_token_meta_key( $mode ), true );
        if ( '' !== $token ) {
            return $token;
        }

        $token = wp_generate_password( 32, false, false );
        update_term_meta( $trip_id, $this->get_trip_share_token_meta_key( $mode ), $token );

        return $token;
    }

    private function normalize_share_mode( string $mode ): string {
        return 'public' === $mode ? 'public' : 'fellow';
    }

    private function get_trip_share_token_meta_key( string $mode ): string {
        return 'public' === $this->normalize_share_mode( $mode ) ? '_travel_app_public_share_token' : '_travel_app_share_token';
    }

    private function get_user_calendar_token( int $user_id ): string {
        return (string) get_user_meta( $user_id, '_travel_app_calendar_token', true );
    }

    private function create_user_calendar_token( int $user_id ): string {
        if ( $user_id <= 0 || get_current_user_id() !== $user_id ) {
            return '';
        }

        $token = $this->get_user_calendar_token( $user_id );
        if ( '' !== $token ) {
            return $token;
        }

        $token = wp_generate_password( 32, false, false );
        update_user_meta( $user_id, '_travel_app_calendar_token', $token );

        return $token;
    }

    private function user_calendar_token_matches( int $user_id, string $token ): bool {
        if ( $user_id <= 0 || '' === $token ) {
            return false;
        }

        $stored_token = $this->get_user_calendar_token( $user_id );

        return '' !== $stored_token && hash_equals( $stored_token, $token );
    }

    public function get_trip_summary_parts( array $trip_data, ?string $today = null, bool $include_relative = true ): array {
        $today = $today ?: current_time( 'Y-m-d' );
        $parts = [];

        $date_range = $this->get_trip_date_range_label( $trip_data );
        if ( '' !== $date_range ) {
            $parts[] = $date_range;
        }

        if ( $include_relative ) {
            $relative_label = $this->get_trip_relative_label( $trip_data, $today );
            if ( '' !== $relative_label ) {
                $parts[] = $relative_label;
            }
        }

        $duration_label = $this->get_trip_duration_label( $trip_data );
        if ( '' !== $duration_label ) {
            $parts[] = $duration_label;
        }

        return $parts;
    }

    public function is_trip_active( array $trip_data, ?string $today = null ): bool {
        return Trip::is_active_data( $trip_data, $today );
    }

    public function get_trip_date_range_label( array $trip_data ): string {
        $starts = (string) ( $trip_data['starts_at'] ?? '' );
        $ends = (string) ( $trip_data['ends_at'] ?? '' );

        return $this->format_date_range_label( $starts, $ends );
    }

    private function maybe_reset_request_caches(): void {
        if ( function_exists( 'wp_cache_get' ) && ! wp_cache_get( 'active', 'travel_app_request' ) ) {
            $this->date_label_format_cache = [];
            $this->date_label_cache = [];
            $this->wp_timezone = null;
            wp_cache_set( 'active', 1, 'travel_app_request' );
        }
    }

    public function format_date_label( string $date, bool $include_year = true ): string {
        $this->maybe_reset_request_caches();
        $format = $this->get_date_label_format( $include_year );
        $cache_key = $format . '|' . $date;
        if ( isset( $this->date_label_cache[ $cache_key ] ) ) {
            return $this->date_label_cache[ $cache_key ];
        }

        $timestamp = strtotime( $date . ' 12:00:00' );
        if ( false === $timestamp ) {
            return $date;
        }

        if ( null === $this->wp_timezone && function_exists( 'wp_timezone' ) ) {
            $this->wp_timezone = wp_timezone();
        }

        $this->date_label_cache[ $cache_key ] = wp_date( $format, $timestamp, $this->wp_timezone );

        return $this->date_label_cache[ $cache_key ];
    }

    private function get_date_label_format( bool $include_year = true, bool $include_weekday = true ): string {
        $raw_format = (string) get_option( 'date_format' );
        $cache_key = $raw_format . '|' . (int) $include_year . '|' . (int) $include_weekday;
        if ( isset( $this->date_label_format_cache[ $cache_key ] ) ) {
            return $this->date_label_format_cache[ $cache_key ];
        }

        $format = '' !== $raw_format ? $raw_format : 'F j, Y';

        if ( ! $include_year ) {
            $format = $this->remove_year_from_date_format( $format );
        }

        if ( $include_weekday && ! $this->date_format_has_unescaped_character( $format, [ 'D', 'l' ] ) ) {
            $format = 'l, ' . $format;
        }

        $this->date_label_format_cache[ $cache_key ] = $format;

        return $format;
    }

    private function remove_year_from_date_format( string $format ): string {
        $format = preg_replace( '/(^|[\s,.\-\/]+)(?<!\\\\)[YyoxX]([\s,.\-\/]+|$)/', '$1', $format );
        $format = preg_replace( '/([\s,.\-\/]+)(?<!\\\\)[YyoxX]($|[\s,.\-\/]+)/', '$2', (string) $format );

        return trim( (string) $format, " \t\n\r\0\x0B,.-/" );
    }

    private function date_format_has_unescaped_character( string $format, array $characters ): bool {
        $escaped = false;
        foreach ( str_split( $format ) as $character ) {
            if ( $escaped ) {
                $escaped = false;
                continue;
            }

            if ( '\\' === $character ) {
                $escaped = true;
                continue;
            }

            if ( in_array( $character, $characters, true ) ) {
                return true;
            }
        }

        return false;
    }

    public function format_date_range_label( string $starts, string $ends = '' ): string {
        if ( '' !== $starts && $starts === $ends ) {
            return $this->format_date_label( $starts );
        }

        $same_year = '' !== $starts && '' !== $ends && substr( $starts, 0, 4 ) === substr( $ends, 0, 4 );
        $start_label = '' !== $starts ? $this->format_date_label( $starts, ! $same_year ) : '';
        $end_label = '' !== $ends ? $this->format_date_label( $ends ) : '';

        if ( '' !== $start_label && '' !== $end_label && $start_label !== $end_label ) {
            return $start_label . ' - ' . $end_label;
        }

        return $start_label ?: $end_label;
    }

    public function get_segment_duration_label( array $segment ): string {
        $starts = (string) ( $segment['date'] ?? '' );
        $ends = (string) ( $segment['end_date'] ?? '' );

        if ( '' === $starts || '' === $ends ) {
            return '';
        }

        $start_date = date_create_immutable( $starts );
        $end_date = date_create_immutable( $ends );
        if ( ! $start_date || ! $end_date || $end_date <= $start_date ) {
            return '';
        }

        $date_diff = (int) $start_date->diff( $end_date )->format( '%a' );
        if ( 'lodging' === ( $segment['type'] ?? '' ) ) {
            return sprintf(
                /* translators: %d: number of nights. */
                _n( '%d night', '%d nights', $date_diff, 'travel-app' ),
                $date_diff
            );
        }

        $days = $date_diff + 1;
        return sprintf(
            /* translators: %d: number of days. */
            _n( '%d day', '%d days', $days, 'travel-app' ),
            $days
        );
    }

    public function get_segment_date_range_label( array $segment, bool $include_duration = true ): string {
        $date_range = $this->format_date_range_label(
            (string) ( $segment['date'] ?? '' ),
            (string) ( $segment['end_date'] ?? '' )
        );

        if ( '' === $date_range || ! $include_duration ) {
            return $date_range;
        }

        $duration_label = $this->get_segment_duration_label( $segment );
        return trim( $date_range . ( $duration_label ? ' · ' . $duration_label : '' ) );
    }

    public function format_time_range_label( string $starts, string $ends = '' ): string {
        if ( '' !== $starts && '' !== $ends && $starts !== $ends ) {
            return $starts . ' - ' . $ends;
        }

        return $starts ?: $ends;
    }

    private function date_to_day_number( string $date ): ?int {
        if ( 10 === strlen( $date ) && '-' === $date[4] && '-' === $date[7] && ctype_digit( substr( $date, 0, 4 ) . substr( $date, 5, 2 ) . substr( $date, 8, 2 ) ) ) {
            $year = (int) substr( $date, 0, 4 );
            $month = (int) substr( $date, 5, 2 );
            $day = (int) substr( $date, 8, 2 );
            if ( ! checkdate( $month, $day, $year ) ) {
                return null;
            }

            return intdiv( gmmktime( 12, 0, 0, $month, $day, $year ), 86400 );
        }

        $parsed = date_create_immutable( $date );
        if ( ! $parsed ) {
            return null;
        }

        return intdiv( gmmktime( 12, 0, 0, (int) $parsed->format( 'n' ), (int) $parsed->format( 'j' ), (int) $parsed->format( 'Y' ) ), 86400 );
    }

    private function get_trip_relative_label( array $trip_data, string $today ): string {
        $starts = (string) ( $trip_data['starts_at'] ?? '' );
        $ends = (string) ( $trip_data['ends_at'] ?? '' );

        if ( '' === $starts ) {
            return '';
        }

        $today_day = $this->date_to_day_number( $today );
        $start_day = $this->date_to_day_number( $starts );
        $end_day = '' !== $ends ? $this->date_to_day_number( $ends ) : null;

        if ( null === $today_day || null === $start_day ) {
            return '';
        }

        if ( $start_day > $today_day ) {
            $days = $start_day - $today_day;
            if ( 1 === $days ) {
                return __( 'Starts tomorrow', 'travel-app' );
            }

            return sprintf(
                /* translators: %d: number of days until the travel plan starts. */
                _n( 'Starts in %d day', 'Starts in %d days', $days, 'travel-app' ),
                $days
            );
        }

        if ( null !== $end_day && $end_day < $today_day ) {
            $days = $today_day - $end_day;
            if ( $days > 30 ) {
                return '';
            }

            if ( 1 === $days ) {
                return __( 'Ended yesterday', 'travel-app' );
            }

            return sprintf(
                /* translators: %d: number of days since the travel plan ended. */
                _n( 'Ended %d day ago', 'Ended %d days ago', $days, 'travel-app' ),
                $days
            );
        }

        return __( 'Active now', 'travel-app' );
    }

    private function get_trip_duration_label( array $trip_data ): string {
        $starts = (string) ( $trip_data['starts_at'] ?? '' );
        $ends = (string) ( $trip_data['ends_at'] ?? '' );

        if ( '' === $starts || '' === $ends ) {
            return '';
        }

        $start_day = $this->date_to_day_number( $starts );
        $end_day = $this->date_to_day_number( $ends );
        if ( null === $start_day || null === $end_day || $end_day < $start_day ) {
            return '';
        }

        $days = ( $end_day - $start_day ) + 1;
        return sprintf(
            /* translators: %d: number of days. */
            _n( '%d day', '%d days', $days, 'travel-app' ),
            $days
        );
    }

    public function parse_itinerary_text( string $text ): array {
        $ics_parser = new IcsParser();
        if ( $ics_parser->supports( $text ) ) {
            return $this->normalize_trip_data( $ics_parser->parse( $text ) );
        }

        $parsed = ( new GenericParser() )->parse( $text );
        if ( 'fallback' === (string) ( $parsed['parser'] ?? '' ) && $this->is_quick_plan_text( $text ) ) {
            $segment = $this->parse_quick_plan_text( $text );
            if ( '' !== $segment['date'] ) {
                $parsed = [
                    'title'     => $this->get_quick_plan_trip_title( $segment ),
                    'starts_at' => (string) $segment['date'],
                    'ends_at'   => (string) ( $segment['end_date'] ?: $segment['date'] ),
                    'segments'  => [ $segment ],
                    'parser'    => 'quick-plan',
                    'parser_error' => $parsed['parser_error'] ?? [],
                ];
            }
        }

        return $this->normalize_trip_data( $parsed );
    }

    public function parse_quick_plan_text( string $text ): array {
        return ItineraryItem::normalize( ( new QuickPlanParser() )->parse( $text ) );
    }

    private function is_quick_plan_text( string $text ): bool {
        return ( new QuickPlanParser() )->looks_like_quick_plan( $text );
    }

    private function find_quick_plan_trip_matches( array $segment, string $text ): array {
        $date = (string) ( $segment['date'] ?? '' );
        if ( '' === $date ) {
            return [];
        }

        $matches = [];
        foreach ( array_map( static function( Trip $trip ): array {
            return $trip->to_array();
        }, Trip::for_current_user() ) as $trip_data ) {
            $starts = (string) ( $trip_data['starts_at'] ?? '' );
            $ends = (string) ( $trip_data['ends_at'] ?? '' );
            $date_matches = '' !== $starts && $starts <= $date && ( '' === $ends || $ends >= $date );
            $location_matches = $this->quick_plan_text_matches_trip_location( $text, $segment, $trip_data );

            if ( ! $date_matches ) {
                continue;
            }

            $score = ( $date_matches ? 2 : 0 ) + ( $location_matches ? 1 : 0 );
            $matches[] = [
                'id'               => (int) ( $trip_data['id'] ?? 0 ),
                'title'            => (string) ( $trip_data['title'] ?? '' ),
                'starts_at'        => $starts,
                'ends_at'          => $ends,
                'date_matches'     => $date_matches,
                'location_matches' => $location_matches,
                'score'            => $score,
            ];
        }

        usort( $matches, static function( array $a, array $b ): int {
            return (int) $b['score'] <=> (int) $a['score'];
        } );

        return array_slice( $matches, 0, 5 );
    }

    private function quick_plan_text_matches_trip_location( string $text, array $segment, array $trip_data ): bool {
        $needle_text = $this->normalize_quick_plan_match_text( $text . ' ' . (string) ( $segment['location'] ?? '' ) );
        $trip_text = $this->normalize_quick_plan_match_text( (string) ( $trip_data['title'] ?? '' ) );

        foreach ( (array) ( $trip_data['segments'] ?? [] ) as $trip_segment ) {
            $trip_text .= ' ' . $this->normalize_quick_plan_match_text( (string) ( $trip_segment['location'] ?? '' ) );
            $trip_text .= ' ' . $this->normalize_quick_plan_match_text( (string) ( $trip_segment['end_location'] ?? '' ) );
        }

        foreach ( preg_split( '/\s+/', $needle_text ) as $token ) {
            if ( strlen( $token ) >= 4 && false !== strpos( ' ' . $trip_text . ' ', ' ' . $token . ' ' ) ) {
                return true;
            }
        }

        return false;
    }

    private function normalize_quick_plan_match_text( string $text ): string {
        $text = strtolower( remove_accents( $text ) );
        $text = preg_replace( '/[^a-z0-9]+/', ' ', $text );

        return trim( (string) $text );
    }

    private function store_quick_plan_draft( array $draft ): string {
        $key = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : wp_generate_password( 20, false, false );
        set_transient( $this->get_quick_plan_transient_name( $key ), $draft, 15 * MINUTE_IN_SECONDS );

        return $key;
    }

    private function get_quick_plan_transient_name( string $key ): string {
        return 'travel_app_quick_plan_' . get_current_user_id() . '_' . sanitize_key( $key );
    }

    private function get_quick_plan_trip_title( array $segment ): string {
        $location = trim( (string) ( $segment['location'] ?? '' ) );
        $date = trim( (string) ( $segment['date'] ?? '' ) );

        if ( '' !== $location ) {
            return $location;
        }

        return __( 'Quick Travel Plan', 'travel-app' );
    }

    private function normalize_trip_data( array $data ): array {
        $segments = isset( $data['segments'] ) && is_array( $data['segments'] ) ? $data['segments'] : [];

        return [
            'title'       => sanitize_text_field( (string) ( $data['title'] ?? __( 'Imported Travel Plan', 'travel-app' ) ) ),
            'starts_at'   => sanitize_text_field( (string) ( $data['starts_at'] ?? '' ) ),
            'ends_at'     => sanitize_text_field( (string) ( $data['ends_at'] ?? '' ) ),
            'segments'    => array_values( array_map( [ $this, 'normalize_imported_segment' ], $segments ) ),
            'parser'      => sanitize_key( (string) ( $data['parser'] ?? 'fallback' ) ),
            'parser_error' => Trip::normalize_parser_error( $data['parser_error'] ?? [] ),
        ];
    }

    private function normalize_imported_segment( $segment ): array {
        $normalized = ItineraryItem::normalize( $segment );
        $normalized['details'] = $this->clean_imported_segment_details( $normalized['details'], $normalized );

        return $normalized;
    }

    private function clean_imported_segment_details( string $details, array $segment ): string {
        $details = trim( $details );
        if ( '' === $details ) {
            return '';
        }

        $title = trim( (string) ( $segment['title'] ?? '' ) );
        $date = trim( (string) ( $segment['date'] ?? '' ) );
        $time = trim( (string) ( $segment['time'] ?? '' ) );
        $location = trim( (string) ( $segment['location'] ?? '' ) );
        $overview_parts = array_filter( [ $title, $date, $time, $location ], static function( string $part ): bool {
            return '' !== $part;
        } );

        if ( $this->normalize_detail_comparison_text( $details ) === $this->normalize_detail_comparison_text( implode( ' ', $overview_parts ) ) ) {
            return '';
        }

        $lines = preg_split( '/\R+/', $details );
        $kept = [];
        foreach ( is_array( $lines ) ? $lines : [ $details ] as $line ) {
            $line = trim( (string) $line );
            if ( '' === $line || $this->is_low_value_import_detail_line( $line ) ) {
                continue;
            }

            $kept[] = $line;
        }

        return implode( "\n", $kept );
    }

    private function is_low_value_import_detail_line( string $line ): bool {
        $patterns = [
            '/\b(?:confirmation|confirm(?:ation)? code|booking(?: reference| number| no\.?)?|reservation(?: number| no\.?)?|reference(?: number| no\.?)?|order(?: number| no\.?)?|ticket(?: number| no\.?)?|e-?ticket|pnr|pin|voucher|invoice|receipt|loyalty|member number)\b/i',
            '/\b(?:payment|paid|total|subtotal|tax|fee|refund|cancell?ation policy|terms and conditions|privacy policy)\b/i',
            '/\b(?:do not reply|unsubscribe|manage booking|view booking|view reservation|download app|add to calendar)\b/i',
            '/^\s*(?:[A-Z0-9]{5,}[-\s]?){1,4}\s*$/i',
        ];

        foreach ( $patterns as $pattern ) {
            if ( preg_match( $pattern, $line ) ) {
                return true;
            }
        }

        return false;
    }

    private function normalize_detail_comparison_text( string $text ): string {
        $text = strtolower( $text );
        $text = preg_replace( '/[^a-z0-9]+/', ' ', $text );

        return trim( (string) $text );
    }

    private function create_trip_item( int $trip_id, array $segment ) {
        $segment = ItineraryItem::normalize( $segment );

        $item_id = wp_insert_post( [
            'post_type'    => 'travel_app_item',
            'post_status'  => 'private',
            'post_author'  => get_current_user_id(),
            'post_title'   => $segment['title'] ?: __( 'Untitled item', 'travel-app' ),
            'post_content' => $segment['details'],
        ], true );

        if ( is_wp_error( $item_id ) ) {
            return $item_id;
        }

        $term_result = wp_set_object_terms( $item_id, [ $trip_id ], 'travel_app_trip', false );
        if ( is_wp_error( $term_result ) ) {
            wp_trash_post( $item_id );
            return $term_result;
        }

        $this->update_item_meta( (int) $item_id, $segment );
        update_post_meta( (int) $item_id, '_travel_app_owner_user_id', Trip::get_owner_id( $trip_id ) );
        update_post_meta( (int) $item_id, '_travel_app_created_by_user_id', get_current_user_id() );

        return (int) $item_id;
    }

    private function update_item_meta( int $item_id, array $segment ): void {
        $previous_url = (string) get_post_meta( $item_id, '_travel_app_url', true );

        update_post_meta( $item_id, '_travel_app_type', $segment['type'] );
        update_post_meta( $item_id, '_travel_app_date', $segment['date'] );
        update_post_meta( $item_id, '_travel_app_end_date', $segment['end_date'] );
        update_post_meta( $item_id, '_travel_app_time', $segment['time'] );
        update_post_meta( $item_id, '_travel_app_end_time', $segment['end_time'] );
        update_post_meta( $item_id, '_travel_app_starts_at_utc', $segment['starts_at_utc'] );
        update_post_meta( $item_id, '_travel_app_ends_at_utc', $segment['ends_at_utc'] );
        update_post_meta( $item_id, '_travel_app_timezone', $segment['timezone'] );
        update_post_meta( $item_id, '_travel_app_location', $segment['location'] );
        update_post_meta( $item_id, '_travel_app_end_location', $segment['end_location'] );
        update_post_meta( $item_id, '_travel_app_url', $segment['url'] );
        update_post_meta( $item_id, '_travel_app_sort', $segment['starts_at_utc'] ?: trim( $segment['date'] . ' ' . $segment['time'] ) );

        $this->get_url_preview_service()->sync_item_preview( $item_id, $segment, $previous_url );
    }

    private function save_trip( array $parsed, string $source_text, ?int $owner_user_id = null ) {
        $owner_user_id = $owner_user_id ?: get_current_user_id();
        $actor_user_id = get_current_user_id();
        $title = $parsed['title'] ?: __( 'Imported Travel Plan', 'travel-app' );

        $trip = wp_insert_term( $title, 'travel_app_trip', [
            'slug' => sanitize_title( $title . '-' . $owner_user_id . '-' . time() ),
        ] );

        if ( is_wp_error( $trip ) ) {
            return $trip;
        }

        $trip_id = (int) $trip['term_id'];
        update_term_meta( $trip_id, '_travel_app_user_id', $owner_user_id );
        update_term_meta( $trip_id, '_travel_app_created_by_user_id', $actor_user_id );
        update_term_meta( $trip_id, '_travel_app_starts_at', $parsed['starts_at'] );
        update_term_meta( $trip_id, '_travel_app_ends_at', $parsed['ends_at'] );
        update_term_meta( $trip_id, '_travel_app_parser', $parsed['parser'] );
        update_term_meta( $trip_id, '_travel_app_parser_error', $parsed['parser_error'] ?? [] );
        update_term_meta( $trip_id, '_travel_app_source_text', $source_text );

        if ( $owner_user_id !== $actor_user_id ) {
            add_term_meta( $trip_id, '_travel_app_editor_user_ids', $actor_user_id, false );
        }

        $created_items = [];
        foreach ( $parsed['segments'] as $segment ) {
            $item_id = $this->create_trip_item( $trip_id, $segment );
            if ( is_wp_error( $item_id ) ) {
                foreach ( $created_items as $created_item_id ) {
                    wp_trash_post( $created_item_id );
                }
                wp_delete_term( $trip_id, 'travel_app_trip' );
                return $item_id;
            }
            $created_items[] = $item_id;
        }

        if ( ! empty( $created_items ) ) {
            $this->update_trip_bounds_from_items( $trip_id );
        }

        return $trip_id;
    }

    public function activate(): void {
        $this->register_post_types();
        $this->register_taxonomies();
        $this->migrate_from_traveler();
        flush_rewrite_rules();
    }

    /**
     * Rename data stored under the plugin's former "traveler" keys.
     *
     * Post types, the trip taxonomy, post/term/user meta keys, and the
     * traveler_trip capabilities in roles and per-user capability lists are
     * rewritten in place to their "travel_app" equivalents. Safe to run
     * repeatedly: each statement only touches rows still using an old key.
     */
    public function migrate_from_traveler(): void {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time activation migration updates legacy plugin records in place.
        $wpdb->query( "UPDATE {$wpdb->posts} SET post_type = 'travel_app_item' WHERE post_type = 'traveler_item'" );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time activation migration updates legacy plugin records in place.
        $wpdb->query( "UPDATE {$wpdb->posts} SET post_type = 'travel_app_journal' WHERE post_type = 'traveler_journal'" );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time activation migration updates legacy taxonomy rows in place.
        $wpdb->query( "UPDATE {$wpdb->term_taxonomy} SET taxonomy = 'travel_app_trip' WHERE taxonomy = 'traveler_trip'" );

        foreach ( [ $wpdb->postmeta, $wpdb->termmeta, $wpdb->usermeta ] as $table ) {
            // The table names come from $wpdb, never from a request, and there is
            // nothing else to interpolate, so there is no placeholder to use here.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $wpdb->query( "UPDATE {$table} SET meta_key = CONCAT( '_travel_app_', SUBSTRING( meta_key, 11 ) ) WHERE meta_key LIKE '\\_traveler\\_%'" );
            $wpdb->query( "UPDATE {$table} SET meta_key = CONCAT( 'travel_app_', SUBSTRING( meta_key, 10 ) ) WHERE meta_key LIKE 'traveler\\_%'" );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        }

        $cap_map = [
            'read_traveler_trip'   => 'read_travel_app_trip',
            'edit_traveler_trip'   => 'edit_travel_app_trip',
            'delete_traveler_trip' => 'delete_travel_app_trip',
        ];

        $roles = wp_roles();
        foreach ( $roles->role_objects as $role ) {
            foreach ( $cap_map as $old_cap => $new_cap ) {
                if ( isset( $role->capabilities[ $old_cap ] ) ) {
                    $role->add_cap( $new_cap, (bool) $role->capabilities[ $old_cap ] );
                    $role->remove_cap( $old_cap );
                }
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time activation migration finds users with legacy per-user capabilities.
        $user_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s",
            $wpdb->get_blog_prefix() . 'capabilities',
            '%traveler_trip%'
        ) );
        foreach ( $user_ids as $user_id ) {
            $user = get_user_by( 'id', (int) $user_id );
            if ( ! $user ) {
                continue;
            }
            foreach ( $cap_map as $old_cap => $new_cap ) {
                if ( isset( $user->caps[ $old_cap ] ) ) {
                    $user->add_cap( $new_cap, (bool) $user->caps[ $old_cap ] );
                    $user->remove_cap( $old_cap );
                }
            }
        }

        wp_cache_flush();
    }
}
