<?php

declare(strict_types=1);

/**
 * Posts a signed, harmless "delivered" status for the PGS phone number to a webhook URL and prints the answer.
 * Use it against Putumayo's webhook.php (to check the forwarding) or against PGS /api/webhooks/whatsapp.
 * Needs only [whatsapp] phone_number_id in config.ini (the secret check is done between Putumayo and PGS).
 *
 * Usage: php admin/cli/wa_webhook_probe.php https://example.com/webhook.php [phone_number_id]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/bootstrap_pgs.php';

use Pgs\Core\Config;

$url = $argv[1] ?? '';
$phoneId = $argv[2] ?? (string) Config::get('whatsapp', 'phone_number_id', '');
if ($url === '' || $phoneId === '') {
    fwrite(STDERR, "Usage: php admin/cli/wa_webhook_probe.php URL [phone_number_id]  (needs [whatsapp] phone_number_id)\n");
    exit(1);
}

$body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'probe', 'changes' => [['field' => 'messages', 'value' => [
    'messaging_product' => 'whatsapp',
    'metadata' => ['display_phone_number' => '0', 'phone_number_id' => $phoneId],
    'statuses' => [['id' => 'wamid.PROBE' . bin2hex(random_bytes(6)), 'status' => 'delivered', 'timestamp' => (string) time(), 'recipient_id' => '0']],
]]]]]]);

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
]);
$answer = curl_exec($ch);
echo 'HTTP ' . curl_getinfo($ch, CURLINFO_HTTP_CODE) . "\n" . $answer . "\n";
