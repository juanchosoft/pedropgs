<?php
require 'admin/classes/Util.php';
require 'admin/classes/DbConection.php';
require_once __DIR__ . '/../classes/PgsRememberSession.php';

// Restore the PHP session before the standard guard can redirect an expired session.
if (PgsRememberSession::hasCookie()) {
    $openedHere = session_status() !== PHP_SESSION_ACTIVE;
    if ($openedHere) {
        session_start();
    }
    PgsRememberSession::resume();
    if ($openedHere && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

require 'admin/include/generic_validate_session.php';
if (!PgsRememberSession::resume(false)) {
    header('Location: login.php', true, 303);
    exit;
}

require 'admin/classes/SessionData.php';
require 'admin/include/page_permissions.php';
PagePermissions::guardCurrentRequest();

