-- Capture before the first hold expires, after the payment worker has caught up.
BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;

WITH target_orders AS (
    SELECT id, event_id, total_minor, participant_count, status
    FROM public.booking_order
    WHERE event_id IN (:'event_id'::uuid, :'race_event_id'::uuid)
), registrations AS (
    SELECT r.order_id, count(*) AS total,
        count(*) FILTER (WHERE r.status IN ('held', 'confirmed')) AS active
    FROM public.booking_registration r JOIN target_orders o ON o.id = r.order_id
    GROUP BY r.order_id
), periods AS (
    SELECT r.order_id, count(*) AS active
    FROM public.booking_registration_period p
    JOIN public.booking_registration r ON r.id = p.registration_id
    JOIN target_orders o ON o.id = r.order_id
    WHERE p.ended_at IS NULL
    GROUP BY r.order_id
), receipts AS (
    SELECT c.result_id, count(*) AS total
    FROM public.command_receipt c JOIN target_orders o ON o.id = c.result_id
    WHERE c.operation = 'booking.create' AND c.result_status = 201
    GROUP BY c.result_id
)
SELECT json_build_object(
    'orders', COALESCE((
        SELECT json_agg(json_build_object(
            'id', o.id, 'event', o.event_id, 'total', o.total_minor,
            'places', o.participant_count, 'status', o.status,
            'registrations', COALESCE(r.total, 0), 'active', COALESCE(r.active, 0),
            'periods', COALESCE(p.active, 0), 'receipts', COALESCE(c.total, 0)
        ))
        FROM target_orders o
        LEFT JOIN registrations r ON r.order_id = o.id
        LEFT JOIN periods p ON p.order_id = o.id
        LEFT JOIN receipts c ON c.result_id = o.id
    ), '[]'::json),
    'payments', COALESCE((
        SELECT json_agg(json_build_object(
            'order', p.order_id, 'id', p.provider_id, 'amount', p.amount_minor,
            'status', p.provider_status, 'stage', p.stage
        ))
        FROM public.payment_creation p JOIN target_orders o ON o.id = p.order_id
    ), '[]'::json),
    'refunds', (
        SELECT count(*) FROM public.payment_refund r
        JOIN public.payment_creation p ON p.id = r.payment_id
        JOIN target_orders o ON o.id = p.order_id
    )
);

COMMIT;
