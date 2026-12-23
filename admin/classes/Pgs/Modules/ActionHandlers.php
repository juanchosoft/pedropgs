<?php

declare(strict_types=1);

namespace Pgs\Modules;

use Pgs\Integrations\WhatsApp\ButtonActions;
use Pgs\Integrations\WhatsApp\WhatsAppClient;

/**
 * What each template button does when someone taps it. Registered in ButtonActions.
 * A handler returns a short result note, or throws to reject (wrong sender, wrong state...).
 */
final class ActionHandlers
{
    public static function register(ButtonActions $actions, \PDO $pdo): void
    {
        $people = new People($pdo);

        $owner = static function (array $a) use ($people): array {
            $o = $people->ownerByPhone($a['from']);
            if ($o === null) {
                throw new \RuntimeException('Sender is not a supervisor');
            }

            return $o;
        };
        $code = static function (array $a, string $prefix): string {
            if (!preg_match('/^' . preg_quote($prefix, '/') . ':([A-Z]{2,3}-\d{4}-\d{6})$/', $a['ref'], $m)) {
                throw new \InvalidArgumentException('Unexpected reference');
            }

            return $m[1];
        };
        $employeeOf = static function (array $a, array $request) use ($people): void {
            $e = $people->employee((int) $request['employee_id']);
            if ($e === null || $e['phone'] !== $a['from']) {
                throw new \RuntimeException('Sender is not the employee of this request');
            }
        };
        $material = new MaterialService($pdo, $people);
        $leave = new LeaveService($pdo, $people);
        $announcements = new AnnouncementService($pdo, $people);

        $actions->register('leave.approve', function (array $a) use ($owner, $code, $leave): ?string {
            $leave->decide($code($a, 'lr'), true, (string) $owner($a)['name'], 'whatsapp');

            return 'approved';
        });
        $actions->register('leave.decline', function (array $a) use ($owner, $code, $leave): ?string {
            $leave->decide($code($a, 'lr'), false, (string) $owner($a)['name'], 'whatsapp');

            return 'declined';
        });

        $actions->register('material.approve', function (array $a) use ($owner, $code, $material): ?string {
            $material->approve($code($a, 'mr'), (string) $owner($a)['name'], 'whatsapp');

            return 'approved';
        });
        $actions->register('material.decline', function (array $a) use ($owner, $code, $material): ?string {
            $material->decline($code($a, 'mr'), '', (string) $owner($a)['name'], 'whatsapp');

            return 'declined';
        });
        $actions->register('material.call_employee', function (array $a) use ($owner, $code, $material, $people): ?string {
            $owner($a);
            $request = $material->byCode($code($a, 'mr'));
            $employee = $people->employee((int) $request['employee_id']);
            if ($employee === null) {
                throw new \RuntimeException('Employee not found');
            }
            $text = "Employee for request {$request['code']}: {$employee['name']}" . ($employee['phone'] !== null ? ' - ' . $employee['phone'] : ' (no phone on file)');
            try {
                (new WhatsAppClient())->sendText($a['from'], $text);
            } catch (\Throwable $e) {
                return 'contact not sent: ' . $e->getMessage();
            }

            return 'contact sent';
        });
        $actions->register('material.review', function (array $a) use ($code, $material, $employeeOf): ?string {
            $c = $code($a, 'mr');
            $employeeOf($a, $material->byCode($c));
            $material->requestReview($c);

            return 'review requested';
        });
        $actions->register('material.received', function (array $a) use ($code, $material, $employeeOf): ?string {
            $c = $code($a, 'mr');
            $employeeOf($a, $material->byCode($c));
            $material->confirmReceipt($c);

            return 'received';
        });
        $actions->register('material.missing', function (array $a) use ($code, $material, $employeeOf): ?string {
            $c = $code($a, 'mr');
            $employeeOf($a, $material->byCode($c));
            $material->reportMissing($c);

            return 'missing items reported';
        });

        $reply = static function (string $prefix, string $answer) use ($announcements): callable {
            return static function (array $a) use ($prefix, $answer, $announcements): ?string {
                if (!preg_match('/^' . $prefix . ':(\d+-\d+)$/', $a['ref'], $m)) {
                    throw new \InvalidArgumentException('Unexpected reference');
                }
                $announcements->reply($m[1], $a['from'], $answer);

                return $answer === 'ack' ? 'acknowledged' : 'information requested';
            };
        };
        $actions->register('announcement.ack', $reply('ann', 'ack'));
        $actions->register('announcement.info', $reply('ann', 'info'));
        $actions->register('notice.ack', $reply('notice', 'ack'));
        $actions->register('notice.help', $reply('notice', 'info'));

        $actions->register('report.ack', function (array $a) use ($owner): ?string {
            $owner($a);

            return 'report acknowledged';
        });
    }
}
