<?php

declare(strict_types=1);

namespace Pgs\Modules;

use Pgs\Core\Clock;
use Pgs\Core\Db;
use Pgs\Core\Exceptions\NotFoundException;
use Pgs\Core\Exceptions\ValidationException;
use Pgs\Core\Sequence;
use Pgs\Notifications\OutboxRepository;
use Pgs\Notifications\WhatsAppNotifier;

/**
 * Employee announcements (pgs_employee_announcement) and customer notices (pgs_customer_notification).
 * Each recipient can acknowledge or ask for more information with the template buttons.
 */
final class AnnouncementService
{
    private \PDO $pdo;
    private People $people;
    private WhatsAppNotifier $wa;
    private OutboxRepository $outbox;

    public function __construct(?\PDO $pdo = null, ?People $people = null, ?WhatsAppNotifier $wa = null, ?OutboxRepository $outbox = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
        $this->people = $people ?? new People($this->pdo);
        $this->wa = $wa ?? new WhatsAppNotifier();
        $this->outbox = $outbox ?? new OutboxRepository($this->pdo);
    }

    /**
     * To all active employees that have a phone (optionally only those of one property).
     *
     * @return array{announcement:array<string,mixed>,recipients:int,without_phone:int}
     */
    public function sendToEmployees(string $subject, string $details, string $effectiveDate, string $issuedBy, ?int $unidadId, ?int $createdBy): array
    {
        $this->validate($subject, $details, $effectiveDate);
        $recipients = [];
        $without = 0;
        foreach ($this->people->activeEmployees($unidadId) as $e) {
            if ($e['phone'] === null) {
                $without++;
                continue;
            }
            $recipients[$e['phone']] = ['employee_id' => $e['id'], 'name' => $e['name'], 'phone' => $e['phone']];
        }
        if ($recipients === []) {
            throw new ValidationException(['recipients' => 'No active employees with a valid phone were found']);
        }
        $announcement = $this->store('ANN', 'employee', $unidadId, $subject, $details, $effectiveDate, $issuedBy, $createdBy);
        foreach ($recipients as $r) {
            $id = $this->addRecipient((int) $announcement['id'], $r);
            if ($id !== null) {
                $this->wa->employeeAnnouncement($r['phone'], $r['name'], $subject, $details, LeaveService::date($effectiveDate), $issuedBy, (int) $announcement['id'] . '-' . $id, 'ann:' . $announcement['id'] . ':' . $id);
            }
        }

        return ['announcement' => $announcement, 'recipients' => count($recipients), 'without_phone' => $without];
    }

    /**
     * To the contacts of one property.
     *
     * @return array{announcement:array<string,mixed>,recipients:int,without_phone:int}
     */
    public function sendToProperty(int $unidadId, string $subject, string $details, string $effectiveDate, string $issuedBy, ?int $createdBy): array
    {
        $this->validate($subject, $details, $effectiveDate);
        $contacts = $this->people->propertyContacts($unidadId);
        if ($contacts === []) {
            throw new ValidationException(['recipients' => 'This property has no valid phone numbers. Add them in Voice Settings > Property phones']);
        }
        $community = $this->people->unitName($unidadId);
        $announcement = $this->store('NTC', 'customer', $unidadId, $subject, $details, $effectiveDate, $issuedBy, $createdBy);
        foreach ($contacts as $c) {
            $id = $this->addRecipient((int) $announcement['id'], ['employee_id' => null, 'name' => $c['name'], 'phone' => $c['phone']]);
            if ($id !== null) {
                $this->wa->customerNotification($c['phone'], $c['name'], $community, $subject, $details, LeaveService::date($effectiveDate), (int) $announcement['id'] . '-' . $id, 'ntc:' . $announcement['id'] . ':' . $id);
            }
        }

        return ['announcement' => $announcement, 'recipients' => count($contacts), 'without_phone' => 0];
    }

    /**
     * A recipient tapped a button. $ref is "<announcement id>-<recipient id>". Returns the recipient row.
     *
     * @return array<string,mixed>
     */
    public function reply(string $ref, string $fromE164, string $answer): array
    {
        if (!preg_match('/^(\d+)-(\d+)$/', $ref, $m)) {
            throw new ValidationException(['ref' => 'Unexpected reference']);
        }
        $stmt = $this->pdo->prepare('SELECT r.*, a.subject, a.kind, a.unidad_id, a.code FROM tec_announcement_recipients r JOIN tec_announcements a ON a.id = r.announcement_id WHERE r.id = :r AND r.announcement_id = :a');
        $stmt->execute([':r' => (int) $m[2], ':a' => (int) $m[1]]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new NotFoundException('Recipient not found');
        }
        if ((string) $row['phone_e164'] !== $fromE164) {
            throw new ValidationException(['sender' => 'The reply does not come from the recipient']);
        }
        $status = $answer === 'ack' ? 'acknowledged' : 'needs_info';
        $this->pdo->prepare('UPDATE tec_announcement_recipients SET status = :s, replied_at = :t WHERE id = :id')->execute([':s' => $status, ':t' => Clock::nowUtcSql(), ':id' => $row['id']]);
        if ($status === 'needs_info') {
            $what = $row['kind'] === 'customer' ? 'asked for assistance with notice' : 'requested more information about announcement';
            OwnerAlert::send(
                $this->people,
                $this->outbox,
                "{$row['name']} {$what} {$row['code']}",
                "{$row['name']} ({$row['phone_e164']}) {$what} \"{$row['subject']}\" ({$row['code']}). Please contact them.",
                'ann:' . $row['id'] . ':needs_info'
            );
        }
        $row['status'] = $status;

        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function list(string $kind, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.*, COUNT(r.id) AS total,
                    SUM(r.status = "acknowledged") AS acknowledged, SUM(r.status = "needs_info") AS needs_info, u.nombre AS unit_name
             FROM tec_announcements a
             LEFT JOIN tec_announcement_recipients r ON r.announcement_id = a.id
             LEFT JOIN tbl_unidades u ON u.id = a.unidad_id
             WHERE a.kind = :k GROUP BY a.id ORDER BY a.id DESC LIMIT ' . max(1, min($limit, 200))
        );
        $stmt->execute([':k' => $kind]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function validate(string $subject, string $details, string $effectiveDate): void
    {
        $errors = [];
        if (trim($subject) === '' || mb_strlen($subject) > 190) {
            $errors['subject'] = 'Subject is required';
        }
        if (trim($details) === '' || mb_strlen($details) > 1000) {
            $errors['details'] = 'Details are required (max 1000 characters)';
        }
        if (\DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveDate) === false) {
            $errors['effective_date'] = 'Effective date is required';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    /** @return array<string,mixed> */
    private function store(string $prefix, string $kind, ?int $unidadId, string $subject, string $details, string $effectiveDate, string $issuedBy, ?int $createdBy): array
    {
        $now = Clock::nowUtc();
        $code = Sequence::code($this->pdo, $prefix, $now);
        $this->pdo->prepare(
            'INSERT INTO tec_announcements (code, kind, unidad_id, subject, details, effective_date, issued_by, created_by, created_at)
             VALUES (:c, :k, :u, :s, :d, :e, :i, :cb, :now)'
        )->execute([':c' => $code, ':k' => $kind, ':u' => $unidadId > 0 ? $unidadId : null, ':s' => trim($subject), ':d' => trim($details), ':e' => $effectiveDate, ':i' => trim($issuedBy) !== '' ? trim($issuedBy) : 'PGS Centrum', ':cb' => $createdBy, ':now' => $now->format('Y-m-d H:i:s')]);
        $id = (int) $this->pdo->lastInsertId();

        return ['id' => $id, 'code' => $code];
    }

    /** @param array{employee_id:?int,name:string,phone:string} $r */
    private function addRecipient(int $announcementId, array $r): ?int
    {
        $stmt = $this->pdo->prepare('INSERT IGNORE INTO tec_announcement_recipients (announcement_id, employee_id, name, phone_e164, status) VALUES (:a, :e, :n, :p, "queued")');
        $stmt->execute([':a' => $announcementId, ':e' => $r['employee_id'], ':n' => mb_substr($r['name'], 0, 120), ':p' => $r['phone']]);

        return $stmt->rowCount() === 1 ? (int) $this->pdo->lastInsertId() : null;
    }
}
