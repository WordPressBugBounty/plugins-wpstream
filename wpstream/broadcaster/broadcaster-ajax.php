<?php
/**
 * Plugin data/authorization adapter for the transportable broadcaster.
 *
 * Holds the channel request/ownership checks, the status poll payload, the
 * quota rule that locks recording and channel settings when the plan has no
 * allowance left, and the wp_ajax_ handlers (status, start, stop, recording,
 * settings) the broadcaster page calls.
 */
defined( 'ABSPATH' ) || exit;

function wpstream_broadcaster_domain() {
    return (string) wp_parse_url( get_site_url(), PHP_URL_HOST );
}

/** Service identities are WordPress post IDs scoped to this site's host. */
function wpstream_broadcaster_is_channel( $id ) {
    $post = get_post( $id );
    // A channel saved in any status can broadcast; an auto-draft has never been saved.
    if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'draft', 'private', 'pending', 'future' ), true ) ) { return false; }
    return Wpstream_Streaming_Content_Creation::is_live_channel_post( $post );
}

function wpstream_broadcaster_authorized( $id ) {
    global $wpstream_plugin;
    return wpstream_broadcaster_is_channel( $id ) && wpstream_can_manage_channel( get_current_user_id(), $id )
        && $wpstream_plugin->main->wpstream_check_user_can_stream();
}

/** Return only module contract fields; never cached publishing credentials. */
function wpstream_broadcaster_status( $id ) {
    global $wpstream_plugin;
    if ( ! wpstream_broadcaster_authorized( $id ) ) {
        return array( 'success' => false, 'error' => __( 'You are not allowed to broadcast this channel.', 'wpstream' ) );
    }
    $row = $wpstream_plugin->main->wpstream_live_connection->get_channel_broadcast_status( $id );
    if ( ! is_array( $row ) || empty( $row['success'] ) || empty( $row['status'] ) ) {
        return array( 'success' => false, 'error' => __( 'Unable to retrieve channel status. Please retry.', 'wpstream' ) );
    }
    $result = array_intersect_key( $row, array_flip( array( 'status', 'whipUrl', 'qos_url_data', 'broadcast_url', 'embedUrl', 'contentId', 'record' ) ) );
    $result['success'] = true;
    $result['contentId'] = (string) ( $result['contentId'] ?? '' );
    if ( 'stopped' === $row['status'] ) {
        $settings = $wpstream_plugin->main->channel_settings->read( $id );
        $result['record'] = (bool) $settings['options']['record'];
        // The WHIP and meter URLs belong to a live event and are stale once it
        // ends. The RTMP ingest (broadcast_url) belongs to the channel itself:
        // an external encoder points at it to bring the channel up, so the
        // Streaming software panel must be able to show it while stopped.
        $result['whipUrl'] = $result['qos_url_data'] = '';
    }
    return $result;
}

/**
 * Strict validation shared by every authenticated module action.
 *
 * @param bool $check_nonce False only for the read-only status check: a long
 *                          broadcast outlives the page nonce, and the reconnect
 *                          must still read the status. Login, domain and channel
 *                          ownership are checked either way.
 * @return int The validated channel id (every refusal ends the request).
 */
function wpstream_broadcaster_request_channel( $check_nonce = true ) {
    if ( ! is_user_logged_in() ) { wp_send_json( array( 'success' => false, 'connected' => false, 'error' => 'NOT_LOGGED_IN' ), 401 ); }
    if ( $check_nonce && ! check_ajax_referer( WPSTREAM_PLUGIN_BC_NONCE, 'nonce', false ) ) {
        wp_send_json( array( 'success' => false, 'connected' => false, 'error' => __( 'Your session has expired. Reload this page and try again.', 'wpstream' ) ), 403 );
    }
    $id = filter_var( $_POST['channel_id'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
    $domain = $_POST['domain'] ?? null;
    if ( ! $id || ! is_string( $domain ) || wp_unslash( $domain ) !== wpstream_broadcaster_domain() ) {
        wp_send_json( array( 'success' => false, 'connected' => false, 'error' => 'INVALID_CHANNEL' ), 400 );
    }
    if ( ! wpstream_broadcaster_authorized( $id ) ) {
        wp_send_json( array( 'success' => false, 'connected' => false, 'error' => 'CHANNEL_NOT_ALLOWED' ), 403 );
    }
    return (int) $id;
}

/**
 * The channel status plus the server's current quota decision, so the page can lock or unlock its controls as hours change.
 * Quota is read from cache only; the status poll makes no extra API call for it.
 *
 * @param int $id Channel id.
 * @return array Status fields and 'quota_locked' with the refusal reason (empty when allowed) for 'recording' and 'settings'.
 */
function wpstream_broadcaster_poll_payload( $id ) {
    // Start from the plain channel status read.
    $payload = wpstream_broadcaster_status( $id );
    // Add the cached-quota refusal reason for each control the page may lock.
    $payload['quota_locked'] = array(
        'recording' => wpstream_broadcaster_quota_refusal( 'recording' ),
        'settings'  => wpstream_broadcaster_quota_refusal( 'settings' ),
    );
    return $payload;
}
/**
 * AJAX: send the channel status plus the quota lock reasons as JSON.
 *
 * @return void Sends JSON and exits.
 */
function wpstream_broadcaster_ajax_status() {
    // Read-only: no nonce, so a reconnect after the page nonce expired still works.
    wp_send_json( wpstream_broadcaster_poll_payload( wpstream_broadcaster_request_channel( false ) ) );
}
function wpstream_broadcaster_ajax_start() {
    global $wpstream_plugin;
    $id = wpstream_broadcaster_request_channel();
    wp_send_json( $wpstream_plugin->main->wpstream_live_connection->start_broadcast_channel( $id ) );
}
function wpstream_broadcaster_ajax_stop() {
    global $wpstream_plugin;
    $id = wpstream_broadcaster_request_channel();
    wp_send_json( $wpstream_plugin->main->wpstream_live_connection->stop_broadcast_channel( $id ) );
}
/**
 * The reason a recording or settings change would be refused for lack of hours, or an empty string when it would be allowed.
 * The endpoints and the page render use this one rule; the page passes $live false so it only reads cached quota.
 *
 * @param string $subject 'recording' or 'settings'.
 * @param bool   $live    True to fetch quota when it is not cached.
 * @return string Reason text, empty when the change is allowed.
 */
function wpstream_broadcaster_quota_refusal( $subject, $live = false ) {
    global $wpstream_plugin;
    $quota = $wpstream_plugin->main->quota_manager;
    // Endpoints ask for a live read (fetch if not cached); page renders and polls read the cache only.
    $data = $live ? $quota->get_live_quota_data( 'broadcaster_' . $subject ) : $quota->get_cached_quota_data();
    // Recording also needs allowance to keep the recording: Recording Hours on an hours plan, storage on a data plan.
    if ( 'recording' === $subject && is_array( $data ) && ! $quota->is_basic_streaming_mode( $data ) && ! $quota->has_storage_quota( $data ) ) {
        return $quota->uses_streaming_hours( $data )
            ? __( 'Recording cannot be turned on while your Recording Hours are used up. Add recording hours to your plan, then try again.', 'wpstream' )
            : __( 'Recording cannot be turned on while your storage is used up. Add storage to your plan, then try again.', 'wpstream' );
    }
    // The plan still has streaming allowance: nothing is refused.
    if ( ! $quota->is_basic_streaming_mode( $data ) ) {
        return '';
    }
    // Name the allowance of the plan that is actually used up: hours on an hours plan, data on a data plan.
    if ( $quota->uses_streaming_hours( $data ) ) {
        return 'recording' === $subject
            ? __( 'Recording cannot be changed while your Broadcast Hours or Viewer Hours are used up. Add hours to your plan, then try again.', 'wpstream' )
            : __( 'Channel settings cannot be saved while your Broadcast Hours or Viewer Hours are used up. Add hours to your plan, then try again.', 'wpstream' );
    }
    return 'recording' === $subject
        ? __( 'Recording cannot be changed while your data allowance is used up. Add data to your plan, then try again.', 'wpstream' )
        : __( 'Channel settings cannot be saved while your data allowance is used up. Add data to your plan, then try again.', 'wpstream' );
}
/**
 * The reason a recording change would be refused. Turning recording Off is always allowed; only turning it On depends on the plan.
 *
 * @param string $record '0' or '1', the requested state.
 * @return string Reason text, empty when the change is allowed.
 */
function wpstream_broadcaster_recording_refusal( $record ) {
    // Only turning recording On is checked, against a live quota read.
    return '1' === $record ? wpstream_broadcaster_quota_refusal( 'recording', true ) : '';
}
/**
 * Save the named settings for a channel (other settings keep their stored value) and make the channel use them.
 * The merge, write and mode switch run under the settings class's per-channel lock, shared with every other settings writer.
 *
 * @param int   $id      Channel id.
 * @param array $changes Setting key => value for the settings being changed.
 * @return array 'result' is the save outcome, 'options' the settings as stored afterwards.
 */
function wpstream_broadcaster_save_options( $id, $changes ) {
    global $wpstream_plugin;
    $settings = $wpstream_plugin->main->channel_settings;
    // Merge the changed keys into the stored settings and push them to the channel.
    $result = $settings->save_changes( $id, $changes );
    // Return the outcome with a fresh read, so the page shows what was really stored.
    return array( 'result' => $result, 'options' => $settings->read( $id )['options'] );
}
/**
 * AJAX: turn channel recording on or off. Refused while the channel runs or when the plan has no allowance to record.
 *
 * @return void Sends JSON and exits.
 */
function wpstream_broadcaster_ajax_recording() {
    global $wpstream_plugin;
    $id = wpstream_broadcaster_request_channel();
    $record = $_POST['record'] ?? null;
    if ( ! in_array( $record, array( '0', '1' ), true ) ) { wp_send_json( array( 'success' => false, 'error' => 'INVALID_RECORDING' ), 400 ); }
    $status = wpstream_broadcaster_status( $id );
    if ( empty( $status['success'] ) || 'stopped' !== $status['status'] ) {
        wp_send_json( array( 'success' => false, 'error' => __( 'Stop the channel before changing recording.', 'wpstream' ) ), 409 );
    }
    // Refuse with the plan's reason when there is no allowance to turn recording on.
    $refusal = wpstream_broadcaster_recording_refusal( $record );
    if ( '' !== $refusal ) {
        wp_send_json( array( 'success' => false, 'error' => $refusal ), 403 );
    }
    // Save only the record flag; the other settings keep their stored values.
    $saved = wpstream_broadcaster_save_options( $id, array( 'record' => (int) $record ) );
    $result = $saved['result'];
    if ( empty( $result['success'] ) || empty( $result['baker_success'] ) ) {
        wp_send_json( array( 'success' => false, 'error' => __( 'Unable to save recording. Please retry.', 'wpstream' ) ), 502 );
    }
    wp_send_json( array( 'success' => true, 'record' => '1' === $record ) );
}
/**
 * AJAX: save the changed channel settings. Refused while the channel runs or when the plan has no allowance left.
 *
 * @return void Sends JSON (success, error, stored options) and exits.
 */
function wpstream_broadcaster_ajax_settings() {
    global $wpstream_plugin;
    $id = wpstream_broadcaster_request_channel();
    $status = wpstream_broadcaster_status( $id );
    if ( empty( $status['success'] ) || 'stopped' !== $status['status'] ) {
        wp_send_json( array( 'success' => false, 'error' => __( 'Stop the channel before changing settings.', 'wpstream' ) ), 409 );
    }
    // Refuse with the plan's reason when there is no allowance left.
    $refusal = wpstream_broadcaster_quota_refusal( 'settings', true );
    if ( '' !== $refusal ) {
        wp_send_json( array( 'success' => false, 'error' => $refusal ), 403 );
    }
    $options = $_POST['options'] ?? null;
    if ( ! is_array( $options ) || array_diff( array_keys( $options ), Wpstream_Channel_Settings::CHANNEL_KEYS ) ) {
        wp_send_json( array( 'success' => false, 'error' => 'INVALID_SETTINGS' ), 400 );
    }
    // Save only the keys the page sent, then report the outcome and the stored settings.
    $saved = wpstream_broadcaster_save_options( $id, $options );
    $result = $saved['result'];
    $stored = $saved['options'];
    wp_send_json( array( 'success' => ! empty( $result['success'] ) && ! empty( $result['baker_success'] ), 'error' => $result['error'] ?? '', 'options' => $stored ) );
}
foreach ( array( 'status', 'start', 'stop', 'recording', 'settings' ) as $wpstream_bc_action ) {
    add_action( 'wp_ajax_wpstream_broadcaster_' . $wpstream_bc_action, 'wpstream_broadcaster_ajax_' . $wpstream_bc_action );
}
