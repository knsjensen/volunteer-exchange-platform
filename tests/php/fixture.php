<?php
/**
 * Fixture commands for the browser tests: php fixture.php <command> [args].
 *
 * @package VEP
 * @subpackage Tests
 */

require __DIR__ . '/bootstrap.php';

use VolunteerExchangePlatform\Services\CompetitionService;

$command = isset( $argv[1] ) ? $argv[1] : '';
$service = new CompetitionService();

switch ( $command ) {
    // Ended event; participants Anna (1), Bent (2), Carl (3); custom competitions
    // One (1), Two (2), Three (3, free text). "Two" is won by Bent.
    case 'seed':
        vep_t_reset();
        $event = vep_t_event( '-60 min', isset( $argv[2] ) ? $argv[2] : '-1 min' );
        $ids   = vep_t_participants( $event, array( 'Anna', 'Bent', 'Carl' ) );
        foreach ( array( 'One', 'Two', 'Three' ) as $i => $title ) {
            $service->create_competition( array( 'type' => 'custom', 'title' => $title, 'sort_order' => $i + 1, 'is_active' => 1 ) );
        }
        $service->update_competition( 3, array( 'winner_input_type' => 'text' ) );
        $service->set_winner( 2, $ids['Bent'], $event );

        $page = get_page_by_path( 'vep-test-form' );
        $id   = $page ? $page->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'vep-test-form', 'post_title' => 'Form', 'post_content' => '[vep_agreement_form]' ) );
        echo (int) $id;
        break;

    case 'winner': // competition, participant (0 = reset).
        $service->set_winner( (int) $argv[2], (int) $argv[3], 1 );
        break;

    case 'text': // competition, text.
        $service->set_winner_text( (int) $argv[2], $argv[3], 1 );
        break;

    case 'shared': // Activates "most agreements" with Anna and Bent on a shared first place; prints its ID.
        $service->ensure_default_competitions();
        $most = vep_t_competition_id( 'most_agreements' );
        $service->set_active( $most );
        vep_t_agreement( 1, 1, 2, '-30 min' );
        $service->auto_select_winners_for_event( 1 );
        echo (int) $most;
        break;

    case 'first': // Activates "first agreement", initiated by Anna with Bent; prints its ID.
        $service->ensure_default_competitions();
        $first = vep_t_competition_id( 'first_agreement' );
        $service->set_active( $first );
        vep_t_agreement( 1, 1, 2, '-30 min' );
        $service->auto_select_winners_for_event( 1 );
        echo (int) $first;
        break;

    case 'option':
        update_option( $argv[2], $argv[3] );
        break;

    case 'row': // Winner row of a competition.
        echo wp_json_encode( $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . vep_t_table( 'competition_winners' ) . ' WHERE competition_id = %d', $argv[2] ) ) );
        break;

    case 'agreements':
        echo (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . vep_t_table( 'agreements' ) );
        break;

    default:
        fwrite( STDERR, "Unknown command\n" );
        exit( 2 );
}
