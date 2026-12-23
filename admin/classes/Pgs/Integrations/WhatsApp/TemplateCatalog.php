<?php

declare(strict_types=1);

namespace Pgs\Integrations\WhatsApp;

/**
 * Templates registered in Meta (WABA of PGS Centrum), all UTILITY and registered in language "en".
 * Names are exact: three of them really start with an underscore.
 *
 * "vars" is the number of {{n}} body variables. "buttons" lists every button in the order Meta stores it:
 * the position is the "index" that the Cloud API expects. Only QUICK_REPLY buttons receive a payload;
 * URL and PHONE_NUMBER buttons are fixed in the template.
 */
final class TemplateCatalog
{
    public const LANGUAGE = 'en';
    private const MAX_PARAM = 900;

    private const QR = 'QUICK_REPLY';
    private const URL = 'URL';
    private const PHONE = 'PHONE_NUMBER';

    /** @return array<string,array{vars:int,buttons:list<array{type:string,text:string,action?:string}>}> */
    public static function all(): array
    {
        return [
            '_pgs_welcome' => ['vars' => 1, 'buttons' => [
                ['type' => self::URL, 'text' => 'Access My Account'],
                ['type' => self::URL, 'text' => 'Visit website'],
                ['type' => self::PHONE, 'text' => 'Contact Support'],
            ]],
            'pgs_maintenance_notice' => ['vars' => 5, 'buttons' => [
                ['type' => self::QR, 'text' => 'Accept Assignment', 'action' => 'assignment.accept'],
                ['type' => self::QR, 'text' => 'Unable to Attend', 'action' => 'assignment.decline'],
                ['type' => self::PHONE, 'text' => 'Call Supervisor'],
            ]],
            'pgs_assignment_accepted' => ['vars' => 6, 'buttons' => [
                ['type' => self::URL, 'text' => 'Visit website'],
            ]],
            'pgs_assignment_declined' => ['vars' => 6, 'buttons' => [
                ['type' => self::URL, 'text' => 'Visit website'],
            ]],
            '_pgs_leave_request' => ['vars' => 6, 'buttons' => [
                ['type' => self::URL, 'text' => 'Open App'],
                ['type' => self::QR, 'text' => 'Approve Request', 'action' => 'leave.approve'],
                ['type' => self::QR, 'text' => 'Decline Request', 'action' => 'leave.decline'],
            ]],
            'pgs_leave_approved' => ['vars' => 6, 'buttons' => []],
            'pgs_leave_declined' => ['vars' => 6, 'buttons' => [
                ['type' => self::PHONE, 'text' => 'Call Supervisor'],
            ]],
            'pgs_employee_announcement' => ['vars' => 5, 'buttons' => [
                ['type' => self::QR, 'text' => 'Acknowledge Receipt', 'action' => 'announcement.ack'],
                ['type' => self::QR, 'text' => 'Request Information', 'action' => 'announcement.info'],
                ['type' => self::PHONE, 'text' => 'Call Supervisor'],
            ]],
            'pgs_customer_notification' => ['vars' => 5, 'buttons' => [
                ['type' => self::QR, 'text' => 'Acknowledge Receipt', 'action' => 'notice.ack'],
                ['type' => self::QR, 'text' => 'Request Assistance', 'action' => 'notice.help'],
                ['type' => self::PHONE, 'text' => 'Call Management'],
            ]],
            '_pgs_material_request' => ['vars' => 7, 'buttons' => [
                ['type' => self::QR, 'text' => 'Approve Request', 'action' => 'material.approve'],
                ['type' => self::QR, 'text' => 'Decline Request', 'action' => 'material.decline'],
                ['type' => self::QR, 'text' => 'Call Employee', 'action' => 'material.call_employee'],
            ]],
            'pgs_material_approved' => ['vars' => 6, 'buttons' => []],
            'pgs_material_declined' => ['vars' => 7, 'buttons' => [
                ['type' => self::QR, 'text' => 'Request Review', 'action' => 'material.review'],
                ['type' => self::PHONE, 'text' => 'Call Supervisor'],
            ]],
            'pgs_material_ready' => ['vars' => 8, 'buttons' => [
                ['type' => self::QR, 'text' => 'Confirm Receipt', 'action' => 'material.received'],
                ['type' => self::QR, 'text' => 'Report Missing Items', 'action' => 'material.missing'],
                ['type' => self::PHONE, 'text' => 'Call Supervisor'],
            ]],
            'pgs_material_daily_report' => ['vars' => 8, 'buttons' => [
                ['type' => self::QR, 'text' => 'Acknowledge Report', 'action' => 'report.ack'],
            ]],
        ];
    }

    public static function has(string $template): bool
    {
        return isset(self::all()[$template]);
    }

    public static function variableCount(string $template): int
    {
        return self::definition($template)['vars'];
    }

    /**
     * @param list<string|int|float|null> $params
     * @return list<string>
     */
    public static function prepareParams(string $template, array $params): array
    {
        $expected = self::variableCount($template);
        if (count($params) !== $expected) {
            throw new \InvalidArgumentException("Template {$template} needs {$expected} variables, " . count($params) . ' given');
        }

        return array_map([self::class, 'cleanParam'], array_values($params));
    }

    /**
     * Meta rejects variables with line breaks, tabs, four or more consecutive spaces, or empty text (error 132018).
     */
    public static function cleanParam(string|int|float|null $value): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        if ($text === '') {
            return '-';
        }

        return mb_strlen($text) > self::MAX_PARAM ? rtrim(mb_substr($text, 0, self::MAX_PARAM - 1)) . '…' : $text;
    }

    /**
     * Payload of each quick reply button, keyed by the button position in the template.
     * The payload travels back in the webhook as "action|ref", so the reply identifies what it refers to.
     *
     * @return array<int,string>
     */
    public static function buttonPayloads(string $template, string $ref): array
    {
        $out = [];
        foreach (self::definition($template)['buttons'] as $index => $button) {
            if ($button['type'] === self::QR) {
                $out[$index] = mb_substr($button['action'] . '|' . $ref, 0, 256);
            }
        }

        return $out;
    }

    /** @return array{0:string,1:string} action and reference of a button payload */
    public static function parsePayload(string $payload): array
    {
        $parts = explode('|', $payload, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    /** @return array{vars:int,buttons:list<array{type:string,text:string,action?:string}>} */
    private static function definition(string $template): array
    {
        $all = self::all();
        if (!isset($all[$template])) {
            throw new \InvalidArgumentException("Unknown WhatsApp template: {$template}");
        }

        return $all[$template];
    }
}
