<?php

namespace GlpiPlugin\Telegramequipes;

use Config;
use GLPIKey;

/**
 * Configuração do plugin. O token do bot fica criptografado pelo GLPI (gancho `secured_configs`).
 */
final class Settings
{
    private const CONTEXT = 'plugin:telegramequipes';

    public static function token(): string
    {
        return (string) (new GLPIKey())->decrypt(self::get('token'));
    }

    public static function botName(): string
    {
        return (string) self::get('bot_name');
    }

    public static function saveBot(string $token, string $name): void
    {
        Config::setConfigurationValues(self::CONTEXT, ['token' => $token, 'bot_name' => $name]);
    }

    /** Incluir a descrição do chamado na mensagem. */
    public static function withContent(): bool
    {
        return (bool) (self::get('with_content') ?? true);
    }

    /** Avisar também quando o grupo é atribuído depois da abertura. */
    public static function onLateAssign(): bool
    {
        return (bool) (self::get('on_late_assign') ?? false);
    }

    public static function saveOptions(bool $with_content, bool $on_late_assign): void
    {
        Config::setConfigurationValues(self::CONTEXT, [
            'with_content'   => (int) $with_content,
            'on_late_assign' => (int) $on_late_assign,
        ]);
    }

    public static function clear(): void
    {
        Config::deleteConfigurationValues(self::CONTEXT, ['token', 'bot_name', 'with_content', 'on_late_assign']);
    }

    private static function get(string $name): ?string
    {
        return Config::getConfigurationValue(self::CONTEXT, $name);
    }
}
