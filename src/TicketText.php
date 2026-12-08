<?php

namespace GlpiPlugin\Telegramequipes;

use CommonITILActor;
use Dropdown;
use Glpi\RichText\RichText;
use Group_Ticket;
use Plugin;
use Ticket;
use Ticket_User;

/**
 * Texto e botões do aviso de um chamado.
 */
final class TicketText
{
    private const CONTENT_LENGTH = 700;

    private const TITLES = [
        Message::OPENED    => '🆕 Novo chamado',
        Message::RECURRENT => '🔁 Novo chamado recorrente',
        Message::ASSIGNED  => '📌 Chamado atribuído à equipe',
    ];

    // Textos próprios, e não os do GLPI, que mudariam conforme o idioma de quem abriu o chamado.
    private const PRIORITIES = [
        1 => 'Muito baixa',
        2 => 'Baixa',
        3 => 'Média',
        4 => 'Alta',
        5 => 'Muito alta',
        6 => 'Crítica',
    ];

    public static function body(Ticket $ticket, string $event): string
    {
        $fields = $ticket->fields;
        $id     = (int) $ticket->getID();

        $details = array_filter([
            '👥 Equipe'      => implode(', ', self::groups($id)),
            '👤 Requerente'  => implode(', ', self::requesters($id)),
            '🏢 Entidade'    => self::dropdown('glpi_entities', (int) $fields['entities_id']),
            '📍 Localização' => self::dropdown('glpi_locations', (int) $fields['locations_id']),
            '🏷 Categoria'   => self::dropdown('glpi_itilcategories', (int) $fields['itilcategories_id']),
            '⚡ Prioridade'   => self::PRIORITIES[(int) $fields['priority']] ?? '',
            '🕐 Data'        => $fields['date'] ? date('d/m/Y H:i', strtotime($fields['date'])) : '',
        ], static fn(string $value): bool => $value !== '');

        $text = '<b>' . (self::TITLES[$event] ?? self::TITLES[Message::OPENED]) . " #$id</b>\n"
            . '<b>' . Telegram::escape((string) $fields['name']) . "</b>\n";
        foreach ($details as $label => $value) {
            $text .= "\n$label: " . Telegram::escape($value);
        }

        $content = Settings::withContent() ? self::content((string) $fields['content']) : '';
        return $content === '' ? $text : "$text\n\n" . Telegram::escape($content);
    }

    /**
     * Os endereços passam pelo `redirect` da página inicial, como nos e-mails do GLPI: com
     * sessão, vai direto ao chamado; sem sessão, pede o login e depois abre o chamado. O
     * endereço direto mostraria antes um aviso de "sessão expirada".
     *
     * @return array<string, string> Rótulo => endereço.
     */
    public static function links(Ticket $ticket): array
    {
        global $CFG_GLPI;

        $base  = rtrim((string) $CFG_GLPI['url_base'], '/') . '/?redirect=';
        $id    = (int) $ticket->getID();
        $links = [];
        if (Plugin::isPluginActive('tecnicomovel')) {
            $links['📱 Atender no Técnico Móvel'] = "$base/plugins/tecnicomovel/chamado/$id";
        }
        $links['🖥 Abrir no GLPI'] = "{$base}ticket_$id";
        return $links;
    }

    private static function content(string $html): string
    {
        $text = RichText::getTextFromHtml($html, keep_presentation: true, compact: true, preserve_case: true);
        $text = trim((string) preg_replace('/\s*\n\s*\n\s*/u', "\n\n", $text));
        return mb_strlen($text) > self::CONTENT_LENGTH
            ? rtrim(mb_substr($text, 0, self::CONTENT_LENGTH)) . '…'
            : $text;
    }

    /** @return string[] */
    private static function groups(int $tickets_id): array
    {
        global $DB;

        $rows = $DB->request([
            'SELECT'     => 'glpi_groups.completename',
            'FROM'       => Group_Ticket::getTable(),
            'INNER JOIN' => [
                'glpi_groups' => ['ON' => [Group_Ticket::getTable() => 'groups_id', 'glpi_groups' => 'id']],
            ],
            'WHERE'      => ['tickets_id' => $tickets_id, 'type' => CommonITILActor::ASSIGN],
            'ORDER'      => 'glpi_groups.completename',
        ]);
        return array_column(iterator_to_array($rows, false), 'completename');
    }

    /** @return string[] */
    private static function requesters(int $tickets_id): array
    {
        global $DB;

        $names = [];
        $rows  = $DB->request([
            'SELECT' => ['users_id', 'alternative_email'],
            'FROM'   => Ticket_User::getTable(),
            'WHERE'  => ['tickets_id' => $tickets_id, 'type' => CommonITILActor::REQUESTER],
        ]);
        foreach ($rows as $row) {
            // Requerente sem cadastro no GLPI: só há o e-mail.
            $names[] = $row['users_id'] > 0 ? (string) getUserName($row['users_id']) : (string) $row['alternative_email'];
        }
        return array_filter($names, static fn(string $name): bool => $name !== '');
    }

    private static function dropdown(string $table, int $id): string
    {
        return $id > 0 ? (string) Dropdown::getDropdownName($table, $id, default: '') : '';
    }
}
