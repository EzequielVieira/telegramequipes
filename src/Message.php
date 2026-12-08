<?php

namespace GlpiPlugin\Telegramequipes;

use CommonDBTM;
use CronTask;
use Glpi\Error\ErrorHandler;
use Throwable;
use Ticket;

/**
 * Fila de avisos. Cada aviso é gravado junto com o chamado e enviado quando a página termina
 * de carregar; se o Telegram falhar, a tarefa automática tenta de novo.
 */
class Message extends CommonDBTM
{
    public static $rightname = 'config';

    public const OPENED    = 'opened';
    public const RECURRENT = 'recurrent';
    public const ASSIGNED  = 'assigned';

    public const WAITING = 0;
    public const SENT    = 1;
    public const FAILED  = 2;

    /** Minutos de espera depois de cada tentativa. Esgotada a lista, o aviso é dado como falho. */
    private const DELAYS = [1, 2, 5, 15, 30, 60, 120, 240];

    private const KEEP_DAYS = 30;

    /** @var int[] Avisos gravados nesta execução, a enviar no fim dela. */
    private static array $fresh = [];

    private static bool $scheduled = false;

    public static function getTypeName($nb = 0)
    {
        return 'Telegram por Equipe';
    }

    /** @param int[] $groups_ids Grupos do GLPI atribuídos ao chamado. */
    public static function queue(int $tickets_id, array $groups_ids, string $event): void
    {
        global $DB;

        foreach (Routing::chatsFor($groups_ids) as $chats_id) {
            $key = ['tickets_id' => $tickets_id, Routing::CHAT_FK => $chats_id];
            $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => $key])->current();
            if (!$row) {
                $DB->insert(self::getTable(), $key + [
                    'event'         => $event,
                    'status'        => self::WAITING,
                    'next_try'      => self::inSeconds(MINUTE_TIMESTAMP),
                    'date_creation' => self::inSeconds(0),
                ]);
                self::$fresh[] = (int) $DB->insertId();
            } elseif ((int) $row['status'] === self::WAITING && $event !== self::ASSIGNED) {
                // Na abertura, o GLPI grava os grupos antes de avisar que o chamado existe.
                $DB->update(self::getTable(), ['event' => $event], ['id' => $row['id']]);
            }
        }

        if (self::$fresh !== [] && !self::$scheduled) {
            self::$scheduled = true;
            register_shutdown_function(self::deliverFresh(...));
        }
    }

    public static function forget(int $tickets_id): void
    {
        global $DB;

        $DB->delete(self::getTable(), ['tickets_id' => $tickets_id]);
    }

    /**
     * Envia os avisos desta execução depois que a resposta já saiu, para não atrasar quem abriu
     * o chamado. Se a gravação do chamado foi desfeita, o aviso sumiu junto com ele.
     */
    private static function deliverFresh(): void
    {
        $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;
        if (((error_get_last()['type'] ?? 0) & $fatal) !== 0) {
            return; // A gravação pode ter ficado pela metade; o que for confirmado sai pela tarefa automática.
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        try {
            self::deliver(self::$fresh);
        } catch (Throwable $error) {
            ErrorHandler::logCaughtException($error);
        }
    }

    /**
     * @param int[]|null $ids     Avisos a enviar; nulo para todos os que já podem ser tentados.
     * @param int        $seconds Não começa novos envios depois desse tempo.
     * @return int Quantos foram enviados.
     */
    public static function deliver(?array $ids = null, int $seconds = 10): int
    {
        global $DB;

        $token = Settings::token();
        if ($token === '' || $ids === []) {
            return 0;
        }
        $telegram = new Telegram($token);
        $deadline = microtime(true) + $seconds;
        $sent     = 0;
        $busy     = [];

        $rows = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['status' => self::WAITING]
                + ($ids === null ? ['next_try' => ['<=', self::inSeconds(0)]] : ['id' => $ids]),
            'ORDER' => 'id',
            'LIMIT' => 200,
        ]);
        foreach ($rows as $row) {
            if (microtime(true) > $deadline) {
                break;
            }
            $chat = Routing::chat((int) $row[Routing::CHAT_FK]);
            if ($chat === null || isset($busy[$chat['id']]) || !self::claim($row)) {
                continue;
            }
            $ticket = new Ticket();
            if (!$ticket->getFromDB($row['tickets_id']) || $ticket->fields['is_deleted']) {
                $DB->delete(self::getTable(), ['id' => $row['id']]);
                continue;
            }
            try {
                $telegram->send($chat['chat_id'], TicketText::body($ticket, $row['event']), TicketText::links($ticket));
                $DB->update(
                    self::getTable(),
                    ['status' => self::SENT, 'date_sent' => self::inSeconds(0), 'error' => null],
                    ['id' => $row['id']]
                );
                $sent++;
            } catch (TelegramError $error) {
                self::postpone($row, $chat['chat_id'], $error);
                if ($error->isOffline()) {
                    break;
                }
                if ($error->retry_after > 0) {
                    $busy[$chat['id']] = true;
                }
            }
        }
        return $sent;
    }

    /** Coloca um aviso falho de volta na fila e tenta enviá-lo agora. */
    public static function retry(int $id): bool
    {
        global $DB;

        $DB->update(
            self::getTable(),
            ['status' => self::WAITING, 'attempts' => 0, 'next_try' => self::inSeconds(0)],
            ['id' => $id, 'status' => [self::WAITING, self::FAILED]]
        );
        return self::deliver([$id]) === 1;
    }

    /** @return array<int, array<string, mixed>> */
    public static function latest(int $limit = 20): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'SELECT'     => [self::getTable() . '.*', Routing::CHATS . '.name AS chat_name'],
            'FROM'       => self::getTable(),
            'INNER JOIN' => [
                Routing::CHATS => ['ON' => [self::getTable() => Routing::CHAT_FK, Routing::CHATS => 'id']],
            ],
            'ORDER'      => self::getTable() . '.id DESC',
            'LIMIT'      => $limit,
        ])));
    }

    /** @return array{description: string} */
    public static function cronInfo(string $name): array
    {
        return ['description' => 'Reenvia ao Telegram os avisos que falharam'];
    }

    /** Tarefa automática `TelegramSend`. */
    public static function cronTelegramSend(CronTask $task): int
    {
        global $DB;

        $DB->delete(self::getTable(), [
            'status'        => [self::SENT, self::FAILED],
            'date_creation' => ['<', self::inSeconds(-self::KEEP_DAYS * DAY_TIMESTAMP)],
        ]);

        $sent = self::deliver(null, 45);
        $task->addVolume($sent);
        return $sent > 0 ? 1 : 0;
    }

    /**
     * Reserva o aviso para esta execução. Duas execuções ao mesmo tempo não enviam o mesmo, e,
     * se esta morrer no meio, ele volta a ser tentado no horário de `next_try`.
     *
     * @param array<string, mixed> $row
     */
    private static function claim(array $row): bool
    {
        global $DB;

        $attempts = (int) $row['attempts'];
        $minutes  = self::DELAYS[$attempts] ?? end(self::DELAYS);
        $DB->update(
            self::getTable(),
            ['attempts' => $attempts + 1, 'next_try' => self::inSeconds($minutes * MINUTE_TIMESTAMP)],
            ['id' => $row['id'], 'status' => self::WAITING, 'attempts' => $attempts]
        );
        return $DB->affectedRows() === 1;
    }

    /** @param array<string, mixed> $row O aviso como estava antes desta tentativa. */
    private static function postpone(array $row, string $chat_id, TelegramError $error): void
    {
        global $DB;

        $changes = ['error' => $error->getMessage()];
        if ($error->migrated_to !== '') {
            Routing::migrateChat($chat_id, $error->migrated_to);
            $changes += ['attempts' => $row['attempts'], 'next_try' => self::inSeconds(0)];
        } elseif ($error->retry_after > 0) {
            // Limite de mensagens por minuto: não conta como tentativa.
            $changes += ['attempts' => $row['attempts'], 'next_try' => self::inSeconds($error->retry_after)];
        } elseif ((int) $row['attempts'] + 1 >= count(self::DELAYS)) {
            $changes += ['status' => self::FAILED];
        }
        $DB->update(self::getTable(), $changes, ['id' => $row['id']]);
    }

    private static function inSeconds(int $seconds): string
    {
        return date('Y-m-d H:i:s', time() + $seconds);
    }
}
