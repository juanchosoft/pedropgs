<?php

declare(strict_types=1);

namespace Pgs\Modules;

use Pgs\Core\Db;
use Pgs\Core\Phone;
use Pgs\Voice\ResponderSelector;

/**
 * Who is who: employees, supervisors (the responders marked as owner) and property contacts.
 */
final class People
{
    private \PDO $pdo;

    public function __construct(?\PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
    }

    /** @return array{id:int,cc:int,name:string,phone:?string,email:?string,unidad_id:?int}|null */
    public function employee(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, cc, nombre, celular, email, tbl_unidad_id FROM tec_employee WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return $this->shape($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    public function employeeByCc(int $cc): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, cc, nombre, celular, email, tbl_unidad_id FROM tec_employee WHERE cc = :c LIMIT 1');
        $stmt->execute([':c' => $cc]);

        return $this->shape($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    /** Employee linked to a system user (tec_usuarios.employee_id holds tec_employee.cc). */
    public function employeeOfUser(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT e.id, e.cc, e.nombre, e.celular, e.email, e.tbl_unidad_id
             FROM tec_usuarios u JOIN tec_employee e ON e.cc = u.employee_id WHERE u.id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);

        return $this->shape($stmt->fetch(\PDO::FETCH_ASSOC) ?: null);
    }

    public function employeeByPhone(string $e164): ?array
    {
        foreach ($this->activeEmployees() as $e) {
            if ($e['phone'] === $e164) {
                return $e;
            }
        }

        return null;
    }

    /** @return list<array{id:int,cc:int,name:string,phone:?string,email:?string,unidad_id:?int}> */
    public function activeEmployees(?int $unidadId = null): array
    {
        $sql = "SELECT id, cc, nombre, celular, email, tbl_unidad_id FROM tec_employee WHERE LOWER(enable) IN ('yes','si','1','true')";
        $args = [];
        if ($unidadId !== null) {
            $sql .= ' AND tbl_unidad_id = :u';
            $args[':u'] = $unidadId;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY nombre');
        $stmt->execute($args);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[] = $this->shape($row);
        }

        return $out;
    }

    /** Supervisors: active responders marked as owner. @return list<array<string,mixed>> */
    public function owners(): array
    {
        return (new ResponderSelector($this->pdo))->owners();
    }

    public function ownerByPhone(string $e164): ?array
    {
        foreach ($this->owners() as $owner) {
            if ((Phone::toE164((string) ($owner['phone_e164'] ?? '')) ?? (string) ($owner['phone_e164'] ?? '')) === $e164) {
                return $owner;
            }
        }

        return null;
    }

    /** Contacts of a property: phones in the directory, plus the property's own numbers. @return list<array{name:string,phone:string}> */
    public function propertyContacts(int $unidadId): array
    {
        $unit = $this->pdo->prepare('SELECT nombre, administrador, celular, telefono_emergencia FROM tbl_unidades WHERE id = :id');
        $unit->execute([':id' => $unidadId]);
        $u = $unit->fetch(\PDO::FETCH_ASSOC) ?: [];
        $fallback = trim((string) ($u['administrador'] ?? '')) !== '' ? trim((string) $u['administrador']) : 'Resident';

        $out = [];
        $stmt = $this->pdo->prepare("SELECT phone_e164, label FROM tec_phone_directory WHERE kind = 'property' AND unidad_id = :u AND is_active = 1");
        $stmt->execute([':u' => $unidadId]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $phone = Phone::toE164((string) $row['phone_e164']);
            if ($phone !== null) {
                $out[$phone] = ['name' => trim((string) $row['label']) !== '' ? trim((string) $row['label']) : $fallback, 'phone' => $phone];
            }
        }
        foreach (['celular', 'telefono_emergencia'] as $col) {
            $phone = Phone::toE164((string) ($u[$col] ?? ''));
            if ($phone !== null && !isset($out[$phone])) {
                $out[$phone] = ['name' => $fallback, 'phone' => $phone];
            }
        }

        return array_values($out);
    }

    public function unitName(?int $unidadId, ?string $fallback = null): string
    {
        if ($unidadId !== null && $unidadId > 0) {
            $stmt = $this->pdo->prepare('SELECT nombre FROM tbl_unidades WHERE id = :id');
            $stmt->execute([':id' => $unidadId]);
            $name = (string) $stmt->fetchColumn();
            if ($name !== '') {
                return $name;
            }
        }

        return trim((string) $fallback) !== '' ? trim((string) $fallback) : 'Property not identified';
    }

    /** @param array<string,mixed>|null $row */
    private function shape(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $phone = null;
        $dir = $this->pdo->prepare("SELECT phone_e164 FROM tec_phone_directory WHERE kind = 'staff' AND employee_id = :e AND is_active = 1 ORDER BY id LIMIT 1");
        $dir->execute([':e' => (int) $row['id']]);
        $fromDirectory = $dir->fetchColumn();
        if (is_string($fromDirectory) && $fromDirectory !== '') {
            $phone = Phone::toE164($fromDirectory) ?? $fromDirectory;
        } else {
            $phone = Phone::toE164((string) ($row['celular'] ?? ''));
        }

        return [
            'id' => (int) $row['id'],
            'cc' => (int) ($row['cc'] ?? 0),
            'name' => trim((string) $row['nombre']),
            'phone' => $phone,
            'email' => trim((string) ($row['email'] ?? '')) !== '' ? trim((string) $row['email']) : null,
            'unidad_id' => isset($row['tbl_unidad_id']) && (int) $row['tbl_unidad_id'] > 0 ? (int) $row['tbl_unidad_id'] : null,
        ];
    }
}
