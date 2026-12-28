<?php
/**
 * Settings of the fullscreen event display.
 *
 * Single place that reads the display options, used both when the admin page
 * is rendered and when open screens poll for changes.
 *
 * @package VEP
 * @subpackage Services
 */

namespace VolunteerExchangePlatform\Services;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class DisplaySettings {

    /**
     * Get all display settings, sanitized and with defaults applied.
     *
     * @param object|null $event Event whose name is used when no title is set.
     * @return array
     */
    public static function get_all( $event = null ) {
        $title = (string) get_option( 'vep_display_title', '' );
        if ( '' === $title && $event && isset( $event->name ) ) {
            $title = (string) $event->name;
        }

        $closing_text = (string) get_option( 'vep_display_closing_text', '' );
        $time_up_text = (string) get_option( 'vep_display_time_up_text', '' );

        return array(
            'title'             => $title,
            'mode'              => self::one_of( get_option( 'vep_display_mode' ), array( 'leaderboard', 'recent_agreements', 'none' ) ),
            'background_type'   => self::one_of( get_option( 'vep_display_background_type' ), array( 'gradient', 'solid' ) ),
            'solid_color'       => self::color( 'vep_display_background_solid_color', '#1e3c72' ),
            'gradient_color_1'  => self::color( 'vep_display_background_gradient_color_1', '#db870f' ),
            'gradient_color_2'  => self::color( 'vep_display_background_gradient_color_2', '#db870f' ),
            'gradient_color_3'  => self::color( 'vep_display_background_gradient_color_3', '#b014db' ),
            'gradient_stop_1'   => self::number( 'vep_display_background_gradient_stop_1', 10, 100 ),
            'gradient_stop_2'   => self::number( 'vep_display_background_gradient_stop_2', 47, 100 ),
            'gradient_stop_3'   => self::number( 'vep_display_background_gradient_stop_3', 85, 100 ),
            'gradient_angle'    => self::number( 'vep_display_background_gradient_angle', 128, 360 ),
            'text_color'        => self::color( 'vep_display_text_color', '#ffffff' ),
            'closing_text'      => '' !== $closing_text ? $closing_text : __( 'Tak for denne gang', 'volunteer-exchange-platform' ),
            'time_up_text'      => '' !== $time_up_text ? $time_up_text : __( 'Tiden er gået', 'volunteer-exchange-platform' ),
            'hide_buttons'      => (bool) get_option( 'vep_display_hide_buttons', 1 ),
            'show_competitions' => (bool) get_option( 'vep_display_show_competitions', 1 ),
        );
    }

    /**
     * Get the value if allowed, otherwise the first allowed value.
     *
     * @param mixed    $value   Stored value.
     * @param string[] $allowed Allowed values, default first.
     * @return string
     */
    private static function one_of( $value, array $allowed ) {
        return in_array( $value, $allowed, true ) ? $value : $allowed[0];
    }

    /**
     * Read a hex color option.
     *
     * @param string $option   Option name.
     * @param string $fallback Default color.
     * @return string
     */
    private static function color( $option, $fallback ) {
        $color = sanitize_hex_color( (string) get_option( $option, $fallback ) );
        return $color ? $color : $fallback;
    }

    /**
     * Read an integer option limited to 0..$max.
     *
     * @param string $option   Option name.
     * @param int    $fallback Default value.
     * @param int    $max      Highest allowed value.
     * @return int
     */
    private static function number( $option, $fallback, $max ) {
        $value = get_option( $option, $fallback );
        return max( 0, min( $max, is_numeric( $value ) ? (int) $value : $fallback ) );
    }
}
