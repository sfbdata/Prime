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

    /**
     * Os únicos hosts que recebem o token no download de mídia. A URL vem da resposta da Graph API (`GET /{media-id}`)
     * e a documentação não lista o host (mostra só `<MEDIA_URL>`); na prática é `lookaside.fbsbx.com`. Host fora da
     * lista: o download nem começa, para o token do escritório não sair da Meta. Se a Meta trocar o host, a mídia falha
     * (passageira, com o host na mensagem da falha, que a fila registra) até a lista ser atualizada.
     */
    public const HOSTS_DA_MIDIA = ['lookaside.fbsbx.com', 'graph.facebook.com'];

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
        // POST com corpo de formulário, nunca GET com query: o HttpClient registra no log o método e a URL inteira,
        // e o App Secret e o código de uso único não podem ir para lá. Conferir com o número de teste da Meta.
        $dados = $this->json($this->http->request('POST', self::GRAPH . 'oauth/access_token', [
            'body' => ['client_id' => $this->appId, 'client_secret' => $this->appSecret, 'code' => $codigo],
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
        self::exigirHostDaMeta($url);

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

    public function listarModelos(AcessoAMeta $acesso): array
    {
        $modelos = [];
        $depois = null;
        // A Meta pagina de 100 em 100; o teto de páginas protege de um cursor que nunca acaba (6.000 é o máximo da conta).
        for ($pagina = 0; $pagina < 60; ++$pagina) {
            $query = ['fields' => 'id,name,language,status,category,quality_score,components,rejected_reason', 'limit' => 100];
            if (null !== $depois) {
                $query['after'] = $depois;
            }
            $dados = $this->chamar('GET', $acesso->wabaId . '/message_templates', $acesso, ['query' => $query]);
            foreach (\is_array($dados['data'] ?? null) ? $dados['data'] : [] as $bruto) {
                $modelo = \is_array($bruto) ? self::modelo($bruto) : null;
                if (null !== $modelo) {
                    $modelos[] = $modelo;
                }
            }
            $paginacao = \is_array($dados['paging'] ?? null) ? $dados['paging'] : [];
            $cursores = \is_array($paginacao['cursors'] ?? null) ? $paginacao['cursors'] : [];
            if (!isset($paginacao['next'])) {
                return $modelos;
            }
            $depois = \is_string($cursores['after'] ?? null) && '' !== $cursores['after'] ? $cursores['after'] : null;
            // Lista pela metade não pode seguir: a sincronização apagaria os modelos que não vieram.
            if (null === $depois) {
                throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta indicou mais modelos sem o cursor da próxima página.');
            }
        }

        throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A lista de modelos da Meta passou do teto de páginas.');
    }

    public function criarModelo(AcessoAMeta $acesso, PedidoDeModelo $pedido): ModeloCriadoNaMeta
    {
        $dados = $this->chamar('POST', $acesso->wabaId . '/message_templates', $acesso, ['json' => [
            'name' => $pedido->nome,
            'language' => $pedido->idioma,
            'category' => $pedido->categoria,
            'components' => $pedido->componentes(),
        ]]);
        $id = $dados['id'] ?? null;
        if (!\is_string($id) && !\is_int($id)) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não devolveu o id do modelo.');
        }

        return new ModeloCriadoNaMeta((string) $id, \is_string($dados['status'] ?? null) ? $dados['status'] : 'PENDING');
    }

    public function editarModelo(AcessoAMeta $acesso, string $metaId, PedidoDeModelo $pedido): void
    {
        $this->chamar('POST', rawurlencode($metaId), $acesso, ['json' => [
            'category' => $pedido->categoria,
            'components' => $pedido->componentes(),
        ]]);
    }

    public function excluirModelo(AcessoAMeta $acesso, string $metaId, string $nome): void
    {
        $this->chamar('DELETE', $acesso->wabaId . '/message_templates', $acesso, ['query' => ['hsm_id' => $metaId, 'name' => $nome]]);
    }

    public function enviarModelo(AcessoAMeta $acesso, DestinoNaMeta $destino, string $nome, string $idioma, array $valores): string
    {
        $modelo = ['name' => $nome, 'language' => ['code' => $idioma]];
        if ([] !== $valores) {
            $modelo['components'] = [[
                'type' => 'body',
                'parameters' => array_map(static fn (string $v): array => ['type' => 'text', 'text' => $v], $valores),
            ]];
        }
        $dados = $this->chamar('POST', $acesso->phoneNumberId . '/messages', $acesso, ['json' => [
            'messaging_product' => 'whatsapp',
            ...self::para($destino, 'to', 'recipient'),
            'type' => 'template',
            'template' => $modelo,
        ]]);
        $mensagens = \is_array($dados['messages'] ?? null) ? $dados['messages'] : [];
        $wamid = \is_array($mensagens[0] ?? null) ? ($mensagens[0]['id'] ?? null) : null;

        return \is_string($wamid) && '' !== $wamid
            ? $wamid
            : throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não devolveu o id da mensagem.');
    }

    public function bloquearUsuario(AcessoAMeta $acesso, DestinoNaMeta $destino): void
    {
        $this->bloqueio('POST', $acesso, $destino);
    }

    public function desbloquearUsuario(AcessoAMeta $acesso, DestinoNaMeta $destino): void
    {
        $this->bloqueio('DELETE', $acesso, $destino);
    }

    /** A Meta responde 200 mesmo quando o número falhou: o que falhou vem em `failed_users`. */
    private function bloqueio(string $metodo, AcessoAMeta $acesso, DestinoNaMeta $destino): void
    {
        $dados = $this->chamar($metodo, $acesso->phoneNumberId . '/block_users', $acesso, ['json' => [
            'messaging_product' => 'whatsapp',
            'block_users' => [self::para($destino, 'user', 'user_id')],
        ]]);
        $resultado = \is_array($dados['block_users'] ?? null) ? $dados['block_users'] : $dados;
        $falhas = \is_array($resultado['failed_users'] ?? null) ? $resultado['failed_users'] : [];
        if ([] !== $falhas) {
            $erro = \is_array($falhas[0]) && \is_array($falhas[0]['errors'][0] ?? null) ? $falhas[0]['errors'][0] : [];
            throw new FalhaNaMeta((int) ($erro['code'] ?? FalhaNaMeta::SEM_RESPOSTA), (string) ($erro['message'] ?? 'A Meta não aplicou o bloqueio.'));
        }
    }

    /** @return array<string, string> */
    private static function para(DestinoNaMeta $destino, string $campoDoTelefone, string $campoDoBsuid): array
    {
        return null !== $destino->telefone
            ? [$campoDoTelefone => $destino->telefone]
            : [$campoDoBsuid => (string) $destino->bsuid];
    }

    /** @param array<mixed> $bruto */
    private static function modelo(array $bruto): ?ModeloNaMeta
    {
        $id = $bruto['id'] ?? null;
        $nome = $bruto['name'] ?? null;
        $idioma = $bruto['language'] ?? null;
        if ((!\is_string($id) && !\is_int($id)) || !\is_string($nome) || !\is_string($idioma)) {
            return null;
        }
        $componentes = \is_array($bruto['components'] ?? null) ? array_values(array_filter($bruto['components'], 'is_array')) : [];
        $corpo = '';
        foreach ($componentes as $componente) {
            if ('BODY' === strtoupper((string) ($componente['type'] ?? '')) && \is_string($componente['text'] ?? null)) {
                $corpo = $componente['text'];
            }
        }
        $qualidade = \is_array($bruto['quality_score'] ?? null) ? ($bruto['quality_score']['score'] ?? null) : null;
        $motivo = $bruto['rejected_reason'] ?? null;

        return new ModeloNaMeta(
            (string) $id,
            mb_substr($nome, 0, 512),
            mb_substr($idioma, 0, 10),
            \is_string($bruto['category'] ?? null) ? $bruto['category'] : 'UTILITY',
            \is_string($bruto['status'] ?? null) ? $bruto['status'] : 'PENDING',
            \is_string($qualidade) && 'UNKNOWN' !== $qualidade ? mb_substr($qualidade, 0, 10) : null,
            $corpo,
            $componentes,
            \is_string($motivo) && 'NONE' !== $motivo ? mb_substr($motivo, 0, 255) : null,
        );
    }

    /**
     * `POST /{phone_number_id}?new_display_name=...`. O endpoint não está confirmado na documentação oficial que a spec
     * leu (spec whatsapp-api-oficial-1812, PR 1.2): conferir com o número de teste da Meta antes de abrir ao escritório.
     */
    public function pedirNomeExibido(AcessoAMeta $acesso, string $nome): void
    {
        $this->chamar('POST', $acesso->phoneNumberId, $acesso, ['query' => ['new_display_name' => $nome]]);
    }

    /**
     * Resumable Upload: `POST /{app_id}/uploads?file_length&file_type` abre a sessão; `POST /{sessão}` com
     * `Authorization: OAuth <token>` e `file_offset: 0` leva os bytes e devolve o identificador `h`;
     * `POST /{phone_number_id}/whatsapp_business_profile` grava a foto com esse identificador.
     */
    public function trocarFotoDoPerfil(AcessoAMeta $acesso, string $caminho, string $mime): void
    {
        if ('' === (string) $this->appId) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'META_APP_ID não configurado.');
        }
        $bytes = @file_get_contents($caminho);
        if (false === $bytes || '' === $bytes) {
            throw new \RuntimeException('Não foi possível ler a imagem da foto do perfil.');
        }
        $sessao = $this->chamar('POST', $this->appId . '/uploads', $acesso, ['query' => ['file_length' => \strlen($bytes), 'file_type' => $mime]]);
        $idDaSessao = $sessao['id'] ?? null;
        if (!\is_string($idDaSessao) || !str_starts_with($idDaSessao, 'upload:')) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não abriu o envio da foto.');
        }
        $this->chamar('POST', $acesso->phoneNumberId . '/whatsapp_business_profile', $acesso, [
            'json' => ['messaging_product' => 'whatsapp', 'profile_picture_handle' => $this->enviarBytes($acesso, $idDaSessao, $bytes)],
        ]);
    }

    /** A Meta responde `{"data": [{"profile_picture_url": "...", ...}]}`; sem foto, sem o campo. */
    public function lerPerfil(AcessoAMeta $acesso): PerfilComercial
    {
        $resposta = $this->chamar('GET', $acesso->phoneNumberId . '/whatsapp_business_profile', $acesso, ['query' => ['fields' => 'profile_picture_url']]);
        $perfil = \is_array($resposta['data'] ?? null) && \is_array($resposta['data'][0] ?? null) ? $resposta['data'][0] : [];
        $url = $perfil['profile_picture_url'] ?? null;

        return new PerfilComercial(\is_string($url) ? $url : null);
    }

    /** O segundo passo do Resumable Upload: os bytes na sessão aberta; devolve o identificador `h` da imagem. */
    private function enviarBytes(AcessoAMeta $acesso, string $idDaSessao, string $bytes): string
    {
        $resposta = $this->json($this->http->request('POST', self::GRAPH . $idDaSessao, [
            'headers' => ['Authorization' => 'OAuth ' . $acesso->token, 'file_offset' => '0'],
            'body' => $bytes,
            'timeout' => 60,
        ]));
        $identificador = $resposta['h'] ?? null;

        return \is_string($identificador) && '' !== $identificador
            ? $identificador
            : throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'A Meta não devolveu o identificador da foto.');
    }

    /** @param resource $arquivo */
    private function copiar(AcessoAMeta $acesso, string $url, $arquivo, int $limiteBytes): int
    {
        self::exigirHostDaMeta($url);
        $gravados = 0;
        try {
            // Sem redirecionamento: o token vai só para o host conferido; um 3xx não é 200 e vira falha abaixo.
            $resposta = $this->http->request('GET', $url, [
                'headers' => ['Authorization' => 'Bearer ' . $acesso->token],
                'timeout' => 60,
                'max_redirects' => 0,
            ]);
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

    /** HTTPS, porta padrão, sem usuário na URL e o host exatamente um dos {@see self::HOSTS_DA_MIDIA}. */
    private static function exigirHostDaMeta(string $url): void
    {
        $partes = parse_url($url);
        $host = \is_array($partes) ? strtolower((string) ($partes['host'] ?? '')) : '';
        $valida = \is_array($partes)
            && 'https' === strtolower((string) ($partes['scheme'] ?? ''))
            && !isset($partes['user'])
            && !isset($partes['pass'])
            && (!isset($partes['port']) || 443 === $partes['port'])
            && \in_array($host, self::HOSTS_DA_MIDIA, true);
        if (!$valida) {
            throw new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, sprintf('A Meta devolveu a mídia num endereço fora da Meta (host "%s").', mb_substr($host, 0, 100)));
        }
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
