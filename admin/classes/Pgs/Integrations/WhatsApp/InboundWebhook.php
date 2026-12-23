<?php

declare(strict_types=1);

namespace Pgs\Integrations\WhatsApp;

use Pgs\Core\AppLog;
use Pgs\Core\Clock;
use Pgs\Core\Config;
use Pgs\Core\Db;
use Pgs\Core\Json;
use Pgs\Core\Phone;

/**
 * Receives what Meta posts for the PGS Centrum WhatsApp number: delivery statuses and replies to template buttons.
 *
 * The main WhatsApp account webhook lives in the Putumayo project, which forwards here every change whose
 * metadata.phone_number_id belongs to PGS. This class checks that id again, so a payload for another number
 * is never processed even if it arrives by mistake.
 */
final class InboundWebhook
{
    private \PDO $pdo;
    private ButtonActions $actions;

    public function __construct(?\PDO $pdo = null, ?ButtonActions $actions = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
        $this->actions = $actions ?? new ButtonActions($this->pdo);
    }

    /** Phone number ids that belong to PGS (config whatsapp.phone_number_id, plus optional whatsapp.extra_phone_number_ids). */
    public static function ownPhoneNumberIds(): array
    {
        $ids = [(string) Config::get('whatsapp', 'phone_number_id', '')];
        foreach (preg_split('/[\s,;]+/', (string) Config::get('whatsapp', 'extra_phone_number_ids', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
            $ids[] = $id;
        }

        return array_values(array_filter(array_unique($ids), static fn (string $id): bool => $id !== ''));
    }

    /**
     * The request is accepted when it carries the internal secret Putumayo shares with PGS ([whatsapp] forward_secret),
     * or, if [whatsapp] app_secret is configured, a valid Meta signature. Nothing configured means nothing is accepted.
     */
    public static function authorized(?string $forwardSecret, ?string $signature, string $rawBody): bool
    {
        $expected = (string) Config::get('whatsapp', 'forward_secret', '');
        if ($expected !== '' && $forwardSecret !== null && hash_equals($expected, $forwardSecret)) {
            return true;
        }

        return self::signatureValid((string) $signature, $rawBody, (string) Config::get('whatsapp', 'app_secret', ''));
    }

    public static function signatureValid(string $header, string $rawBody, string $appSecret): bool
    {
        if ($appSecret === '' || !preg_match('/^sha256=([a-f0-9]{64})$/i', $header, $m)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $appSecret), strtolower($m[1]));
    }

    /**
     * @param array<string,mixed> $payload decoded Meta body
     * @return array{statuses:int,messages:int,actions:int,ignored:int}
     */
    public function process(array $payload): array
    {
        $own = self::ownPhoneNumberIds();
        $stats = ['statuses' => 0, 'messages' => 0, 'actions' => 0, 'ignored' => 0];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $phoneId = (string) ($value['metadata']['phone_number_id'] ?? '');
                if ($phoneId === '' || !in_array($phoneId, $own, true)) {
                    $stats['ignored']++;
                    continue;
                }
                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    if (is_array($status) && $this->status($phoneId, $status)) {
                        $stats['statuses']++;
                    }
                }
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    if (is_array($message) && $this->message($phoneId, $message, $stats)) {
                        $stats['messages']++;
                    }
                }
            }
        }

        return $stats;
    }

    /** @param array<string,mixed> $st */
    private function status(string $phoneId, array $st): bool
    {
        $wamid = (string) ($st['id'] ?? '');
        $status = (string) ($st['status'] ?? '');
        if ($wamid === '' || !in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return false;
        }
        if (!$this->remember('status', $phoneId, $wamid, $status, (string) ($st['timestamp'] ?? ''), $st)) {
            return false;
        }
        $at = $this->eventTime($st['timestamp'] ?? null);
        if ($status === 'delivered') {
            $this->pdo->prepare('UPDATE tec_outbox SET delivered_at = COALESCE(delivered_at, :t) WHERE provider_message_id = :w')->execute([':t' => $at, ':w' => $wamid]);
        } elseif ($status === 'read') {
            $this->pdo->prepare('UPDATE tec_outbox SET read_at = COALESCE(read_at, :t), delivered_at = COALESCE(delivered_at, :t2) WHERE provider_message_id = :w')->execute([':t' => $at, ':t2' => $at, ':w' => $wamid]);
        } elseif ($status === 'failed') {
            $error = (array) (($st['errors'][0] ?? null) ?: []);
            $text = '[' . ($error['code'] ?? '?') . '] ' . ($error['title'] ?? $error['message'] ?? 'Delivery failed');
            $this->pdo->prepare('UPDATE tec_outbox SET status = "failed", last_error = :e WHERE provider_message_id = :w AND status = "sent"')->execute([':e' => mb_substr($text, 0, 255), ':w' => $wamid]);
        }

        return true;
    }

    /**
     * @param array<string,mixed> $msg
     * @param array{statuses:int,messages:int,actions:int,ignored:int} $stats
     */
    private function message(string $phoneId, array $msg, array &$stats): bool
    {
        $wamid = (string) ($msg['id'] ?? '');
        if ($wamid === '' || !$this->remember('message', $phoneId, $wamid, null, (string) ($msg['timestamp'] ?? ''), $msg)) {
            return false;
        }
        // Reply to a template quick reply button: type "button" (templates) or "interactive.button_reply".
        $payload = '';
        if (($msg['type'] ?? '') === 'button') {
            $payload = (string) ($msg['button']['payload'] ?? '');
        } elseif (($msg['type'] ?? '') === 'interactive') {
            $payload = (string) ($msg['interactive']['button_reply']['id'] ?? '');
        }
        if ($payload === '' || !str_contains($payload, '|')) {
            return true;
        }
        [$action, $ref] = TemplateCatalog::parsePayload($payload);
        $from = Phone::toE164('+' . ltrim((string) ($msg['from'] ?? ''), '+')) ?? '+' . ltrim((string) ($msg['from'] ?? ''), '+');
        try {
            $this->actions->handle($action, $ref, $from, $wamid, (string) ($msg['context']['id'] ?? ''));
            $stats['actions']++;
        } catch (\Throwable $e) {
            AppLog::error('whatsapp_inbound', $e, ['action' => $action, 'wamid' => $wamid]);
        }

        return true;
    }

    /** @param array<string,mixed> $raw */
    private function remember(string $kind, string $phoneId, string $wamid, ?string $status, string $ts, array $raw): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO tec_wa_events (dedupe_hash, kind, phone_number_id, wamid, status, payload, received_at)
             VALUES (:h, :k, :p, :w, :s, :pl, :now)'
        );
        $stmt->execute([
            ':h' => hash('sha256', $kind . '|' . $wamid . '|' . $status . '|' . $ts),
            ':k' => $kind,
            ':p' => $phoneId,
            ':w' => $wamid,
            ':s' => $status,
            ':pl' => Json::encode($raw),
            ':now' => Clock::nowUtcSql(),
        ]);

        return $stmt->rowCount() === 1;
    }

    private function eventTime(mixed $ts): string
    {
        return is_numeric($ts) ? gmdate('Y-m-d H:i:s', (int) $ts) : Clock::nowUtcSql();
    }
}
