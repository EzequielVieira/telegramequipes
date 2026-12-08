<?php

/**
 * Telegram por Equipe - plugin para GLPI 11
 *
 * Avisa no Telegram a abertura de chamados, escolhendo o grupo do Telegram pelo grupo
 * do GLPI atribuído ao chamado.
 *
 * @license GPL-3.0-or-later
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Telegramequipes\Listener;

define('PLUGIN_TELEGRAMEQUIPES_VERSION', '1.0.0');

function plugin_version_telegramequipes(): array
{
    return [
        'name'         => 'Telegram por Equipe',
        'version'      => PLUGIN_TELEGRAMEQUIPES_VERSION,
        'author'       => 'Telegram por Equipe contributors',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => ['min' => '11.0.0', 'max' => '11.0.99'],
            'php'  => ['min' => '8.2'],
        ],
    ];
}

function plugin_init_telegramequipes(): void
{
    global $PLUGIN_HOOKS;

    // Fora do "if": a troca da chave de criptografia do GLPI precisa achar o token mesmo
    // com o plugin desativado.
    $PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]['telegramequipes'] = ['token'];

    if (!Plugin::isPluginActive('telegramequipes')) {
        return;
    }

    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['telegramequipes'] = 'config';

    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['telegramequipes'] = [
        Ticket::class       => [Listener::class, 'ticketCreated'],
        Group_Ticket::class => [Listener::class, 'groupAssigned'],
    ];
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['telegramequipes'] = [
        Ticket::class => [Listener::class, 'ticketPurged'],
        Group::class  => [Listener::class, 'groupPurged'],
    ];
}
