\set ON_ERROR_STOP on
SELECT json_build_object(
    'audit', (
        SELECT COALESCE(json_agg(evidence ORDER BY request_id), '[]'::json)
        FROM (
            SELECT actor_account_id, target_id, action, subject, result, request_id
            FROM operations_audit
            WHERE request_id IN (
                :'create_request', :'replay_request', :'download_request',
                :'denied_download', :'denied_status', :'denied_list', :'denied_create'
            )
        ) evidence
    ),
    'exports', (
        SELECT count(*)
        FROM participant_csv_export
        WHERE actor_id = :'actor'::uuid
            AND event_id = :'event'::uuid
            AND created_at >= :'created_at'::timestamptz
    ),
    'intents', (
        SELECT count(*)
        FROM background_outbox
        WHERE message_type = 'participant.csv_export'
            AND reference_id = :'export'::uuid
    )
);
