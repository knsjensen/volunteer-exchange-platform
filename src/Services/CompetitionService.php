<?php
/**
 * Competition Service
 *
 * @package VEP
 * @subpackage Services
 * @since 1.0.0
 */

namespace VolunteerExchangePlatform\Services;

use VolunteerExchangePlatform\Database\CompetitionRepository;
use VolunteerExchangePlatform\Database\CompetitionWinnerRepository;
use VolunteerExchangePlatform\Database\EventRepository;
use VolunteerExchangePlatform\Database\ParticipantRepository;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Competition Service class
 *
 * Handles business logic for competitions.
 *
 * @package VolunteerExchangePlatform\Services
 */
class CompetitionService extends AbstractService {
    
    /**
     * Competition repository
     *
     * @var CompetitionRepository
     */
    private $competition_repository;
    
    /**
     * Competition winner repository
     *
     * @var CompetitionWinnerRepository
     */
    private $winner_repository;

    /**
     * Event repository
     *
     * @var EventRepository
     */
    private $event_repository;

    /**
     * Participant repository
     *
     * @var ParticipantRepository
     */
    private $participant_repository;

    /**
     * Seconds after the event end in which changed agreements still affect
     * automatic winners (same as the agreement grace window). Later changes
     * must not alter winners that have been announced.
     */
    const RECALCULATE_GRACE_SECONDS = 1800;

    /**
     * Competitions won by the participants of a single agreement.
     */
    const AGREEMENT_TYPES = array( 'first_agreement', 'last_agreement', 'deadline_rush' );

    /**
     * Constructor
     *
     * @param CompetitionRepository|null       $competition_repository Competition repository
     * @param EventRepository|null             $event_repository       Event repository
     * @param ParticipantRepository|null       $participant_repository Participant repository
     * @param CompetitionWinnerRepository|null $winner_repository      Competition winner repository
     */
    public function __construct(
        ?CompetitionRepository $competition_repository = null,
        ?EventRepository $event_repository = null,
        ?ParticipantRepository $participant_repository = null,
        ?CompetitionWinnerRepository $winner_repository = null
    ) {
        $this->competition_repository = $competition_repository ?: new CompetitionRepository();
        $this->event_repository       = $event_repository       ?: new EventRepository();
        $this->participant_repository = $participant_repository  ?: new ParticipantRepository();
        $this->winner_repository      = $winner_repository      ?: new CompetitionWinnerRepository();
    }

    /**
     * Keep stored winners in step with changed events, agreements and participants.
     *
     * Called once for the shared service instance (see Plugin::run()).
     *
     * @return void
     */
    public function register_hooks() {
        add_action( 'vep_event_dates_changed', array( $this, 'recalculate_winners_for_event' ) );
        add_action( 'vep_agreement_changed', array( $this, 'handle_agreement_changed' ) );
        add_action( 'vep_participant_deleted', array( $this, 'handle_participant_deleted' ), 10, 2 );
    }

    /**
     * Get active competitions enriched with per-event winner data.
     *
     * @param int $event_id Event ID
     * @return array
     */
    public function get_active_competitions( $event_id ) {
        return $this->enrich_competitions_with_winners(
            $this->competition_repository->get_active(),
            $event_id
        );
    }

    /**
     * Get inactive competitions enriched with per-event winner data.
     *
     * @param int $event_id Event ID
     * @return array
     */
    public function get_inactive_competitions( $event_id ) {
        return $this->enrich_competitions_with_winners(
            $this->competition_repository->get_inactive(),
            $event_id
        );
    }

    /**
     * Get all active competitions enriched with per-event winner data.
     *
     * @param int $event_id Event ID
     * @return array
     */
    public function get_competitions_for_event( $event_id ) {
        return $this->enrich_competitions_with_winners(
            $this->competition_repository->get_active(),
            $event_id
        );
    }

    /**
     * Enrich a list of competition objects with winner data for a specific event.
     *
     * @param array $competitions Array of competition objects.
     * @param int   $event_id     Event ID.
     * @return array The same array, each object augmented with winner_id / winner_text.
     */
    public function enrich_competitions_with_winners( array $competitions, $event_id ) {
        if ( empty( $competitions ) ) {
            return $competitions;
        }

        if ( (int) $event_id <= 0 ) {
            foreach ( $competitions as $competition ) {
                $competition->winner_id   = null;
                $competition->winner_ids  = array();
                $competition->winner_text = null;
                $competition->is_manual   = false;
            }
            return $competitions;
        }

        $winners_map = $this->winner_repository->get_all_for_event_keyed( (int) $event_id );

        foreach ( $competitions as $competition ) {
            $id     = (int) $competition->id;
            $winner = isset( $winners_map[ $id ] ) ? $winners_map[ $id ] : null;

            $competition->winner_ids  = $winner ? CompetitionWinnerRepository::winner_ids( $winner ) : array();
            $competition->winner_id   = $competition->winner_ids ? $competition->winner_ids[0] : null;
            $competition->is_manual   = $winner && ! empty( $winner->is_manual );
            $competition->winner_text = ( $winner && null !== $winner->winner_text && '' !== $winner->winner_text )
                ? $winner->winner_text
                : null;
        }

        return $competitions;
    }

    /**
     * Create a new competition
     *
     * @param array $data Competition data
     * @return int|false Competition ID or false on failure
     */
    public function create_competition( array $data ) {
        if ( empty( $data['sort_order'] ) ) {
            $data['sort_order'] = count( $this->competition_repository->get_all() ) + 1;
        }

        // Strip event-specific or winner fields; competitions are now global.
        unset( $data['event_id'], $data['winner_id'], $data['winner_text'] );

        return $this->competition_repository->create( $data );
    }

    /**
     * Ensure all predefined competitions exist globally.
     *
     * Idempotent; safe to call multiple times.
     *
     * @return int Number of competitions created.
     */
    public function ensure_default_competitions() {
        $created     = 0;
        $definitions = $this->get_default_competition_definitions();

        foreach ( $definitions as $index => $definition ) {
            if ( 'custom' === $definition['type'] ) {
                $existing = $this->competition_repository->get_by_type_and_title(
                    $definition['type'],
                    $definition['title']
                );
            } else {
                $existing = $this->competition_repository->get_by_type( $definition['type'] );
            }

            if ( $existing ) {
                continue;
            }

            $result = $this->competition_repository->create(
                array(
                    'type'        => $definition['type'],
                    'title'       => $definition['title'],
                    'description' => isset( $definition['description'] ) ? $definition['description'] : '',
                    'is_active'   => ( 'custom' === $definition['type'] ) ? 1 : 0,
                    'sort_order'  => $index + 1,
                )
            );

            if ( $result ) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * Back-compat alias for ensure_default_competitions().
     *
     * The $event_id parameter is ignored; competitions are now global.
     *
     * @param int $event_id Ignored.
     * @return int
     */
    public function ensure_default_competitions_for_event( $event_id ) {
        return $this->ensure_default_competitions();
    }

    /**
     * Update a competition
     *
     * @param int   $id   Competition ID
     * @param array $data Competition data (winner fields are managed via set_winner / set_winner_text)
     * @return bool
     */
    public function update_competition( $id, array $data ) {
        $update_data = array();
        $format      = array();

        if ( isset( $data['title'] ) ) {
            $update_data['title'] = sanitize_text_field( $data['title'] );
            $format[] = '%s';
        }

        if ( isset( $data['description'] ) ) {
            $update_data['description'] = sanitize_textarea_field( $data['description'] );
            $format[] = '%s';
        }

        if ( isset( $data['is_active'] ) ) {
            $update_data['is_active'] = (int) $data['is_active'];
            $format[] = '%d';
        }

        if ( isset( $data['winner_input_type'] ) ) {
            $winner_input_type = in_array( $data['winner_input_type'], array( 'dropdown', 'text' ), true )
                ? $data['winner_input_type']
                : 'dropdown';
            $update_data['winner_input_type'] = $winner_input_type;
            $format[] = '%s';
        }

        if ( isset( $data['initiator_only'] ) ) {
            $update_data['custom_data'] = wp_json_encode( array( 'initiator_only' => (bool) $data['initiator_only'] ) );
            $format[] = '%s';
        }

        if ( isset( $data['sort_order'] ) ) {
            $update_data['sort_order'] = (int) $data['sort_order'];
            $format[] = '%d';
        }

        if ( empty( $update_data ) ) {
            return false;
        }

        // wpdb returns 0 when nothing changed; only false is an error.
        return false !== $this->competition_repository->update( $update_data, array( 'id' => $id ), $format, array( '%d' ) );
    }

    /**
     * Delete a competition (only if it's custom type)
     *
     * @param int $id Competition ID
     * @return bool
     */
    public function delete_competition( $id ) {
        $competition = $this->competition_repository->get_by_id( $id );
        
        if ( ! $competition ) {
            return false;
        }
        
        // Only custom competitions can be deleted
        if ( 'custom' !== $competition->type ) {
            return false;
        }
        
        return $this->competition_repository->delete_by_id( $id );
    }

    /**
     * Activate a competition
     *
     * @param int $id Competition ID
     * @return bool
     */
    public function set_active( $id ) {
        return $this->competition_repository->update( array( 'is_active' => 1 ), array( 'id' => (int) $id ), array( '%d' ), array( '%d' ) );
    }

    /**
     * Deactivate a competition
     *
     * @param int $id Competition ID
     * @return bool
     */
    public function set_inactive( $id ) {
        return $this->competition_repository->update( array( 'is_active' => 0 ), array( 'id' => (int) $id ), array( '%d' ), array( '%d' ) );
    }

    /**
     * Reorder competitions
     *
     * @param array $order_map Array of competition_id => sort_order
     * @return bool
     */
    public function reorder_competitions( array $order_map ) {
        return $this->competition_repository->update_sort_order( $order_map );
    }

    /**
     * Whether only the initiator wins an agreement competition (default: both participants).
     *
     * @param object $competition Competition object.
     * @return bool
     */
    public function is_initiator_only( $competition ) {
        $settings = ! empty( $competition->custom_data ) ? json_decode( (string) $competition->custom_data, true ) : null;

        return is_array( $settings ) && ! empty( $settings['initiator_only'] );
    }

    /**
     * Select the winner of one competition again, unless it was chosen manually.
     *
     * @param int $competition_id Competition ID.
     * @param int $event_id       Event ID.
     * @return void
     */
    public function refresh_automatic_winner( $competition_id, $event_id ) {
        if ( $this->has_automatic_winner( $competition_id, $event_id ) ) {
            $this->set_winner( $competition_id, null, $event_id );
            $this->auto_select_winners_for_event( $event_id );
        }
    }

    /**
     * Whether a competition currently has a winner that was selected automatically.
     *
     * @param int $competition_id Competition ID.
     * @param int $event_id       Event ID.
     * @return bool
     */
    public function has_automatic_winner( $competition_id, $event_id ) {
        $row = $this->winner_repository->get_by_event_and_competition( (int) $event_id, (int) $competition_id );

        return $row && empty( $row->is_manual ) && ! empty( $row->winner_id );
    }

    /**
     * Set winner for a competition on a specific event.
     *
     * Pass null as $winner_id to clear the winner (deletes the winner record).
     *
     * @param int      $competition_id Competition ID
     * @param int|null $winner_id      Participant ID or null to clear
     * @param int      $event_id       Event ID
     * @return bool
     */
    public function set_winner( $competition_id, $winner_id = null, $event_id = 0 ) {
        if ( $winner_id ) {
            $result = $this->winner_repository->upsert( (int) $event_id, (int) $competition_id, (int) $winner_id, null, true );
        } else {
            $result = $this->winner_repository->reset_for_event_and_competition( (int) $event_id, (int) $competition_id );
        }

        $this->flush_display_cache( $event_id );

        return $result;
    }

    /**
     * Set free-text winner for a competition on a specific event.
     *
     * Pass an empty string to clear the winner text.
     *
     * @param int    $competition_id Competition ID
     * @param string $winner_text    Free-text winner value
     * @param int    $event_id       Event ID
     * @return bool
     */
    public function set_winner_text( $competition_id, $winner_text, $event_id = 0 ) {
        if ( '' !== $winner_text ) {
            $result = $this->winner_repository->upsert( (int) $event_id, (int) $competition_id, null, sanitize_text_field( $winner_text ), true );
        } else {
            $result = $this->winner_repository->reset_for_event_and_competition( (int) $event_id, (int) $competition_id );
        }

        $this->flush_display_cache( $event_id );

        return $result;
    }

    /**
     * Reset all competition winners for an event.
     *
     * @param int $event_id Event ID
     * @return bool
     */
    public function reset_all_winners_for_event( $event_id ) {
        $result = $this->winner_repository->reset_all_for_event( (int) $event_id );
        $this->flush_display_cache( $event_id );

        return $result;
    }

    /**
     * Check if a competition can be deleted
     *
     * @param int $competition_id Competition ID
     * @return bool
     */
    public function can_delete_competition( $competition_id ) {
        $competition = $this->competition_repository->get_by_id( $competition_id );
        
        if ( ! $competition ) {
            return false;
        }
        
        return 'custom' === $competition->type;
    }

    /**
     * Auto-select winner if criteria are met.
     *
     * The competition object must already be enriched with winner_id / winner_text
     * (via enrich_competitions_with_winners / get_competitions_for_event).
     *
     * @param object $competition Enriched competition object.
     * @param object $event       Event object.
     * @return int[] Participant IDs if winners were set, empty otherwise (several when first place is shared)
     */
    public function auto_select_winner_if_needed( $competition, $event ) {
        if ( ! is_object( $competition ) || ! is_object( $event ) || empty( $event->id ) ) {
            return array();
        }

        if ( ! (int) $competition->is_active || $competition->winner_id ) {
            // Inactive or already has a winner.
            return array();
        }

        // Text-type custom competitions are winner-managed manually; skip auto-select.
        if ( isset( $competition->winner_input_type ) && 'text' === $competition->winner_input_type ) {
            return array();
        }

        if ( ! $this->should_auto_select_now( $competition->type, $event ) ) {
            return array();
        }

        $winner_ids = $this->get_competition_winners( $competition->type, (int) $event->id, $this->is_initiator_only( $competition ) );

        if ( $winner_ids ) {
            $this->winner_repository->upsert( (int) $event->id, (int) $competition->id, $winner_ids[0], null, false, $winner_ids );
        }

        return $winner_ids;
    }

    /**
     * Auto-select winners for all eligible competitions on an event.
     *
     * Winners already stored are left alone; see recalculate_winners_for_event().
     *
     * @param int $event_id Event ID.
     * @return array Competition ID => array of winner IDs for newly selected winners.
     */
    public function auto_select_winners_for_event( $event_id ) {
        $event = (int) $event_id > 0 ? $this->event_repository->get_by_id( (int) $event_id ) : null;

        if ( ! is_object( $event ) ) {
            return array();
        }

        $selected_winners = array();

        foreach ( $this->get_competitions_for_event( (int) $event_id ) as $competition ) {
            $winner_ids = $this->auto_select_winner_if_needed( $competition, $event );

            if ( $winner_ids ) {
                $selected_winners[ (int) $competition->id ] = $winner_ids;
            }
        }

        if ( $selected_winners ) {
            $this->flush_display_cache( $event_id );
        }

        return $selected_winners;
    }

    /**
     * Discard the automatic winners of an event and select them again.
     *
     * Winners chosen by an administrator are kept.
     *
     * @param int $event_id Event ID.
     * @return void
     */
    public function recalculate_winners_for_event( $event_id ) {
        foreach ( $this->winner_repository->get_all_for_event_keyed( (int) $event_id ) as $competition_id => $row ) {
            if ( empty( $row->is_manual ) ) {
                $this->winner_repository->reset_for_event_and_competition( (int) $event_id, $competition_id );
            }
        }

        $this->auto_select_winners_for_event( $event_id );
        $this->flush_display_cache( $event_id );
    }

    /**
     * An agreement was edited, cancelled or deleted.
     *
     * @param int $event_id Event ID.
     * @return void
     */
    public function handle_agreement_changed( $event_id ) {
        if ( $this->is_within_recalculation_window( $event_id ) ) {
            $this->recalculate_winners_for_event( $event_id );
        }
    }

    /**
     * A participant was deleted: they can no longer be a winner.
     *
     * @param int $participant_id Participant ID.
     * @param int $event_id       Event ID.
     * @return void
     */
    public function handle_participant_deleted( $participant_id, $event_id ) {
        foreach ( $this->winner_repository->get_all_for_participant( $participant_id ) as $row ) {
            $remaining = array_values( array_diff( CompetitionWinnerRepository::winner_ids( $row ), array( (int) $participant_id ) ) );

            if ( $remaining ) {
                $this->winner_repository->upsert( $row->event_id, $row->competition_id, $remaining[0], null, ! empty( $row->is_manual ), $remaining );
            } else {
                $this->winner_repository->reset_for_event_and_competition( $row->event_id, $row->competition_id );
            }
        }

        if ( $this->is_within_recalculation_window( $event_id ) ) {
            $this->recalculate_winners_for_event( $event_id );
            return;
        }

        $this->auto_select_winners_for_event( $event_id );
        $this->flush_display_cache( $event_id );
    }

    /**
     * Whether changed agreements may still alter automatic winners.
     *
     * @param int $event_id Event ID.
     * @return bool
     */
    private function is_within_recalculation_window( $event_id ) {
        $event = $this->event_repository->get_by_id( (int) $event_id );
        if ( ! is_object( $event ) ) {
            return false;
        }

        try {
            $end = new \DateTimeImmutable( (string) $event->end_date, wp_timezone() );
        } catch ( \Exception $e ) {
            return false;
        }

        return time() <= $end->getTimestamp() + self::RECALCULATE_GRACE_SECONDS;
    }

    /**
     * Drop the cached winner list of the fullscreen display.
     *
     * @param int $event_id Event ID.
     * @return void
     */
    private function flush_display_cache( $event_id ) {
        delete_transient( 'vep_display_comp_summary_' . (int) $event_id );
    }

    /**
     * Get competition winners based on type.
     *
     * @param string $type     Competition type.
     * @param int    $event_id Event ID.
     * @param bool   $initiator_only For agreement competitions: only the initiator wins, not both participants.
     * @return int[] Participant IDs, sorted by name when first place is shared (agreements: initiator first).
     */
    public function get_competition_winners( $type, $event_id, $initiator_only = false ) {
        $participant = null;
        $agreement   = null;

        switch ( $type ) {
            case 'first_registered':
                $participant = $this->participant_repository->get_first_registered( $event_id );
                break;

            case 'last_minute':
                $participant = $this->participant_repository->get_last_minute_registration( $event_id );
                break;

            case 'longest_description':
                $participant = $this->participant_repository->get_longest_description( $event_id );
                break;

            case 'first_agreement':
                $agreement = $this->event_repository->get_first_agreement( $event_id );
                break;

            case 'last_agreement':
                $agreement = $this->event_repository->get_last_agreement( $event_id );
                break;

            case 'deadline_rush':
                $agreement = $this->event_repository->get_deadline_rush_agreement( $event_id );
                break;

            case 'most_agreements':
            case 'shortest_time':
                return $this->get_shared_first_place( $type, (int) $event_id );
        }

        if ( $participant ) {
            return array( (int) $participant->id );
        }

        if ( $agreement ) {
            // The initiator if available, else participant 1.
            $initiator = (int) ( $agreement->initiator_id ?: $agreement->participant1_id );
            if ( $initiator_only ) {
                return array( $initiator );
            }

            return array_values( array_unique( array( $initiator, (int) $agreement->participant1_id, (int) $agreement->participant2_id ) ) );
        }

        return array();
    }

    /**
     * Everyone on first place in an agreement-based competition.
     *
     * @param string $type     'most_agreements' or 'shortest_time'.
     * @param int    $event_id Event ID.
     * @return int[] Participant IDs sorted by name; empty when nobody qualifies.
     */
    private function get_shared_first_place( $type, $event_id ) {
        $times = array();
        foreach ( $this->event_repository->get_counted_agreements_for_stats( $event_id ) as $row ) {
            foreach ( array_unique( array( (int) $row->participant1_id, (int) $row->participant2_id ) ) as $participant_id ) {
                $times[ $participant_id ][] = strtotime( $row->created_at . ' UTC' );
            }
        }

        $names  = array();
        $scores = array();
        foreach ( $this->event_repository->get_participant_names_for_stats( $event_id ) as $participant ) {
            $id = (int) $participant->id;
            if ( empty( $participant->is_approved ) || empty( $times[ $id ] ) ) {
                continue;
            }

            if ( 'most_agreements' === $type ) {
                $scores[ $id ] = count( $times[ $id ] );
            } else {
                // Rows are ordered by time. Same-second agreements (gap 0) are
                // ignored, like in the live statistics.
                $gaps = array();
                for ( $i = 1, $n = count( $times[ $id ] ); $i < $n; $i++ ) {
                    $gaps[] = $times[ $id ][ $i ] - $times[ $id ][ $i - 1 ];
                }
                $gaps = array_filter( $gaps );
                if ( ! $gaps ) {
                    continue;
                }
                $scores[ $id ] = min( $gaps );
            }
            $names[ $id ] = (string) $participant->organization_name;
        }

        if ( ! $scores ) {
            return array();
        }

        $winners = array_keys( $scores, 'most_agreements' === $type ? max( $scores ) : min( $scores ), true );
        usort(
            $winners,
            static function ( $a, $b ) use ( $names ) {
                return strcasecmp( $names[ $a ], $names[ $b ] );
            }
        );

        return $winners;
    }

    /**
     * Check if competition winner should be auto-selected now.
     *
     * Timing rules:
     * - After event start: first_registered, last_minute, longest_description, first_agreement
     * - After event end: last_agreement, deadline_rush, most_agreements, shortest_time
     *
     * @param string $type Competition type.
     * @param object $event Event object.
     * @return bool
     */
    public function should_auto_select_now( $type, $event ) {
        if ( ! is_object( $event ) ) {
            return false;
        }

        $timezone = wp_timezone();
        // SERVER time (epoch); event dates are parsed as WP-local wall time below.
        $current_time = time();

        $to_timestamp = static function ( $value ) use ( $timezone ) {
            $value = trim( (string) $value );
            if ( '' === $value ) {
                return false;
            }

            $formats = array(
                'Y-m-d H:i:s',
                'Y-m-d H:i',
                'Y-m-d H:i:sP',
                'Y-m-d H:iP',
                'Y-m-d\\TH:i:s',
                'Y-m-d\\TH:i',
                'Y-m-d\\TH:i:sP',
                'Y-m-d\\TH:iP',
            );

            foreach ( $formats as $format ) {
                $date = \DateTimeImmutable::createFromFormat( $format, $value, $timezone );
                if ( ! ( $date instanceof \DateTimeImmutable ) ) {
                    continue;
                }

                $errors = \DateTimeImmutable::getLastErrors();
                if ( false === $errors || ( 0 === (int) $errors['warning_count'] && 0 === (int) $errors['error_count'] ) ) {
                    return $date->getTimestamp();
                }
            }

            try {
                $date = new \DateTimeImmutable( $value, $timezone );
                return $date->getTimestamp();
            } catch ( \Exception $e ) {
                return false;
            }
        };

        $start_time = $to_timestamp( $event->start_date );
        $end_time = $to_timestamp( $event->end_date );

        if ( false === $start_time || false === $end_time ) {
            // Fallback for legacy/bad datetime values in existing events.
            // If event is active, allow "after start" competitions to auto-select.
            if ( in_array( $type, array( 'first_registered', 'last_minute', 'longest_description', 'first_agreement' ), true ) ) {
                return ! empty( $event->is_active );
            }

            return false;
        }
        
        // After event start competitions
        if ( in_array( $type, array( 'first_registered', 'last_minute', 'longest_description', 'first_agreement' ), true ) ) {
            return $current_time >= $start_time;
        }
        
        // After event end competitions
        if ( in_array( $type, array( 'last_agreement', 'deadline_rush', 'most_agreements', 'shortest_time' ), true ) ) {
            return $current_time >= $end_time;
        }
        
        return false;
    }

    /**
     * Get competition with localized type name
     *
     * @param object $competition Competition object
     * @return object Competition with localized type_label
     */
    public function get_competition_with_label( $competition ) {
        $labels = array(
            'first_registered'   => __( 'First Registered Participant', 'volunteer-exchange-platform' ),
            'last_minute'        => __( 'Last Minute Registration', 'volunteer-exchange-platform' ),
            'longest_description' => __( 'Longest Description', 'volunteer-exchange-platform' ),
            'first_agreement'    => __( 'First Agreement', 'volunteer-exchange-platform' ),
            'last_agreement'     => __( 'Last Agreement of the Day', 'volunteer-exchange-platform' ),
            'deadline_rush'      => __( 'Last Minute Agreement', 'volunteer-exchange-platform' ),
            'most_agreements'    => __( 'Actor with Most Agreements', 'volunteer-exchange-platform' ),
            'shortest_time'      => __( 'Shortest Time Between Agreements', 'volunteer-exchange-platform' ),
            'custom'             => __( 'Custom Competition', 'volunteer-exchange-platform' ),
        );
        
        $competition->type_label = isset( $labels[ $competition->type ] ) ? $labels[ $competition->type ] : $competition->type;
        
        return $competition;
    }

            /**
             * Get predefined competition definitions.
             *
             * @return array
             */
            private function get_default_competition_definitions() {
                return array(
                    array(
                        'type'  => 'first_registered',
                        'title' => __( 'First Registered Participant', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til den deltager, der først blev registreret til eventet.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'last_minute',
                        'title' => __( 'Last Minute Registration', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til den deltager, der registrerede sig senest op mod eventstart.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'longest_description',
                        'title' => __( 'Longest Description', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til den deltager, der har skrevet den længste profilbeskrivelse.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'first_agreement',
                        'title' => __( 'First Agreement', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til begge deltagere i den første aftale, der blev indgået på eventet.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'last_agreement',
                        'title' => __( 'Last Agreement of the Day', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til begge deltagere i dagens sidste aftale.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'deadline_rush',
                        'title' => __( 'Last Minute Agreement', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til begge deltagere i den aftale, der blev indgået tættest på eventets afslutning.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'most_agreements',
                        'title' => __( 'Actor with Most Agreements', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til den deltager, der har indgået flest aftaler i løbet af eventet.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'shortest_time',
                        'title' => __( 'Shortest Time Between Agreements', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til den deltager, der hurtigst lavede to aftaler efter hinanden.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'custom',
                        'title' => __( 'Bedste børsudklædning', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til den aktør, der har den mest kreative og gennemførte udklædning.', 'volunteer-exchange-platform' ),
                    ),
                    array(
                        'type'  => 'custom',
                        'title' => __( 'Bedste børsoptræden', 'volunteer-exchange-platform' ),
                        'description' => __( 'Gives til den stand, der skaber den bedste energi, formidling og oplevelse.', 'volunteer-exchange-platform' ),
                    ),
                );
            }
}
