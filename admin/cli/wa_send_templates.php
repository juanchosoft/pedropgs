<?php

declare(strict_types=1);

/**
 * Sends the 14 WhatsApp templates to ONE phone, with sample data, to check the Meta account end to end.
 * Uses the credentials of config.ini ([whatsapp] enabled is NOT required for this test).
 *
 * Usage: php admin/cli/wa_send_templates.php +573136429175 [template ...]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/bootstrap_pgs.php';

use Pgs\Core\Phone;
use Pgs\Integrations\WhatsApp\TemplateCatalog;
use Pgs\Integrations\WhatsApp\WhatsAppClient;

$to = Phone::toE164($argv[1] ?? '');
if ($to === null) {
    fwrite(STDERR, "Usage: php admin/cli/wa_send_templates.php +573136429175 [template ...]\n");
    exit(1);
}
$only = array_slice($argv, 2);
$items = '10 PVC pipes, 6 elbows, 2 PVC cement containers, 1 electric drill and 1 pipe wrench.';
$when = 'December 28, 2026 - 8:30 AM';
$samples = [
    '_pgs_welcome' => ['Michael Johnson'],
    'pgs_maintenance_notice' => ['Michael Johnson', 'WO-2026-00125', 'Palm Gardens HOA', 'Building 3, Unit 205', 'Water leak requiring immediate repair'],
    'pgs_assignment_accepted' => ['Michael Johnson', 'WO-2026-00125', 'Palm Gardens HOA', 'Building 3, Unit 205', 'Water leak requiring immediate repair', $when],
    'pgs_assignment_declined' => ['Michael Johnson', 'WO-2026-00125', 'Palm Gardens HOA', 'Building 3, Unit 205', 'Water leak requiring immediate repair', $when],
    '_pgs_leave_request' => ['Michael Johnson', 'LR-2026-00125', 'Personal Leave', 'December 28, 2026', 'December 29, 2026', 'Personal appointment'],
    'pgs_leave_approved' => ['Michael Johnson', 'LR-2026-00125', 'Personal Leave', 'December 28, 2026', 'December 29, 2026', 'Robert Smith'],
    'pgs_leave_declined' => ['Michael Johnson', 'LR-2026-00125', 'Personal Leave', 'December 28, 2026', 'December 29, 2026', 'Robert Smith'],
    'pgs_employee_announcement' => ['Michael Johnson', 'Mandatory Staff Meeting', 'All maintenance employees must attend the staff meeting on Monday at 8:00 AM.', 'December 28, 2026', 'Operations Management'],
    'pgs_customer_notification' => ['Michael Johnson', 'Palm Gardens HOA', 'Scheduled Water Service Interruption', 'Water service will be interrupted from 9:00 AM to 12:00 PM.', 'December 28, 2026'],
    '_pgs_material_request' => ['Michael Johnson', 'MR-2026-00125', 'Palm Gardens HOA', 'Building 3, Unit 205', 'December 28, 2026', 'Repair of damaged water pipes.', $items],
    'pgs_material_approved' => ['Michael Johnson', 'MR-2026-00125', 'Palm Gardens HOA', 'December 28, 2026', $items, 'Robert Smith'],
    'pgs_material_declined' => ['Michael Johnson', 'MR-2026-00125', 'Palm Gardens HOA', 'December 28, 2026', '10 PVC pipes and 1 electric drill.', 'The items are already available in the property inventory.', 'Robert Smith'],
    'pgs_material_ready' => ['Michael Johnson', 'MR-2026-00125', 'Palm Gardens HOA', 'December 28, 2026', $items, 'Main Maintenance Warehouse', 'December 28, 2026 - 7:00 AM', 'Robert Smith'],
    'pgs_material_daily_report' => ['Robert Smith', 'December 28, 2026', '5', '4', '8', '12', '5', '3'],
];

$client = new WhatsAppClient();
$failed = 0;
foreach ($samples as $name => $params) {
    if ($only !== [] && !in_array($name, $only, true)) {
        continue;
    }
    try {
        $id = $client->sendTemplate($to, $name, TemplateCatalog::LANGUAGE, $params, null, TemplateCatalog::buttonPayloads($name, 'test:1'));
        printf("OK    %-28s %s\n", $name, $id);
    } catch (Throwable $e) {
        $failed++;
        printf("FAIL  %-28s %s\n", $name, $e->getMessage());
    }
    usleep(700000);
}
exit($failed === 0 ? 0 : 1);
