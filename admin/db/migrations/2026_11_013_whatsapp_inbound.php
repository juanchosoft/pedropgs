<?php

declare(strict_types=1);

use Pgs\Migrations\AbstractMigration;
use Pgs\Migrations\MigrationContext;
use Pgs\Migrations\SchemaHelper;

return new class extends AbstractMigration {
    public function id(): string
    {
        return '2026_11_013_whatsapp_inbound';
    }

    public function description(): string
    {
        return 'WhatsApp webhook: event log, button replies and delivery times';
    }

    public function up(\PDO $pdo, MigrationContext $ctx): void
    {
        SchemaHelper::createTable($pdo, 'tec_wa_events', <<<'SQL'
(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  dedupe_hash CHAR(64) NOT NULL,
  kind ENUM('status','message') NOT NULL,
  phone_number_id VARCHAR(30) NOT NULL,
  wamid VARCHAR(120) NULL,
  status VARCHAR(20) NULL,
  payload TEXT NOT NULL,
  received_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_event (dedupe_hash),
  KEY idx_wamid (wamid)
)
SQL, $ctx);

        SchemaHelper::createTable($pdo, 'tec_wa_actions', <<<'SQL'
(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  action VARCHAR(40) NOT NULL,
  ref VARCHAR(200) NOT NULL DEFAULT '',
  from_e164 VARCHAR(20) NOT NULL,
  wamid VARCHAR(120) NOT NULL,
  context_wamid VARCHAR(120) NULL,
  status ENUM('pending','handled','rejected') NOT NULL DEFAULT 'pending',
  result VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  handled_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wamid (wamid),
  KEY idx_pending (status, action)
)
SQL, $ctx);

        SchemaHelper::addColumn($pdo, 'tec_outbox', 'delivered_at', 'DATETIME NULL AFTER sent_at', $ctx);
        SchemaHelper::addColumn($pdo, 'tec_outbox', 'read_at', 'DATETIME NULL AFTER delivered_at', $ctx);
        SchemaHelper::addIndex($pdo, 'tec_outbox', 'idx_provider', 'INDEX idx_provider (provider_message_id)', $ctx);
    }
};
