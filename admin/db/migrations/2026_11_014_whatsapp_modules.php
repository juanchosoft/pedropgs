<?php

declare(strict_types=1);

use Pgs\Migrations\AbstractMigration;
use Pgs\Migrations\MigrationContext;
use Pgs\Migrations\SchemaHelper;

return new class extends AbstractMigration {
    public function id(): string
    {
        return '2026_11_014_whatsapp_modules';
    }

    public function description(): string
    {
        return 'Leave requests, tools and materials, announcements and customer notices (WhatsApp flows)';
    }

    public function up(\PDO $pdo, MigrationContext $ctx): void
    {
        SchemaHelper::createTable($pdo, 'tec_leave_requests', <<<'SQL'
(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(24) NOT NULL,
  employee_id INT NOT NULL,
  leave_type VARCHAR(40) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  days SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  reason VARCHAR(500) NOT NULL,
  status ENUM('pending','approved','declined','cancelled') NOT NULL DEFAULT 'pending',
  decided_by VARCHAR(120) NULL,
  decided_via VARCHAR(20) NULL,
  decided_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_code (code),
  KEY idx_employee (employee_id, status),
  KEY idx_status (status, created_at)
)
SQL, $ctx);

        SchemaHelper::createTable($pdo, 'tec_material_requests', <<<'SQL'
(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(24) NOT NULL,
  employee_id INT NOT NULL,
  unidad_id INT NULL,
  property_text VARCHAR(190) NULL,
  work_location VARCHAR(190) NOT NULL,
  work_date DATE NOT NULL,
  work_description VARCHAR(600) NOT NULL,
  items TEXT NOT NULL,
  status ENUM('pending','approved','declined','ready','received','missing') NOT NULL DEFAULT 'pending',
  decline_reason VARCHAR(500) NULL,
  review_requested TINYINT(1) NOT NULL DEFAULT 0,
  decided_by VARCHAR(120) NULL,
  decided_at DATETIME NULL,
  ready_location VARCHAR(190) NULL,
  ready_at_text VARCHAR(120) NULL,
  person_in_charge VARCHAR(120) NULL,
  ready_at DATETIME NULL,
  closed_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_code (code),
  KEY idx_employee (employee_id, status),
  KEY idx_work (work_date, status)
)
SQL, $ctx);

        SchemaHelper::createTable($pdo, 'tec_announcements', <<<'SQL'
(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(24) NOT NULL,
  kind ENUM('employee','customer') NOT NULL,
  unidad_id INT NULL,
  subject VARCHAR(190) NOT NULL,
  details TEXT NOT NULL,
  effective_date DATE NOT NULL,
  issued_by VARCHAR(120) NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_code (code),
  KEY idx_kind (kind, created_at)
)
SQL, $ctx);

        SchemaHelper::createTable($pdo, 'tec_announcement_recipients', <<<'SQL'
(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  announcement_id BIGINT UNSIGNED NOT NULL,
  employee_id INT NULL,
  name VARCHAR(120) NOT NULL,
  phone_e164 VARCHAR(20) NOT NULL,
  status ENUM('queued','acknowledged','needs_info') NOT NULL DEFAULT 'queued',
  replied_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_recipient (announcement_id, phone_e164),
  KEY idx_announcement (announcement_id, status)
)
SQL, $ctx);
    }
};
