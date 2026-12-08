# Telegram por Equipe

Plugin para GLPI 11 que avisa no Telegram quando um chamado é aberto. O grupo do Telegram é escolhido pelo grupo do GLPI atribuído ao chamado:

| Chamado atribuído ao grupo (GLPI) | Avisa no grupo (Telegram) |
| --- | --- |
| Equipe 01 | Grupo X |
| Equipe 02 | Grupo Y |

Vale para chamados normais e recorrentes. A mensagem traz um botão para o chamado no [Técnico Móvel](https://github.com/EzequielVieira/tecnicomovel), se ele estiver ativo, e outro para a tela completa do GLPI.

## Instalação

Requisitos: GLPI 11.0, PHP 8.2 ou mais novo e saída do servidor para `api.telegram.org` na porta 443. Se o GLPI tiver um proxy configurado, ele é usado.

1. Copie esta pasta para `plugins/telegramequipes` no servidor do GLPI. O nome da pasta precisa ser esse.
2. Em **Configurar > Plug-ins**, instale e ative **Telegram por Equipe**.
3. Em **Configurar > Geral**, confira a **URL da aplicação**. Os links das mensagens usam esse endereço, que precisa abrir no celular do técnico.

## Configuração

Em **Configurar > Plug-ins**, clique no ícone de ferramenta do plugin. É preciso ter direito de alterar a configuração geral do GLPI.

1. **Bot:** no Telegram, converse com o **@BotFather**, envie `/newbot` e cole o token na tela. Use um bot só para o GLPI.
2. **Grupos do Telegram:** adicione o bot a cada grupo e clique em **Buscar grupos**. A busca vê as últimas 24 horas. Use **Testar** para conferir.
3. **Vínculos:** escolha o grupo do GLPI e o grupo do Telegram. Um grupo do GLPI pode avisar em mais de um grupo do Telegram, e o contrário também vale.
4. **Mensagem:** escolha se a descrição do chamado entra no texto e se o aviso também sai quando o grupo é atribuído depois da abertura.

## De onde vem o grupo do chamado

Vale o grupo no campo **Atribuído** no momento da abertura, qualquer que seja a origem:

- escolhido na tela;
- predefinido no modelo de chamado;
- definido por regra de negócio ou pela categoria.

**Chamados recorrentes** usam o modelo: em **Assistência > Chamados recorrentes**, veja qual é o modelo e, nele, predefina o campo do grupo técnico com a equipe.

Chamado sem grupo, ou com um grupo sem vínculo, não gera aviso. O vínculo não passa para os subgrupos: cada um precisa do seu.

## Se o Telegram falhar

O chamado é gravado normalmente. O aviso fica na fila e a ação automática `TelegramSend` tenta até 8 vezes, em cerca de 4 horas. A tela do plugin mostra os últimos avisos, o motivo da falha e o botão **Tentar agora**.

A ação é instalada no mesmo modo (GLPI ou CLI) da fila de e-mails. Se você mudar o modo de uma, mude o da outra em **Configurar > Ações automáticas**.

## Privacidade

Título, requerente, localização, categoria e, se a opção estiver ligada, a descrição do chamado são enviados ao Telegram e ficam visíveis para todos do grupo. O token do bot fica criptografado no banco do GLPI.

## Desinstalação

Apaga o token, os vínculos e o histórico de avisos. Nenhum chamado é alterado.

## Licença

GPL versão 3 ou posterior (veja `LICENSE`).
