<?php

declare(strict_types=1);

namespace Pgs\Modules;

use Pgs\Core\Clock;
use Pgs\Core\Config;
use Pgs\Core\Db;
use Pgs\Core\Exceptions\NotFoundException;
use Pgs\Core\Exceptions\ValidationException;
use Pgs\Core\Sequence;
use Pgs\Notifications\OutboxRepository;
use Pgs\Notifications\WhatsAppNotifier;
use Pgs\Responders\SettingsRepository;

/**
 * Tools and materials: request -> supervisor approves or declines -> ready for pickup -> employee confirms.
 * A declined employee can ask for a review; missing items go back to the supervisors.
 */
final class MaterialService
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

    /** @return array<string,mixed> */
    public function create(int $employeeId, ?int $unidadId, ?string $propertyText, string $workLocation, string $workDate, string $description, string $items, ?int $createdBy): array
    {
        if ($this->people->employee($employeeId) === null) {
            throw new ValidationException(['employee' => 'Employee not found']);
        }
        $workLocation = trim($workLocation);
        $description = trim($description);
        $items = trim($items);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $workDate);
        $errors = [];
        if (($unidadId === null || $unidadId <= 0) && trim((string) $propertyText) === '') {
            $errors['property'] = 'Select a property';
        }
        if ($workLocation === '' || mb_strlen($workLocation) > 190) {
            $errors['work_location'] = 'Work location is required';
        }
        if ($date === false) {
            $errors['work_date'] = 'Scheduled work date is required';
        }
        if ($description === '' || mb_strlen($description) > 600) {
            $errors['work_description'] = 'Work description is required (max 600 characters)';
        }
        if ($items === '' || mb_strlen($items) > 2000) {
            $errors['items'] = 'List the tools and materials (max 2000 characters)';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $now = Clock::nowUtc();
        $code = Sequence::code($this->pdo, 'MR', $now);
        $this->pdo->prepare(
            'INSERT INTO tec_material_requests (code, employee_id, unidad_id, property_text, work_location, work_date, work_description, items, status, created_by, created_at)
             VALUES (:c, :e, :u, :p, :l, :d, :w, :i, "pending", :cb, :now)'
        )->execute([':c' => $code, ':e' => $employeeId, ':u' => $unidadId > 0 ? $unidadId : null, ':p' => $propertyText !== null && trim($propertyText) !== '' ? trim($propertyText) : null,
            ':l' => $workLocation, ':d' => $workDate, ':w' => $description, ':i' => $items, ':cb' => $createdBy, ':now' => $now->format('Y-m-d H:i:s')]);

        $this->askOwners($code, 'first');

        return $this->byCode($code);
    }

    /** @return array<string,mixed> */
    public function approve(string $code, string $by, string $via): array
    {
        $row = $this->move($code, ['pending'], 'approved', ['decided_by' => $by, 'decided_at' => Clock::nowUtcSql(), 'decline_reason' => null]);
        $this->tellEmployee($row, fn (array $e, string $property) => $this->wa->materialApproved((string) $e['phone'], $e['name'], $code, $property, LeaveService::date((string) $row['work_date']), (string) $row['items'], $by, 'mr:' . $code . ':approved:' . time()));

        return $row;
    }

    /** @return array<string,mixed> */
    public function decline(string $code, string $reason, string $by, string $via): array
    {
        $reason = trim($reason) !== '' ? trim($reason) : 'The request was declined by your supervisor. Please contact them for details.';
        $row = $this->move($code, ['pending'], 'declined', ['decided_by' => $by, 'decided_at' => Clock::nowUtcSql(), 'decline_reason' => mb_substr($reason, 0, 500)]);
        $this->tellEmployee($row, fn (array $e, string $property) => $this->wa->materialDeclined((string) $e['phone'], $e['name'], $code, $property, LeaveService::date((string) $row['work_date']), (string) $row['items'], $reason, $by, 'mr:' . $code . ':declined:' . time()));

        return $row;
    }

    /** The employee asks for a second look after a decline: it goes back to the supervisors. @return array<string,mixed> */
    public function requestReview(string $code): array
    {
        $row = $this->move($code, ['declined'], 'pending', ['review_requested' => 1]);
        $this->askOwners($code, 'review');

        return $row;
    }

    /** @return array<string,mixed> */
    public function markReady(string $code, string $pickupLocation, string $availableAt, string $personInCharge): array
    {
        $pickupLocation = trim($pickupLocation);
        $availableAt = trim($availableAt);
        $personInCharge = trim($personInCharge);
        if ($pickupLocation === '' || $availableAt === '' || $personInCharge === '') {
            throw new ValidationException(['ready' => 'Pickup location, date and time, and person in charge are required']);
        }
        $row = $this->move($code, ['approved', 'missing'], 'ready', [
            'ready_location' => mb_substr($pickupLocation, 0, 190), 'ready_at_text' => mb_substr($availableAt, 0, 120),
            'person_in_charge' => mb_substr($personInCharge, 0, 120), 'ready_at' => Clock::nowUtcSql(),
        ]);
        $this->tellEmployee($row, fn (array $e, string $property) => $this->wa->materialReady((string) $e['phone'], $e['name'], $code, $property, LeaveService::date((string) $row['work_date']), (string) $row['items'], $pickupLocation, $availableAt, $personInCharge, 'mr:' . $code . ':ready:' . time()));

        return $row;
    }

    /** @return array<string,mixed> */
    public function confirmReceipt(string $code): array
    {
        return $this->move($code, ['ready'], 'received', ['closed_at' => Clock::nowUtcSql()]);
    }

    /** @return array<string,mixed> */
    public function reportMissing(string $code): array
    {
        $row = $this->move($code, ['ready'], 'missing', []);
        $employee = $this->people->employee((int) $row['employee_id']);
        OwnerAlert::send(
            $this->people,
            $this->outbox,
            "Missing items reported: {$code}",
            ($employee['name'] ?? 'An employee') . " reported missing items for tools and materials request {$code} (" . $this->property($row) . ").\n\nItems requested:\n" . $row['items'] . "\n\nOpen Team & Notices > Tools & Materials and mark it ready again when the items are complete.",
            'mr:' . $code . ':missing:' . time()
        );

        return $row;
    }

    /**
     * Daily summary for the supervisors (pgs_material_daily_report). Counts the requests scheduled for $date.
     *
     * @return array{date:string,properties:int,employees:int,requests:int,approved:int,pending_approval:int,pending_delivery:int,sent:int}
     */
    public function dailyReport(\DateTimeImmutable $date): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tec_material_requests WHERE work_date = :d');
        $stmt->execute([':d' => $date->format('Y-m-d')]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $properties = [];
        $employees = [];
        $approved = $pendingApproval = $pendingDelivery = 0;
        foreach ($rows as $r) {
            $properties[(string) ($r['unidad_id'] ?? 'p:' . $r['property_text'])] = true;
            $employees[(int) $r['employee_id']] = true;
            if (in_array($r['status'], ['approved', 'ready', 'received', 'missing'], true)) {
                $approved++;
            }
            if ($r['status'] === 'pending') {
                $pendingApproval++;
            }
            if (in_array($r['status'], ['approved', 'ready', 'missing'], true)) {
                $pendingDelivery++;
            }
        }
        $summary = ['date' => $date->format('Y-m-d'), 'properties' => count($properties), 'employees' => count($employees), 'requests' => count($rows),
            'approved' => $approved, 'pending_approval' => $pendingApproval, 'pending_delivery' => $pendingDelivery, 'sent' => 0];
        if ($rows === []) {
            return $summary;
        }
        foreach ($this->people->owners() as $owner) {
            if (!empty($owner['phone_e164']) && $this->wa->materialDailyReport((string) $owner['phone_e164'], (string) $owner['name'], LeaveService::date($summary['date']), $summary['properties'], $summary['employees'], $summary['requests'], $approved, $pendingApproval, $pendingDelivery, 'mrrep:' . $summary['date'] . ':' . $owner['id']) !== null) {
                $summary['sent']++;
            }
        }

        return $summary;
    }

    /** Sends the daily report once per day, at [materials] report_hour (business time, default 6). */
    public function dailyReportIfDue(\DateTimeImmutable $nowUtc, SettingsRepository $settings): ?array
    {
        $local = $nowUtc->setTimezone(Clock::businessTz());
        $hour = (int) Config::get('materials', 'report_hour', 6);
        $today = $local->format('Y-m-d');
        if ((int) $local->format('G') < $hour || $settings->get('materials.report_last', '') === $today) {
            return null;
        }
        $settings->set('materials.report_last', $today);

        return $this->dailyReport($local);
    }

    /** @return array<string,mixed> */
    public function byCode(string $code): array
    {
        $stmt = $this->pdo->prepare('SELECT m.*, e.nombre AS employee_name, u.nombre AS unit_name FROM tec_material_requests m LEFT JOIN tec_employee e ON e.id = m.employee_id LEFT JOIN tbl_unidades u ON u.id = m.unidad_id WHERE m.code = :c');
        $stmt->execute([':c' => $code]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new NotFoundException('Request not found');
        }

        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function list(?int $employeeId, ?string $status = null, int $limit = 100): array
    {
        $sql = 'SELECT m.*, e.nombre AS employee_name, u.nombre AS unit_name FROM tec_material_requests m LEFT JOIN tec_employee e ON e.id = m.employee_id LEFT JOIN tbl_unidades u ON u.id = m.unidad_id WHERE 1=1';
        $args = [];
        if ($employeeId !== null) {
            $sql .= ' AND m.employee_id = :e';
            $args[':e'] = $employeeId;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND m.status = :s';
            $args[':s'] = $status;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY m.id DESC LIMIT ' . max(1, min($limit, 500)));
        $stmt->execute($args);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param array<string,mixed> $row */
    public function property(array $row): string
    {
        return $this->people->unitName(isset($row['unidad_id']) ? (int) $row['unidad_id'] : null, (string) ($row['property_text'] ?? ''));
    }

    private function askOwners(string $code, string $round): void
    {
        $row = $this->byCode($code);
        $employee = $this->people->employee((int) $row['employee_id']);
        foreach ($this->people->owners() as $owner) {
            if (!empty($owner['phone_e164'])) {
                $this->wa->materialRequest((string) $owner['phone_e164'], $employee['name'] ?? 'Employee', $code, $this->property($row), (string) $row['work_location'], LeaveService::date((string) $row['work_date']), (string) $row['work_description'], (string) $row['items'], 'mr:' . $code . ':ask:' . $round . ':' . $owner['id']);
            }
        }
    }

    /** @param array<string,mixed> $row @param callable(array<string,mixed>,string):mixed $send */
    private function tellEmployee(array $row, callable $send): void
    {
        $employee = $this->people->employee((int) $row['employee_id']);
        if ($employee !== null && $employee['phone'] !== null) {
            $send($employee, $this->property($row));
        }
    }

    /**
     * @param list<string> $from
     * @param array<string,mixed> $set
     * @return array<string,mixed>
     */
    private function move(string $code, array $from, string $to, array $set): array
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT id, status FROM tec_material_requests WHERE code = :c FOR UPDATE');
            $stmt->execute([':c' => $code]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new NotFoundException('Request not found');
            }
            if (!in_array($row['status'], $from, true)) {
                throw new ValidationException(['status' => "This request is {$row['status']}; it cannot become {$to}"]);
            }
            $cols = ['status = :__status'];
            $args = [':__status' => $to, ':__id' => $row['id']];
            foreach ($set as $col => $value) {
                $cols[] = "`{$col}` = :c_{$col}";
                $args[":c_{$col}"] = $value;
            }
            $this->pdo->prepare('UPDATE tec_material_requests SET ' . implode(', ', $cols) . ' WHERE id = :__id')->execute($args);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->byCode($code);
    }
}
