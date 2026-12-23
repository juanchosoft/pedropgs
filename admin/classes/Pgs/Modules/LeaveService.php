<?php

declare(strict_types=1);

namespace Pgs\Modules;

use Pgs\Core\Clock;
use Pgs\Core\Db;
use Pgs\Core\Exceptions\NotFoundException;
use Pgs\Core\Exceptions\ValidationException;
use Pgs\Core\Sequence;
use Pgs\Notifications\WhatsAppNotifier;

/**
 * Employee leave: the employee asks, supervisors approve or decline (app or WhatsApp button), the employee is told.
 */
final class LeaveService
{
    public const TYPES = ['Vacation', 'Personal Leave', 'Sick Leave', 'Family Emergency', 'Other'];

    private \PDO $pdo;
    private People $people;
    private WhatsAppNotifier $wa;

    public function __construct(?\PDO $pdo = null, ?People $people = null, ?WhatsAppNotifier $wa = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
        $this->people = $people ?? new People($this->pdo);
        $this->wa = $wa ?? new WhatsAppNotifier();
    }

    /** @return array<string,mixed> */
    public function create(int $employeeId, string $type, string $start, string $end, string $reason, ?int $createdBy): array
    {
        $employee = $this->people->employee($employeeId);
        if ($employee === null) {
            throw new ValidationException(['employee' => 'Employee not found']);
        }
        $type = trim($type);
        $reason = trim($reason);
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $end);
        if ($type === '' || mb_strlen($type) > 40) {
            throw new ValidationException(['leave_type' => 'Leave type is required']);
        }
        if ($from === false || $to === false) {
            throw new ValidationException(['dates' => 'Start and end date are required']);
        }
        if ($to < $from) {
            throw new ValidationException(['dates' => 'The end date cannot be before the start date']);
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new ValidationException(['reason' => 'Reason is required (max 500 characters)']);
        }
        $days = (int) $from->diff($to)->days + 1;

        $now = Clock::nowUtc();
        $code = Sequence::code($this->pdo, 'LR', $now);
        $this->pdo->prepare(
            'INSERT INTO tec_leave_requests (code, employee_id, leave_type, start_date, end_date, days, reason, status, created_by, created_at)
             VALUES (:c, :e, :t, :s, :n, :d, :r, "pending", :u, :now)'
        )->execute([':c' => $code, ':e' => $employeeId, ':t' => $type, ':s' => $start, ':n' => $end, ':d' => $days, ':r' => $reason, ':u' => $createdBy, ':now' => $now->format('Y-m-d H:i:s')]);
        $row = $this->byCode($code);

        foreach ($this->people->owners() as $owner) {
            if (!empty($owner['phone_e164'])) {
                $this->wa->leaveRequest((string) $owner['phone_e164'], $employee['name'], $code, $type, self::date($start), self::date($end), $reason, 'lr:' . $code . ':' . $owner['id']);
            }
        }

        return $row;
    }

    /** @return array<string,mixed> */
    public function decide(string $code, bool $approve, string $by, string $via): array
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM tec_leave_requests WHERE code = :c FOR UPDATE');
            $stmt->execute([':c' => $code]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new NotFoundException('Leave request not found');
            }
            if ($row['status'] !== 'pending') {
                throw new ValidationException(['status' => 'This request was already ' . $row['status']]);
            }
            $this->pdo->prepare('UPDATE tec_leave_requests SET status = :s, decided_by = :b, decided_via = :v, decided_at = :t WHERE id = :id')
                ->execute([':s' => $approve ? 'approved' : 'declined', ':b' => $by, ':v' => $via, ':t' => Clock::nowUtcSql(), ':id' => $row['id']]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $row = $this->byCode($code);
        $employee = $this->people->employee((int) $row['employee_id']);
        if ($employee !== null && $employee['phone'] !== null) {
            $args = [$employee['phone'], $employee['name'], $code, (string) $row['leave_type'], self::date((string) $row['start_date']), self::date((string) $row['end_date']), $by, 'lr:' . $code . ':decision'];
            $approve ? $this->wa->leaveApproved(...$args) : $this->wa->leaveDeclined(...$args);
        }

        return $row;
    }

    /** @return array<string,mixed> */
    public function byCode(string $code): array
    {
        $stmt = $this->pdo->prepare('SELECT l.*, e.nombre AS employee_name FROM tec_leave_requests l LEFT JOIN tec_employee e ON e.id = l.employee_id WHERE l.code = :c');
        $stmt->execute([':c' => $code]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new NotFoundException('Leave request not found');
        }

        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function list(?int $employeeId, ?string $status = null, int $limit = 100): array
    {
        $sql = 'SELECT l.*, e.nombre AS employee_name FROM tec_leave_requests l LEFT JOIN tec_employee e ON e.id = l.employee_id WHERE 1=1';
        $args = [];
        if ($employeeId !== null) {
            $sql .= ' AND l.employee_id = :e';
            $args[':e'] = $employeeId;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND l.status = :s';
            $args[':s'] = $status;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY l.id DESC LIMIT ' . max(1, min($limit, 500)));
        $stmt->execute($args);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function date(string $ymd): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));

        return $d === false ? $ymd : $d->format('F j, Y');
    }
}
