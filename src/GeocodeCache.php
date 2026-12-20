<?php
namespace TravelApp;

/** Coordinates stored with the itinerary item and its location text. */
class GeocodeCache {
    const META_KEY = '_travel_app_geocode_cache';
    const MAX_LOCATIONS = 500;
    const MAX_CANDIDATES = 5;

    /**
     * Locations differing only in case or spacing are the same place.
     */
    public static function normalize_location( string $location ): string {
        $location = preg_replace( '/\s+/u', ' ', $location );

        return trim( mb_strtolower( trim( (string) $location ), 'UTF-8' ), " \t\n\r\0\x0B," );
    }

    /**
     * Keeps only well-formed candidates: the browser sends these back, so the
     * coordinates, the ranking hint and the label all get checked here.
     *
     * @param mixed $candidates Candidate list as received.
     * @return array<int,array<string,mixed>>
     */
    public static function sanitize_candidates( $candidates ): array {
        if ( ! is_array( $candidates ) ) {
            return [];
        }

        $clean = [];
        foreach ( $candidates as $candidate ) {
            if ( ! is_array( $candidate ) || ! isset( $candidate['lat'], $candidate['lon'] ) ) {
                continue;
            }

            // Nominatim sends coordinates as strings, but anything not numeric would cast to
            // zero and put the waypoint in the Atlantic.
            if ( ! is_numeric( $candidate['lat'] ) || ! is_numeric( $candidate['lon'] ) ) {
                continue;
            }

            $lat = (float) $candidate['lat'];
            $lon = (float) $candidate['lon'];
            if ( ! is_finite( $lat ) || ! is_finite( $lon ) || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 ) {
                continue;
            }

            $importance = isset( $candidate['importance'] ) ? (float) $candidate['importance'] : 0.0;
            $importance = is_finite( $importance ) ? max( 0.0, min( 1.0, $importance ) ) : 0.0;

            $label = isset( $candidate['label'] ) ? (string) $candidate['label'] : '';
            // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Only reached when WordPress is not loaded, so wp_strip_all_tags() does not exist.
            $label = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $label ) : trim( strip_tags( $label ) );

            $clean[] = [
                'lat'        => round( $lat, 6 ),
                'lon'        => round( $lon, 6 ),
                'importance' => round( $importance, 4 ),
                'label'      => mb_substr( $label, 0, 200 ),
            ];

            if ( count( $clean ) >= self::MAX_CANDIDATES ) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Drops the least recently stored locations so one big itinerary cannot
     * grow the option without bound.
     *
     * @param array<string,array<string,mixed>> $cache
     * @return array<string,array<string,mixed>>
     */
    public static function prune( array $cache, int $max = self::MAX_LOCATIONS ): array {
        if ( count( $cache ) <= $max ) {
            return $cache;
        }

        uasort( $cache, static function( $a, $b ) {
            return ( (int) ( $b['time'] ?? 0 ) ) <=> ( (int) ( $a['time'] ?? 0 ) );
        } );

        return array_slice( $cache, 0, $max, true );
    }

    /**
     * Read only the endpoints included in this map (including public-share filtering).
     *
     * @param array<int,array<string,mixed>> $entries Route entries.
     * @return array<string,array<int,array<string,mixed>>>
     */
    public static function get_many( array $entries ): array {
        if ( function_exists( 'update_meta_cache' ) && ! empty( $entries ) ) {
            $item_ids = array_values( array_unique( array_filter( array_map( static function( array $entry ): int {
                return (int) ( $entry['id'] ?? 0 );
            }, $entries ) ) ) );
            if ( ! empty( $item_ids ) ) {
                update_meta_cache( 'post', $item_ids );
            }
        }

        $known = [];
        foreach ( $entries as $entry ) {
            $location = (string) ( $entry['location'] ?? '' );
            if ( isset( $known[ $location ] ) ) {
                continue;
            }
            $cache = get_post_meta( (int) $entry['id'], self::META_KEY, true );
            $field = ! empty( $entry['is_end'] ) ? 'end_location' : 'location';
            $record = is_array( $cache ) ? ( $cache[ $field ] ?? [] ) : [];
            if ( self::normalize_location( (string) ( $record['location'] ?? '' ) ) !== self::normalize_location( $location ) ) {
                continue;
            }
            $candidates = self::sanitize_candidates( $record['candidates'] ?? [] );
            if ( $candidates ) {
                $known[ $location ] = $candidates;
            }
        }
        return $known;
    }

    /**
     * Adds the given locations to a cache array, skipping the ones with nothing
     * usable in them, and prunes the result.
     *
     * @param array<string,array<string,mixed>>            $cache     Cache to add to.
     * @param array<string,array<int,array<string,mixed>>> $locations Candidates keyed by location.
     * @return array<string,array<string,mixed>>
     */
    public static function merge( array $cache, array $locations, int $time = 0 ): array {
        $time = $time ?: time();

        foreach ( $locations as $location => $candidates ) {
            $key = self::normalize_location( (string) $location );
            $candidates = is_array( $candidates ) ? self::sanitize_candidates( $candidates ) : [];

            if ( '' === $key || ! $candidates ) {
                continue;
            }

            $cache[ $key ] = [
                'candidates' => $candidates,
                'time'       => $time,
            ];
        }

        return self::prune( $cache );
    }

    /**
     * Cache results only for the item's current endpoint locations.
     *
     * @param array<string,array<int,array<string,mixed>>> $locations Lookup results.
     */
    public static function remember_item( ItineraryItem $item, array $locations ): void {
        $cache = get_post_meta( $item->id, self::META_KEY, true );
        $cache = is_array( $cache ) ? $cache : [];
        foreach ( [ 'location', 'end_location' ] as $field ) {
            $location = trim( $item->$field );
            if ( ! isset( $locations[ $location ] ) ) {
                continue;
            }
            $candidates = self::sanitize_candidates( $locations[ $location ] );
            if ( $candidates ) {
                $cache[ $field ] = [ 'location' => $location, 'candidates' => $candidates ];
            }
        }
        if ( $cache ) {
            update_post_meta( $item->id, self::META_KEY, $cache );
        }
    }
}
