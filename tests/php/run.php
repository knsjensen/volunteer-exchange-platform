<?php
/**
 * Integration tests. Usage: see tests/README.md.
 *
 * @package VEP
 * @subpackage Tests
 */

require __DIR__ . '/bootstrap.php';

use VolunteerExchangePlatform\Database\EventRepository;
use VolunteerExchangePlatform\Database\Installer;
use VolunteerExchangePlatform\Services\CompetitionService;
use VolunteerExchangePlatform\Services\EventService;
use VolunteerExchangePlatform\Services\ParticipantService;

$tests = array();

$tests['shortest time requires two agreements'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent', 'Carl', 'Dora' ) );
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-50 min' );
    vep_t_agreement( $e, $p['Anna'], $p['Dora'], '-49 min' );
    vep_t_agreement( $e, $p['Carl'], $p['Bent'], '-20 min' );
    same( array( $p['Anna'] ), winners( 'shortest_time', $e ) );
};

$tests['shortest time has no winner without two agreements'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent' ) );
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-50 min' );
    same( array(), winners( 'shortest_time', $e ) );
};

$tests['most agreements: tie is a shared first place, sorted by name'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Zeta', 'Anna', 'Carl', 'Dora' ) );
    vep_t_agreement( $e, $p['Zeta'], $p['Anna'], '-50 min' );
    vep_t_agreement( $e, $p['Zeta'], $p['Anna'], '-49 min' );
    vep_t_agreement( $e, $p['Carl'], $p['Dora'], '-30 min' );
    same( array( $p['Anna'], $p['Zeta'] ), winners( 'most_agreements', $e ) );
    vep_t_competitions();
    ( new CompetitionService() )->auto_select_winners_for_event( $e );
    same( array( $p['Anna'], $p['Zeta'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
};

$tests['most agreements: nobody wins with zero agreements'] = function () {
    $e = vep_t_event();
    vep_t_participants( $e, array( 'Anna', 'Bent' ) );
    same( array(), winners( 'most_agreements', $e ) );
};

$tests['cancelled agreements never count'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent', 'Carl', 'Dora' ) );
    vep_t_agreement( $e, $p['Carl'], $p['Dora'], '-55 min', 'cancelled' );
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-50 min' );
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-40 min' );
    foreach ( array( '-31 min', '-30 min', '-10 min -30 sec' ) as $offset ) {
        vep_t_agreement( $e, $p['Carl'], $p['Dora'], $offset, 'cancelled' );
    }
    $events = new EventService();
    same( 2, $events->count_agreements_for_event( $e ) );
    same( array( 'Anna', 'Bent' ), array_column( $events->get_event_leaderboard( $e, 10 ), 'organization_name' ) );
    same( 2, count( $events->get_recent_agreements( $e, 10 ) ) );
    $stats = $events->get_display_statistics( $e );
    same( 2, (int) $stats['total'] );
    same( 600, (int) $stats['first_agreement_seconds'] );
    $live = $events->get_live_event_stats( $e );
    same( 2, $live['summary']['total'] );
    same( array( $p['Anna'], $p['Bent'] ), winners( 'most_agreements', $e ) );
    same( array( $p['Anna'], $p['Bent'] ), winners( 'shortest_time', $e ) );
    same( array( $p['Anna'], $p['Bent'] ), winners( 'first_agreement', $e ) );
    same( array( $p['Anna'], $p['Bent'] ), winners( 'last_agreement', $e ) );
    same( array(), winners( 'deadline_rush', $e ) );
};

$tests['agreement competitions: both participants win unless set to initiator only'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent' ) );
    vep_t_competitions();
    vep_t_agreement( $e, $p['Bent'], $p['Anna'], '-10 min -30 sec' ); // Bent initiates.
    $service = new CompetitionService();
    $service->update_competition( vep_t_competition_id( 'last_agreement' ), array( 'initiator_only' => true ) );
    $service->auto_select_winners_for_event( $e );
    same( array( $p['Bent'], $p['Anna'] ), vep_t_stored_winners( $e, 'first_agreement' ), 'initiator first' );
    same( array( $p['Bent'], $p['Anna'] ), vep_t_stored_winners( $e, 'deadline_rush' ) );
    same( array( $p['Bent'] ), vep_t_stored_winners( $e, 'last_agreement' ) );
    $service->update_competition( vep_t_competition_id( 'last_agreement' ), array( 'title' => 'Renamed' ) );
    $service->recalculate_winners_for_event( $e );
    same( array( $p['Bent'] ), vep_t_stored_winners( $e, 'last_agreement' ), 'setting survives other edits' );
};

$tests['moving the end time recalculates automatic winners'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent', 'Carl' ) );
    vep_t_competitions();
    $service = new CompetitionService();
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-50 min' );
    $service->auto_select_winners_for_event( $e );
    same( array( $p['Anna'], $p['Bent'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
    vep_t_agreement( $e, $p['Carl'], $p['Bent'], '-5 min' );
    move_end( $e, '-1 min' );
    same( array( $p['Bent'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
};

$tests['moving the end time into the future removes end-of-event winners'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent' ) );
    vep_t_competitions();
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-50 min' );
    ( new CompetitionService() )->auto_select_winners_for_event( $e );
    move_end( $e, '+30 min' );
    same( array(), vep_t_stored_winners( $e, 'most_agreements' ) );
    same( array( $p['Anna'], $p['Bent'] ), vep_t_stored_winners( $e, 'first_agreement' ) );
};

$tests['moving the end time keeps manual winners'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent', 'Carl' ) );
    vep_t_competitions();
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-50 min' );
    $service = new CompetitionService();
    $service->set_winner( vep_t_competition_id( 'most_agreements' ), $p['Carl'], $e );
    $service->set_winner( vep_t_competition_id( 'custom' ), $p['Carl'], $e );
    move_end( $e, '-1 min' );
    same( array( $p['Carl'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
    same( array( $p['Carl'] ), vep_t_stored_winners( $e, 'custom' ) );
};

$tests['saving an event without moving dates keeps announced winners'] = function () {
    $e = vep_t_event( '-600 min', '-500 min' );
    $p = vep_t_participants( $e, array( 'Anna', 'Bent' ) );
    vep_t_competitions();
    $a = vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-550 min' );
    ( new CompetitionService() )->auto_select_winners_for_event( $e );
    $GLOBALS['wpdb']->update( vep_t_table( 'agreements' ), array( 'status' => 'cancelled' ), array( 'id' => $a ) );
    $event = ( new EventService() )->get_by_id( $e );
    ( new EventService() )->update_event( $e, array( 'name' => 'Renamed', 'start_date' => $event->start_date, 'end_date' => $event->end_date ) );
    same( array( $p['Anna'], $p['Bent'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
};

$tests['cancelling an agreement right after the end updates automatic winners'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent', 'Carl' ) );
    vep_t_competitions();
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-50 min' );
    $extra = vep_t_agreement( $e, $p['Carl'], $p['Bent'], '-40 min' );
    ( new CompetitionService() )->auto_select_winners_for_event( $e );
    same( array( $p['Bent'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
    ( new EventService() )->update_agreement( $extra, array( 'status' => 'cancelled' ) );
    same( array( $p['Anna'], $p['Bent'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
};

$tests['cancelling an agreement long after the event keeps announced winners'] = function () {
    $e = vep_t_event( '-600 min', '-500 min' );
    $p = vep_t_participants( $e, array( 'Anna', 'Bent' ) );
    vep_t_competitions();
    $a = vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-550 min' );
    ( new CompetitionService() )->auto_select_winners_for_event( $e );
    ( new EventService() )->update_agreement( $a, array( 'status' => 'cancelled' ) );
    ( new CompetitionService() )->auto_select_winners_for_event( $e );
    same( array( $p['Anna'], $p['Bent'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
};

$tests['deleting a winner selects a new automatic winner'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent', 'Carl' ) );
    vep_t_competitions();
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-50 min' );
    vep_t_agreement( $e, $p['Bent'], $p['Carl'], '-45 min' );
    vep_t_agreement( $e, $p['Bent'], $p['Carl'], '-40 min' );
    $service = new CompetitionService();
    $service->auto_select_winners_for_event( $e );
    $service->set_winner( vep_t_competition_id( 'custom' ), $p['Bent'], $e );
    same( array( $p['Bent'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
    vep_t_agreement( $e, $p['Anna'], $p['Carl'], '-30 min' );
    ( new ParticipantService() )->delete_participant( $p['Bent'] );
    same( array( $p['Anna'], $p['Carl'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
    same( array(), vep_t_stored_winners( $e, 'custom' ) );
};

$tests['deleting one of two shared winners of an old event keeps the other'] = function () {
    $e = vep_t_event( '-600 min', '-500 min' );
    $p = vep_t_participants( $e, array( 'Anna', 'Bent' ) );
    vep_t_competitions();
    vep_t_agreement( $e, $p['Anna'], $p['Bent'], '-550 min' );
    ( new CompetitionService() )->auto_select_winners_for_event( $e );
    ( new ParticipantService() )->delete_participant( $p['Anna'] );
    same( array( $p['Bent'] ), vep_t_stored_winners( $e, 'most_agreements' ) );
};

$tests['updating a competition without text changes is a success'] = function () {
    vep_t_event();
    vep_t_competitions();
    $id = vep_t_competition_id( 'custom' );
    $c  = $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . vep_t_table( 'competitions' ) . " WHERE id = $id" );
    same( true, ( new CompetitionService() )->update_competition( $id, array( 'title' => $c->title, 'description' => $c->description, 'is_active' => 1 ) ) );
};

$tests['re-approval keeps the participant number'] = function () {
    $e = vep_t_event();
    $p = vep_t_participants( $e, array( 'Anna', 'Bent', 'Carl' ) );
    $s = new ParticipantService();
    $s->unapprove_participant( $p['Bent'] );
    $s->approve_participant( $p['Bent'] );
    same( 2, (int) $s->get_by_id( $p['Bent'] )->participant_number );
};

$tests['mail worker sends more than five mails per run'] = function () {
    update_option( 'vep_email_settings', array( 'api_key' => 'test', 'sender_email' => 'a@example.com' ) );
    $sent = 0;
    $mock = function () use ( &$sent ) {
        ++$sent;
        return array( 'headers' => array(), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => '{"data":{"failed":0,"email_id":"x"}}', 'cookies' => array(), 'filename' => null );
    };
    add_filter( 'pre_http_request', $mock );
    for ( $i = 0; $i < 30; $i++ ) {
        $GLOBALS['wpdb']->insert( vep_t_table( 'transactional_emails' ), array( 'status' => 'pending', 'scheduled_at' => '2020-01-01 00:00:00', 'payload' => '{"to":["a@example.com"],"subject":"x","text_body":"x"}' ) );
    }
    do_action( 'vep_process_transactional_email_queue' );
    remove_filter( 'pre_http_request', $mock );
    delete_option( 'vep_email_settings' );
    same( 30, $sent );
};

$tests['mail worker stops when its time budget is used'] = function () {
    update_option( 'vep_email_settings', array( 'api_key' => 'test', 'sender_email' => 'a@example.com' ) );
    $mock = function () {
        return array( 'headers' => array(), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => '{"data":{"failed":0}}', 'cookies' => array(), 'filename' => null );
    };
    add_filter( 'pre_http_request', $mock );
    add_filter( 'vep_transactional_email_time_budget', '__return_zero' );
    for ( $i = 0; $i < 3; $i++ ) {
        $GLOBALS['wpdb']->insert( vep_t_table( 'transactional_emails' ), array( 'status' => 'pending', 'scheduled_at' => '2020-01-01 00:00:00', 'payload' => '{"to":["a@example.com"],"subject":"x","text_body":"x"}' ) );
    }
    do_action( 'vep_process_transactional_email_queue' );
    remove_filter( 'pre_http_request', $mock );
    remove_filter( 'vep_transactional_email_time_budget', '__return_zero' );
    delete_option( 'vep_email_settings' );
    same( '1', $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . vep_t_table( 'transactional_emails' ) . " WHERE status = 'sent'" ) );
};

foreach ( array( 'maybe_upgrade' => 'upgrade on page load', 'install' => 'deactivate + reactivate' ) as $method => $label ) {
    $tests[ "database migration from 1.1.0 keeps winners ($label)" ] = function () use ( $method ) {
        global $wpdb;
        $e = vep_t_event();
        $p = vep_t_participants( $e, array( 'Anna', 'Bent' ) );
        vep_t_competitions();
        $table = vep_t_table( 'competition_winners' );
        // Recreate the exact 1.1.0 table.
        $wpdb->query( "DROP TABLE $table" );
        $wpdb->query( "CREATE TABLE $table (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, event_id bigint(20) UNSIGNED NOT NULL,
            competition_id bigint(20) UNSIGNED NOT NULL, winner_id bigint(20) UNSIGNED DEFAULT NULL,
            winner_text varchar(255) DEFAULT NULL, created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id),
            UNIQUE KEY event_competition (event_id, competition_id), KEY event_id (event_id), KEY competition_id (competition_id)
        ) " . $wpdb->get_charset_collate() );
        $wpdb->insert( $table, array( 'event_id' => $e, 'competition_id' => 1, 'winner_id' => $p['Anna'] ) );
        $wpdb->insert( $table, array( 'event_id' => $e, 'competition_id' => 2, 'winner_text' => 'Free text' ) );
        $wpdb->insert( $table, array( 'event_id' => $e, 'competition_id' => 3, 'winner_id' => 99999 ) );
        update_option( 'vep_db_version', '1.1.0' );

        ( new Installer() )->$method();

        same( '', $wpdb->last_error );
        same( VEP_DB_VERSION, get_option( 'vep_db_version' ) );
        $rows = $wpdb->get_results( "SELECT * FROM $table ORDER BY competition_id", ARRAY_A );
        same( 2, count( $rows ), 'the row of a deleted participant is removed, the others stay' );
        same( (string) $p['Anna'], $rows[0]['winner_id'] );
        same( '1', $rows[0]['is_manual'], 'existing winners are protected' );
        same( 'Free text', $rows[1]['winner_text'] );

        // Running it again must not change anything.
        $wpdb->update( $table, array( 'is_manual' => 0 ), array( 'competition_id' => 1 ) );
        update_option( 'vep_db_version', '1.1.0' );
        ( new Installer() )->$method();
        same( '0', $wpdb->get_var( "SELECT is_manual FROM $table WHERE competition_id = 1" ) );
        $wpdb->insert( $table, array( 'event_id' => $e, 'competition_id' => 9 ) );
        same( '0', $wpdb->get_var( "SELECT is_manual FROM $table WHERE competition_id = 9" ), 'new rows default to automatic' );
    };
}

/* ---------------------------------------------------------------- */

function same( $expected, $actual, $what = '' ) {
    if ( $expected !== $actual ) {
        throw new Exception( trim( $what . ' expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) ) );
    }
}

function winners( $type, $event_id ) {
    return ( new CompetitionService() )->get_competition_winners( $type, $event_id );
}

function move_end( $event_id, $offset ) {
    $event = ( new EventService() )->get_by_id( $event_id );
    ( new EventService() )->update_event( $event_id, array( 'name' => $event->name, 'start_date' => $event->start_date, 'end_date' => vep_t_time( $offset ) ) );
}

$failed = 0;
foreach ( $tests as $name => $test ) {
    vep_t_reset();
    try {
        $test();
        echo "PASS  $name\n";
    } catch ( Throwable $t ) {
        ++$failed;
        echo "FAIL  $name\n      {$t->getMessage()}\n";
    }
}
vep_t_reset();
echo "\n" . ( count( $tests ) - $failed ) . '/' . count( $tests ) . " passed\n";
exit( $failed ? 1 : 0 );
