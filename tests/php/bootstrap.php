<?php
/**
 * Shared test bootstrap: loads a throw-away WordPress and offers fixtures.
 *
 * WARNING: the tests EMPTY the plugin tables. They only run against a
 * WordPress marked as disposable with VEP_TEST_ALLOW_RESET=1.
 *
 * @package VEP
 * @subpackage Tests
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}

$vep_wp_root = getenv( 'VEP_TEST_WP_ROOT' );
if ( ! $vep_wp_root || '1' !== getenv( 'VEP_TEST_ALLOW_RESET' ) ) {
    fwrite( STDERR, "Set VEP_TEST_WP_ROOT to a DISPOSABLE WordPress and VEP_TEST_ALLOW_RESET=1 (plugin tables are emptied).\n" );
    exit( 2 );
}

$vep_url = getenv( 'VEP_TEST_URL' ) ? getenv( 'VEP_TEST_URL' ) : 'http://localhost:8099';
$_SERVER['HTTP_HOST'] = preg_replace( '#^https?://#', '', $vep_url );
require_once rtrim( $vep_wp_root, '/' ) . '/wp-load.php';

use VolunteerExchangePlatform\Services\CompetitionService;
use VolunteerExchangePlatform\Services\EventService;
use VolunteerExchangePlatform\Services\ParticipantService;

function vep_t_table( $name ) {
    global $wpdb;
    return $wpdb->prefix . 'vep_' . $name;
}

function vep_t_time( $offset ) {
    return ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( $offset )->format( 'Y-m-d H:i:s' );
}

function vep_t_reset() {
    global $wpdb;
    foreach ( array( 'events', 'participants', 'agreements', 'competition_winners', 'competitions', 'transactional_emails' ) as $table ) {
        $wpdb->query( 'TRUNCATE ' . vep_t_table( $table ) );
    }
    $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'vep\\_display\\_%' OR option_name LIKE '\\_transient%vep%'" );
    wp_cache_flush();
}

/** Create the active event; returns its ID. */
function vep_t_event( $start = '-60 min', $end = '-10 min' ) {
    ( new EventService() )->create_active( array( 'name' => 'Test', 'start_date' => vep_t_time( $start ), 'end_date' => vep_t_time( $end ) ) );
    return (int) $GLOBALS['wpdb']->get_var( 'SELECT MAX(id) FROM ' . vep_t_table( 'events' ) );
}

/** Create approved participants; returns name => ID. */
function vep_t_participants( $event_id, array $names ) {
    global $wpdb;
    $service = new ParticipantService();
    $type    = (int) $wpdb->get_var( 'SELECT id FROM ' . vep_t_table( 'participant_types' ) . ' LIMIT 1' );
    $ids     = array();
    foreach ( $names as $name ) {
        $ids[ $name ] = (int) $service->create( array( 'event_id' => $event_id, 'organization_name' => $name, 'participant_type_id' => $type, 'contact_person_name' => $name ) );
        $service->approve_participant( $ids[ $name ] );
    }
    return $ids;
}

function vep_t_agreement( $event_id, $p1, $p2, $offset, $status = 'agreed' ) {
    global $wpdb;
    $wpdb->insert( vep_t_table( 'agreements' ), array( 'event_id' => $event_id, 'participant1_id' => $p1, 'participant2_id' => $p2, 'initiator_id' => $p1, 'description' => 'x', 'status' => $status, 'created_at' => vep_t_time( $offset ) ) );
    return (int) $wpdb->insert_id;
}

/** Create all built-in competitions, active. */
function vep_t_competitions() {
    global $wpdb;
    ( new CompetitionService() )->ensure_default_competitions();
    $wpdb->query( 'UPDATE ' . vep_t_table( 'competitions' ) . ' SET is_active = 1' );
}

function vep_t_competition_id( $type ) {
    global $wpdb;
    return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . vep_t_table( 'competitions' ) . ' WHERE type = %s ORDER BY id LIMIT 1', $type ) );
}

/** Stored winner IDs of one competition as the UI sees them. */
function vep_t_stored_winners( $event_id, $type ) {
    foreach ( ( new CompetitionService() )->get_competitions_for_event( $event_id ) as $competition ) {
        if ( $type === $competition->type ) {
            return isset( $competition->winner_ids ) ? $competition->winner_ids : ( $competition->winner_id ? array( $competition->winner_id ) : array() );
        }
    }
    return array();
}
