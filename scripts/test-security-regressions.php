<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'MULTIRENT_DISPOSABLE_TEST' ) || 'Regression' !== get_option( 'blogname' ) ) {
	exit( 1 );
}

function multirent_test_check( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( $message );
	}
	WP_CLI::log( 'PASS: ' . $message );
}

wp_set_current_user( 1 );
$pages = array();
foreach ( array( 'Contact' => 'private', 'Local' => 'draft', 'Apartments' => 'future' ) as $title => $status ) {
	$pages[ $status ] = wp_insert_post( array( 'post_type' => 'page', 'post_title' => $title, 'post_status' => $status, 'post_date' => 'future' === $status ? gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) : current_time( 'mysql' ) ) );
}
$_POST = array( 'multirent_action' => 'save_settings', 'multirent_setup_nonce' => wp_create_nonce( 'multirent_setup_action' ) );
$_REQUEST = $_POST;
multirent_companion_handle_setup_actions();
foreach ( $pages as $status => $page_id ) {
	multirent_test_check( $status === get_post_status( $page_id ), 'Settings preserve ' . $status . ' pages' );
}

$menu = wp_create_nav_menu( 'MultiRent Top Menu' );
$manual = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Manual', 'menu-item-url' => home_url( '/manual/' ), 'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ) );
multirent_companion_apply_top_menu( 'One | /one/' );
multirent_companion_apply_top_menu( 'Two | /two/' );
multirent_companion_apply_top_menu( 'Two | /two/' );
$links = wp_list_pluck( wp_get_nav_menu_items( $menu ), 'title' );
multirent_test_check( get_post( $manual ) && ! in_array( 'One', $links, true ) && 1 === count( array_keys( $links, 'Two', true ) ), 'Applying the generated menu preserves manual links and is repeatable' );
$reject_item = static function ( $empty, $post ) {
	return 'nav_menu_item' === $post['post_type'] || $empty;
};
add_filter( 'wp_insert_post_empty_content', $reject_item, 10, 2 );
$result = multirent_companion_apply_top_menu( 'Replacement | /replacement/' );
remove_filter( 'wp_insert_post_empty_content', $reject_item, 10 );
multirent_test_check( is_wp_error( $result ) && $links === wp_list_pluck( wp_get_nav_menu_items( $menu ), 'title' ), 'Failed menu insertion retains existing links' );

$unit = wp_insert_post( array( 'post_type' => 'rental_unit', 'post_title' => 'Fixture unit', 'post_status' => 'publish', 'post_password' => wp_generate_password() ) );
update_post_meta( $unit, '_capacity', 'fixture-capacity' );
$old = wp_insert_term( 'Wi-Fi', 'rental_amenity', array( 'slug' => 'wi-fi' ) );
wp_set_object_terms( $unit, array( $old['term_id'] ), 'rental_amenity' );
delete_option( 'multirent_amenity_migration' );
wp_set_current_user( 0 );
multirent_companion_migrate_legacy_amenities();
multirent_test_check( false === get_option( 'multirent_amenity_migration' ), 'Anonymous requests do not run migration' );
wp_set_current_user( 1 );
multirent_companion_migrate_legacy_amenities();
multirent_test_check( '1' === get_option( 'multirent_amenity_migration' ) && has_term( 'wifi', 'rental_amenity', $unit ) && term_exists( 'wi-fi', 'rental_amenity' ), 'Migration copies the relationship and retains the old term' );

wp_set_current_user( 0 );
query_posts( array( 'p' => $unit, 'post_type' => 'rental_unit' ) );
$_SERVER['SERVER_NAME'] = 'localhost';
ob_start();
include get_template_directory() . '/single-rental_unit.php';
$single = ob_get_clean();
multirent_test_check( str_contains( $single, 'post-password-form' ) && ! str_contains( $single, 'fixture-capacity' ), 'Protected detail page shows a password form without rental metadata' );
rewind_posts();
the_post();
ob_start();
get_template_part( 'template-parts/content', 'rental-card' );
$card = ob_get_clean();
multirent_test_check( str_contains( $card, 'Fixture unit' ) && ! str_contains( $card, 'fixture-capacity' ), 'Protected listing card omits rental metadata' );
$response = rest_do_request( '/wp/v2/rental_unit/' . $unit );
multirent_test_check( 200 === $response->get_status() && ! isset( $response->get_data()['meta'] ), 'Anonymous protected REST response omits metadata' );
wp_set_current_user( 1 );
$response = rest_do_request( '/wp/v2/rental_unit/' . $unit );
multirent_test_check( 'fixture-capacity' === ( $response->get_data()['meta']['_capacity'] ?? null ), 'Authorized editor retains rental REST metadata' );