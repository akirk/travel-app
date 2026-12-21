<?php

namespace TravelApp;

/** Private, per-user bookmarks of shared trips, including trips on other sites. */
class FollowedTrips {
    private const META_KEY = '_travel_app_followed_trips';

    public function get_trips(): array {
        $trips = get_user_meta( get_current_user_id(), self::META_KEY, true );
        return is_array( $trips ) ? $trips : [];
    }

    /** Refresh a bounded number on dashboard visits so remote sites cannot stall the page. */
    public function refresh_due(): array {
        $trips = $this->get_trips();
        $remaining = 2;
        $changed = false;
        uasort( $trips, static function( array $a, array $b ): int {
            return (int) $a['checked_at'] <=> (int) $b['checked_at'];
        } );
        foreach ( $trips as &$trip ) {
            if ( $remaining > 0 && (int) $trip['checked_at'] < time() - 15 * MINUTE_IN_SECONDS ) {
                $trip = $this->refresh( $trip );
                --$remaining;
                $changed = true;
            }
        }
        unset( $trip );
        if ( $changed ) {
            update_user_meta( get_current_user_id(), self::META_KEY, $trips );
        }
        return $trips;
    }

    /** Accept only an original Travel App share URL, without alternate views or credentials. */
    public static function normalize_url( string $url ): string {
        $parts = wp_parse_url( trim( $url ) );
        if ( ! is_array( $parts ) || ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! preg_match( '#/travel-app/share/[1-9][0-9]*/?$#', $parts['path'] ?? '' ) ) {
            return '';
        }
        parse_str( $parts['query'] ?? '', $query );
        if ( ! isset( $query['token'] ) || ! is_string( $query['token'] ) || ! preg_match( '/\A[a-zA-Z0-9]+\z/', $query['token'] ) ) {
            return '';
        }
        $base = $parts['scheme'] . '://' . $parts['host'];
        if ( isset( $parts['port'] ) ) {
            $base .= ':' . $parts['port'];
        }
        return add_query_arg( 'token', $query['token'], $base . $parts['path'] );
    }

    private function refresh( array $trip ): array {
        $trip['checked_at'] = time();
        // Safe HTTP also validates redirect destinations and blocks private network addresses.
        $response = wp_safe_remote_get( add_query_arg( 'format', 'follow', $trip['url'] ), [
            'timeout' => 3,
            'redirection' => 0,
            'limit_response_size' => 16384,
            'headers' => [ 'Accept' => 'application/json' ],
            'cookies' => [],
        ] );
        $status = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
        $data = 200 === $status ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
        if ( ! is_array( $data ) || 1 !== ( $data['travel_app_follow'] ?? null ) || ! isset( $data['title'], $data['starts_at'], $data['ends_at'] ) || ! is_string( $data['title'] ) || ! is_string( $data['starts_at'] ) || ! is_string( $data['ends_at'] ) ) {
            $trip['unavailable'] = true;
            // Stop retaining shared metadata when the source explicitly withdraws access.
            if ( in_array( $status, [ 401, 403, 404, 410 ], true ) ) {
                $trip['title'] = __( 'Unavailable trip', 'travel-app' );
                $trip['starts_at'] = '';
                $trip['ends_at'] = '';
            }
            return $trip;
        }
        $trip['title'] = sanitize_text_field( $data['title'] );
        foreach ( [ 'starts_at', 'ends_at' ] as $key ) {
            $date = $data[ $key ];
            $valid = preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts );
            $trip[ $key ] = $valid && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $date : '';
        }
        $trip['unavailable'] = false;
        $trip['updated_at'] = time();
        return $trip;
    }

    /** Public discovery avoids assumptions about WordPress subdirectory installations. */
    public function maybe_discover(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public, read-only discovery.
        if ( ! isset( $_GET['travel_app_discovery'] ) || '1' !== $_GET['travel_app_discovery'] ) {
            return;
        }
        nocache_headers();
        wp_send_json( [ 'travel_app_follow' => 1, 'follow_url' => home_url( '/travel-app/following/' ) ] );
    }

    /** Keep the invitation through the app router's login redirect. */
    public function preserve_follow_login( string $login_url, string $redirect ): string {
        $following_url = home_url( '/travel-app/following/' );
        if ( untrailingslashit( $redirect ) !== untrailingslashit( $following_url ) ) {
            return $login_url;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only invitation; saving requires confirmation after login.
        $source = isset( $_GET['source'] ) && is_string( $_GET['source'] ) ? self::normalize_url( esc_url_raw( wp_unslash( $_GET['source'] ) ) ) : '';
        return '' === $source ? $login_url : add_query_arg( 'redirect_to', add_query_arg( 'source', $source, $following_url ), $login_url );
    }

    public function blummy_url(): string {
        $action = [
            'id' => 'travel-app-follow-trip',
            'name' => __( 'Follow trip in Travel App', 'travel-app' ),
            'category' => __( 'Travel', 'travel-app' ),
            'url' => home_url( '/travel-app/following/' ) . '?source={current_url}',
            'method' => 'GET',
        ];
        return 'https://blummy.com/#add=' . rawurlencode( wp_json_encode( $action ) );
    }

    public static function is_ongoing( array $trip, string $today ): bool {
        return empty( $trip['unavailable'] ) && ! empty( $trip['starts_at'] ) && ! empty( $trip['ends_at'] )
            && $trip['starts_at'] <= $today && $trip['ends_at'] >= $today;
    }

    /** Read-only handoff. Following is confirmed with a nonce on the destination site. */
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only public handoff; the destination requires nonce-protected confirmation. Cached shared pages must remain usable.
    public function handle_connect(): void {
        $trip_id = isset( $_POST['trip_id'] ) ? absint( $_POST['trip_id'] ) : 0;
        $token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
        $app = App::get_instance();
        $mode = $app->get_trip_share_mode_by_token( $trip_id, $token );
        if ( '' === $mode ) {
            wp_die( esc_html__( 'This trip is no longer shared.', 'travel-app' ), '', [ 'response' => 404 ] );
        }
        $address = isset( $_POST['site_address'] ) && is_string( $_POST['site_address'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['site_address'] ) ) ) : '';
        if ( ! preg_match( '#^https?://#i', $address ) ) {
            $address = 'https://' . $address;
        }
        $address = esc_url_raw( $address, [ 'https', 'http' ] );
        $parts = wp_parse_url( $address );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
            wp_die( esc_html__( 'Enter your WordPress site address, including its subdirectory if needed.', 'travel-app' ), '', [ 'response' => 400, 'back_link' => true ] );
        }
        $response = wp_safe_remote_get( add_query_arg( 'travel_app_discovery', '1', trailingslashit( $address ) ), [
            'timeout' => 5,
            'redirection' => 0,
            'limit_response_size' => 8192,
            'headers' => [ 'Accept' => 'application/json' ],
            'cookies' => [],
        ] );
        $data = ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
        $destination = is_array( $data ) && 1 === ( $data['travel_app_follow'] ?? null ) && isset( $data['follow_url'] ) && is_string( $data['follow_url'] ) ? esc_url_raw( $data['follow_url'], [ 'https', 'http' ] ) : '';
        $target = wp_parse_url( $destination );
        // Discovery may select a subdirectory, but cannot send the share token to another origin.
        if ( ! is_array( $target ) || isset( $target['user'] ) || isset( $target['pass'] ) || isset( $target['query'] ) || isset( $target['fragment'] ) || strtolower( $target['host'] ?? '' ) !== strtolower( $parts['host'] ) || ( $target['scheme'] ?? '' ) !== ( $parts['scheme'] ?? '' ) || ( $target['port'] ?? null ) !== ( $parts['port'] ?? null ) || ! preg_match( '#/travel-app/following/$#', $target['path'] ?? '' ) ) {
            wp_die( esc_html__( 'Could not find Travel App at that address. Use your site’s final address and check that Travel App is up to date.', 'travel-app' ), '', [ 'response' => 400, 'back_link' => true ] );
        }
        nocache_headers();
        header( 'Referrer-Policy: no-referrer' );
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- User explicitly chose this site; discovery is constrained to its origin.
        wp_redirect( add_query_arg( 'source', $app->get_trip_share_url( $trip_id, $mode ), $destination ), 303 );
        exit;
    }

    // phpcs:enable WordPress.Security.NonceVerification.Missing

    public function handle_action(): void {
        if ( ! current_user_can( 'read' ) ) {
            wp_die( esc_html__( 'You must be logged in to follow trips.', 'travel-app' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( 'travel_app_follow' );
        $operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
        $id = isset( $_POST['follow_id'] ) && is_string( $_POST['follow_id'] ) ? sanitize_key( wp_unslash( $_POST['follow_id'] ) ) : '';
        $trips = $this->get_trips();
        $notice = 'saved';
        if ( 'add' === $operation ) {
            $url = isset( $_POST['share_url'] ) && is_string( $_POST['share_url'] ) ? self::normalize_url( esc_url_raw( wp_unslash( $_POST['share_url'] ) ) ) : '';
            $id = md5( $url );
            if ( '' === $url || ( count( $trips ) >= 20 && ! isset( $trips[ $id ] ) ) ) {
                $notice = 'invalid';
            } else {
                $trip = $this->refresh( [ 'url' => $url, 'checked_at' => 0 ] );
                if ( ! empty( $trip['unavailable'] ) ) {
                    $notice = 'unavailable';
                } else {
                    $trips[ $id ] = $trip;
                }
            }
        } elseif ( 'remove' === $operation && isset( $trips[ $id ] ) ) {
            unset( $trips[ $id ] );
            $notice = 'removed';
        } elseif ( 'refresh' === $operation && isset( $trips[ $id ] ) ) {
            $trips[ $id ] = $this->refresh( $trips[ $id ] );
            $notice = empty( $trips[ $id ]['unavailable'] ) ? 'refreshed' : 'unavailable';
        }
        update_user_meta( get_current_user_id(), self::META_KEY, $trips );
        wp_safe_redirect( add_query_arg( 'follow_notice', $notice, home_url( '/travel-app/following/' ) ) . '#following' );
        exit;
    }
}
