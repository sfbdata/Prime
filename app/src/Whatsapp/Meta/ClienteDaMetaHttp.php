<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * {@see ClienteDaMeta} pela Graph API. O token vai só no cabeçalho `Authorization`, nunca na URL; o App ID e o App
 * Secret são da plataforma (env `META_APP_ID` e `META_APP_SECRET`) e só entram na troca do código.
 */
final readonly class ClienteDaMetaHttp implements ClienteDaMeta
{
    public const VERSAO = 'v24.0';
    private const GRAPH = 'https://graph.facebook.com/' . self::VERSAO . '/';
    private const TEMPO_LIMITE = 20;
    /** Subir um documento de até 100 MB leva mais que uma chamada comum. */
    private const TEMPO_DE_SUBIDA = 300;

    public function __construct(
        private HttpClientInterface $http,
        #[Autowire(env: 'default::META_APP_ID')]
        private ?string $appId,
        #[Autowire(env: 'default::META_APP_SECRET')]
        #[\SensitiveParameter]
        private ?string $appSecret,
    ) {
    }

    public function trocarCodigoPorToken(#[\SensitiveParameter] string $codigo): ConexaoConcedida
    {
        if ('' === (string) $this->appId || '' === (string) $this->appSecret) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_CONFIGURACAO, 'META_APP_ID ou META_APP_SECRET não configurado.');
        }
        $dados = $this->json($this->http->request('GET', self::GRAPH . 'oauth/access_token', [
            'query' => ['client_id' => $this->appId, 'client_secret' => $this->appSecret, 'code' => $codigo],
            'timeout' => self::TEMPO_LIMITE,
        ]));
        $token = $dados['access_token'] ?? null;

        return \is_string($token) && '' !== $token
            ? new ConexaoConcedida($token)
            : throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não devolveu o token.');
    }

    public function assinarWebhooks(AcessoAMeta $acesso): void
    {
        $this->chamar('POST', $acesso->wabaId . '/subscribed_apps', $acesso);
    }

    public function removerAssinatura(AcessoAMeta $acesso): void
    {
        $this->chamar('DELETE', $acesso->wabaId . '/subscribed_apps', $acesso);
    }

    public function registrarNumero(AcessoAMeta $acesso, #[\SensitiveParameter] string $pin): void
    {
        $this->chamar('POST', $acesso->phoneNumberId . '/register', $acesso, ['json' => ['messaging_product' => 'whatsapp', 'pin' => $pin]]);
    }

    public function lerNumero(AcessoAMeta $acesso): DadosDoNumero
    {
        $dados = $this->chamar('GET', $acesso->phoneNumberId, $acesso, [
            'query' => ['fields' => 'display_phone_number,verified_name,quality_rating,is_official_business_account'],
        ]);

        return new DadosDoNumero(
            (string) ($dados['display_phone_number'] ?? ''),
            isset($dados['verified_name']) ? (string) $dados['verified_name'] : null,
            isset($dados['quality_rating']) ? (string) $dados['quality_rating'] : null,
            true === ($dados['is_official_business_account'] ?? false),
        );
    }

    public function localizarMidia(AcessoAMeta $acesso, string $mediaId): MidiaNaMeta
    {
        $dados = $this->chamar('GET', rawurlencode($mediaId), $acesso, ['query' => ['phone_number_id' => $acesso->phoneNumberId]]);
        $url = $dados['url'] ?? null;
        if (!\is_string($url) || !str_starts_with($url, 'https://')) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não devolveu o endereço da mídia.');
        }

        return new MidiaNaMeta(
            $mediaId,
            $url,
            (string) ($dados['mime_type'] ?? 'application/octet-stream'),
            isset($dados['sha256']) ? (string) $dados['sha256'] : null,
            isset($dados['file_size']) ? (int) $dados['file_size'] : null,
        );
    }

    public function baixarMidia(AcessoAMeta $acesso, MidiaNaMeta $midia, string $destino, int $limiteBytes): int
    {
        if (null !== $midia->tamanhoBytes && $midia->tamanhoBytes > $limiteBytes) {
            throw new FalhaNaMeta(FalhaNaMeta::MIDIA_GRANDE_DEMAIS, 'A mídia passa do limite de tamanho.');
        }
        $arquivo = fopen($destino, 'wb') ?: throw new \RuntimeException('Não foi possível abrir o temporário da mídia.');
        try {
            return $this->copiar($acesso, $midia->url, $arquivo, $limiteBytes);
        } finally {
            fclose($arquivo);
        }
    }

    /** @param resource $arquivo */
    private function copiar(AcessoAMeta $acesso, string $url, $arquivo, int $limiteBytes): int
    {
        $gravados = 0;
        try {
            $resposta = $this->http->request('GET', $url, ['headers' => ['Authorization' => 'Bearer ' . $acesso->token], 'timeout' => 60]);
            if (200 !== $resposta->getStatusCode()) {
                throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não entregou a mídia.', $resposta->getStatusCode());
            }
            foreach ($this->http->stream($resposta) as $pedaco) {
                $gravados += \strlen($pedaco->getContent());
                if ($gravados > $limiteBytes) {
                    throw new FalhaNaMeta(FalhaNaMeta::MIDIA_GRANDE_DEMAIS, 'A mídia passa do limite de tamanho.');
                }
                fwrite($arquivo, $pedaco->getContent());
            }
        } catch (ExceptionInterface $e) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não respondeu.', null, $e);
        }

        return $gravados;
    }

    public function enviarTexto(AcessoAMeta $acesso, string $paraE164Digitos, string $texto, ?string $respondeAWamid = null): string
    {
        $corpo = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $paraE164Digitos,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $texto],
        ];
        if (null !== $respondeAWamid) {
            $corpo['context'] = ['message_id' => $respondeAWamid];
        }
        $dados = $this->chamar('POST', $acesso->phoneNumberId . '/messages', $acesso, ['json' => $corpo]);
        $mensagens = \is_array($dados['messages'] ?? null) ? $dados['messages'] : [];
        $primeira = \is_array($mensagens[0] ?? null) ? $mensagens[0] : [];
        $wamid = $primeira['id'] ?? null;

        return \is_string($wamid) && '' !== $wamid
            ? $wamid
            : throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não devolveu o id da mensagem.');
    }

    public function subirMidia(AcessoAMeta $acesso, string $caminhoLocal, string $mime, string $nomeDoArquivo): string
    {
        $formulario = new FormDataPart([
            'messaging_product' => 'whatsapp',
            'type' => $mime,
            'file' => DataPart::fromPath($caminhoLocal, $nomeDoArquivo, $mime),
        ]);
        $cabecalhos = $formulario->getPreparedHeaders()->toArray();
        $cabecalhos[] = 'Authorization: Bearer ' . $acesso->token;
        try {
            $resposta = $this->http->request('POST', self::GRAPH . $acesso->phoneNumberId . '/media', [
                'headers' => $cabecalhos,
                'body' => $formulario->bodyToIterable(),
                'timeout' => self::TEMPO_DE_SUBIDA,
            ]);
        } catch (ExceptionInterface $e) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não respondeu.', null, $e);
        }
        $id = $this->json($resposta)['id'] ?? null;

        return \is_string($id) && '' !== $id
            ? $id
            : throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não devolveu o id do arquivo.');
    }

    public function enviarMidia(
        AcessoAMeta $acesso,
        string $paraE164Digitos,
        string $tipoNaMeta,
        string $mediaId,
        ?string $legenda,
        ?string $nomeDoArquivo,
        ?string $respondeAWamid = null,
    ): string {
        $midia = ['id' => $mediaId];
        if (null !== $legenda && '' !== $legenda && \in_array($tipoNaMeta, ['image', 'document', 'video'], true)) {
            $midia['caption'] = $legenda;
        }
        if (null !== $nomeDoArquivo && '' !== $nomeDoArquivo && 'document' === $tipoNaMeta) {
            $midia['filename'] = $nomeDoArquivo;
        }

        return $this->enviarMensagem($acesso, $paraE164Digitos, $tipoNaMeta, [$tipoNaMeta => $midia], $respondeAWamid);
    }

    public function enviarContatos(AcessoAMeta $acesso, string $paraE164Digitos, array $cartoes, ?string $respondeAWamid = null): string
    {
        $contatos = array_map(static fn (array $cartao): array => [
            'name' => ['formatted_name' => $cartao['nome'], 'first_name' => explode(' ', trim($cartao['nome']))[0]],
            'phones' => array_map(static fn (string $telefone): array => ['phone' => $telefone, 'type' => 'CELL', 'wa_id' => (string) preg_replace('/\D+/', '', $telefone)], $cartao['telefones']),
        ], $cartoes);

        return $this->enviarMensagem($acesso, $paraE164Digitos, 'contacts', ['contacts' => $contatos], $respondeAWamid);
    }

    /**
     * O envelope comum de `POST /{phone_number_id}/messages` e o wamid da resposta.
     *
     * @param array<string, mixed> $conteudo
     */
    private function enviarMensagem(AcessoAMeta $acesso, string $para, string $tipo, array $conteudo, ?string $respondeAWamid): string
    {
        $corpo = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $para, 'type' => $tipo] + $conteudo;
        if (null !== $respondeAWamid) {
            $corpo['context'] = ['message_id' => $respondeAWamid];
        }
        $dados = $this->chamar('POST', $acesso->phoneNumberId . '/messages', $acesso, ['json' => $corpo]);
        $mensagens = \is_array($dados['messages'] ?? null) ? $dados['messages'] : [];
        $primeira = \is_array($mensagens[0] ?? null) ? $mensagens[0] : [];
        $wamid = $primeira['id'] ?? null;

        return \is_string($wamid) && '' !== $wamid
            ? $wamid
            : throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não devolveu o id da mensagem.');
    }

    /**
     * @param array<string, mixed> $opcoes
     *
     * @return array<string, mixed>
     */
    private function chamar(string $metodo, string $caminho, AcessoAMeta $acesso, array $opcoes = []): array
    {
        $opcoes['headers'] = ['Authorization' => 'Bearer ' . $acesso->token];
        $opcoes['timeout'] = self::TEMPO_LIMITE;

        return $this->json($this->http->request($metodo, self::GRAPH . $caminho, $opcoes));
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $resposta): array
    {
        try {
            $status = $resposta->getStatusCode();
            $dados = $resposta->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não respondeu.', null, $e);
        }
        if ($status >= 400 || isset($dados['error'])) {
            $erro = \is_array($dados['error'] ?? null) ? $dados['error'] : [];

            throw new FalhaNaMeta((int) ($erro['code'] ?? FalhaNaMeta::SEM_RESPOSTA), (string) ($erro['message'] ?? 'A Meta recusou o pedido.'), $status);
        }

        return $dados;
    }
}
