<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Shared template state.
if ( ! $is_shared_timeline || '' === $share_token || '' === $share_mode ) {
    return;
}
?>
<section class="panel follow-connect" aria-labelledby="follow-connect-heading">
    <details>
        <summary id="follow-connect-heading"><?php esc_html_e( 'Follow in your Travel App', 'travel-app' ); ?></summary>
        <p><?php esc_html_e( 'Enter your WordPress site address to continue there and confirm following this trip.', 'travel-app' ); ?></p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="travel_app_connect">
            <input type="hidden" name="trip_id" value="<?php echo esc_attr( $trip_id ); ?>">
            <input type="hidden" name="token" value="<?php echo esc_attr( $share_token ); ?>">
            <label for="follow-site-address"><?php esc_html_e( 'Your site address', 'travel-app' ); ?></label>
            <input id="follow-site-address" name="site_address" type="text" inputmode="url" autocomplete="url" placeholder="https://your-site.example" required>
            <button type="submit"><?php esc_html_e( 'Continue to my Travel App', 'travel-app' ); ?></button>
        </form>
    </details>
</section>
