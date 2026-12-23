<?php

declare(strict_types=1);

namespace Pgs\Modules;

use Pgs\Core\Db;
use Pgs\Notifications\WhatsAppNotifier;

/**
 * Welcome message (_pgs_welcome) for people who get an account. Never throws: a failure here must not block creating the user.
 */
final class WelcomeService
{
    /** By tec_employee.cc, the value stored in tec_usuarios.employee_id. */
    public static function forEmployeeCc(int $cc): bool
    {
        try {
            $people = new People(Db::pdo());
            $employee = $cc > 0 ? $people->employeeByCc($cc) : null;

            return self::deliver($employee);
        } catch (\Throwable $e) {
            \Pgs\Core\AppLog::error('welcome', $e);

            return false;
        }
    }

    public static function forEmployeeId(int $id): bool
    {
        try {
            return self::deliver((new People(Db::pdo()))->employee($id));
        } catch (\Throwable $e) {
            \Pgs\Core\AppLog::error('welcome', $e);

            return false;
        }
    }

    /** @param array{id:int,name:string,phone:?string}|null $employee */
    private static function deliver(?array $employee): bool
    {
        if ($employee === null || $employee['phone'] === null) {
            return false;
        }
        // One welcome per employee: the dedupe key is the employee id.
        return (new WhatsAppNotifier())->welcome($employee['phone'], $employee['name'], 'welcome:' . $employee['id']) !== null;
    }
}
