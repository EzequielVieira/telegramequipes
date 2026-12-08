<?php

namespace GlpiPlugin\Telegramequipes;

use RuntimeException;

/**
 * O Telegram recusou o pedido ou não respondeu.
 */
final class TelegramError extends RuntimeException
{
    public function __construct(
        string $message,
        /** Código HTTP devolvido pelo Telegram; 0 se não houve resposta. */
        public readonly int $status = 0,
        /** Segundos que o Telegram mandou esperar antes de tentar de novo. */
        public readonly int $retry_after = 0,
        /** Novo ID do grupo, quando ele mudou. */
        public readonly string $migrated_to = '',
    ) {
        parent::__construct($message);
    }

    public function isOffline(): bool
    {
        return $this->status === 0;
    }
}
