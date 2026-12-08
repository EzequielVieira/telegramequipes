<?php

namespace GlpiPlugin\Telegramequipes;

use CommonDBTM;
use CommonITILActor;
use Glpi\Error\ErrorHandler;
use Group_Ticket;
use Throwable;
use Ticket;
use TicketRecurrent;

/**
 * Ganchos do GLPI. Nenhum erro daqui pode impedir a gravação do chamado.
 */
final class Listener
{
    /** @var array<int, string> Chamados criados nesta execução e o tipo de aviso de cada um. */
    private static array $created = [];

    /**
     * Chamado aberto por qualquer caminho: tela, formulário, Técnico Móvel, e-mail, API ou
     * recorrência. Neste ponto o GLPI já gravou os grupos vindos de modelo, regra ou categoria.
     */
    public static function ticketCreated(Ticket $ticket): void
    {
        self::safely(static function () use ($ticket): void {
            $id    = (int) $ticket->getID();
            $event = self::isFromRecurrence() ? Message::RECURRENT : Message::OPENED;

            self::$created[$id] = $event;
            Message::queue($id, self::assignedGroups($id), $event);
        });
    }

    /**
     * Grupo acrescentado a um chamado. Logo após a abertura (ao clonar, por exemplo) ainda
     * conta como abertura; depois disso, só avisa se a opção estiver ligada.
     */
    public static function groupAssigned(Group_Ticket $link): void
    {
        self::safely(static function () use ($link): void {
            if ((int) $link->fields['type'] !== CommonITILActor::ASSIGN) {
                return;
            }
            $id    = (int) $link->fields['tickets_id'];
            $event = self::$created[$id] ?? (Settings::onLateAssign() ? Message::ASSIGNED : null);
            if ($event !== null) {
                Message::queue($id, [(int) $link->fields['groups_id']], $event);
            }
        });
    }

    public static function ticketPurged(Ticket $ticket): void
    {
        self::safely(static fn() => Message::forget((int) $ticket->getID()));
    }

    public static function groupPurged(CommonDBTM $group): void
    {
        self::safely(static fn() => Routing::removeGroup((int) $group->getID()));
    }

    /**
     * O GLPI não marca no chamado que ele veio de uma recorrência. A única pista é quem está
     * criando o chamado neste momento.
     */
    private static function isFromRecurrence(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['object'] ?? null) instanceof TicketRecurrent) {
                return true;
            }
        }
        return false;
    }

    /** @return int[] */
    private static function assignedGroups(int $tickets_id): array
    {
        global $DB;

        $rows = $DB->request([
            'SELECT' => 'groups_id',
            'FROM'   => Group_Ticket::getTable(),
            'WHERE'  => ['tickets_id' => $tickets_id, 'type' => CommonITILActor::ASSIGN],
        ]);
        return array_map(intval(...), array_column(iterator_to_array($rows, false), 'groups_id'));
    }

    private static function safely(callable $action): void
    {
        try {
            $action();
        } catch (Throwable $error) {
            ErrorHandler::logCaughtException($error);
        }
    }
}
