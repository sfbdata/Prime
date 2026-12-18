<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * A única porta do BlueJus para a Graph API do WhatsApp (spec whatsapp-api-oficial-1812, §3). Nenhum outro código chama
 * `graph.facebook.com` para o WhatsApp. Implementação: {@see ClienteDaMetaHttp}; nos testes, o falso
 * `App\Tests\Whatsapp\Falso\ClienteDaMetaFalso`. Cada método lança {@see FalhaNaMeta} quando a Meta recusa ou não
 * responde. O envio de texto entra no PR 2.2.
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
}
