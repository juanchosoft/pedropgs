<?php

declare(strict_types=1);

namespace Pgs\Notifications;

use Pgs\Core\Config;
use Pgs\Core\Phone;
use Pgs\Integrations\WhatsApp\TemplateCatalog;

/**
 * One method per Meta template. Arguments follow the order of the {{n}} variables registered in Meta.
 * Each method queues the message in the outbox and returns its id, or null when it was not queued
 * (WhatsApp disabled, invalid phone, or the same message was already queued).
 *
 * $ref identifies what a button reply refers to (for example "req:123"); it comes back in the webhook.
 */
final class WhatsAppNotifier
{
    private OutboxRepository $outbox;

    public function __construct(?OutboxRepository $outbox = null)
    {
        $this->outbox = $outbox ?? new OutboxRepository();
    }

    public function welcome(string $phone, string $name, ?string $dedupe = null): ?int
    {
        return $this->queue('_pgs_welcome', $phone, [$name], null, $dedupe);
    }

    public function maintenanceNotice(string $phone, string $name, string $workOrderId, string $community, string $location, string $description, ?int $requestId = null, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_maintenance_notice', $phone, [$name, $workOrderId, $community, $location, $description], $requestId !== null ? 'req:' . $requestId : null, $dedupe, $requestId);
    }

    public function assignmentAccepted(string $phone, string $technician, string $workOrderId, string $community, string $location, string $description, string $acceptedOn, ?int $requestId = null, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_assignment_accepted', $phone, [$technician, $workOrderId, $community, $location, $description, $acceptedOn], null, $dedupe, $requestId);
    }

    public function assignmentDeclined(string $phone, string $technician, string $workOrderId, string $community, string $location, string $description, string $declinedOn, ?int $requestId = null, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_assignment_declined', $phone, [$technician, $workOrderId, $community, $location, $description, $declinedOn], null, $dedupe, $requestId);
    }

    public function leaveRequest(string $phone, string $employee, string $leaveId, string $leaveType, string $start, string $end, string $reason, ?string $dedupe = null): ?int
    {
        return $this->queue('_pgs_leave_request', $phone, [$employee, $leaveId, $leaveType, $start, $end, $reason], 'lr:' . $leaveId, $dedupe);
    }

    public function leaveApproved(string $phone, string $name, string $leaveId, string $leaveType, string $start, string $end, string $approvedBy, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_leave_approved', $phone, [$name, $leaveId, $leaveType, $start, $end, $approvedBy], null, $dedupe);
    }

    public function leaveDeclined(string $phone, string $name, string $leaveId, string $leaveType, string $start, string $end, string $reviewedBy, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_leave_declined', $phone, [$name, $leaveId, $leaveType, $start, $end, $reviewedBy], null, $dedupe);
    }

    public function employeeAnnouncement(string $phone, string $name, string $subject, string $details, string $effectiveDate, string $issuedBy, string $ref, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_employee_announcement', $phone, [$name, $subject, $details, $effectiveDate, $issuedBy], 'ann:' . $ref, $dedupe);
    }

    public function customerNotification(string $phone, string $name, string $community, string $subject, string $details, string $effectiveDate, string $ref, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_customer_notification', $phone, [$name, $community, $subject, $details, $effectiveDate], 'notice:' . $ref, $dedupe);
    }

    public function materialRequest(string $phone, string $employee, string $requestId, string $property, string $workLocation, string $workDate, string $workDescription, string $items, ?string $dedupe = null): ?int
    {
        return $this->queue('_pgs_material_request', $phone, [$employee, $requestId, $property, $workLocation, $workDate, $workDescription, $items], 'mr:' . $requestId, $dedupe);
    }

    public function materialApproved(string $phone, string $name, string $requestId, string $property, string $workDate, string $items, string $approvedBy, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_material_approved', $phone, [$name, $requestId, $property, $workDate, $items, $approvedBy], null, $dedupe);
    }

    public function materialDeclined(string $phone, string $name, string $requestId, string $property, string $workDate, string $items, string $reason, string $reviewedBy, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_material_declined', $phone, [$name, $requestId, $property, $workDate, $items, $reason, $reviewedBy], 'mr:' . $requestId, $dedupe);
    }

    public function materialReady(string $phone, string $name, string $requestId, string $property, string $workDate, string $items, string $pickupLocation, string $availableAt, string $personInCharge, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_material_ready', $phone, [$name, $requestId, $property, $workDate, $items, $pickupLocation, $availableAt, $personInCharge], 'mr:' . $requestId, $dedupe);
    }

    public function materialDailyReport(string $phone, string $name, string $reportDate, int $properties, int $employees, int $requests, int $approved, int $pendingApproval, int $pendingDelivery, ?string $dedupe = null): ?int
    {
        return $this->queue('pgs_material_daily_report', $phone, [$name, $reportDate, $properties, $employees, $requests, $approved, $pendingApproval, $pendingDelivery], 'rep:' . $reportDate, $dedupe);
    }

    /**
     * Generic entry point (used by the MCP server and cron jobs): template name plus its ordered variables.
     *
     * @param list<string|int|float|null> $params
     */
    public function send(string $template, string $phone, array $params, ?string $ref = null, ?string $dedupe = null, ?int $requestId = null): ?int
    {
        return $this->queue($template, $phone, $params, $ref, $dedupe, $requestId);
    }

    /**
     * @param list<string|int|float|null> $params
     */
    private function queue(string $template, string $phone, array $params, ?string $ref, ?string $dedupe, ?int $requestId = null): ?int
    {
        if (!Config::bool('whatsapp', 'enabled', false)) {
            return null;
        }
        $to = Phone::toE164($phone);
        if ($to === null) {
            return null;
        }
        $clean = TemplateCatalog::prepareParams($template, $params);
        $payload = ['params' => $clean];
        if ($ref !== null) {
            $buttons = TemplateCatalog::buttonPayloads($template, $ref);
            if ($buttons !== []) {
                $payload['buttons'] = $buttons;
            }
        }
        $key = $dedupe ?? 'wa:' . sha1($template . '|' . $to . '|' . json_encode($clean) . '|' . ($ref ?? ''));
        $id = $this->outbox->enqueue('whatsapp', $to, $template, TemplateCatalog::LANGUAGE, $payload, $requestId, $key);
        if ($id !== null) {
            Flusher::request();
        }

        return $id;
    }
}
