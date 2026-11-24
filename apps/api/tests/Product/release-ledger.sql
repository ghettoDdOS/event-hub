SELECT json_build_object(
    'orders', (SELECT count(*) FROM booking_order),
    'acceptedIds', (SELECT json_agg(id ORDER BY id) FROM booking_order),
    'bookingReceipts', (SELECT count(*) FROM command_receipt WHERE operation = 'booking.create'),
    'active', (SELECT count(*) FROM booking_registration WHERE status IN ('held','confirmed')),
    'openPeriods', (SELECT count(*) FROM booking_registration_period WHERE end_generation IS NULL),
    'distinctEmails', (SELECT count(DISTINCT email_key) FROM booking_registration),
    'unpublishedPaymentWork', (SELECT count(*) FROM background_outbox WHERE message_type LIKE 'payment.%' AND published_at IS NULL),
    'unsupported', (SELECT count(*) FROM background_delivery WHERE error_code = 'unsupported_envelope'),
    'outboxVersions', (SELECT json_agg(DISTINCT schema_version) FROM background_outbox),
    'bookingNetworks', (SELECT count(*) FROM api_rate_limit WHERE bucket_key LIKE 'booking-network-%'),
    'payments', (
        SELECT json_agg(json_build_array(provider_id, order_id, amount_minor, provider_status) ORDER BY provider_id)
        FROM payment_creation
    ),
    'refunds', (
        SELECT json_agg(json_build_array(provider_refund_id, provider_payment_id, amount_minor,
            CASE WHEN stage = 'succeeded' THEN 'succeeded' ELSE stage END) ORDER BY provider_refund_id)
        FROM payment_refund
    )
);
