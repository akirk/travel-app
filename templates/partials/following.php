<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template-local state.
$followed_trips = ( new \TravelApp\FollowedTrips() )->refresh_due();
$follow_today = current_time( 'Y-m-d' );
$follow_manage = ! empty( $follow_manage );
if ( ! $follow_manage ) {
    $followed_trips = array_filter( $followed_trips, static function( array $trip ) use ( $follow_today ): bool {
        return \TravelApp\FollowedTrips::is_ongoing( $trip, $follow_today );
    } );
    if ( ! $followed_trips ) {
        return;
    }
}
// Keep current and upcoming trips above completed trips.
uasort( $followed_trips, static function( array $a, array $b ) use ( $follow_today ): int {
    $rank = static function( array $trip ) use ( $follow_today ): int {
        if ( ! empty( $trip['unavailable'] ) ) {
            return 3;
        }
        if ( $trip['starts_at'] && $trip['starts_at'] <= $follow_today && $trip['ends_at'] >= $follow_today ) {
            return 0;
        }
        return $trip['ends_at'] && $trip['ends_at'] < $follow_today ? 2 : 1;
    };
    return ( $rank( $a ) <=> $rank( $b ) ) ?: strcmp( $a['starts_at'], $b['starts_at'] );
} );
$follow_notice = $travel_app->get_query_arg_key( 'follow_notice' );
$follow_messages = [
    'saved' => __( 'Trip followed.', 'travel-app' ),
    'removed' => __( 'Trip unfollowed.', 'travel-app' ),
    'refreshed' => __( 'Trip refreshed.', 'travel-app' ),
    'invalid' => __( 'Enter a Travel App share link. You can follow up to 20 trips.', 'travel-app' ),
    'unavailable' => __( 'Could not refresh this trip. The site may be offline, the link may have been removed, or the source may need a Travel App update.', 'travel-app' ),
];
?>
<section id="following" class="panel" aria-labelledby="following-heading">
    <h2 id="following-heading"><?php echo esc_html( $follow_manage ? __( 'Following', 'travel-app' ) : __( 'Friends travelling now', 'travel-app' ) ); ?></h2>
    <?php if ( $follow_manage && isset( $follow_messages[ $follow_notice ] ) ) : ?>
        <p role="status"><?php echo esc_html( $follow_messages[ $follow_notice ] ); ?></p>
    <?php endif; ?>
    <?php if ( $followed_trips ) : ?>
        <div class="trip-list">
        <?php foreach ( $followed_trips as $follow_id => $followed_trip ) : ?>
            <article class="followed-trip">
                <h3><a href="<?php echo esc_url( $followed_trip['url'] ); ?>" rel="noreferrer"><?php echo esc_html( $followed_trip['title'] ); ?></a></h3>
                <p><?php echo esc_html( wp_parse_url( $followed_trip['url'], PHP_URL_HOST ) ); ?></p>
                <?php if ( empty( $followed_trip['unavailable'] ) && $followed_trip['starts_at'] && $followed_trip['starts_at'] <= $follow_today && $followed_trip['ends_at'] >= $follow_today ) : ?>
                    <p><strong><?php
                        $follow_start = new \DateTimeImmutable( $followed_trip['starts_at'] );
                        $follow_end = new \DateTimeImmutable( $followed_trip['ends_at'] );
                        $follow_now = new \DateTimeImmutable( $follow_today );
                        printf(
                            /* translators: 1: current trip day, 2: total trip days. */
                            esc_html__( 'Travelling · Day %1$d of %2$d', 'travel-app' ),
                            (int) $follow_start->diff( $follow_now )->days + 1,
                            (int) $follow_start->diff( $follow_end )->days + 1
                        );
                    ?></strong></p>
                <?php elseif ( $followed_trip['ends_at'] && $followed_trip['ends_at'] < $follow_today ) : ?>
                    <p><?php esc_html_e( 'Completed', 'travel-app' ); ?></p>
                <?php endif; ?>
                <?php if ( $followed_trip['starts_at'] ) : ?>
                    <p><?php echo esc_html( $followed_trip['starts_at'] . ' – ' . $followed_trip['ends_at'] ); ?></p>
                <?php endif; ?>
                <?php if ( ! empty( $followed_trip['unavailable'] ) ) : ?>
                    <p><?php esc_html_e( 'Unable to refresh. This trip may no longer be shared.', 'travel-app' ); ?></p>
                <?php else : ?>
                    <p><?php
                        printf(
                            /* translators: %s: elapsed time since the trip was checked. */
                            esc_html__( 'Checked %s ago. Open the trip for the latest itinerary.', 'travel-app' ),
                            esc_html( human_time_diff( $followed_trip['updated_at'], time() ) )
                        );
                    ?></p>
                <?php endif; ?>
                <?php if ( $follow_manage ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="travel_app_follow">
                    <input type="hidden" name="follow_id" value="<?php echo esc_attr( $follow_id ); ?>">
                    <?php wp_nonce_field( 'travel_app_follow' ); ?>
                    <button type="submit" name="operation" value="refresh"><?php esc_html_e( 'Refresh', 'travel-app' ); ?></button>
                    <button type="submit" name="operation" value="remove"><?php esc_html_e( 'Unfollow', 'travel-app' ); ?></button>
                </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
    <?php else : ?>
        <p><?php esc_html_e( 'Keep friends’ trips handy by adding their shared trip links.', 'travel-app' ); ?></p>
    <?php endif; ?>
    <?php if ( $follow_manage ) : ?>
    <details>
        <summary><?php esc_html_e( 'Follow a trip', 'travel-app' ); ?></summary>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="travel_app_follow">
            <input type="hidden" name="operation" value="add">
            <?php wp_nonce_field( 'travel_app_follow' ); ?>
            <label for="follow-share-url"><?php esc_html_e( 'Shared trip link', 'travel-app' ); ?></label>
            <input id="follow-share-url" type="url" name="share_url" required placeholder="https://example.com/travel-app/share/123/?token=…">
            <p><?php esc_html_e( 'Your site will contact the sharing site to check the trip. Summaries refresh periodically when you visit this dashboard.', 'travel-app' ); ?></p>
            <button type="submit"><?php esc_html_e( 'Follow trip', 'travel-app' ); ?></button>
        </form>
    </details>
    <h3><?php esc_html_e( 'Follow trips with Blummy', 'travel-app' ); ?></h3>
    <p><?php esc_html_e( 'Add your Travel App action to Blummy once. On a shared trip, run “Follow trip in Travel App” to open a confirmation here.', 'travel-app' ); ?></p>
    <p><a href="<?php echo esc_url( ( new \TravelApp\FollowedTrips() )->blummy_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Add to Blummy', 'travel-app' ); ?></a></p>
    <?php else : ?>
    <p><a href="<?php echo esc_url( home_url( '/travel-app/following/' ) ); ?>"><?php esc_html_e( 'Manage followed trips', 'travel-app' ); ?></a></p>
    <?php endif; ?>
</section>
