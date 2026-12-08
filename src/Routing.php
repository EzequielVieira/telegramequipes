<?php

namespace GlpiPlugin\Telegramequipes;

/**
 * Grupos do Telegram cadastrados e o vínculo de cada grupo do GLPI com eles.
 */
final class Routing
{
    public const CHATS  = 'glpi_plugin_telegramequipes_chats';
    public const ROUTES = 'glpi_plugin_telegramequipes_routes';
    public const CHAT_FK = 'plugin_telegramequipes_chats_id';

    /** @return array<int, array{id: int, chat_id: string, name: string}> */
    public static function chats(): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request(['FROM' => self::CHATS, 'ORDER' => 'name'])));
    }

    /** @return array{id: int, chat_id: string, name: string}|null */
    public static function chat(int $id): ?array
    {
        return self::findChat(['id' => $id]);
    }

    /** Cadastra o grupo do Telegram ou atualiza o nome dele. Devolve se é novo. */
    public static function saveChat(string $chat_id, string $name): bool
    {
        global $DB;

        $name = mb_substr($name, 0, 255);
        $chat = self::findChat(['chat_id' => $chat_id]);
        if ($chat !== null) {
            $DB->update(self::CHATS, ['name' => $name], ['id' => $chat['id']]);
            return false;
        }
        $DB->insert(self::CHATS, ['chat_id' => $chat_id, 'name' => $name]);
        return true;
    }

    public static function removeChat(int $id): void
    {
        global $DB;

        $DB->delete(self::ROUTES, [self::CHAT_FK => $id]);
        $DB->delete(Message::getTable(), [self::CHAT_FK => $id]);
        $DB->delete(self::CHATS, ['id' => $id]);
    }

    /**
     * O Telegram troca o ID do grupo quando ele vira "supergrupo" (por exemplo, ao ligar o
     * histórico visível). Mantém os vínculos e a fila apontando para o grupo certo.
     */
    public static function migrateChat(string $old, string $new): void
    {
        global $DB;

        $chat = self::findChat(['chat_id' => $old]);
        if ($chat === null) {
            return;
        }
        $duplicate = self::findChat(['chat_id' => $new]);
        if ($duplicate !== null) {
            foreach ($DB->request(['FROM' => self::ROUTES, 'WHERE' => [self::CHAT_FK => $duplicate['id']]]) as $route) {
                self::addRoute((int) $route['groups_id'], (int) $chat['id']);
            }
            self::removeChat((int) $duplicate['id']);
        }
        $DB->update(self::CHATS, ['chat_id' => $new], ['id' => $chat['id']]);
    }

    /** @return array<int, array{id: int, group_name: string, chat_name: string}> */
    public static function routes(): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'SELECT'     => [
                self::ROUTES . '.id',
                'glpi_groups.completename AS group_name',
                self::CHATS . '.name AS chat_name',
            ],
            'FROM'       => self::ROUTES,
            'INNER JOIN' => [
                'glpi_groups' => ['ON' => [self::ROUTES => 'groups_id', 'glpi_groups' => 'id']],
                self::CHATS   => ['ON' => [self::ROUTES => self::CHAT_FK, self::CHATS => 'id']],
            ],
            'ORDER'      => ['glpi_groups.completename', self::CHATS . '.name'],
        ])));
    }

    public static function addRoute(int $groups_id, int $chats_id): void
    {
        global $DB;

        $route = ['groups_id' => $groups_id, self::CHAT_FK => $chats_id];
        if (countElementsInTable(self::ROUTES, $route) === 0) {
            $DB->insert(self::ROUTES, $route);
        }
    }

    public static function removeRoute(int $id): void
    {
        global $DB;

        $DB->delete(self::ROUTES, ['id' => $id]);
    }

    public static function removeGroup(int $groups_id): void
    {
        global $DB;

        $DB->delete(self::ROUTES, ['groups_id' => $groups_id]);
    }

    /**
     * Grupos do Telegram que atendem a estes grupos do GLPI, sem repetição.
     *
     * @param int[] $groups_ids
     * @return int[]
     */
    public static function chatsFor(array $groups_ids): array
    {
        global $DB;

        if ($groups_ids === []) {
            return [];
        }
        $rows = $DB->request([
            'SELECT'   => self::CHAT_FK,
            'DISTINCT' => true,
            'FROM'     => self::ROUTES,
            'WHERE'    => ['groups_id' => $groups_ids],
        ]);
        return array_map(intval(...), array_column(iterator_to_array($rows, false), self::CHAT_FK));
    }

    /** @param array<string, int|string> $where */
    private static function findChat(array $where): ?array
    {
        global $DB;

        return $DB->request(['FROM' => self::CHATS, 'WHERE' => $where])->current() ?: null;
    }
}
