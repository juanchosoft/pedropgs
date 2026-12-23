<?php

declare(strict_types=1);

use Pgs\Migrations\AbstractMigration;
use Pgs\Migrations\MigrationContext;

return new class extends AbstractMigration {
    public function id(): string
    {
        return '2026_11_012_outbox_sms';
    }

    public function description(): string
    {
        return 'SMS channel in the outbox';
    }

    public function up(\PDO $pdo, MigrationContext $ctx): void
    {
        $stmt = $pdo->prepare(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
        );
        $stmt->execute([':t' => 'tec_outbox', ':c' => 'channel']);
        $type = (string) $stmt->fetchColumn();
        if ($type === '') {
            throw new \RuntimeException('tec_outbox.channel not found; run the earlier migrations first');
        }
        if (str_contains($type, "'sms'")) {
            $ctx->out('SKIP tec_outbox.channel already has sms');
            return;
        }
        $pdo->exec("ALTER TABLE tec_outbox MODIFY COLUMN channel ENUM('email','whatsapp','sms') NOT NULL");
        $ctx->out('OK tec_outbox.channel now accepts sms');
    }
};
