<?php

final class PgsRememberSession
{
    private const COOKIE = '__Host-pgs_remember';
    private const SESSION_KEY = 'pgs_remember_hash';
    private const MAX_AGE = 90 * 86400;
    private const MAX_IDLE = 30 * 86400;

    private static $validated = null;

    public static function hasCookie(): bool
    {
        return array_key_exists(self::COOKIE, $_COOKIE);
    }

    public static function setUser(array $output): void
    {
        $user = $output['response'][0];
        $user['permisos'] = $output['permisos'];
        $user['permission_keys'] = $user['permission_keys'] ?? [];
        $user['role'] = $user['role'] ?? null;
        $user['config'] = $output['config'];
        $user['telefono_emergencia'] = $output['telefono_emergencia'];
        $user['unidad'] = $output['unidad'];
        $user['unidades'] = $output['unidades'] ?? [];
        $_SESSION['session_user'] = $user;
    }

    public static function remember(array $user): void
    {
        $id = (int) ($user['id'] ?? 0);
        $credential = (string) ($user['hashpass'] ?? '');
        if ($id <= 0 || $credential === '') {
            return;
        }

        try {
            $db = new DbConection();
            $pdo = $db->openConect();
            $table = $db->getTable('pgs_remember_sessions');
            $now = time();
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);

            $prune = $pdo->prepare("DELETE FROM $table WHERE user_id = ? AND (expires_at <= ? OR last_used_at <= ?)");
            $prune->execute([$id, $now, $now - self::MAX_IDLE]);

            $insert = $pdo->prepare("INSERT INTO $table
                (token_hash, user_id, credential_fingerprint, expires_at, last_used_at)
                VALUES (?, ?, ?, ?, ?)");
            if ($insert->execute([$hash, $id, hash('sha256', $credential), $now + self::MAX_AGE, $now])
                && self::setCookie($token, $now + self::MAX_AGE)) {
                $_SESSION[self::SESSION_KEY] = $hash;
            }
        } catch (Throwable $error) {
            error_log('PGS: could not create the remembered session.');
        }
    }

    // Call from login.php and from pages that already run the regular session guard.
    public static function resume(bool $allowRestore = true): bool
    {
        $active = isset($_SESSION['session_user']);
        $sessionHash = $_SESSION[self::SESSION_KEY] ?? null;
        $hash = $active ? $sessionHash : ($allowRestore ? self::cookieHash() : null);

        if ($hash === null) {
            if (!$active && $allowRestore && self::hasCookie()) {
                self::clearCookie();
            }
            return true;
        }
        if ($hash === self::$validated) {
            return true;
        }

        try {
            $db = new DbConection();
            $pdo = $db->openConect();
            $tokens = $db->getTable('pgs_remember_sessions');
            $users = $db->getTable('tec_usuarios');
            $now = time();

            // The password and account status come from the current user row.
            $query = $pdo->prepare("SELECT u.*, r.credential_fingerprint AS pgs_credential_fingerprint
                FROM $tokens r JOIN $users u ON u.id = r.user_id
                WHERE r.token_hash = ? AND r.expires_at > ? AND r.last_used_at > ? AND u.habilitado = 'yes'");
            $query->execute([$hash, $now, $now - self::MAX_IDLE]);
            $user = $query->fetch(PDO::FETCH_ASSOC);
            $query->closeCursor();
            if (!$user || !hash_equals($user['pgs_credential_fingerprint'], hash('sha256', (string) $user['hashpass']))
                || ($active && (int) $_SESSION['session_user']['id'] !== (int) $user['id'])) {
                self::forget();
                unset($_SESSION['session_user']);
                return false;
            }
            unset($user['pgs_credential_fingerprint']);

            if (!$active) {
                $output = self::loadUser($pdo, $db, $user);
                if (!session_regenerate_id(true)) {
                    return false;
                }
                self::setUser($output);
                $_SESSION[self::SESSION_KEY] = $hash;
                unset($_SESSION['pgs_passkey_offer']);
            }

            $touch = $pdo->prepare("UPDATE $tokens SET last_used_at = ?
                WHERE token_hash = ? AND last_used_at < ?");
            $touch->execute([$now, $hash, $now]);
            self::$validated = $hash;
            return true;
        } catch (Throwable $error) {
            error_log('PGS: could not verify the remembered session.');
            unset($_SESSION['session_user'], $_SESSION[self::SESSION_KEY]);
            return false;
        }
    }

    public static function forget(): void
    {
        $hashes = array_unique(array_filter([self::cookieHash(), $_SESSION[self::SESSION_KEY] ?? null]));
        unset($_SESSION[self::SESSION_KEY]);
        self::$validated = null;
        if (self::hasCookie() || $hashes) {
            self::clearCookie();
        }
        if (!$hashes) {
            return;
        }

        try {
            $db = new DbConection();
            $pdo = $db->openConect();
            $table = $db->getTable('pgs_remember_sessions');
            $delete = $pdo->prepare("DELETE FROM $table WHERE token_hash = ?");
            foreach ($hashes as $hash) {
                $delete->execute([$hash]);
            }
        } catch (Throwable $error) {
            error_log('PGS: could not revoke the remembered session in the database.');
        }
    }

    private static function loadUser(PDO $pdo, DbConection $db, array $user): array
    {
        require_once __DIR__ . '/Authorization.php';
        require_once __DIR__ . '/PermissionLegacyMap.php';

        $id = (int) $user['id'];
        $unitId = (int) ($user['tbl_unidad_id'] ?? 0);
        $user['application'][] = Util::get_app_id();

        $permissions = $db->getTable('tec_usuarios_has_tec_permisos');
        $query = $pdo->prepare("SELECT tec_permiso_id FROM $permissions WHERE tec_usuarios_id = ? ORDER BY tec_permiso_id");
        $query->execute([$id]);
        $legacy = $query->fetchAll(PDO::FETCH_COLUMN);
        $auth = Authorization::loadUserAuth($pdo, $db, $id, (string) ($user['tipo'] ?? ''));
        $user['permission_keys'] = $auth['permission_keys'] ?: PermissionLegacyMap::legacyIdsToKeys($legacy);
        $user['role'] = $auth['role'];
        $permissions = !empty($auth['permission_keys']) && !empty($auth['legacy_ids']) ? $auth['legacy_ids'] : $legacy;

        $assignedUnits = $db->getTable('tec_usuarios_has_tbl_unidades');
        $query = $pdo->prepare("SELECT tbl_unidades_id FROM $assignedUnits WHERE tec_usuarios_id = ? ORDER BY tbl_unidades_id");
        $query->execute([$id]);
        $unitIds = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
        if (!$unitIds && $unitId > 0) {
            $unitIds[] = $unitId;
        }

        $settings = $db->getTable('tec_config');
        $config = $pdo->query("SELECT * FROM $settings ORDER BY id LIMIT 1")->fetchAll(PDO::FETCH_ASSOC);
        $unit = [];
        if ($unitId > 0) {
            $units = $db->getTable('tbl_unidades');
            $query = $pdo->prepare("SELECT nombre, telefono_emergencia FROM $units WHERE id = ? LIMIT 1");
            $query->execute([$unitId]);
            $unit = $query->fetch(PDO::FETCH_ASSOC) ?: [];
        }

        return [
            'response' => [$user],
            'permisos' => $permissions,
            'config' => $config,
            'telefono_emergencia' => $unit['telefono_emergencia'] ?? '',
            'unidad' => $unit['nombre'] ?? '',
            'unidades' => $unitIds,
        ];
    }

    private static function cookieHash(): ?string
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) ? hash('sha256', $token) : null;
    }

    private static function setCookie(string $value, int $expires): bool
    {
        return setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clearCookie(): void
    {
        self::setCookie('', time() - 3600);
        unset($_COOKIE[self::COOKIE]);
    }
}
