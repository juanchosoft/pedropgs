<?php

declare(strict_types=1);

namespace Pgs\Modules;

use Pgs\Notifications\Flusher;
use Pgs\Notifications\OutboxRepository;

/**
 * Plain email to the supervisors. Used for events that have no WhatsApp template
 * (missing items reported, information requested, customer asked for assistance).
 */
final class OwnerAlert
{
    public static function send(People $people, OutboxRepository $outbox, string $subject, string $text, string $dedupe): int
    {
        $queued = 0;
        $html = '<!DOCTYPE html><html><body style="margin:0;padding:20px;background:#F6F7FB;font-family:Arial,Helvetica,sans-serif">'
            . '<div style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #e7eaf1;border-radius:12px;overflow:hidden">'
            . '<div style="background:#0B0F19;padding:16px 22px;border-bottom:3px solid #E10600"><span style="color:#fff;font-size:18px;font-weight:700">PGS <span style="color:#E10600">CENTRUM</span></span></div>'
            . '<div style="padding:22px"><h2 style="margin:0 0 14px;font-size:18px;color:#0B0F19">' . htmlspecialchars($subject) . '</h2>'
            . '<p style="font-size:14px;color:#0B0F19;line-height:1.5">' . nl2br(htmlspecialchars($text)) . '</p></div></div></body></html>';
        foreach ($people->owners() as $owner) {
            $email = trim((string) ($owner['email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $queued += $outbox->enqueue('email', strtolower($email), 'owner_alert', 'en', ['subject' => $subject, 'html' => $html, 'text' => $text], null, $dedupe . ':' . strtolower($email)) !== null ? 1 : 0;
        }
        if ($queued > 0) {
            Flusher::request();
        }

        return $queued;
    }
}
