<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template-local state.
$travel_app = \TravelApp\App::get_instance();
$follow_manage = true;
$follow_source_raw = $travel_app->get_query_arg_text( 'source' );
$follow_source = \TravelApp\FollowedTrips::normalize_url( $follow_source_raw );
nocache_headers();
header( 'Referrer-Policy: no-referrer' );
if ( ! empty( $follow_ledger_theme ) ) {
    $travel_app->enqueue_command_ledger_template_assets( 'index' );
} else {
    $travel_app->enqueue_template_assets( 'index' );
}
?>
<!DOCTYPE html>
<html <?php wp_app_language_attributes(); ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
    <meta name="referrer" content="no-referrer">
    <title><?php wp_app_the_title( __( 'Following', 'travel-app' ) ); ?></title>
    <?php remove_action( 'wp_head', '_wp_render_title_tag', 1 ); ?>
    <?php wp_app_head(); ?>
</head>
<body>
    <?php wp_app_body_open(); ?>
    <main>
        <p><a href="<?php echo esc_url( home_url( '/travel-app/' ) ); ?>"><?php esc_html_e( 'Travel App', 'travel-app' ); ?></a></p>
        <?php if ( '' !== $follow_source ) : ?>
            <section class="panel" aria-labelledby="follow-confirm-heading">
                <h1 id="follow-confirm-heading"><?php esc_html_e( 'Follow this trip?', 'travel-app' ); ?></h1>
                <p><?php
                    printf(
                        /* translators: %s: the site sharing the trip. */
                        esc_html__( 'Add the shared trip from %s to your followed trips. Your site will check its title and dates, and show it on your dashboard while it is ongoing.', 'travel-app' ),
                        esc_html( wp_parse_url( $follow_source, PHP_URL_HOST ) )
                    );
                ?></p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="travel_app_follow">
                    <input type="hidden" name="operation" value="add">
                    <input type="hidden" name="share_url" value="<?php echo esc_attr( $follow_source ); ?>">
                    <?php wp_nonce_field( 'travel_app_follow' ); ?>
                    <button type="submit"><?php esc_html_e( 'Follow trip', 'travel-app' ); ?></button>
                    <a href="<?php echo esc_url( home_url( '/travel-app/following/' ) ); ?>"><?php esc_html_e( 'Cancel', 'travel-app' ); ?></a>
                </form>
            </section>
        <?php elseif ( '' !== $follow_source_raw ) : ?>
            <p role="alert"><?php esc_html_e( 'This is not a valid shared Travel App trip link.', 'travel-app' ); ?></p>
        <?php endif; ?>
        <?php require TRAVEL_APP_PLUGIN_DIR . 'templates/partials/following.php'; ?>
    </main>
    <?php wp_app_body_close(); ?>
</body>
</html>
