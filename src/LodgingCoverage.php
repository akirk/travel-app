<?php

namespace TravelApp;

class LodgingCoverage {
    public static function analyze( array $trip_data, array $segments ): array {
        $required_nights = self::required_nights(
            (string) ( $trip_data['starts_at'] ?? '' ),
            (string) ( $trip_data['ends_at'] ?? '' )
        );
        $covered_nights = self::covered_nights( $segments );
        $missing_nights = [];
        foreach ( $required_nights as $night ) {
            if ( empty( $covered_nights[ $night ] ) ) {
                $missing_nights[] = $night;
            }
        }
        $timeline_segments = self::timeline_segments( $segments );

        $night_locations = self::resolve_night_locations( $required_nights, $timeline_segments );
        $covered_details = [];
        foreach ( $required_nights as $night ) {
            if ( empty( $covered_nights[ $night ] ) ) {
                continue;
            }

            $segment = $covered_nights[ $night ];
            $type = (string) ( $segment['type'] ?? '' );
            $location = trim( (string) ( $segment['location'] ?? '' ) );
            $end_location = trim( (string) ( $segment['end_location'] ?? '' ) );

            if ( ( 'flight' === $type || 'train' === $type ) && '' !== $end_location ) {
                $location = $end_location;
            }

            $covered_details[] = [
                'date'       => $night,
                'end_date'   => self::next_day( $night ),
                'item_id'    => (int) ( $segment['id'] ?? 0 ),
                'item_title' => (string) ( $segment['title'] ?? '' ),
                'item_type'  => $type,
                'location'   => '' !== $location ? $location : ( $night_locations[ $night ] ?? '' ),
            ];
        }

        $missing_details = [];
        foreach ( $missing_nights as $night ) {
            $missing_details[] = [
                'date'     => $night,
                'end_date' => self::next_day( $night ),
                'location' => $night_locations[ $night ] ?? '',
            ];
        }

        return [
            'required_nights'   => $required_nights,
            'covered_nights'    => array_keys( $covered_nights ),
            'covered_details'   => $covered_details,
            'missing_nights'    => $missing_nights,
            'missing_ranges'    => self::missing_ranges( $missing_nights ),
            'missing_details'   => $missing_details,
            'timeline_segments' => $timeline_segments,
        ];
    }

    public static function timeline_segments( array $segments ): array {
        $timeline_segments = [];
        $inbound_by_date = [];

        foreach ( $segments as $segment ) {
            $type = (string) ( $segment['type'] ?? '' );
            $date = (string) ( $segment['date'] ?? '' );
            $time = (string) ( $segment['time'] ?? '' );
            $end_date = (string) ( $segment['end_date'] ?? '' );
            $end_time = (string) ( $segment['end_time'] ?? '' );

            $segment['_index'] = (int) ( $segment['id'] ?? 0 );
            $segment['_sort']  = trim( $date . ' ' . $time );
            $timeline_segments[] = $segment;

            if ( ( 'flight' === $type || 'train' === $type ) && '' !== $end_date && '' !== $end_time ) {
                $arrival = $end_date . ' ' . $end_time;
                $after_travel = $arrival >= $segment['_sort'] ? $arrival : $segment['_sort'];
                if ( ! isset( $inbound_by_date[ $end_date ] ) || $after_travel > $inbound_by_date[ $end_date ] ) {
                    $inbound_by_date[ $end_date ] = $after_travel;
                }
            }

            if ( 'lodging' === $type && '' !== $end_date ) {
                $checkout_segment = $segment;
                $checkout_segment['date'] = $end_date;
                $checkout_segment['time'] = $end_time;
                $checkout_segment['title'] = (string) ( $segment['title'] ?? '' );
                $checkout_segment['end_date'] = '';
                $checkout_segment['_timeline_kind'] = 'checkout';
                $checkout_segment['_sort'] = trim( $end_date . ' ' . $end_time );
                $timeline_segments[] = $checkout_segment;
            } elseif ( 'car' === $type && '' !== $end_date ) {
                $return_segment = $segment;
                $return_segment['date'] = $end_date;
                $return_segment['time'] = $end_time;
                $return_segment['title'] = (string) ( $segment['title'] ?? '' );
                $return_segment['location'] = (string) ( ( $segment['end_location'] ?? '' ) ?: ( $segment['location'] ?? '' ) );
                $return_segment['end_date'] = '';
                $return_segment['end_location'] = '';
                $return_segment['_timeline_kind'] = 'return';
                $return_segment['_sort'] = trim( $end_date . ' ' . $end_time );
                $timeline_segments[] = $return_segment;
            }
        }

        // A hotel's opening time is a window, rather than a scheduled arrival.
        // Keep it behind same-day inbound travel without changing the booking.
        if ( ! empty( $inbound_by_date ) ) {
            foreach ( $timeline_segments as &$entry ) {
                if ( 'lodging' !== ( $entry['type'] ?? '' ) || isset( $entry['_timeline_kind'] ) ) {
                    continue;
                }

                $entry_date = (string) ( $entry['date'] ?? '' );
                if ( isset( $inbound_by_date[ $entry_date ] ) && $inbound_by_date[ $entry_date ] >= $entry['_sort'] ) {
                    $after_travel = $inbound_by_date[ $entry_date ];
                    $entry['_sort'] = $after_travel . ' lodging';
                    $entry['_timeline_time'] = substr( $after_travel, 11, 5 );
                }
            }
            unset( $entry );
        }

        usort( $timeline_segments, static function( array $a, array $b ): int {
            return strcmp( (string) ( $a['_sort'] ?? '' ), (string) ( $b['_sort'] ?? '' ) );
        } );

        return $timeline_segments;
    }

    private static function next_day( string $date ): string {
        $ts = strtotime( $date . ' 00:00:00 UTC' );
        return false !== $ts ? gmdate( 'Y-m-d', $ts + 86400 ) : '';
    }

    private static function required_nights( string $starts_at, string $ends_at ): array {
        if ( '' === $starts_at || '' === $ends_at ) {
            return [];
        }

        $start_ts = strtotime( $starts_at . ' 00:00:00 UTC' );
        $end_ts = strtotime( $ends_at . ' 00:00:00 UTC' );
        if ( false === $start_ts || false === $end_ts || $end_ts <= $start_ts ) {
            return [];
        }

        $required_nights = [];
        for ( $ts = $start_ts; $ts < $end_ts; $ts += 86400 ) {
            $required_nights[] = gmdate( 'Y-m-d', $ts );
        }

        return $required_nights;
    }

    private static function covered_nights( array $segments ): array {
        $covered_nights = [];

        foreach ( $segments as $segment ) {
            $type = (string) ( $segment['type'] ?? '' );
            if ( empty( $segment['end_date'] ) || ( 'lodging' !== $type && 'flight' !== $type && 'train' !== $type ) ) {
                continue;
            }

            if ( empty( $segment['date'] ) ) {
                continue;
            }

            $start_ts = strtotime( (string) $segment['date'] . ' 00:00:00 UTC' );
            $end_ts = strtotime( (string) $segment['end_date'] . ' 00:00:00 UTC' );
            if ( false === $start_ts || false === $end_ts || $end_ts <= $start_ts ) {
                continue;
            }

            for ( $ts = $start_ts; $ts < $end_ts; $ts += 86400 ) {
                $covered_nights[ gmdate( 'Y-m-d', $ts ) ] = $segment;
            }
        }

        return $covered_nights;
    }

    private static function missing_ranges( array $missing_nights ): array {
        $ranges = [];

        foreach ( $missing_nights as $missing_night ) {
            $last_range_index = count( $ranges ) - 1;
            if ( $last_range_index >= 0 && $missing_night === $ranges[ $last_range_index ]['end'] ) {
                $ranges[ $last_range_index ]['end'] = self::next_day( $missing_night );
                continue;
            }

            $end = self::next_day( $missing_night );
            if ( '' !== $end ) {
                $ranges[] = [
                    'start' => $missing_night,
                    'end'   => $end,
                ];
            }
        }

        return $ranges;
    }

    private static function resolve_night_locations( array $nights, array $timeline_segments ): array {
        if ( empty( $nights ) ) {
            return [];
        }

        $locations = [];
        $segment_count = count( $timeline_segments );
        $cursor = 0;
        $current_location = '';

        foreach ( $nights as $night ) {
            while ( $cursor < $segment_count ) {
                $segment = $timeline_segments[ $cursor ];
                $segment_date = substr( trim( (string) ( $segment['date'] ?? '' ) ), 0, 10 );
                if ( '' === $segment_date ) {
                    $cursor++;
                    continue;
                }
                if ( $segment_date > $night ) {
                    break;
                }

                $segment_location = trim( (string) ( $segment['location'] ?? '' ) );
                $segment_end_location = trim( (string) ( $segment['end_location'] ?? '' ) );
                $type = (string) ( $segment['type'] ?? '' );

                if ( ( 'flight' === $type || 'train' === $type || 'car' === $type ) && '' !== $segment_end_location ) {
                    $current_location = $segment_end_location;
                } elseif ( '' !== $segment_location ) {
                    $current_location = $segment_location;
                }

                $cursor++;
            }

            $locations[ $night ] = $current_location;
        }

        return $locations;
    }
}
