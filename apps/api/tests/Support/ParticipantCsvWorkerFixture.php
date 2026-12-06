<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;

final readonly class ParticipantCsvWorkerFixture
{
    public string $actor;
    public BackgroundMessage $message;
    public string $directory;

    public function __construct(private Connection $db, string $role = 'organizer')
    {
        $email = 'csv-worker-'.bin2hex(random_bytes(12)).'@example.test';
        $actor = $db->fetchOne(<<<'SQL'
            INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
            VALUES (?, ?, 'Worker fixture', 'fixture-hash', 'en', statement_timestamp()) RETURNING id
            SQL, [$email, $email]);
        if (!\is_string($actor)) {
            throw new \RuntimeException('Missing worker fixture actor.');
        }
        $this->actor = $actor;
        $db->executeStatement('INSERT INTO identity_account_role (account_id, role) VALUES (?, ?)', [$actor, $role]);
        $this->message = $db->transactional(static function () use ($db, $actor): BackgroundMessage {
            $id = $db->fetchOne(<<<'SQL'
                INSERT INTO participant_csv_export (id, actor_id, event_id, request_digest)
                VALUES (gen_random_uuid(), ?, ?, decode(?, 'hex')) RETURNING id
                SQL, [$actor, ParticipantCsvFixture::EVENT, str_repeat('00', 32)]);
            if (!\is_string($id)) {
                throw new \RuntimeException('Missing worker fixture export.');
            }
            $intent = (new Outbox($db))->append('participant-csv-export:'.$id, 'participant.csv_export', 1, $id);

            return new BackgroundMessage($intent, 'participant.csv_export', 1, $id);
        });
        $this->directory = sys_get_temp_dir().'/eventhub-csv-worker-'.bin2hex(random_bytes(12));
    }

    public function clean(): void
    {
        $this->db->executeStatement('DELETE FROM booking_registration WHERE order_id IN (SELECT id FROM booking_order WHERE owner_id = ?)', [$this->actor]);
        $this->db->executeStatement('DELETE FROM booking_order WHERE owner_id = ?', [$this->actor]);
        $this->db->executeStatement('DELETE FROM operations_audit WHERE actor_account_id = ?', [$this->actor]);
        $this->db->executeStatement('DELETE FROM background_delivery WHERE intent_id = ?', [$this->message->intentId]);
        $this->db->executeStatement('DELETE FROM background_outbox WHERE reference_id = ?', [$this->message->referenceId]);
        $this->db->executeStatement('DELETE FROM participant_csv_export WHERE actor_id = ?', [$this->actor]);
        $this->db->executeStatement('DELETE FROM identity_account_role WHERE account_id = ?', [$this->actor]);
        $this->db->executeStatement('DELETE FROM identity_account WHERE id = ?', [$this->actor]);
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }
}
