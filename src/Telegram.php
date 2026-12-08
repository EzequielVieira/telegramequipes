<?php

namespace GlpiPlugin\Telegramequipes;

use GuzzleHttp\Exception\GuzzleException;
use Toolbox;

/**
 * Cliente da API de bots do Telegram. Usa o proxy configurado no GLPI, se houver.
 */
final class Telegram
{
    public function __construct(private readonly string $token)
    {
    }

    /** Nome de usuário do bot. Serve para conferir o token. */
    public function botName(): string
    {
        return (string) ($this->call('getMe')['username'] ?? '');
    }

    public function chatName(string $chat_id): string
    {
        return self::nameOf($this->call('getChat', ['chat_id' => $chat_id]));
    }

    /**
     * Grupos em que o bot foi adicionado ou citado nas últimas 24 horas, que é o tempo que o
     * Telegram guarda os eventos.
     *
     * @return array{groups: array<string, string>, migrated: array<string, string>}
     */
    public function recentGroups(): array
    {
        $groups   = [];
        $migrated = [];
        // Deslocamento negativo: os 100 eventos mais recentes, e não os 100 mais antigos.
        foreach ($this->call('getUpdates', ['offset' => -100, 'limit' => 100]) as $update) {
            foreach ($update as $event) {
                $chat = is_array($event) ? ($event['chat'] ?? []) : [];
                if (!in_array($chat['type'] ?? '', ['group', 'supergroup', 'channel'], true)) {
                    continue;
                }
                $id = (string) $chat['id'];
                if (isset($event['migrate_to_chat_id'])) {
                    $migrated[$id] = (string) $event['migrate_to_chat_id'];
                }
                if (in_array($event['new_chat_member']['status'] ?? '', ['left', 'kicked'], true)) {
                    unset($groups[$id]);
                } else {
                    $groups[$id] = self::nameOf($chat);
                }
            }
        }
        return ['groups' => array_diff_key($groups, $migrated), 'migrated' => $migrated];
    }

    /**
     * @param string                $html  Texto no HTML reduzido que o Telegram aceita.
     * @param array<string, string> $links Rótulo => endereço, um botão para cada.
     */
    public function send(string $chat_id, string $html, array $links = []): void
    {
        $message = [
            'chat_id'              => $chat_id,
            'text'                 => $html,
            'parse_mode'           => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];
        $buttons = [];
        foreach ($links as $label => $url) {
            $buttons[] = [['text' => $label, 'url' => $url]];
        }

        try {
            $this->call('sendMessage', $message + ($buttons === [] ? [] : ['reply_markup' => ['inline_keyboard' => $buttons]]));
        } catch (TelegramError $error) {
            // O Telegram recusa botões para endereços internos, como http://glpi/ ou
            // http://localhost/. Nesse caso os endereços vão escritos no texto.
            if ($buttons === [] || $error->status !== 400 || preg_match('/url/i', $error->getMessage()) !== 1) {
                throw $error;
            }
            foreach ($links as $label => $url) {
                $message['text'] .= "\n\n" . self::escape($label) . ":\n" . self::escape($url);
            }
            $this->call('sendMessage', $message);
        }
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string, mixed> $chat */
    private static function nameOf(array $chat): string
    {
        return (string) ($chat['title'] ?? $chat['username'] ?? $chat['first_name'] ?? $chat['id'] ?? '');
    }

    /**
     * @param array<string, mixed> $params
     * @return mixed O campo `result` da resposta.
     */
    private function call(string $method, array $params = []): mixed
    {
        // Permite usar um servidor próprio da API do Telegram, definido em config/local_define.php.
        $server = defined('PLUGIN_TELEGRAMEQUIPES_API') ? PLUGIN_TELEGRAMEQUIPES_API : 'https://api.telegram.org';

        try {
            $response = Toolbox::getGuzzleClient(['connect_timeout' => 4, 'timeout' => 8, 'http_errors' => false])
                ->request('POST', "$server/bot{$this->token}/$method", ['json' => (object) $params]);
            $status = $response->getStatusCode();
            $body   = json_decode((string) $response->getBody(), true);
        } catch (GuzzleException $exception) {
            // A mensagem original traz o endereço completo, com o token dentro.
            throw new TelegramError(
                'Sem resposta do Telegram: ' . str_replace($this->token, '***', $exception->getMessage())
            );
        }

        if (!is_array($body) || !isset($body['ok'])) {
            // Quem respondeu não foi o Telegram (proxy ou firewall, por exemplo).
            throw new TelegramError("Resposta inesperada ao chamar o Telegram (HTTP $status).");
        }
        if ($body['ok'] !== true) {
            throw new TelegramError(
                self::explain($status, (string) ($body['description'] ?? '')),
                $status,
                (int) ($body['parameters']['retry_after'] ?? 0),
                (string) ($body['parameters']['migrate_to_chat_id'] ?? '')
            );
        }
        return $body['result'];
    }

    private static function explain(int $status, string $description): string
    {
        $hint = match (true) {
            $status === 401, $status === 404            => 'O token do bot não é válido.',
            $status === 403                             => 'O bot não está no grupo ou foi bloqueado nele.',
            $status === 409                             => 'Este bot já é usado por outro sistema. Crie um só para o GLPI.',
            str_contains($description, 'chat not found') => 'O grupo não existe ou o bot não participa dele.',
            default                                     => '',
        };
        return trim("$hint Telegram: $description ($status)");
    }
}
