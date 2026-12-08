<?php

namespace GlpiPlugin\Telegramequipes\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Http\RedirectResponse;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Telegramequipes\Message;
use GlpiPlugin\Telegramequipes\Routing;
use GlpiPlugin\Telegramequipes\Settings;
use GlpiPlugin\Telegramequipes\Telegram;
use GlpiPlugin\Telegramequipes\TelegramError;
use Group;
use Plugin;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tela de configuração. Só entra quem pode alterar a configuração geral do GLPI.
 */
#[SecurityStrategy(Firewall::STRATEGY_ADMIN_ACCESS)]
final class ConfigController extends AbstractController
{
    #[Route('/config', name: 'config', methods: ['GET'])]
    public function show(): Response
    {
        global $CFG_GLPI;

        return $this->render('@telegramequipes/config.html.twig', [
            'url'            => self::url(),
            'has_token'      => Settings::token() !== '',
            'bot_name'       => Settings::botName(),
            'with_content'   => Settings::withContent(),
            'on_late_assign' => Settings::onLateAssign(),
            'chats'          => Routing::chats(),
            'routes'         => Routing::routes(),
            'messages'       => Message::latest(),
            'glpi_url'       => $CFG_GLPI['url_base'],
            'has_mobile'     => Plugin::isPluginActive('tecnicomovel'),
        ]);
    }

    #[Route('/config', name: 'config_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $form = $request->request;
        $id   = $form->getInt('id');
        try {
            $message = match ($form->getString('action')) {
                'bot'          => $this->saveBot(trim($form->getString('token'))),
                'options'      => $this->saveOptions($form->getBoolean('with_content'), $form->getBoolean('on_late_assign')),
                'find_chats'   => $this->findChats(),
                'add_chat'     => $this->addChat(trim($form->getString('chat_id'))),
                'test_chat'    => $this->testChat($id),
                'remove_chat'  => $this->removeChat($id),
                'add_route'    => $this->addRoute($form->getInt('groups_id'), $form->getInt('chats_id')),
                'remove_route' => $this->removeRoute($id),
                'retry'        => $this->retry($id),
                default        => throw new BadRequestHttpException(),
            };
            Session::addMessageAfterRedirect(htmlescape($message));
        } catch (TelegramError $error) {
            Session::addMessageAfterRedirect(htmlescape($error->getMessage()), false, ERROR);
        }
        return new RedirectResponse(self::url());
    }

    private function saveBot(string $token): string
    {
        if (preg_match('/^\d+:[\w-]+$/', $token) !== 1) {
            throw new TelegramError('O token não está no formato do BotFather, como 123456789:ABC-def.');
        }
        $name = (new Telegram($token))->botName();
        Settings::saveBot($token, $name);
        return "Conectado ao bot @$name.";
    }

    private function saveOptions(bool $with_content, bool $on_late_assign): string
    {
        Settings::saveOptions($with_content, $on_late_assign);
        return 'Opções salvas.';
    }

    private function findChats(): string
    {
        $found = $this->telegram()->recentGroups();
        foreach ($found['migrated'] as $old => $new) {
            Routing::migrateChat((string) $old, $new);
        }
        $added = 0;
        foreach ($found['groups'] as $chat_id => $name) {
            $added += (int) Routing::saveChat((string) $chat_id, $name);
        }
        return $added > 0
            ? "Grupos do Telegram encontrados: $added."
            : 'Nenhum grupo novo. Adicione o bot ao grupo e busque de novo. Se ele já estava lá, remova e adicione outra vez.';
    }

    private function addChat(string $chat_id): string
    {
        if (preg_match('/^(-?\d+|@\w+)$/', $chat_id) !== 1) {
            throw new TelegramError('Informe o ID do grupo, como -1001234567890.');
        }
        $name = $this->telegram()->chatName($chat_id);
        Routing::saveChat($chat_id, $name);
        return "Grupo \"$name\" cadastrado.";
    }

    private function testChat(int $id): string
    {
        $chat = Routing::chat($id) ?? throw new BadRequestHttpException();
        try {
            $this->telegram()->send($chat['chat_id'], '✅ Teste do GLPI: este grupo vai receber os avisos de chamados.');
        } catch (TelegramError $error) {
            if ($error->migrated_to === '') {
                throw $error;
            }
            Routing::migrateChat($chat['chat_id'], $error->migrated_to);
            return 'O ID deste grupo mudou no Telegram e já foi corrigido. Teste de novo.';
        }
        return "Mensagem de teste enviada para \"{$chat['name']}\".";
    }

    private function removeChat(int $id): string
    {
        Routing::removeChat($id);
        return 'Grupo do Telegram removido, com os vínculos dele.';
    }

    private function addRoute(int $groups_id, int $chats_id): string
    {
        if (Group::getById($groups_id) === false || Routing::chat($chats_id) === null) {
            throw new TelegramError('Escolha o grupo do GLPI e o grupo do Telegram.');
        }
        Routing::addRoute($groups_id, $chats_id);
        return 'Vínculo salvo.';
    }

    private function removeRoute(int $id): string
    {
        Routing::removeRoute($id);
        return 'Vínculo removido.';
    }

    private function retry(int $id): string
    {
        return Message::retry($id)
            ? 'Aviso enviado.'
            : throw new TelegramError('O aviso ainda não foi enviado. Veja o motivo na lista.');
    }

    private function telegram(): Telegram
    {
        $token = Settings::token();
        return $token !== '' ? new Telegram($token) : throw new TelegramError('Informe primeiro o token do bot.');
    }

    private static function url(): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/telegramequipes/config';
    }
}
