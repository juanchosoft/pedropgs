<?php

declare(strict_types=1);

/**
 * AJAX of the Team & Notices page (time off, tools and materials, announcements, customer notices, message history).
 * Session + CSRF required. Supervisors (Administrador / SuperAdministrador) manage everything;
 * Staff can only create and see their own leave and material requests.
 */

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../bootstrap_pgs.php';
require_once __DIR__ . '/../classes/SessionData.php';

use Pgs\Core\AppLog;
use Pgs\Core\Csrf;
use Pgs\Core\Db;
use Pgs\Core\Exceptions\ForbiddenException;
use Pgs\Core\Exceptions\NotFoundException;
use Pgs\Core\Exceptions\ValidationException;
use Pgs\Modules\AnnouncementService;
use Pgs\Modules\LeaveService;
use Pgs\Modules\MaterialService;
use Pgs\Modules\People;
use Pgs\Modules\WelcomeService;

function wa_out(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$user = $_SESSION['session_user'] ?? null;
if (!is_array($user) || (int) ($user['id'] ?? 0) <= 0) {
    wa_out(['ok' => false, 'error' => 'Your session has expired. Please sign in again.'], 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    wa_out(['ok' => false, 'error' => 'Method not allowed'], 405);
}

try {
    Csrf::verify($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null));
    $pdo = Db::pdo();
    $userId = (int) $user['id'];
    $type = (string) ($user['tipo'] ?? '');
    $isSuper = $type === 'SuperAdministrador';
    $isManager = $isSuper || $type === 'Administrador';
    $people = new People($pdo);
    $me = $people->employeeOfUser($userId);
    $myName = trim((string) ($user['nombre'] ?? '') . ' ' . (string) ($user['apellido'] ?? ''));
    $op = (string) ($_POST['op'] ?? '');
    $text = static fn (string $k): string => trim((string) ($_POST[$k] ?? ''));
    $intOrNull = static fn (string $k): ?int => isset($_POST[$k]) && (int) $_POST[$k] > 0 ? (int) $_POST[$k] : null;
    $needManager = static function () use ($isManager): void {
        if (!$isManager) {
            throw new ForbiddenException('Only supervisors can do this');
        }
    };
    // The employee a request is made for: staff can only act for themselves.
    $employeeFor = static function () use ($isManager, $me, $intOrNull): int {
        $id = $isManager ? ($intOrNull('employee_id') ?? ($me['id'] ?? null)) : ($me['id'] ?? null);
        if ($id === null) {
            throw new ValidationException(['employee' => 'Your user is not linked to an employee. Ask an administrator to link it.']);
        }

        return (int) $id;
    };
    $unitAllowed = static function (int $unidadId) use ($isSuper, $isManager): void {
        if ($isSuper) {
            return;
        }
        $mine = array_map('intval', (array) \SessionData::getUnidadesUser());
        if ($mine !== [] && !in_array($unidadId, $mine, true)) {
            throw new ForbiddenException('You cannot send notices to this property');
        }
    };
    $leave = new LeaveService($pdo, $people);
    $material = new MaterialService($pdo, $people);
    $ann = new AnnouncementService($pdo, $people);

    switch ($op) {
        case 'bootstrap':
            $units = $pdo->query("SELECT id, nombre FROM tbl_unidades WHERE LOWER(enable) IN ('yes','si','1') ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
            $employees = $isManager
                ? array_map(static fn (array $e): array => ['id' => $e['id'], 'name' => $e['name'], 'phone' => $e['phone']], $people->activeEmployees())
                : ($me !== null ? [['id' => $me['id'], 'name' => $me['name'], 'phone' => $me['phone']]] : []);
            wa_out(['ok' => true, 'data' => [
                'manager' => $isManager, 'me' => $me, 'user_name' => $myName, 'units' => $units, 'employees' => $employees,
                'leave_types' => LeaveService::TYPES,
                'owners' => $isManager ? count($people->owners()) : null,
                'notifications_enabled' => \Pgs\Core\Config::bool('whatsapp', 'enabled', false),
            ]]);

        case 'leave_list':
            wa_out(['ok' => true, 'data' => $leave->list($isManager ? null : (int) ($me['id'] ?? -1), $text('status') ?: null)]);
        case 'leave_create':
            wa_out(['ok' => true, 'data' => $leave->create($employeeFor(), $text('leave_type'), $text('start_date'), $text('end_date'), $text('reason'), $userId)]);
        case 'leave_decide':
            $needManager();
            wa_out(['ok' => true, 'data' => $leave->decide($text('code'), $text('decision') === 'approve', $myName, 'app')]);

        case 'mat_list':
            $rows = $material->list($isManager ? null : (int) ($me['id'] ?? -1), $text('status') ?: null);
            foreach ($rows as &$r) {
                $r['property'] = $material->property($r);
            }
            unset($r);
            wa_out(['ok' => true, 'data' => $rows]);
        case 'mat_create':
            wa_out(['ok' => true, 'data' => $material->create($employeeFor(), $intOrNull('unidad_id'), $text('property_text') ?: null, $text('work_location'), $text('work_date'), $text('work_description'), $text('items'), $userId)]);
        case 'mat_approve':
            $needManager();
            wa_out(['ok' => true, 'data' => $material->approve($text('code'), $myName, 'app')]);
        case 'mat_decline':
            $needManager();
            wa_out(['ok' => true, 'data' => $material->decline($text('code'), $text('reason'), $myName, 'app')]);
        case 'mat_ready':
            $needManager();
            wa_out(['ok' => true, 'data' => $material->markReady($text('code'), $text('pickup_location'), $text('available_at'), $text('person_in_charge') ?: $myName)]);
        case 'mat_report':
            $needManager();
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text('date')) ?: \Pgs\Core\Clock::todayLocal();
            wa_out(['ok' => true, 'data' => $material->dailyReport($date)]);

        case 'ann_list':
            $needManager();
            wa_out(['ok' => true, 'data' => $ann->list('employee')]);
        case 'ann_send':
            $needManager();
            $unit = $intOrNull('unidad_id');
            if ($unit !== null) {
                $unitAllowed($unit);
            } elseif (!$isSuper) {
                throw new ValidationException(['unidad' => 'Select a property']);
            }
            wa_out(['ok' => true, 'data' => $ann->sendToEmployees($text('subject'), $text('details'), $text('effective_date'), $text('issued_by') ?: $myName, $unit, $userId)]);
        case 'ntc_list':
            $needManager();
            wa_out(['ok' => true, 'data' => $ann->list('customer')]);
        case 'ntc_send':
            $needManager();
            $unit = $intOrNull('unidad_id');
            if ($unit === null) {
                throw new ValidationException(['unidad' => 'Select a property']);
            }
            $unitAllowed($unit);
            wa_out(['ok' => true, 'data' => $ann->sendToProperty($unit, $text('subject'), $text('details'), $text('effective_date'), $text('issued_by') ?: $myName, $userId)]);

        case 'welcome_send':
            $needManager();
            $sent = WelcomeService::forEmployeeId((int) ($_POST['employee_id'] ?? 0));
            wa_out(['ok' => true, 'data' => ['sent' => $sent]]);

        case 'log_list':
            $needManager();
            $messages = $pdo->query(
                "SELECT id, channel, recipient, template, status, attempts, last_error, created_at, sent_at, delivered_at, read_at
                 FROM tec_outbox WHERE channel = 'whatsapp' ORDER BY id DESC LIMIT 100"
            )->fetchAll(PDO::FETCH_ASSOC);
            $replies = $pdo->query('SELECT id, action, ref, from_e164, status, result, created_at FROM tec_wa_actions ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
            wa_out(['ok' => true, 'data' => ['messages' => $messages, 'replies' => $replies]]);

        default:
            wa_out(['ok' => false, 'error' => 'Unknown operation'], 400);
    }
} catch (ValidationException $e) {
    wa_out(['ok' => false, 'error' => $e->getMessage(), 'fields' => $e->fields()], 422);
} catch (ForbiddenException $e) {
    wa_out(['ok' => false, 'error' => $e->getMessage()], 403);
} catch (NotFoundException $e) {
    wa_out(['ok' => false, 'error' => $e->getMessage()], 404);
} catch (Throwable $e) {
    AppLog::error('team_ajax', $e, ['op' => $_POST['op'] ?? '']);
    wa_out(['ok' => false, 'error' => 'Unexpected error. Please try again.'], 500);
}
