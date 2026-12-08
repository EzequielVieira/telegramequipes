<?php

/**
 * Instalação e desinstalação.
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Telegramequipes\Message;
use GlpiPlugin\Telegramequipes\Settings;

function plugin_telegramequipes_install(): bool
{
    global $DB;

    $options = sprintf(
        'ENGINE=InnoDB DEFAULT CHARSET=%s COLLATE=%s ROW_FORMAT=DYNAMIC',
        DBConnection::getDefaultCharset(),
        DBConnection::getDefaultCollation()
    );
    $sign = DBConnection::getDefaultPrimaryKeySignOption();

    // Grupos do Telegram.
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_telegramequipes_chats` (
        `id` int $sign NOT NULL AUTO_INCREMENT,
        `chat_id` varchar(64) NOT NULL,
        `name` varchar(255) NOT NULL DEFAULT '',
        PRIMARY KEY (`id`),
        UNIQUE KEY `chat_id` (`chat_id`)
    ) $options");

    // Grupo do GLPI -> grupo do Telegram.
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_telegramequipes_routes` (
        `id` int $sign NOT NULL AUTO_INCREMENT,
        `groups_id` int $sign NOT NULL DEFAULT '0',
        `plugin_telegramequipes_chats_id` int $sign NOT NULL DEFAULT '0',
        PRIMARY KEY (`id`),
        UNIQUE KEY `unicity` (`groups_id`, `plugin_telegramequipes_chats_id`),
        KEY `plugin_telegramequipes_chats_id` (`plugin_telegramequipes_chats_id`)
    ) $options");

    // Fila de envio. A chave única impede avisar o mesmo chamado duas vezes no mesmo grupo.
    $DB->doQuery("CREATE TABLE IF NOT EXISTS `glpi_plugin_telegramequipes_messages` (
        `id` int $sign NOT NULL AUTO_INCREMENT,
        `tickets_id` int $sign NOT NULL DEFAULT '0',
        `plugin_telegramequipes_chats_id` int $sign NOT NULL DEFAULT '0',
        `event` varchar(20) NOT NULL DEFAULT '',
        `status` tinyint NOT NULL DEFAULT '0',
        `attempts` int NOT NULL DEFAULT '0',
        `next_try` timestamp NULL DEFAULT NULL,
        `error` text,
        `date_creation` timestamp NULL DEFAULT NULL,
        `date_sent` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `unicity` (`tickets_id`, `plugin_telegramequipes_chats_id`),
        KEY `plugin_telegramequipes_chats_id` (`plugin_telegramequipes_chats_id`),
        KEY `waiting` (`status`, `next_try`),
        KEY `date_creation` (`date_creation`)
    ) $options");

    // Mesmo modo (GLPI ou CLI) da fila de e-mails, que é o que este servidor já executa.
    $mail = $DB->request([
        'SELECT' => 'mode',
        'FROM'   => CronTask::getTable(),
        'WHERE'  => ['itemtype' => QueuedNotification::class, 'name' => 'queuednotification'],
    ])->current();
    CronTask::register(Message::class, 'TelegramSend', MINUTE_TIMESTAMP, [
        'comment' => 'Reenvia ao Telegram os avisos que falharam',
        'mode'    => (int) ($mail['mode'] ?? CronTask::MODE_INTERNAL),
    ]);

    return true;
}

function plugin_telegramequipes_uninstall(): bool
{
    global $DB;

    // As tarefas automáticas do plugin são removidas pelo próprio GLPI.
    foreach (['messages', 'routes', 'chats'] as $name) {
        $DB->dropTable("glpi_plugin_telegramequipes_$name", true);
    }
    Settings::clear();

    return true;
}
