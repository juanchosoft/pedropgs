<?php

declare(strict_types=1);

chdir(__DIR__);
require_once __DIR__ . '/admin/include/generic_classes.php';
require_once __DIR__ . '/admin/bootstrap_pgs.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function pgs_mig_page(string $title, string $body): void
{
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . htmlspecialchars($title) . '</title></head>'
        . '<body style="margin:0;padding:24px;background:#F6F7FB;font-family:Arial,Helvetica,sans-serif;color:#0B0F19">'
        . '<div style="max-width:760px;margin:30px auto;background:#fff;border:1px solid #e7eaf1;border-radius:14px;overflow:hidden">'
        . '<div style="background:#0B0F19;padding:16px 22px;border-bottom:3px solid #E10600"><span style="color:#fff;font-size:18px;font-weight:700">PGS <span style="color:#E10600">CENTRUM</span> · Migraciones</span></div>'
        . '<div style="padding:22px">' . $body . '</div></div></body></html>';
}

if (!SessionData::superAdministrador()) {
    http_response_code(403);
    pgs_mig_page('Acceso denegado', '<h2 style="margin-top:0">Acceso denegado</h2><p>Inicie sesión en la aplicación como <b>SuperAdministrador</b> y vuelva a abrir esta página.</p>');
    exit;
}

set_time_limit(180);

$migrator = new \Pgs\Migrations\Migrator();
$log = '';
$error = '';
$ran = false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        \Pgs\Core\Csrf::verify($_POST['csrf_token'] ?? null);
        $userId = (int) (SessionData::getUserId() ?? 0);
        $count = 0;
        while (true) {
            $res = $migrator->runNext('web', $userId);
            if ($res === null) {
                $log .= "No hay más migraciones pendientes.\n";
                break;
            }
            $count++;
            $log .= "=== {$res['id']} ({$res['status']}) ===\n" . trim((string) $res['output']) . "\n\n";
            if (($res['status'] ?? '') !== 'applied') {
                $error = "La migración {$res['id']} terminó en estado '{$res['status']}'. Se detuvo aquí; no se aplicó ninguna de las siguientes.";
                break;
            }
        }
        $log .= "Migraciones ejecutadas en esta pasada: {$count}\n";
        $ran = true;
    } catch (\Throwable $e) {
        $error = 'ERROR: ' . $e->getMessage();
        $ran = true;
    }
}

$rows = '';
$pending = 0;
foreach ($migrator->status() as $m) {
    $isPending = $m['status'] !== 'applied';
    $pending += $isPending ? 1 : 0;
    $rows .= '<tr><td style="padding:5px 10px 5px 0;white-space:nowrap">' . ($isPending ? '⏳ pendiente' : '✅ aplicada') . '</td><td style="padding:5px 0"><b>'
        . htmlspecialchars((string) $m['id']) . '</b><br><span style="color:#64748b;font-size:12px">' . htmlspecialchars((string) $m['description']) . '</span></td></tr>';
}

$body = '<h2 style="margin-top:0">Migraciones de la base de datos</h2>';
if ($error !== '') {
    $body .= '<p style="background:#fde8e8;border:1px solid #f5b5b5;padding:10px 14px;border-radius:8px"><b>' . htmlspecialchars($error) . '</b></p>';
} elseif ($ran) {
    $body .= '<p style="background:#e8f7ee;border:1px solid #a8dfbd;padding:10px 14px;border-radius:8px"><b>Listo.</b> Ahora <b>borre este archivo (ejecutar_migraciones.php) del servidor</b>.</p>';
}
if ($log !== '') {
    $body .= '<pre style="background:#0B0F19;color:#e6edf3;padding:14px;border-radius:8px;overflow:auto;font-size:13px">' . htmlspecialchars($log) . '</pre>';
}
$body .= '<table style="border-collapse:collapse;font-size:14px;width:100%">' . $rows . '</table>';
if ($pending > 0) {
    $body .= '<form method="post" style="margin-top:18px"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(\Pgs\Core\Csrf::token()) . '">'
        . '<button type="submit" style="background:#E10600;color:#fff;border:0;border-radius:8px;padding:12px 22px;font-size:15px;font-weight:700;cursor:pointer">Ejecutar ' . $pending . ' migración(es) pendiente(s)</button></form>'
        . '<p style="color:#64748b;font-size:13px">Solo agregan tablas y columnas; no borran datos y se pueden repetir sin riesgo.</p>';
} else {
    $body .= '<p style="margin-top:18px"><b>Todas las migraciones están aplicadas.</b> Borre este archivo del servidor.</p>';
}
pgs_mig_page('Migraciones', $body);
