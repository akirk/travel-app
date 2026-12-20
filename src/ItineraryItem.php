<?php

namespace TravelApp;

class ItineraryItem {
    public const TYPES = [ 'flight', 'lodging', 'train', 'car', 'activity', 'other' ];

    public int $id;
    public string $type;
    public string $title;
    public string $date;
    public string $end_date;
    public string $time;
    public string $end_time;
    public string $starts_at_utc;
    public string $ends_at_utc;
    public string $timezone;
    public string $location;
    public string $end_location;
    public string $url;
    public string $app_url;
    public array $url_preview;
    public array $url_preview_debug;
    public array $attachments;
    public string $details;
    private int $trip_id;

    public function __construct( object $post, ?int $trip_id = null, bool $load_attachments = true, bool $load_previews = true, ?array $prefetched_attachments = null, ?string $trip_url_prefix = null, ?array $prefetched_meta = null ) {
        $this->id = (int) $post->ID;
        $this->trip_id = $trip_id ?? self::resolve_trip_id( $this->id );

        if ( null !== $prefetched_meta ) {
            $this->type = (string) ( $prefetched_meta['_travel_app_type'] ?? '' );
            $this->date = (string) ( $prefetched_meta['_travel_app_date'] ?? '' );
            $this->end_date = (string) ( $prefetched_meta['_travel_app_end_date'] ?? '' );
            $this->time = (string) ( $prefetched_meta['_travel_app_time'] ?? '' );
            $this->end_time = (string) ( $prefetched_meta['_travel_app_end_time'] ?? '' );
            $this->starts_at_utc = (string) ( $prefetched_meta['_travel_app_starts_at_utc'] ?? '' );
            $this->ends_at_utc = (string) ( $prefetched_meta['_travel_app_ends_at_utc'] ?? '' );
            $this->timezone = (string) ( $prefetched_meta['_travel_app_timezone'] ?? '' );
            $this->location = (string) ( $prefetched_meta['_travel_app_location'] ?? '' );
            $this->end_location = (string) ( $prefetched_meta['_travel_app_end_location'] ?? '' );
            $this->url = (string) ( $prefetched_meta['_travel_app_url'] ?? '' );
            $raw_preview = $prefetched_meta['_travel_app_url_preview'] ?? null;
            $raw_preview_debug = $prefetched_meta['_travel_app_url_preview_debug'] ?? null;
        } else {
            $meta = get_post_meta( $this->id );
            $meta = is_array( $meta ) ? $meta : [];
            $this->type = isset( $meta['_travel_app_type'][0] ) ? (string) $meta['_travel_app_type'][0] : '';
            $this->date = isset( $meta['_travel_app_date'][0] ) ? (string) $meta['_travel_app_date'][0] : '';
            $this->end_date = isset( $meta['_travel_app_end_date'][0] ) ? (string) $meta['_travel_app_end_date'][0] : '';
            $this->time = isset( $meta['_travel_app_time'][0] ) ? (string) $meta['_travel_app_time'][0] : '';
            $this->end_time = isset( $meta['_travel_app_end_time'][0] ) ? (string) $meta['_travel_app_end_time'][0] : '';
            $this->starts_at_utc = isset( $meta['_travel_app_starts_at_utc'][0] ) ? (string) $meta['_travel_app_starts_at_utc'][0] : '';
            $this->ends_at_utc = isset( $meta['_travel_app_ends_at_utc'][0] ) ? (string) $meta['_travel_app_ends_at_utc'][0] : '';
            $this->timezone = isset( $meta['_travel_app_timezone'][0] ) ? (string) $meta['_travel_app_timezone'][0] : '';
            $this->location = isset( $meta['_travel_app_location'][0] ) ? (string) $meta['_travel_app_location'][0] : '';
            $this->end_location = isset( $meta['_travel_app_end_location'][0] ) ? (string) $meta['_travel_app_end_location'][0] : '';
            $this->url = isset( $meta['_travel_app_url'][0] ) ? (string) $meta['_travel_app_url'][0] : '';
            $raw_preview = $meta['_travel_app_url_preview'][0] ?? null;
            $raw_preview_debug = $meta['_travel_app_url_preview_debug'][0] ?? null;
        }

        $this->title = (string) $post->post_title;
        if ( $this->trip_id ) {
            $prefix = null !== $trip_url_prefix ? $trip_url_prefix : home_url( '/travel-app/trip/' );
            $this->app_url = $prefix . $this->trip_id . '/#segment-' . $this->id;
        } else {
            $this->app_url = '';
        }
        $this->url_preview = ( $load_previews && null !== $raw_preview )
            ? UrlPreviewService::format_stored_preview( maybe_unserialize( $raw_preview ) )
            : [];
        $this->url_preview_debug = ( $load_previews && null !== $raw_preview_debug )
            ? UrlPreviewService::format_stored_preview_debug( maybe_unserialize( $raw_preview_debug ) )
            : [];
        if ( null !== $prefetched_attachments ) {
            $this->attachments = $prefetched_attachments;
        } else {
            $this->attachments = $load_attachments ? $this->attachments() : [];
        }
        $this->details = (string) $post->post_content;
    }

    public static function schema(): array {
        return [
            'type'       => 'object',
            'properties' => self::schema_properties(),
        ];
    }

    public static function array_schema(): array {
        return [
            'type'  => 'array',
            'items' => self::schema(),
        ];
    }

    public static function input_schema(): array {
        return [
            'type'                 => 'object',
            'properties'           => self::input_schema_properties(),
            'additionalProperties' => false,
        ];
    }

    private static function field_definitions(): array {
        return [
            'id'                => [
                'schema' => [ 'type' => 'integer', 'description' => 'Itinerary item ID. Use with travel-app/get-itinerary-item, travel-app/update-itinerary-item, or travel-app/delete-itinerary-item.' ],
            ],
            'type'              => [
                'schema' => [ 'type' => 'string', 'enum' => self::TYPES, 'description' => 'Kind of itinerary item.' ],
            ],
            'title'             => [
                'schema' => [ 'type' => 'string', 'description' => 'User-visible item title, often the flight number, hotel name, train, car booking, activity, or venue.' ],
            ],
            'date'              => [
                'schema' => [ 'type' => 'string', 'description' => 'Start date in YYYY-MM-DD format.' ],
            ],
            'end_date'          => [
                'schema' => [ 'type' => 'string', 'description' => 'End date in YYYY-MM-DD format when known.' ],
            ],
            'time'              => [
                'schema' => [ 'type' => 'string', 'description' => 'Start time in local 24-hour HH:MM format when known.' ],
            ],
            'end_time'          => [
                'schema' => [ 'type' => 'string', 'description' => 'End time in local 24-hour HH:MM format when known.' ],
            ],
            'starts_at_utc'     => [
                'schema' => [ 'type' => 'string', 'description' => 'UTC start timestamp from the booking or calendar source when known.' ],
            ],
            'ends_at_utc'       => [
                'schema' => [ 'type' => 'string', 'description' => 'UTC end timestamp from the booking or calendar source when known.' ],
            ],
            'timezone'          => [
                'schema' => [ 'type' => 'string', 'description' => 'IANA timezone when known, such as Europe/Berlin.' ],
            ],
            'location'          => [
                'schema' => [ 'type' => 'string', 'description' => 'Start location, hotel, venue, airport code, station, address, or city.' ],
            ],
            'end_location'      => [
                'schema' => [ 'type' => 'string', 'description' => 'Destination location for transport items, such as an arrival airport code or station.' ],
            ],
            'url'               => [
                'schema' => [ 'type' => 'string', 'description' => 'Booking, map, source, or reference URL saved on the itinerary item.' ],
            ],
            'app_url'           => [
                'schema' => [ 'type' => 'string', 'description' => 'Travel App URL for this itinerary item.' ],
                'input'  => false,
            ],
            'details'           => [
                'schema' => [ 'type' => 'string', 'description' => 'Short overview-useful notes, excluding confirmation codes and payment details when imported cleanly.' ],
            ],
            'url_preview'       => [
                'schema' => self::url_preview_schema(),
                'input'  => false,
            ],
            'url_preview_debug' => [
                'schema' => self::url_preview_schema(),
                'input'  => false,
            ],
            'attachments'       => [
                'schema' => self::attachments_schema(),
                'input'  => false,
            ],
        ];
    }

    private static function schema_properties(): array {
        return array_map( static function( array $definition ): array {
            return $definition['schema'];
        }, self::field_definitions() );
    }

    private static function input_schema_properties(): array {
        $properties = [];
        foreach ( self::field_definitions() as $field => $definition ) {
            if ( false === ( $definition['input'] ?? true ) || 'id' === $field ) {
                continue;
            }

            $properties[ $field ] = $definition['schema'];
        }

        return $properties;
    }

    private static function url_preview_schema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'title'       => [ 'type' => 'string' ],
                'description' => [ 'type' => 'string' ],
                'image'       => [ 'type' => 'string' ],
                'site_name'   => [ 'type' => 'string' ],
                'url'         => [ 'type' => 'string' ],
            ],
        ];
    }

    private static function attachments_schema(): array {
        return [
            'type'  => 'array',
            'items' => [
                'type'       => 'object',
                'properties' => [
                    'id'       => [ 'type' => 'integer' ],
                    'title'    => [ 'type' => 'string' ],
                    'filename' => [ 'type' => 'string' ],
                    'mime'     => [ 'type' => 'string' ],
                    'size'     => [ 'type' => 'string' ],
                    'url'      => [ 'type' => 'string' ],
                ],
            ],
        ];
    }

    public static function normalize( $segment ): array {
        $segment = is_array( $segment ) ? $segment : [];
        $type = sanitize_key( (string) ( $segment['type'] ?? 'other' ) );
        if ( 'hotel' === $type ) {
            $type = 'lodging';
        }
        $date = sanitize_text_field( (string) ( $segment['date'] ?? '' ) );
        $end_date = sanitize_text_field( (string) ( $segment['end_date'] ?? '' ) );
        $end_time = sanitize_text_field( (string) ( $segment['end_time'] ?? '' ) );
        if ( '' === $end_date && '' !== $end_time ) {
            $end_date = $date;
        }

        return [
            'type'          => in_array( $type, self::TYPES, true ) ? $type : 'other',
            'title'         => sanitize_text_field( (string) ( $segment['title'] ?? '' ) ),
            'date'          => $date,
            'end_date'      => $end_date,
            'time'          => sanitize_text_field( (string) ( $segment['time'] ?? '' ) ),
            'end_time'      => $end_time,
            'starts_at_utc' => sanitize_text_field( (string) ( $segment['starts_at_utc'] ?? '' ) ),
            'ends_at_utc'   => sanitize_text_field( (string) ( $segment['ends_at_utc'] ?? '' ) ),
            'timezone'      => sanitize_text_field( (string) ( $segment['timezone'] ?? '' ) ),
            'location'      => sanitize_text_field( (string) ( $segment['location'] ?? '' ) ),
            'end_location'  => sanitize_text_field( (string) ( $segment['end_location'] ?? '' ) ),
            'url'           => esc_url_raw( (string) ( $segment['url'] ?? '' ) ),
            'url_preview'   => ( new UrlPreviewService() )->normalize_preview( $segment['url_preview'] ?? [] ),
            'details'       => sanitize_textarea_field( (string) ( $segment['details'] ?? '' ) ),
        ];
    }

    /**
     * Maps the segment fields of an admin-post request onto a segment array.
     *
     * The nonce is verified by the App handler that calls this - the sniff
     * cannot see across the call - and every field is unslashed and sanitized
     * below.
     *
     * phpcs:disable WordPress.Security.NonceVerification.Missing
     */
    public static function from_request(): array {
        return [
            'type'         => isset( $_POST['segment_type'] ) ? sanitize_key( wp_unslash( $_POST['segment_type'] ) ) : 'other',
            'title'        => isset( $_POST['segment_title'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_title'] ) ) : '',
            'date'         => isset( $_POST['segment_date'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_date'] ) ) : '',
            'end_date'     => isset( $_POST['segment_end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_end_date'] ) ) : '',
            'time'         => isset( $_POST['segment_time'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_time'] ) ) : '',
            'end_time'     => isset( $_POST['segment_end_time'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_end_time'] ) ) : '',
            'location'     => isset( $_POST['segment_location'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_location'] ) ) : '',
            'end_location' => isset( $_POST['segment_end_location'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_end_location'] ) ) : '',
            'url'          => isset( $_POST['segment_url'] ) ? esc_url_raw( wp_unslash( $_POST['segment_url'] ) ) : '',
            'url_preview'  => self::url_preview_from_request(),
            'details'      => isset( $_POST['segment_details'] ) ? sanitize_textarea_field( wp_unslash( $_POST['segment_details'] ) ) : '',
        ];
    }

    public static function url_preview_from_request(): array {
        return [
            'title'       => isset( $_POST['segment_url_preview_title'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_url_preview_title'] ) ) : '',
            'description' => isset( $_POST['segment_url_preview_description'] ) ? sanitize_text_field( wp_unslash( $_POST['segment_url_preview_description'] ) ) : '',
            'image'       => isset( $_POST['segment_url_preview_image'] ) ? esc_url_raw( wp_unslash( $_POST['segment_url_preview_image'] ) ) : '',
        ];
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    public static function get_user_item( int $trip_id, int $item_id ): ?self {
        if ( ! current_user_can( 'read_travel_app_trip', $trip_id ) || $item_id <= 0 ) {
            return null;
        }

        $post = get_post( $item_id );
        if ( ! $post || 'travel_app_item' !== $post->post_type ) {
            return null;
        }

        if ( 'trash' === $post->post_status || ! has_term( $trip_id, 'travel_app_trip', $post ) ) {
            return null;
        }

        return new self( $post, $trip_id );
    }

    public static function get_for_trip( int $trip_id, ?int $user_id = null, bool $load_attachments = true, bool $load_previews = true, ?int $term_taxonomy_id = null ): array {
        $use_tt_id = null !== $term_taxonomy_id && $term_taxonomy_id > 0;
        if ( $use_tt_id && isset( $GLOBALS['wpdb'] ) ) {
            $grouped = self::fetch_by_term_taxonomy_ids( [ $term_taxonomy_id => $trip_id ], $load_attachments, $load_previews, true );
            return $grouped[ $trip_id ] ?? [];
        }

        $posts = get_posts( [
            'post_type'              => 'travel_app_item',
            'post_status'            => [ 'private', 'publish', 'draft' ],
            'posts_per_page'         => -1,
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            'orderby'                => 'meta_value',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Itinerary order is stored as post meta so items remain normal WordPress posts.
            'meta_key'               => '_travel_app_sort',
            'order'                  => 'ASC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Items are attached to the trip taxonomy; this is the canonical WordPress relationship query.
            'tax_query'              => [
                [
                    'taxonomy' => 'travel_app_trip',
                    'field'    => $use_tt_id ? 'term_taxonomy_id' : 'term_id',
                    'terms'    => [ $use_tt_id ? $term_taxonomy_id : $trip_id ],
                ],
            ],
        ] );

        if ( empty( $posts ) ) {
            return [];
        }

        $attachments_by_parent = $load_attachments ? self::attachments_for_posts( $posts ) : null;
        $trip_url_prefix = home_url( '/travel-app/trip/' );

        return array_values( array_map( static function( \WP_Post $post ) use ( $trip_id, $load_attachments, $load_previews, $attachments_by_parent, $trip_url_prefix ): self {
            $prefetched = null !== $attachments_by_parent ? ( $attachments_by_parent[ (int) $post->ID ] ?? [] ) : null;
            return new self( $post, $trip_id, $load_attachments, $load_previews, $prefetched, $trip_url_prefix );
        }, $posts ) );
    }

    /**
     * Batch-load itinerary items for multiple trips in a single query.
     *
     * @param int[] $trip_ids         Trip term IDs.
     * @param bool  $load_attachments Whether to load item attachments.
     * @param bool  $load_previews    Whether to load URL preview metadata.
     * @param array $tt_id_to_trip_id Optional map of term_taxonomy_id => trip_id.
     * @return array<int,self[]> Items indexed by trip ID.
     */
    public static function get_for_trips( array $trip_ids, bool $load_attachments = false, bool $load_previews = false, array $tt_id_to_trip_id = [] ): array {
        $trip_ids = array_values( array_unique( array_filter( array_map( 'intval', $trip_ids ), static function( int $id ): bool {
            return $id > 0;
        } ) ) );

        if ( empty( $trip_ids ) ) {
            return [];
        }

        $grouped = array_fill_keys( $trip_ids, [] );
        if ( ! empty( $tt_id_to_trip_id ) && isset( $GLOBALS['wpdb'] ) ) {
            $fetched = self::fetch_by_term_taxonomy_ids( $tt_id_to_trip_id, $load_attachments, $load_previews );
            foreach ( $fetched as $tid => $items ) {
                if ( isset( $grouped[ $tid ] ) ) {
                    $grouped[ $tid ] = $items;
                }
            }
            return $grouped;
        }

        $trip_lookup = array_flip( $trip_ids );
        $posts = get_posts( [
            'post_type'              => 'travel_app_item',
            'post_status'            => [ 'private', 'publish', 'draft' ],
            'posts_per_page'         => -1,
            'no_found_rows'          => true,
            'update_post_term_cache' => true,
            'update_post_meta_cache' => true,
            'orderby'                => 'meta_value',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Itinerary order is stored as post meta so items remain normal WordPress posts.
            'meta_key'               => '_travel_app_sort',
            'order'                  => 'ASC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Items are attached to the trip taxonomy; this is the canonical WordPress relationship query.
            'tax_query'              => [
                [
                    'taxonomy' => 'travel_app_trip',
                    'field'    => 'term_id',
                    'terms'    => $trip_ids,
                ],
            ],
        ] );

        if ( empty( $posts ) ) {
            return $grouped;
        }

        $attachments_by_parent = $load_attachments ? self::attachments_for_posts( $posts ) : null;
        $trip_url_prefix = home_url( '/travel-app/trip/' );

        foreach ( $posts as $post ) {
            $terms = get_the_terms( $post->ID, 'travel_app_trip' );
            if ( ! is_array( $terms ) ) {
                continue;
            }

            $prefetched = null !== $attachments_by_parent ? ( $attachments_by_parent[ (int) $post->ID ] ?? [] ) : null;
            foreach ( $terms as $term ) {
                $tid = (int) $term->term_id;
                if ( isset( $trip_lookup[ $tid ] ) ) {
                    $grouped[ $tid ][] = new self( $post, $tid, $load_attachments, $load_previews, $prefetched, $trip_url_prefix );
                }
            }
        }

        return $grouped;
    }

    /**
     * Fetch itinerary items directly by term_taxonomy_id without WP_Post/term-cache hydration or postmeta filesorts.
     *
     * @param array<int,int> $tt_id_to_trip_id Map of term_taxonomy_id => trip_id.
     * @param bool           $load_attachments Whether to load item attachments.
     * @param bool           $load_previews    Whether to load URL preview metadata.
     * @param bool           $prime_meta_cache Whether to populate WP's post_meta object cache for downstream lookups.
     * @return array<int,self[]> Items indexed by trip ID, sorted by _travel_app_sort ascending.
     */
    private static function fetch_by_term_taxonomy_ids( array $tt_id_to_trip_id, bool $load_attachments, bool $load_previews, bool $prime_meta_cache = false ): array {
        global $wpdb;

        $tt_ids = array_values( array_unique( array_filter( array_map( 'intval', array_keys( $tt_id_to_trip_id ) ), static function( int $id ): bool {
            return $id > 0;
        } ) ) );

        if ( empty( $tt_ids ) ) {
            return [];
        }

        $tt_placeholders = implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Direct indexed join fetches only needed columns and avoids WP_Query postmeta joins and filesorts.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, p.post_content, tr.term_taxonomy_id FROM {$wpdb->posts} AS p INNER JOIN {$wpdb->term_relationships} AS tr ON tr.object_id = p.ID WHERE tr.term_taxonomy_id IN ({$tt_placeholders}) AND p.post_type = 'travel_app_item' AND p.post_status IN ('private', 'publish', 'draft')", ...$tt_ids ) );

        if ( empty( $rows ) || ! is_array( $rows ) ) {
            return [];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Subquery keeps the SQL small while still probing postmeta by post_id without sorting by meta_id.
        $meta_rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$tt_placeholders}))", ...$tt_ids ), ARRAY_N );

        $meta_by_post = [];
        $cache_by_post = $prime_meta_cache ? [] : null;
        if ( is_array( $meta_rows ) ) {
            foreach ( $meta_rows as $meta_row ) {
                $pid = (int) $meta_row[0];
                $key = (string) $meta_row[1];
                if ( ! isset( $meta_by_post[ $pid ][ $key ] ) ) {
                    $meta_by_post[ $pid ][ $key ] = $meta_row[2];
                }
                if ( null !== $cache_by_post ) {
                    $cache_by_post[ $pid ][ $key ][] = $meta_row[2];
                }
            }
        }

        if ( null !== $cache_by_post && function_exists( 'wp_cache_add' ) ) {
            foreach ( $rows as $row ) {
                $pid = (int) $row->ID;
                wp_cache_add( $pid, $cache_by_post[ $pid ] ?? [], 'post_meta' );
            }
        }

        $sorted_rows_by_trip = [];
        foreach ( $rows as $row ) {
            $pid = (int) $row->ID;
            if ( ! isset( $meta_by_post[ $pid ]['_travel_app_sort'] ) ) {
                continue;
            }
            $tt_id = (int) $row->term_taxonomy_id;
            if ( ! isset( $tt_id_to_trip_id[ $tt_id ] ) ) {
                continue;
            }
            $tid = (int) $tt_id_to_trip_id[ $tt_id ];
            $sorted_rows_by_trip[ $tid ][] = [
                'row'  => $row,
                'sort' => (string) $meta_by_post[ $pid ]['_travel_app_sort'],
                'id'   => $pid,
            ];
        }

        $attachments_by_parent = $load_attachments ? self::attachments_for_term_taxonomy_ids( $tt_ids ) : null;
        $trip_url_prefix = home_url( '/travel-app/trip/' );
        $grouped = [];

        foreach ( $sorted_rows_by_trip as $tid => $entries ) {
            usort( $entries, static function( array $a, array $b ): int {
                return strcmp( $a['sort'], $b['sort'] ) ?: ( $a['id'] <=> $b['id'] );
            } );

            $items = [];
            foreach ( $entries as $entry ) {
                $pid = $entry['id'];
                $prefetched_attachments = null !== $attachments_by_parent ? ( $attachments_by_parent[ $pid ] ?? [] ) : [];
                $items[] = new self( $entry['row'], $tid, $load_attachments, $load_previews, $prefetched_attachments, $trip_url_prefix, $meta_by_post[ $pid ] );
            }
            $grouped[ $tid ] = $items;
        }

        return $grouped;
    }

    public static function count_for_trip( int $trip_id ): int {
        $post_ids = get_posts( [
            'post_type'              => 'travel_app_item',
            'post_status'            => [ 'private', 'publish', 'draft' ],
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Items are attached to the trip taxonomy; this is the canonical WordPress relationship query.
            'tax_query'              => [
                [
                    'taxonomy' => 'travel_app_trip',
                    'field'    => 'term_id',
                    'terms'    => [ $trip_id ],
                ],
            ],
        ] );

        return is_array( $post_ids ) ? count( $post_ids ) : 0;
    }

    public static function get_user_attachment( int $trip_id, int $item_id, int $attachment_id ) {
        $item = self::get_user_item( $trip_id, $item_id );
        if ( ! $item || $attachment_id <= 0 ) {
            return null;
        }

        $attachment = get_post( $attachment_id );
        if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
            return null;
        }

        if ( (int) $attachment->post_parent !== $item->id ) {
            return null;
        }

        return $attachment;
    }

    public function to_array(): array {
        return $this->base_array();
    }

    private static function resolve_trip_id( int $post_id ): int {
        $trip_ids = wp_get_object_terms( $post_id, 'travel_app_trip', [ 'fields' => 'ids' ] );

        return ! is_wp_error( $trip_ids ) && ! empty( $trip_ids ) ? (int) $trip_ids[0] : 0;
    }

    private static function attachments_for_term_taxonomy_ids( array $tt_ids ): array {
        if ( empty( $tt_ids ) || ! isset( $GLOBALS['wpdb'] ) ) {
            return [];
        }

        global $wpdb;
        $tt_placeholders = implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Subquery avoids large post_parent IN lists when loading attachments for a trip's items.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit' AND post_parent IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$tt_placeholders})) ORDER BY post_date DESC", ...$tt_ids ) );

        if ( empty( $rows ) || ! is_array( $rows ) ) {
            return [];
        }

        $attachments = [];
        $attachment_ids = [];
        foreach ( $rows as $row ) {
            $post = new \WP_Post( $row );
            $attachments[] = $post;
            $attachment_ids[] = (int) $post->ID;
            if ( function_exists( 'wp_cache_add' ) ) {
                wp_cache_add( (int) $post->ID, $row, 'posts' );
            }
        }

        if ( function_exists( 'update_meta_cache' ) ) {
            update_meta_cache( 'post', $attachment_ids );
        }

        $grouped = [];
        foreach ( $attachments as $attachment ) {
            $parent_id = (int) $attachment->post_parent;
            $grouped[ $parent_id ][] = self::format_attachment( $attachment );
        }

        return $grouped;
    }

    private static function attachments_for_posts( array $posts ): array {
        $post_ids = array_values( array_filter( array_map( static function( \WP_Post $post ): int {
            return (int) $post->ID;
        }, $posts ) ) );

        if ( empty( $post_ids ) ) {
            return [];
        }

        $attachments = get_posts( [
            'post_parent__in'        => $post_ids,
            'post_type'              => 'attachment',
            'post_status'            => 'inherit',
            'posts_per_page'         => -1,
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            'orderby'                => 'date',
            'order'                  => 'DESC',
        ] );

        if ( empty( $attachments ) || ! is_array( $attachments ) ) {
            return [];
        }

        $grouped = [];
        foreach ( $attachments as $attachment ) {
            $parent_id = (int) $attachment->post_parent;
            $grouped[ $parent_id ][] = self::format_attachment( $attachment );
        }

        return $grouped;
    }

    private static function format_attachment( \WP_Post $attachment ): array {
        $file = get_attached_file( $attachment->ID );
        $size = $file && file_exists( $file ) ? size_format( filesize( $file ) ) : '';

        return [
            'id'       => (int) $attachment->ID,
            'title'    => (string) get_the_title( $attachment ),
            'filename' => wp_basename( (string) $file ),
            'mime'     => (string) get_post_mime_type( $attachment ),
            'size'     => $size,
            'url'      => (string) wp_get_attachment_url( $attachment->ID ),
        ];
    }

    public function attachments(): array {
        $attachments = get_children( [
            'post_parent'    => $this->id,
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ] );

        if ( empty( $attachments ) || ! is_array( $attachments ) ) {
            return [];
        }

        return array_values( array_map( [ self::class, 'format_attachment' ], $attachments ) );
    }

    private function base_array(): array {
        return [
            'id'                => $this->id,
            'type'              => $this->type,
            'title'             => $this->title,
            'date'              => $this->date,
            'end_date'          => $this->end_date,
            'time'              => $this->time,
            'end_time'          => $this->end_time,
            'starts_at_utc'     => $this->starts_at_utc,
            'ends_at_utc'       => $this->ends_at_utc,
            'timezone'          => $this->timezone,
            'location'          => $this->location,
            'end_location'      => $this->end_location,
            'url'               => $this->url,
            'app_url'           => $this->app_url,
            'details'           => $this->details,
            'url_preview'       => $this->url_preview,
            'url_preview_debug' => $this->url_preview_debug,
            'attachments'       => $this->attachments,
        ];
    }
}
