<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are render-local state.
use TravelApp\App;
use TravelApp\ItineraryItem;
use TravelApp\LodgingCoverage;
use TravelApp\Parser\AiParser;
use TravelApp\Trip;

$travel_app = App::get_instance();
$trip_objects = Trip::for_current_user();
$trip_tt_ids = [];
$trips = [];
foreach ( $trip_objects as $trip_object ) {
    $trip_tt_ids[ $trip_object->id ] = $trip_object->term_taxonomy_id();
    $trips[] = $trip_object->to_array( false );
}
$imported   = $travel_app->get_query_arg_absint( 'imported' );
$deleted    = $travel_app->get_query_arg_absint( 'deleted' );
$error      = $travel_app->get_query_arg_key( 'travel_app_error' );
$shared_draft_key = $travel_app->get_query_arg_key( 'shared_draft' );
$shared_text = '' !== $shared_draft_key ? $travel_app->take_share_target_text( $shared_draft_key ) : '';
$quick_plan_draft_key = $travel_app->get_query_arg_key( 'quick_plan_draft' );
$quick_plan_draft = '' !== $quick_plan_draft_key ? $travel_app->get_quick_plan_draft( $quick_plan_draft_key ) : [];
$quick_plan_segment = isset( $quick_plan_draft['segment'] ) && is_array( $quick_plan_draft['segment'] ) ? $quick_plan_draft['segment'] : [];
$quick_plan_matches = isset( $quick_plan_draft['matches'] ) && is_array( $quick_plan_draft['matches'] ) ? $quick_plan_draft['matches'] : [];
$has_ai     = AiParser::is_available();
$has_ai_assistant = defined( 'AI_ASSISTANT_VERSION' ) || class_exists( '\AI_Assistant' );
$delegated_owner_options = $travel_app->get_delegated_trip_owner_options();
$demo_mode_enabled = $travel_app->is_demo_mode_enabled();
$is_playground = $travel_app->is_playground();
$all_trips_calendar_url = $is_playground ? '' : $travel_app->get_user_calendar_url( get_current_user_id(), true );
$today      = current_time( 'Y-m-d' );
$segment_type_labels = [
    'flight'   => __( 'Flight', 'travel-app' ),
    'lodging'  => __( 'Lodging', 'travel-app' ),
    'train'    => __( 'Train', 'travel-app' ),
    'car'      => __( 'Rental car', 'travel-app' ),
    'activity' => __( 'Activity', 'travel-app' ),
    'other'    => __( 'Other', 'travel-app' ),
];
$front_demo_control_id = 'front-page-demo';
$demo_seed_trip = null;

if ( $demo_mode_enabled && ! empty( $trips ) ) {
    $demo_candidates = $trips;
    usort( $demo_candidates, static function( array $a, array $b ): int {
        return strcmp( (string) ( $a['starts_at'] ?? '' ), (string) ( $b['starts_at'] ?? '' ) );
    } );

    foreach ( $demo_candidates as $trip_data ) {
        if ( ! empty( $trip_data['starts_at'] ) && $trip_data['starts_at'] >= $today ) {
            $demo_seed_trip = $trip_data;
            break;
        }
    }

    $demo_seed_trip = $demo_seed_trip ?: $demo_candidates[0];
}

$front_demo_control_value = $demo_seed_trip ? ( ( $demo_seed_trip['starts_at'] ?: $today ) . 'T12:00' ) : ( $today . 'T12:00' );
if ( $demo_mode_enabled ) {
    $today = substr( $front_demo_control_value, 0, 10 );
}

$current_trips = [];
$upcoming_trips = [];
$past_trips = [];
$imported_trip = null;

foreach ( $trips as $trip_data ) {
    if ( (int) $trip_data['id'] === $imported ) {
        $imported_trip = $trip_data;
    }

    $starts = (string) ( $trip_data['starts_at'] ?? '' );
    $ends   = (string) ( $trip_data['ends_at'] ?? '' );

    if ( $starts && $ends && $starts <= $today && $ends >= $today ) {
        $current_trips[] = $trip_data;
    } elseif ( $starts && $starts > $today ) {
        $upcoming_trips[] = $trip_data;
    } elseif ( $ends && $ends < $today ) {
        $past_trips[] = $trip_data;
    } else {
        $upcoming_trips[] = $trip_data;
    }
}

$sort_asc = static function( array $a, array $b ): int {
    return strcmp( (string) ( $a['starts_at'] ?? '' ), (string) ( $b['starts_at'] ?? '' ) );
};
$sort_desc = static function( array $a, array $b ): int {
    return strcmp( (string) ( $b['ends_at'] ?? '' ), (string) ( $a['ends_at'] ?? '' ) );
};

usort( $current_trips, $sort_asc );
usort( $upcoming_trips, $sort_asc );
$next_upcoming_trip = $upcoming_trips[0] ?? null;
if ( 'desc' === $travel_app->get_upcoming_trip_order() ) {
    $upcoming_trips = array_reverse( $upcoming_trips );
}
usort( $past_trips, $sort_desc );

$quick_plan_selectable_trips = array_values( array_merge( $current_trips, $upcoming_trips ) );

$past_trips_by_year = [];
foreach ( $past_trips as $trip_data ) {
    $year = substr( (string) ( ( $trip_data['ends_at'] ?? '' ) ?: ( $trip_data['starts_at'] ?? '' ) ), 0, 4 );
    $year = preg_match( '/^\d{4}$/', $year ) ? $year : __( 'Earlier', 'travel-app' );
    $past_trips_by_year[ $year ][] = $trip_data;
}

$featured_trip = $current_trips[0] ?? ( $demo_mode_enabled ? ( $next_upcoming_trip ?? $past_trips[0] ?? null ) : null );
if ( $featured_trip ) {
    $featured_trip_id = (int) $featured_trip['id'];
    $featured_trip['segments'] = array_map( static function( ItineraryItem $item ): array {
        return $item->to_array();
    }, ItineraryItem::get_for_trip( $featured_trip_id, null, false, false, $trip_tt_ids[ $featured_trip_id ] ?? null ) );
}

$trip_url_prefix = home_url( '/travel-app/trip/' );
$get_trip_url = static function( array $trip_data ) use ( $trip_url_prefix ): string {
    return $trip_url_prefix . absint( $trip_data['id'] ?? 0 ) . '/';
};
// The full date range is already in the trip meta, so this mark is decorative.
$render_trip_date_mark = static function( array $trip_data ): void {
    $timestamp = strtotime( substr( (string) ( $trip_data['starts_at'] ?? '' ), 0, 10 ) . ' 12:00:00' );
    if ( empty( $trip_data['starts_at'] ) || ! $timestamp ) {
        echo '<span class="trip-date-mark" aria-hidden="true"><strong>—</strong></span>';
        return;
    }

    printf(
        '<span class="trip-date-mark" aria-hidden="true"><strong>%1$s</strong><span>%2$s</span></span>',
        esc_html( date_i18n( 'd', $timestamp ) ),
        esc_html( date_i18n( 'M', $timestamp ) )
    );
};

$travel_app->enqueue_command_ledger_template_assets(
    'index',
    true,
    'travelAppIndexData',
    [
        'fileLabel'      => __( 'ICS or text file', 'travel-app' ),
        'copied'         => __( 'Copied!', 'travel-app' ),
        'calendarCopied' => __( 'Calendar subscription link copied.', 'travel-app' ),
        'copyUrl'        => __( 'Copy URL', 'travel-app' ),
        'copyFailed'     => __( 'Copy failed.', 'travel-app' ),
    ]
);
?>
<!DOCTYPE html>
<html <?php wp_app_language_attributes(); ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
    <title><?php wp_app_the_title( __( 'Travel App', 'travel-app' ) ); ?></title>
    <?php remove_action( 'wp_head', '_wp_render_title_tag', 1 ); ?>
    <?php wp_app_head(); ?>
</head>
<body>
    <?php wp_app_body_open(); ?>

    <main>
        <header class="app-header">
            <div>
                <h1><?php esc_html_e( 'Travel App', 'travel-app' ); ?></h1>
                <p class="lede"><?php esc_html_e( 'A private travel organizer for WordPress: turn booking confirmations into itineraries, follow them on a day-by-day timeline, and keep a travel journal.', 'travel-app' ); ?></p>
            </div>
            <div class="status-stack" aria-label="<?php esc_attr_e( 'Integration status', 'travel-app' ); ?>">
                <span class="status <?php echo $has_ai ? 'available' : 'unavailable'; ?>">
                    <?php echo esc_html( $has_ai ? __( 'WordPress AI parser available', 'travel-app' ) : __( 'Fallback parser active', 'travel-app' ) ); ?>
                </span>
                <span class="status <?php echo $has_ai_assistant ? 'available' : 'unavailable'; ?>">
                    <?php echo esc_html( $has_ai_assistant ? __( 'AI Assistant connected', 'travel-app' ) : __( 'AI Assistant not detected', 'travel-app' ) ); ?>
                </span>
            </div>
        </header>

        <?php if ( $imported ) : ?>
            <div class="notice" role="status">
                <?php if ( $imported_trip ) : ?>
                    <?php
                    printf(
                        /* translators: %s: Linked travel plan name. */
                        esc_html__( 'Travel plan %s imported.', 'travel-app' ),
                        '<a href="' . esc_url( $get_trip_url( $imported_trip ) ) . '"><span' . esc_attr( App::mask_attr( 'title', (string) $imported_trip['id'] ) ) . '>' . esc_html( $imported_trip['title'] ) . '</span></a>'
                    );
                    ?>
                <?php else : ?>
                    <?php esc_html_e( 'Travel plan imported.', 'travel-app' ); ?>
                <?php endif; ?>
            </div>
        <?php elseif ( $deleted ) : ?>
            <div class="notice" role="status"><?php esc_html_e( 'Travel plan deleted.', 'travel-app' ); ?></div>
        <?php elseif ( $travel_app->has_query_arg( 'settings_updated' ) ) : ?>
            <div class="notice" role="status"><?php esc_html_e( 'Settings saved.', 'travel-app' ); ?></div>
        <?php elseif ( $error ) : ?>
            <div class="notice error" role="alert"><?php echo esc_html( $travel_app->get_error_notice_message( $error, __( 'The itinerary could not be imported.', 'travel-app' ) ) ); ?></div>
        <?php endif; ?>

        <?php if ( $demo_mode_enabled && ! empty( $trips ) ) : ?>
            <?php
            $demo_control_id = $front_demo_control_id;
            $demo_control_value = $front_demo_control_value;
            require TRAVEL_APP_PLUGIN_DIR . 'templates/partials/demo-controls.php';
            ?>
        <?php endif; ?>

        <div class="dashboard <?php echo ! empty( $quick_plan_segment ) ? 'dashboard-import-confirm' : ''; ?>">
            <?php if ( $featured_trip ) : ?>
                <section class="panel current-panel" style="--trip-transition: trip-<?php echo esc_attr( (string) $featured_trip['id'] ); ?>" aria-labelledby="current-trip-heading" data-ai-assistant-important>
                    <div class="section-title">
                        <h2 id="current-trip-heading"><?php echo esc_html( ! empty( $current_trips ) ? __( 'Current Trip', 'travel-app' ) : __( 'Trip Preview', 'travel-app' ) ); ?></h2>
                    </div>
                    <?php $current_trip = $featured_trip; ?>
                    <?php $current_trip_timeline_segments = LodgingCoverage::timeline_segments( $current_trip['segments'] ?? [] ); ?>
                    <article class="current-card">
                        <h3 style="--trip-title-transition: trip-title-<?php echo esc_attr( (string) $current_trip['id'] ); ?>"><a href="<?php echo esc_url( $get_trip_url( $current_trip ) ); ?>"><span<?php echo esc_attr( App::mask_attr( 'title', (string) ( $current_trip['id'] ?? '' ) ) ); ?>><?php echo esc_html( $current_trip['title'] ); ?></span></a></h3>
                        <div class="trip-meta">
                            <?php $current_trip_owner_label = $travel_app->get_trip_traveller_label( $current_trip ); ?>
                            <?php if ( '' !== $current_trip_owner_label ) : ?>
                                <span<?php echo esc_attr( App::mask_attr( 'person', (string) ( $current_trip['owner_id'] ?? '' ) ) ); ?>><?php echo esc_html( $current_trip_owner_label ); ?></span>
                            <?php endif; ?>
                            <?php foreach ( $travel_app->get_trip_summary_parts( $current_trip, $today ) as $summary_part ) : ?>
                                <span><?php echo esc_html( $summary_part ); ?></span>
                            <?php endforeach; ?>
                        </div>
                        <?php
                        // Match the days the trip timeline renders, so every link has a target.
                        $current_trip_days = array_filter( array_column( $current_trip_timeline_segments, 'date' ) );
                        if ( ! empty( $current_trips ) ) {
                            $current_trip_days[] = $today;
                        }
                        $current_trip_days = array_unique( $current_trip_days );
                        sort( $current_trip_days );
                        ?>
                        <nav class="trip-day-strip" aria-label="<?php esc_attr_e( 'Jump to day', 'travel-app' ); ?>">
                            <?php foreach ( $current_trip_days as $trip_day ) : ?>
                                <?php $trip_day_timestamp = strtotime( $trip_day . ' 12:00:00' ); ?>
                                <?php if ( $trip_day_timestamp ) : ?>
                                    <a href="<?php echo esc_url( $get_trip_url( $current_trip ) . '#timeline-day-' . $trip_day ); ?>"<?php echo $trip_day === $today ? ' aria-current="date"' : ''; ?>>
                                        <strong><?php echo esc_html( date_i18n( 'd', $trip_day_timestamp ) ); ?></strong>
                                        <span><?php echo esc_html( date_i18n( 'D', $trip_day_timestamp ) ); ?></span>
                                    </a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </nav>
                        <div class="mini-timeline" data-demo-target="<?php echo esc_attr( $front_demo_control_id ); ?>" data-demo-preview>
                            <?php foreach ( $current_trip_timeline_segments as $step ) : ?>
                                <?php
                                $step_timeline_kind = (string) ( $step['_timeline_kind'] ?? 'start' );
                                $step_anchor_suffix = in_array( $step_timeline_kind, [ 'checkout', 'return' ], true ) ? '-' . $step_timeline_kind : '';
                                $step_anchor = 'segment-' . (int) ( $step['_index'] ?? ( $step['id'] ?? 0 ) ) . $step_anchor_suffix;
                                $step_date = (string) ( $step['date'] ?? '' );
                                $step_end_time = (string) ( $step['end_time'] ?? '' );
                                $step_end_date = (string) ( $step['end_date'] ?? '' );
                                $step_effective_end_date = '' !== $step_end_date ? $step_end_date : ( '' !== $step_end_time ? $step_date : '' );
                                $step_datetime = trim( (string) ( $step['date'] ?? '' ) . 'T' . ( (string) ( $step['time'] ?? '' ) ?: '00:00' ) );
                                $step_time_label = ( '' !== $step_effective_end_date && $step_effective_end_date === $step_date && '' !== $step_end_time )
                                    ? $travel_app->format_time_range_label( (string) ( $step['time'] ?? '' ), $step_end_time )
                                    : (string) ( $step['time'] ?? '' );
                                $step_start_label = trim( $travel_app->format_date_label( $step_date ) . ' ' . (string) ( $step['time'] ?? '' ) );
                                $step_end_label = '' !== $step_effective_end_date && $step_effective_end_date !== $step_date
                                    ? trim( $travel_app->format_date_label( $step_effective_end_date ) . ' ' . $step_end_time )
                                    : '';
                                $step_title = (string) ( $step['title'] ?? '' );
                                if ( 'checkout' === $step_timeline_kind ) {
                                    $step_title = '' !== $step_title
                                        /* translators: %s: name of the lodging being checked out of. */
                                        ? sprintf( __( 'Check out: %s', 'travel-app' ), $step_title )
                                        : __( 'Check out', 'travel-app' );
                                } elseif ( 'return' === $step_timeline_kind ) {
                                    $step_title = '' !== $step_title
                                        /* translators: %s: name of the rental car being returned. */
                                        ? sprintf( __( 'Return car: %s', 'travel-app' ), $step_title )
                                        : __( 'Return car', 'travel-app' );
                                }
                                ?>
                                <span hidden data-preview-item data-url="<?php echo esc_url( $trip_url_prefix . $current_trip['id'] . '/#' . $step_anchor ); ?>" data-datetime="<?php echo esc_attr( $step_datetime ); ?>" data-timeline-kind="<?php echo esc_attr( $step_timeline_kind ); ?>" data-type="<?php echo esc_attr( (string) ( $step['type'] ?? '' ) ); ?>" data-date="<?php echo esc_attr( $step_date ); ?>" data-time-label="<?php echo esc_attr( $step_time_label ); ?>" data-date-time-label="<?php echo esc_attr( $step_start_label ); ?>" data-end-date="<?php echo esc_attr( $step_effective_end_date ); ?>" data-end-time="<?php echo esc_attr( $step_end_time ); ?>" data-end-label="<?php echo esc_attr( $step_end_label ); ?>" data-location="<?php echo esc_attr( (string) ( $step['location'] ?? '' ) ); ?>" data-end-location="<?php echo esc_attr( (string) ( $step['end_location'] ?? '' ) ); ?>" data-title="<?php echo esc_attr( $step_title ); ?>"></span>
                            <?php endforeach; ?>
                            <?php foreach ( [ 'current' => __( 'Current', 'travel-app' ), 'next' => __( 'Next', 'travel-app' ) ] as $key => $label ) : ?>
                                <a class="mini-step <?php echo esc_attr( $key ); ?>" href="#" data-preview-slot="<?php echo esc_attr( $key ); ?>" data-empty-title="<?php esc_attr_e( 'No item', 'travel-app' ); ?>">
                                    <div class="mini-label"><?php echo esc_html( $label ); ?></div>
                                    <div class="mini-title" data-preview-title<?php echo esc_attr( App::mask_attr( 'title' ) ); ?>><?php esc_html_e( 'No item', 'travel-app' ); ?></div>
                                    <div class="mini-countdown" data-preview-countdown></div>
                                    <div class="mini-location" data-preview-meta<?php echo esc_attr( App::mask_attr( 'text' ) ); ?>></div>
                                    <div class="mini-location" data-preview-location<?php echo esc_attr( App::mask_attr( 'place' ) ); ?>></div>
                                    <div class="mini-location" data-preview-end<?php echo esc_attr( App::mask_attr( 'text' ) ); ?>></div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </article>
                </section>
            <?php endif; ?>

            <?php if ( empty( $trips ) || ! empty( $upcoming_trips ) || ! empty( $past_trips ) ) : ?>
            <div class="trip-sections">
                <?php if ( empty( $trips ) ) : ?>
                    <section class="panel">
                        <div class="empty"><?php esc_html_e( 'No travel plans yet. Import a confirmation or calendar file to build your first itinerary.', 'travel-app' ); ?></div>
                    </section>
                <?php endif; ?>

                <?php if ( ! empty( $upcoming_trips ) ) : ?>
                    <section class="panel" aria-labelledby="upcoming-heading">
                        <div class="section-title">
                            <h2 id="upcoming-heading"><?php esc_html_e( 'Upcoming Trips', 'travel-app' ); ?></h2>
                        </div>
                        <div class="trip-list">
                            <?php foreach ( $upcoming_trips as $trip_data ) : ?>
                                <?php $trip_owner_label = $travel_app->get_trip_traveller_label( $trip_data ); ?>
                                <?php $trip_summary_parts = $travel_app->get_trip_summary_parts( $trip_data, $today ); ?>
                                <?php $trip_card_is_empty = '' === $trip_owner_label && empty( $trip_summary_parts ); ?>
                                <a class="trip-card<?php echo $trip_card_is_empty ? ' trip-card-empty' : ''; ?><?php echo (int) $trip_data['id'] === $imported ? ' highlight' : ''; ?>" href="<?php echo esc_url( $get_trip_url( $trip_data ) ); ?>" style="--trip-title-transition: trip-title-<?php echo esc_attr( (string) $trip_data['id'] ); ?>">
                                    <?php $render_trip_date_mark( $trip_data ); ?>
                                    <h3><span<?php echo esc_attr( App::mask_attr( 'title', (string) ( $trip_data['id'] ?? '' ) ) ); ?>><?php echo esc_html( $trip_data['title'] ); ?></span></h3>
                                    <div class="trip-meta">
                                        <?php if ( '' !== $trip_owner_label ) : ?>
                                            <span<?php echo esc_attr( App::mask_attr( 'person', (string) ( $trip_data['owner_id'] ?? '' ) ) ); ?>><?php echo esc_html( $trip_owner_label ); ?></span>
                                        <?php endif; ?>
                                        <?php foreach ( $trip_summary_parts as $summary_part ) : ?>
                                            <span><?php echo esc_html( $summary_part ); ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>

                <?php foreach ( $past_trips_by_year as $year => $year_trips ) : ?>
                    <section class="panel" aria-labelledby="past-<?php echo esc_attr( sanitize_key( (string) $year ) ); ?>-heading">
                        <div class="section-title">
                            <h2 id="past-<?php echo esc_attr( sanitize_key( (string) $year ) ); ?>-heading"><?php echo esc_html( $year ); ?></h2>
                        </div>
                        <div class="trip-list">
                            <?php foreach ( $year_trips as $trip_data ) : ?>
                                <?php $trip_owner_label = $travel_app->get_trip_traveller_label( $trip_data ); ?>
                                <?php $trip_summary_parts = $travel_app->get_trip_summary_parts( $trip_data, $today ); ?>
                                <?php $trip_card_is_empty = '' === $trip_owner_label && empty( $trip_summary_parts ); ?>
                                <a class="trip-card<?php echo $trip_card_is_empty ? ' trip-card-empty' : ''; ?>" href="<?php echo esc_url( $get_trip_url( $trip_data ) ); ?>" style="--trip-title-transition: trip-title-<?php echo esc_attr( (string) $trip_data['id'] ); ?>">
                                    <?php $render_trip_date_mark( $trip_data ); ?>
                                    <h3><span<?php echo esc_attr( App::mask_attr( 'title', (string) ( $trip_data['id'] ?? '' ) ) ); ?>><?php echo esc_html( $trip_data['title'] ); ?></span></h3>
                                    <div class="trip-meta">
                                        <?php if ( '' !== $trip_owner_label ) : ?>
                                            <span<?php echo esc_attr( App::mask_attr( 'person', (string) ( $trip_data['owner_id'] ?? '' ) ) ); ?>><?php echo esc_html( $trip_owner_label ); ?></span>
                                        <?php endif; ?>
                                        <?php foreach ( $trip_summary_parts as $summary_part ) : ?>
                                            <span><?php echo esc_html( $summary_part ); ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <aside class="panel import-panel" aria-labelledby="import-trip-heading">
                <h2 id="import-trip-heading"><?php esc_html_e( 'Import', 'travel-app' ); ?></h2>
                    <?php if ( ! empty( $quick_plan_segment ) ) : ?>
                        <?php
                        $quick_plan_trip_title = isset( $quick_plan_draft['trip_title'] )
                            ? (string) $quick_plan_draft['trip_title']
                            : ( ! empty( $quick_plan_segment['location'] ) ? (string) $quick_plan_segment['location'] : __( 'Quick Travel Plan', 'travel-app' ) );
                        $quick_plan_parser = (string) ( $quick_plan_draft['parser'] ?? 'quick-plan' );
                        $quick_plan_parser_labels = [
                            'wp-ai-client' => __( 'AI extraction', 'travel-app' ),
                            'quick-plan'   => __( 'quick planner fallback', 'travel-app' ),
                            'fallback'     => __( 'basic parser fallback', 'travel-app' ),
                            'ics'          => __( 'calendar parser', 'travel-app' ),
                        ];
                        $quick_plan_parser_label = $quick_plan_parser_labels[ $quick_plan_parser ] ?? $quick_plan_parser;
                        $quick_plan_parser_error = isset( $quick_plan_draft['parser_error'] ) && is_array( $quick_plan_draft['parser_error'] )
                            ? $quick_plan_draft['parser_error']
                            : [];
                        $quick_plan_parser_error_code = (string) ( $quick_plan_parser_error['code'] ?? '' );
                        $quick_plan_parser_error_message = (string) ( $quick_plan_parser_error['message'] ?? '' );
                        ?>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <input type="hidden" name="action" value="travel_app_import">
                            <input type="hidden" name="quick_plan_draft" value="<?php echo esc_attr( $quick_plan_draft_key ); ?>">
                            <?php wp_nonce_field( 'travel_app_import' ); ?>
                            <p class="quick-plan-confirm">
                                <?php esc_html_e( 'Review the parsed entry fields, then choose whether to add it to an existing trip or create a new trip.', 'travel-app' ); ?>
                                <?php
                                printf(
                                    /* translators: %s: parser source label. */
                                    esc_html__( ' Parsed with: %s.', 'travel-app' ),
                                    esc_html( $quick_plan_parser_label )
                                );
                                ?>
                                <?php if ( '' !== $quick_plan_parser_error_code || '' !== $quick_plan_parser_error_message ) : ?>
                                    <?php
                                    printf(
                                        /* translators: 1: parser error code, 2: parser error message. */
                                        esc_html__( ' AI parser error: %1$s %2$s', 'travel-app' ),
                                        esc_html( $quick_plan_parser_error_code ),
                                        esc_html( $quick_plan_parser_error_message )
                                    );
                                    ?>
                                <?php endif; ?>
                            </p>
                            <div class="quick-plan-fields">
                                <label class="field-wide">
                                    <?php esc_html_e( 'Title', 'travel-app' ); ?>
                                    <input name="segment_title" value="<?php echo esc_attr( (string) ( $quick_plan_segment['title'] ?? '' ) ); ?>">
                                </label>
                                <label>
                                    <?php esc_html_e( 'Type', 'travel-app' ); ?>
                                    <select name="segment_type">
                                        <?php foreach ( [ 'flight', 'lodging', 'train', 'car', 'activity', 'other' ] as $type ) : ?>
                                            <option value="<?php echo esc_attr( $type ); ?>" <?php selected( $quick_plan_segment['type'] ?? 'activity', $type ); ?>><?php echo esc_html( $segment_type_labels[ $type ] ?? ucfirst( $type ) ); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>
                                    <?php esc_html_e( 'Location', 'travel-app' ); ?>
                                    <input name="segment_location" value="<?php echo esc_attr( (string) ( $quick_plan_segment['location'] ?? '' ) ); ?>">
                                </label>
                                <label>
                                    <?php esc_html_e( 'Start Date', 'travel-app' ); ?>
                                    <input type="date" name="segment_date" value="<?php echo esc_attr( (string) ( $quick_plan_segment['date'] ?? '' ) ); ?>">
                                </label>
                                <label>
                                    <?php esc_html_e( 'Start Time', 'travel-app' ); ?>
                                    <input type="time" name="segment_time" value="<?php echo esc_attr( (string) ( $quick_plan_segment['time'] ?? '' ) ); ?>">
                                </label>
                                <label>
                                    <?php esc_html_e( 'End Date', 'travel-app' ); ?>
                                    <input type="date" name="segment_end_date" value="<?php echo esc_attr( (string) ( $quick_plan_segment['end_date'] ?? '' ) ); ?>">
                                </label>
                                <label>
                                    <?php esc_html_e( 'End Time', 'travel-app' ); ?>
                                    <input type="time" name="segment_end_time" value="<?php echo esc_attr( (string) ( $quick_plan_segment['end_time'] ?? '' ) ); ?>">
                                </label>
                                <label class="field-wide">
                                    <?php esc_html_e( 'End Location', 'travel-app' ); ?>
                                    <input name="segment_end_location" value="<?php echo esc_attr( (string) ( $quick_plan_segment['end_location'] ?? '' ) ); ?>">
                                </label>
                                <label class="field-wide">
                                    <?php esc_html_e( 'URL', 'travel-app' ); ?>
                                    <input type="url" name="segment_url" value="<?php echo esc_attr( (string) ( $quick_plan_segment['url'] ?? '' ) ); ?>">
                                </label>
                                <label class="field-wide">
                                    <?php esc_html_e( 'Details', 'travel-app' ); ?>
                                    <textarea name="segment_details"><?php echo esc_textarea( (string) ( $quick_plan_segment['details'] ?? '' ) ); ?></textarea>
                                </label>
                            </div>
                            <div class="quick-plan-match-list">
                                <?php if ( ! empty( $quick_plan_matches ) ) : ?>
                                    <?php foreach ( $quick_plan_matches as $index => $match ) : ?>
                                        <label class="quick-plan-choice">
                                            <input type="radio" name="quick_plan_target" value="<?php echo esc_attr( (string) ( $match['id'] ?? 0 ) ); ?>" <?php checked( 0, $index ); ?>>
                                            <span>
                                                <strong><?php echo esc_html( (string) ( $match['title'] ?? __( 'Travel plan', 'travel-app' ) ) ); ?></strong>
                                                <?php echo esc_html( $travel_app->format_date_range_label( (string) ( $match['starts_at'] ?? '' ), (string) ( $match['ends_at'] ?? '' ) ) ); ?>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                <?php else : ?>
                                    <p class="quick-plan-confirm"><?php esc_html_e( 'No matching existing travel plan was found for these fields.', 'travel-app' ); ?></p>
                                <?php endif; ?>
                                <div class="quick-plan-choice">
                                    <input id="quick_plan_target_new" type="radio" name="quick_plan_target" value="new" <?php checked( empty( $quick_plan_matches ) ); ?>>
                                    <div class="quick-plan-choice-body">
                                        <label for="quick_plan_target_new">
                                            <strong><?php esc_html_e( 'Create a new travel plan', 'travel-app' ); ?></strong>
                                            <?php esc_html_e( 'Use this item as the first entry.', 'travel-app' ); ?>
                                        </label>
                                        <input type="text" name="quick_plan_trip_title" value="<?php echo esc_attr( $quick_plan_trip_title ); ?>" aria-label="<?php esc_attr_e( 'New travel plan title', 'travel-app' ); ?>">
                                        <?php if ( count( $delegated_owner_options ) > 1 ) : ?>
                                            <select name="travel_app_owner_user_id" aria-label="<?php esc_attr_e( 'Create travel plan for', 'travel-app' ); ?>">
                                                <?php foreach ( $delegated_owner_options as $owner_option ) : ?>
                                                    <option value="<?php echo esc_attr( (string) $owner_option->ID ); ?>">
                                                        <?php echo esc_html( get_current_user_id() === (int) $owner_option->ID ? __( 'Myself', 'travel-app' ) : $owner_option->display_name ); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php if ( count( $quick_plan_selectable_trips ) > 1 ) : ?>
                                    <div class="quick-plan-choice">
                                        <input id="quick_plan_target_existing" type="radio" name="quick_plan_target" value="existing">
                                        <div class="quick-plan-choice-body">
                                            <label for="quick_plan_target_existing">
                                                <strong><?php esc_html_e( 'Choose a current or upcoming trip', 'travel-app' ); ?></strong>
                                            </label>
                                            <select name="quick_plan_existing_trip" data-quick-plan-existing-trip aria-label="<?php esc_attr_e( 'Current or upcoming trip', 'travel-app' ); ?>">
                                                <?php foreach ( $quick_plan_selectable_trips as $trip_data ) : ?>
                                                    <option value="<?php echo esc_attr( (string) ( $trip_data['id'] ?? 0 ) ); ?>">
                                                        <?php
                                                        echo esc_html(
                                                            trim(
                                                                (string) ( $trip_data['title'] ?? __( 'Travel plan', 'travel-app' ) ) . ' - ' .
                                                                $travel_app->format_date_range_label( (string) ( $trip_data['starts_at'] ?? '' ), (string) ( $trip_data['ends_at'] ?? '' ) )
                                                            )
                                                        );
                                                        ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="quick-plan-actions">
                                <button type="submit"><?php esc_html_e( 'Add Plan', 'travel-app' ); ?></button>
                            </div>
                        </form>
                    <?php else : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="travel_app_import">
                    <?php wp_nonce_field( 'travel_app_import' ); ?>
                    <label class="drop-zone" id="itinerary_drop_zone" for="itinerary_file">
                        <span class="drop-title"><?php esc_html_e( 'Drop file', 'travel-app' ); ?></span>
                        <span class="drop-file-name" id="itinerary_file_name"><?php esc_html_e( 'ICS or text file', 'travel-app' ); ?></span>
                        <input type="file" id="itinerary_file" name="itinerary_file" accept=".ics,.txt,text/calendar,text/plain">
                    </label>
                    <label for="itinerary_text"><?php esc_html_e( 'Enter a trip name, paste a confirmation, or type an entry', 'travel-app' ); ?></label>
                    <textarea id="itinerary_text" name="itinerary_text" placeholder="<?php esc_attr_e( 'Example: Dinner in Hamburg on August 2 at 7pm...', 'travel-app' ); ?>"<?php echo '' !== $shared_text ? ' autofocus' : ''; ?>><?php echo esc_textarea( $shared_text ); ?></textarea>
                    <?php if ( count( $delegated_owner_options ) > 1 ) : ?>
                        <label for="travel_app_owner_user_id"><?php esc_html_e( 'Create for', 'travel-app' ); ?></label>
                        <select id="travel_app_owner_user_id" name="travel_app_owner_user_id">
                            <?php foreach ( $delegated_owner_options as $owner_option ) : ?>
                                <option value="<?php echo esc_attr( (string) $owner_option->ID ); ?>">
                                    <?php echo esc_html( get_current_user_id() === (int) $owner_option->ID ? __( 'Myself', 'travel-app' ) : $owner_option->display_name ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                    <p class="hint"><?php echo esc_html( $has_ai ? __( 'Enter only a trip name to create a new trip. AI extraction can also turn plain text into an entry for review; files and confirmations still work too.', 'travel-app' ) : __( 'Enter only a trip name to create a new trip, or use quick parsing, calendar parsing, or a basic parser for itinerary text.', 'travel-app' ) ); ?></p>
                    <button type="submit"><?php esc_html_e( 'Create or Import', 'travel-app' ); ?></button>
                </form>
                <?php if ( '' !== $all_trips_calendar_url && ! $is_playground ) : ?>
                    <div class="calendar-subscription" data-calendar-subscription>
                        <h3><?php esc_html_e( 'Calendar Subscription', 'travel-app' ); ?></h3>
                        <p class="hint"><?php esc_html_e( 'Add this URL to your calendar app to see all your trips there.', 'travel-app' ); ?></p>
                        <button class="calendar-button" type="button" data-copy-url="<?php echo esc_attr( $all_trips_calendar_url ); ?>"><?php esc_html_e( 'Copy URL', 'travel-app' ); ?></button>
                        <p class="hint" data-copy-status aria-live="polite"></p>
                    </div>
                <?php endif; ?>
                    <?php endif; ?>
            </aside>
        </div>
    </main>

    <?php wp_app_body_close(); ?>
</body>
</html>
