<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * A única porta do BlueJus para a Graph API do WhatsApp (spec whatsapp-api-oficial-1812, §3). Nenhum outro código chama
 * `graph.facebook.com` para o WhatsApp. Implementação: {@see ClienteDaMetaHttp}; nos testes, o falso
 * `App\Tests\Whatsapp\Falso\ClienteDaMetaFalso`. Cada método lança {@see FalhaNaMeta} quando a Meta recusa ou não
 * responde. O envio de texto entra no PR 2.2; o de modelo, os modelos e o bloqueio, no 2.5.
 */
interface ClienteDaMeta
{
    /** Troca o `code` devolvido pelo Embedded Signup pelo token de negócio do escritório. */
    public function trocarCodigoPorToken(#[\SensitiveParameter] string $codigo): ConexaoConcedida;

    /** Assina o app do BlueJus nos webhooks da conta do escritório (`POST /{waba_id}/subscribed_apps`). */
    public function assinarWebhooks(AcessoAMeta $acesso): void;

    /** Tira a assinatura ao desconectar (`DELETE /{waba_id}/subscribed_apps`). */
    public function removerAssinatura(AcessoAMeta $acesso): void;

    /** Registra o número na Cloud API com o PIN de duas etapas escolhido pelo escritório (`POST /{id}/register`). */
    public function registrarNumero(AcessoAMeta $acesso, #[\SensitiveParameter] string $pin): void;

    public function lerNumero(AcessoAMeta $acesso): DadosDoNumero;

    /** Onde baixar a mídia que o cliente mandou (`GET /{media_id}`). */
    public function localizarMidia(AcessoAMeta $acesso, string $mediaId): MidiaNaMeta;

    /**
     * Baixa a mídia para o arquivo `$destino` (um temporário de quem chama, ex.: AreaTemporariaPrivada), sem passar de
     * `$limiteBytes`. Devolve quantos bytes gravou.
     */
    public function baixarMidia(AcessoAMeta $acesso, MidiaNaMeta $midia, string $destino, int $limiteBytes): int;

    /**
     * Envia uma mensagem de texto livre (só dentro da janela de 24 horas; quem chama confere antes na
     * `GuardaDeEnvioDoWhatsapp`) para o número em E.164 só com dígitos (`POST /{phone_number_id}/messages`). Com
     * `$respondeAWamid`, a mensagem sai como resposta àquela. Devolve o wamid que a Meta deu.
     */
    public function enviarTexto(AcessoAMeta $acesso, string $paraE164Digitos, string $texto, ?string $respondeAWamid = null): string;

    /**
     * Sobe um arquivo do escritório para a Meta (`POST /{phone_number_id}/media`, multipart) e devolve o id da mídia,
     * que vale 30 dias. `$caminhoLocal` é um temporário de quem chama (ex.: AreaTemporariaPrivada).
     */
    public function subirMidia(AcessoAMeta $acesso, string $caminhoLocal, string $mime, string $nomeDoArquivo): string;

    /**
     * Envia a mídia já subida (dentro da janela; quem chama confere na guarda). `$tipoNaMeta` é `image`, `document`,
     * `audio`, `video` ou `sticker`; a legenda vale só em imagem, documento e vídeo, e o nome do arquivo só em documento.
     * Devolve o wamid.
     */
    public function enviarMidia(
        AcessoAMeta $acesso,
        string $paraE164Digitos,
        string $tipoNaMeta,
        string $mediaId,
        ?string $legenda,
        ?string $nomeDoArquivo,
        ?string $respondeAWamid = null,
    ): string;

    /**
     * Envia cartões de contato (`type: contacts`): nome e telefones em E.164 com "+". Devolve o wamid.
     *
     * @param list<array{nome: string, telefones: list<string>}> $cartoes
     */
    public function enviarContatos(AcessoAMeta $acesso, string $paraE164Digitos, array $cartoes, ?string $respondeAWamid = null): string;

    /**
     * Todos os modelos da conta (`GET /{waba_id}/message_templates`, seguindo as páginas).
     *
     * @return list<ModeloNaMeta>
     */
    public function listarModelos(AcessoAMeta $acesso): array;

    /** Manda um modelo novo para a Meta avaliar (`POST /{waba_id}/message_templates`, B8). */
    public function criarModelo(AcessoAMeta $acesso, PedidoDeModelo $pedido): ModeloCriadoNaMeta;

    /** Troca a categoria e o corpo de um modelo (`POST /{template_id}`); a Meta avalia de novo. */
    public function editarModelo(AcessoAMeta $acesso, string $metaId, PedidoDeModelo $pedido): void;

    /** Apaga o modelo da conta (`DELETE /{waba_id}/message_templates?hsm_id=&name=`). */
    public function excluirModelo(AcessoAMeta $acesso, string $metaId, string $nome): void;

    /**
     * Envia um modelo aprovado (`POST /{phone_number_id}/messages`, `type = template`) com os valores das variáveis
     * do corpo, na ordem. Devolve o wamid. Quem chama passou antes pela guarda de envio (§9 O2).
     *
     * @param list<string> $valores
     */
    public function enviarModelo(AcessoAMeta $acesso, DestinoNaMeta $destino, string $nome, string $idioma, array $valores): string;

    /** Bloqueia o número na conta (`POST /{phone_number_id}/block_users`). A Meta só aceita quem escreveu em 24 horas. */
    public function bloquearUsuario(AcessoAMeta $acesso, DestinoNaMeta $destino): void;

    /** Desbloqueia (`DELETE /{phone_number_id}/block_users`). */
    public function desbloquearUsuario(AcessoAMeta $acesso, DestinoNaMeta $destino): void;

    /**
     * Pede à Meta o nome de exibição novo do número (A5): a Meta analisa antes de aprovar, e até lá o nome continua o
     * antigo. Quem chama guarda o pedido como "em análise".
     */
    public function pedirNomeExibido(AcessoAMeta $acesso, string $nome): void;

    /**
     * Troca a foto do perfil do número pela imagem em `$caminho` (JPEG ou PNG, `$mime`), pelo Resumable Upload da Meta:
     * abre a sessão no app, envia os bytes, recebe o identificador e o grava no perfil do WhatsApp Business.
     */
    public function trocarFotoDoPerfil(AcessoAMeta $acesso, string $caminho, string $mime): void;

    /**
     * Lê o perfil do WhatsApp Business do número (`GET /{phone_number_id}/whatsapp_business_profile`), hoje só a URL da
     * foto (decisão A20). A URL expira: quem chama não guarda nem registra em log.
     */
    public function lerPerfil(AcessoAMeta $acesso): PerfilComercial;
}
