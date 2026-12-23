<?php

declare(strict_types=1);

namespace Pgs\Integrations\WhatsApp;

use Pgs\Core\Clock;
use Pgs\Core\Db;
use Pgs\Core\Phone;
use Pgs\Notifications\AlertComposer;
use Pgs\Notifications\WhatsAppNotifier;
use Pgs\Requests\RequestService;
use Pgs\Voice\ResponderSelector;

/**
 * What happens when someone taps a quick reply button of a template.
 *
 * assignment.* act on service requests; leave.*, material.*, announcement.*, notice.* and report.ack are handled
 * by Pgs\Modules\ActionHandlers. Any unknown action is stored in tec_wa_actions as "pending".
 */
final class ButtonActions
{
    private \PDO $pdo;
    /** @var array<string,callable(array<string,mixed>):?string> */
    private array $handlers = [];

    public function __construct(?\PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::pdo();
        $this->handlers['assignment.accept'] = fn (array $a): ?string => $this->assignment($a, true);
        $this->handlers['assignment.decline'] = fn (array $a): ?string => $this->assignment($a, false);
        \Pgs\Modules\ActionHandlers::register($this, $this->pdo);
    }

    /**
     * @param callable(array{id:int,action:string,ref:string,from:string}):?string $handler returns a result note, or throws to reject
     */
    public function register(string $action, callable $handler): void
    {
        $this->handlers[$action] = $handler;
    }

    public function handle(string $action, string $ref, string $from, string $wamid, string $contextWamid): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO tec_wa_actions (action, ref, from_e164, wamid, context_wamid, status, created_at)
             VALUES (:a, :r, :f, :w, :c, "pending", :now)'
        );
        $stmt->execute([':a' => mb_substr($action, 0, 40), ':r' => mb_substr($ref, 0, 200), ':f' => $from, ':w' => $wamid, ':c' => $contextWamid !== '' ? $contextWamid : null, ':now' => Clock::nowUtcSql()]);
        if ($stmt->rowCount() !== 1 || !isset($this->handlers[$action])) {
            return;
        }
        $row = ['id' => (int) $this->pdo->lastInsertId(), 'action' => $action, 'ref' => $ref, 'from' => $from];
        try {
            $note = ($this->handlers[$action])($row);
            $this->close($row['id'], 'handled', $note);
        } catch (\Throwable $e) {
            $this->close($row['id'], 'rejected', $e->getMessage());
        }
    }

    private function close(int $id, string $status, ?string $note): void
    {
        $this->pdo->prepare('UPDATE tec_wa_actions SET status = :s, result = :r, handled_at = :t WHERE id = :id')
            ->execute([':s' => $status, ':r' => $note !== null ? mb_substr($note, 0, 255) : null, ':t' => Clock::nowUtcSql(), ':id' => $id]);
    }

    /** @param array{id:int,action:string,ref:string,from:string} $action */
    private function assignment(array $action, bool $accepted): ?string
    {
        if (!preg_match('/^req:(\d+)$/', $action['ref'], $m)) {
            throw new \InvalidArgumentException('Unexpected reference');
        }
        $requestId = (int) $m[1];
        $responder = $this->responderByPhone($action['from']);
        if ($responder === null) {
            throw new \RuntimeException('Sender is not a registered responder');
        }
        $label = 'whatsapp ' . $responder['name'];
        $service = new RequestService($this->pdo);
        $request = $service->get($requestId);
        if ($accepted) {
            $service->acknowledge($requestId, $label);
        } else {
            $service->addNote($requestId, null, $responder['name'] . ' is unable to attend (WhatsApp)');
        }
        $this->tellOwners($request, $responder, $accepted);

        return $accepted ? 'acknowledged' : 'declined';
    }

    /**
     * @param array<string,mixed> $request
     * @param array<string,mixed> $responder
     */
    private function tellOwners(array $request, array $responder, bool $accepted): void
    {
        $params = AlertComposer::whatsappParams($request, (string) $responder['name']);
        // [name, code, community, location, description] -> [technician, work order, community, location, description, date]
        $when = Clock::toLocal(Clock::nowUtcSql())->format('F j, Y - g:i A');
        $notifier = new WhatsAppNotifier();
        foreach ((new ResponderSelector($this->pdo))->owners() as $owner) {
            $phone = (string) ($owner['phone_e164'] ?? '');
            if ($phone === '' || $phone === (string) $responder['phone_e164']) {
                continue;
            }
            $key = 'resp:' . $request['id'] . ':' . ($accepted ? 'acc' : 'dec') . ':' . $responder['id'] . ':' . $owner['id'];
            if ($accepted) {
                $notifier->assignmentAccepted($phone, $params[0], $params[1], $params[2], $params[3], $params[4], $when, (int) $request['id'], $key);
            } else {
                $notifier->assignmentDeclined($phone, $params[0], $params[1], $params[2], $params[3], $params[4], $when, (int) $request['id'], $key);
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function responderByPhone(string $e164): ?array
    {
        $stmt = $this->pdo->query('SELECT * FROM tec_responders WHERE is_active = 1 AND deleted_at IS NULL AND phone_e164 IS NOT NULL');
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ((Phone::toE164((string) $row['phone_e164']) ?? (string) $row['phone_e164']) === $e164) {
                return $row;
            }
        }

        return null;
    }
}
