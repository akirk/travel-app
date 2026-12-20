<?php

namespace TravelApp;

class Trip {
    public int $id;
    public string $title;
    public string $starts_at;
    public string $ends_at;
    public string $parser;
    public array $parser_error;
    private int $term_taxonomy_id;
    private ?int $segments_user_id;
    private int $owner_id;

    public function __construct( object $term, ?int $segments_user_id = null, ?array $prefetched_meta = null ) {
        $this->id = (int) $term->term_id;
        $this->term_taxonomy_id = (int) ( $term->term_taxonomy_id ?? 0 );
        $this->title = (string) $term->name;
        if ( null !== $prefetched_meta ) {
            $this->starts_at = (string) ( $prefetched_meta['_travel_app_starts_at'] ?? '' );
            $this->ends_at = (string) ( $prefetched_meta['_travel_app_ends_at'] ?? '' );
            $this->parser = (string) ( $prefetched_meta['_travel_app_parser'] ?? '' );
            $raw_error = isset( $prefetched_meta['_travel_app_parser_error'] ) ? maybe_unserialize( $prefetched_meta['_travel_app_parser_error'] ) : [];
            $this->owner_id = (int) ( $prefetched_meta['_travel_app_user_id'] ?? 0 );
        } else {
            $meta = get_term_meta( $this->id );
            $meta = is_array( $meta ) ? $meta : [];
            $this->starts_at = isset( $meta['_travel_app_starts_at'][0] ) ? (string) $meta['_travel_app_starts_at'][0] : '';
            $this->ends_at = isset( $meta['_travel_app_ends_at'][0] ) ? (string) $meta['_travel_app_ends_at'][0] : '';
            $this->parser = isset( $meta['_travel_app_parser'][0] ) ? (string) $meta['_travel_app_parser'][0] : '';
            $raw_error = isset( $meta['_travel_app_parser_error'][0] ) ? maybe_unserialize( $meta['_travel_app_parser_error'][0] ) : [];
            $this->owner_id = isset( $meta['_travel_app_user_id'][0] ) ? (int) $meta['_travel_app_user_id'][0] : 0;
        }
        $this->parser_error = self::normalize_parser_error( $raw_error );
        $this->segments_user_id = $segments_user_id;
    }

    public static function schema(): array {
        $properties = self::schema_properties();
        $properties['is_active'] = [ 'type' => 'boolean' ];
        $properties['segment_count'] = [ 'type' => 'integer' ];
        $properties['segments'] = ItineraryItem::array_schema();
        $properties['url'] = [ 'type' => 'string' ];
        $properties['share_urls'] = self::share_urls_schema();
        $properties['missing_fields'] = self::missing_fields_schema();

        return [
            'type'       => 'object',
            'properties' => $properties,
        ];
    }

    private static function schema_properties(): array {
        return [
            'id'           => [ 'type' => 'integer' ],
            'title'        => [ 'type' => 'string' ],
            'starts_at'    => [ 'type' => 'string' ],
            'ends_at'      => [ 'type' => 'string' ],
            'parser'       => [ 'type' => 'string' ],
            'parser_error' => self::parser_error_schema(),
        ];
    }

    public static function parser_error_schema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'code'    => [ 'type' => 'string' ],
                'message' => [ 'type' => 'string' ],
            ],
        ];
    }

    public static function share_urls_schema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'fellow' => [ 'type' => 'string' ],
                'public' => [ 'type' => 'string' ],
            ],
        ];
    }

    public static function missing_fields_schema(): array {
        return [
            'type'  => 'array',
            'items' => [
                'type'       => 'object',
                'properties' => [
                    'item_id'    => [ 'type' => 'integer' ],
                    'item_title' => [ 'type' => 'string' ],
                    'field'      => [ 'type' => 'string' ],
                    'label'      => [ 'type' => 'string' ],
                    'reason'     => [ 'type' => 'string' ],
                ],
            ],
        ];
    }

    public static function from_term( $term, ?int $segments_user_id = null ): ?self {
        if ( is_numeric( $term ) ) {
            $term = get_term( (int) $term, 'travel_app_trip' );
        }

        if ( ! $term || is_wp_error( $term ) ) {
            return null;
        }

        return new self( $term, $segments_user_id );
    }

    public static function for_user( int $user_id ): array {
        if ( $user_id <= 0 ) {
            return [];
        }

        return self::for_user_ids( [ $user_id ] );
    }

    private static function for_user_ids( array $user_ids ): array {
        $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static function( int $id ): bool {
            return $id > 0;
        } ) ) );

        if ( empty( $user_ids ) ) {
            return [];
        }

        $string_ids = array_map( 'strval', $user_ids );
        if ( isset( $GLOBALS['wpdb'] ) ) {
            global $wpdb;
            $placeholders = implode( ',', array_fill( 0, count( $string_ids ), '%s' ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Direct indexed join avoids get_terms multi-query hydration for trip listings.
            $term_rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT t.term_id, t.name, tt.term_taxonomy_id FROM {$wpdb->terms} AS t INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = t.term_id INNER JOIN {$wpdb->termmeta} AS tm ON tm.term_id = t.term_id WHERE tt.taxonomy = 'travel_app_trip' AND tm.meta_key IN ('_travel_app_user_id', '_travel_app_editor_user_ids') AND tm.meta_value IN ({$placeholders})", ...$string_ids ) );
            if ( empty( $term_rows ) || ! is_array( $term_rows ) ) {
                return [];
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Subquery fetches trip termmeta in numeric tuples without sorting by meta_id.
            $meta_rows = $wpdb->get_results( $wpdb->prepare( "SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id IN (SELECT tm.term_id FROM {$wpdb->termmeta} AS tm INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = tm.term_id WHERE tt.taxonomy = 'travel_app_trip' AND tm.meta_key IN ('_travel_app_user_id', '_travel_app_editor_user_ids') AND tm.meta_value IN ({$placeholders}))", ...$string_ids ), ARRAY_N );
            $meta_by_term = [];
            if ( is_array( $meta_rows ) ) {
                foreach ( $meta_rows as $meta_row ) {
                    $tid = (int) $meta_row[0];
                    $key = (string) $meta_row[1];
                    if ( ! isset( $meta_by_term[ $tid ][ $key ] ) ) {
                        $meta_by_term[ $tid ][ $key ] = $meta_row[2];
                    }
                }
            }

            $trips = [];
            foreach ( $term_rows as $term_row ) {
                $tid = (int) $term_row->term_id;
                $trips[ $tid ] = new self( $term_row, null, $meta_by_term[ $tid ] ?? [] );
            }

            $trips = array_values( $trips );
            usort( $trips, static function( self $a, self $b ): int {
                return strcmp( $b->starts_at, $a->starts_at );
            } );

            return $trips;
        }

        $compare = 1 === count( $string_ids ) ? '=' : 'IN';
        $value = 1 === count( $string_ids ) ? $string_ids[0] : $string_ids;

        $meta_query = [
            'relation' => 'OR',
            [
                'key'     => '_travel_app_user_id',
                'value'   => $value,
                'compare' => $compare,
            ],
            [
                'key'     => '_travel_app_editor_user_ids',
                'value'   => $value,
                'compare' => $compare,
            ],
        ];

        $terms = get_terms( [
            'taxonomy'   => 'travel_app_trip',
            'hide_empty' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Trip editor relationships are stored in term meta so trips remain WordPress taxonomy terms.
            'meta_query' => $meta_query,
        ] );

        if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
            return [];
        }

        $trips = [];
        foreach ( $terms as $term ) {
            $trip = new self( $term );
            $trips[ $trip->id ] = $trip;
        }

        $trips = array_values( $trips );
        usort( $trips, static function( self $a, self $b ): int {
            return strcmp( $b->starts_at, $a->starts_at );
        } );

        return $trips;
    }

    public static function for_current_user(): array {
        if ( ! is_user_logged_in() ) {
            return [];
        }

        $user_ids = [ get_current_user_id() ];
        $global_editor_owner_ids = App::get_instance()->get_global_editor_owner_ids_for_user();
        if ( ! empty( $global_editor_owner_ids ) ) {
            $user_ids = array_merge( $user_ids, $global_editor_owner_ids );
        }

        return self::for_user_ids( $user_ids );
    }

    public static function get( int $trip_id ): ?self {
        if ( $trip_id <= 0 ) {
            return null;
        }

        $term = get_term( $trip_id, 'travel_app_trip' );
        if ( ! $term || is_wp_error( $term ) ) {
            return null;
        }

        return new self( $term );
    }

    public static function get_owner_id( int $trip_id ): int {
        return (int) get_term_meta( $trip_id, '_travel_app_user_id', true );
    }

    public function owner_id(): int {
        return $this->owner_id;
    }

    public function term_taxonomy_id(): int {
        return $this->term_taxonomy_id;
    }

    public function with_segments_user_id( ?int $user_id ): self {
        if ( $this->segments_user_id === $user_id ) {
            return $this;
        }

        $copy = clone $this;
        $copy->segments_user_id = $user_id;

        return $copy;
    }

    public static function is_active_data( array $trip_data, ?string $today = null ): bool {
        $today = $today ?: ( function_exists( 'current_time' ) ? current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
        $starts = (string) ( $trip_data['starts_at'] ?? '' );
        $ends = (string) ( $trip_data['ends_at'] ?? '' );

        if ( '' === $starts ) {
            return false;
        }

        return $starts <= $today && ( '' === $ends || $ends >= $today );
    }

    public static function matches_status( array $trip_data, string $status, string $today ): bool {
        $starts = (string) ( $trip_data['starts_at'] ?? '' );
        $ends = (string) ( $trip_data['ends_at'] ?? '' );
        $current = self::is_active_data( $trip_data, $today );
        $upcoming = '' !== $starts && $starts > $today;

        switch ( $status ) {
            case 'all':
                return true;
            case 'current':
                return $current;
            case 'upcoming':
                return $upcoming;
            case 'current-or-upcoming':
                return $current || $upcoming;
            case 'past':
                return '' !== $ends && $ends < $today;
        }

        return false;
    }

    public function is_active( ?string $today = null ): bool {
        return self::is_active_data( [
            'starts_at' => $this->starts_at,
            'ends_at'   => $this->ends_at,
        ], $today );
    }

    public function to_array( bool $include_segments = true, bool $include_attachments = true, bool $include_previews = true ): array {
        $segments = $include_segments
            ? array_map( static function( ItineraryItem $item ): array {
                return $item->to_array();
            }, ItineraryItem::get_for_trip( $this->id, $this->segments_user_id, $include_attachments, $include_previews, $this->term_taxonomy_id() ) )
            : [];
        $owner_id = $this->owner_id();
        $owner = $owner_id > 0 ? get_user_by( 'id', $owner_id ) : false;

        $trip = [
            'id'           => $this->id,
            'title'        => $this->title,
            'starts_at'    => $this->starts_at,
            'ends_at'      => $this->ends_at,
            'parser'       => $this->parser,
            'parser_error' => $this->parser_error,
            'owner_id'     => $owner_id,
            'owner_name'   => $owner ? (string) $owner->display_name : '',
            'is_active'    => $this->is_active(),
        ];
        if ( $include_segments ) {
            $trip['segments'] = $segments;
            $trip['segment_count'] = count( $segments );
        }

        return $trip;
    }

    public function to_summary_array(): array {
        return [
            'id'            => $this->id,
            'title'         => $this->title,
            'starts_at'     => $this->starts_at,
            'ends_at'       => $this->ends_at,
            'is_active'     => $this->is_active(),
            'segment_count' => ItineraryItem::count_for_trip( $this->id ),
        ];
    }

    public function to_ability_array( callable $share_url_callback ): array {
        $trip = $this->to_array();
        $trip['url'] = home_url( '/travel-app/trip/' . $this->id . '/' );
        $trip['share_urls'] = [
            'fellow' => (string) $share_url_callback( $this->id, 'fellow' ),
            'public' => (string) $share_url_callback( $this->id, 'public' ),
        ];
        $trip['missing_fields'] = $this->missing_fields( $trip );

        return $trip;
    }

    public static function normalize_parser_error( $error ): array {
        if ( ! is_array( $error ) ) {
            return [];
        }

        $code = sanitize_key( (string) ( $error['code'] ?? '' ) );
        $message = sanitize_text_field( (string) ( $error['message'] ?? '' ) );
        if ( '' === $code && '' === $message ) {
            return [];
        }

        return [
            'code'    => $code,
            'message' => $message,
        ];
    }

    public function missing_fields( ?array $trip = null ): array {
        $trip = $trip ?? $this->to_array();
        $parser = (string) ( $trip['parser'] ?? '' );
        $parser_error = isset( $trip['parser_error'] ) && is_array( $trip['parser_error'] ) ? $trip['parser_error'] : [];
        $parser_error_code = (string) ( $parser_error['code'] ?? '' );
        $parser_error_message = (string) ( $parser_error['message'] ?? '' );
        $reason = __( 'No value is saved for this field.', 'travel-app' );

        if ( '' !== $parser ) {
            $reason = __( 'The parser did not find a value for this field in the imported text.', 'travel-app' );
        }

        if ( '' !== $parser_error_code || '' !== $parser_error_message ) {
            $reason = trim(
                sprintf(
                    /* translators: 1: parser error code, 2: parser error message. */
                    __( 'The parser reported %1$s %2$s, and no value was saved for this field.', 'travel-app' ),
                    $parser_error_code,
                    $parser_error_message
                )
            );
        }

        $field_labels = [
            'title'        => __( 'Title', 'travel-app' ),
            'date'         => __( 'Start Date', 'travel-app' ),
            'time'         => __( 'Start Time', 'travel-app' ),
            'location'     => __( 'Location', 'travel-app' ),
            'end_location' => __( 'End Location', 'travel-app' ),
        ];
        $report = [];

        foreach ( (array) ( $trip['segments'] ?? [] ) as $segment ) {
            if ( ! is_array( $segment ) ) {
                continue;
            }

            $fields = [ 'title', 'date', 'time', 'location' ];
            if ( in_array( (string) ( $segment['type'] ?? '' ), [ 'flight', 'train', 'car' ], true ) ) {
                $fields[] = 'end_location';
            }

            foreach ( $fields as $field ) {
                $value = trim( (string) ( $segment[ $field ] ?? '' ) );
                if ( 'title' === $field && __( 'Untitled item', 'travel-app' ) === $value ) {
                    $value = '';
                }

                if ( '' !== $value ) {
                    continue;
                }

                $report[] = [
                    'item_id'    => (int) ( $segment['id'] ?? 0 ),
                    'item_title' => (string) ( $segment['title'] ?? '' ),
                    'field'      => $field,
                    'label'      => (string) ( $field_labels[ $field ] ?? $field ),
                    'reason'     => $reason,
                ];
            }
        }

        return $report;
    }
}
