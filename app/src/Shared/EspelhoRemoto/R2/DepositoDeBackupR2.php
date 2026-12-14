<?php

declare(strict_types=1);

namespace App\Shared\EspelhoRemoto\R2;

use App\Shared\DepositoDeBackup\ChaveNoDeposito;
use App\Shared\DepositoDeBackup\DepositoDeBackup;
use App\Shared\DepositoDeBackup\FalhaNoDeposito;
use App\Shared\EspelhoRemoto\Reconciliacao\PausaEntreTentativas;
use AsyncAws\Core\Exception\Exception as ExcecaoDoAsyncAws;
use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\S3\Exception\NoSuchKeyException;
use AsyncAws\S3\S3Client;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as ExcecaoDoHttpClient;

/**
 * O depósito dos ZIPs de backup no R2, com as mesmas `ESPELHO_R2_*` e o mesmo bucket do espelho, e SÓ no prefixo
 * {@see ChaveNoDeposito::PREFIXO} (spec `backup-e-exportacao-de-dados.md`, seção 9).
 *
 * É a única classe fora do {@see EspelhoRemotoR2} que fala com o S3, e a única que desiste de um envio em partes:
 * exceção nominal em `EspelhoRemotoArquiteturaTest`. Cada operação passa antes por {@see ChaveNoDeposito::exigir()},
 * então daqui não se alcança `core/t/` nem `core/g/`, que são o acervo espelhado.
 *
 * ## Envio em partes
 *
 * Um PUT só vai até 4,995 GiB e tem de caber em uma requisição; o ZIP pode passar disso. As partes têm todas o mesmo
 * tamanho, menos a última (exigência do R2), e cada uma leva `Content-MD5`: o R2 recusa a que chegar corrompida. O
 * SHA-256 do que foi lido é conferido com o declarado ANTES de concluir, e o tamanho do objeto, depois. Em qualquer
 * falha o envio é desfeito e a exceção sobe; a origem nunca é tocada.
 */
final class DepositoDeBackupR2 implements DepositoDeBackup
{
    /** Cada parte fica inteira em memória: cabe com folga no `memory_limit` do worker (256M). Mínimo do R2: 5 MiB. */
    public const TAMANHO_DA_PARTE = 16 * 1024 * 1024;
    /** Cada bloco do download é uma requisição curta: quem baixa devagar não segura a conexão com o R2. */
    public const TAMANHO_DO_BLOCO_DE_LEITURA = 8 * 1024 * 1024;

    /** Segundos de espera antes da 2ª e da 3ª tentativa de uma parte ou de um bloco. */
    private const PAUSAS = [2, 10];

    public function __construct(
        private readonly PausaEntreTentativas $pausa,
        private readonly string $endpoint = '',
        private readonly string $bucket = '',
        private readonly string $chaveDeAcesso = '',
        #[\SensitiveParameter]
        private readonly string $segredo = '',
        private readonly LoggerInterface $logger = new NullLogger(),
        // Nulo em produção: o cliente nasce das variáveis só quando alguém usa o depósito. Os testes passam o simulado.
        private ?S3Client $cliente = null,
        private readonly int $tamanhoDaParte = self::TAMANHO_DA_PARTE,
        private readonly int $tamanhoDoBloco = self::TAMANHO_DO_BLOCO_DE_LEITURA,
    ) {
    }

    public function estaConfigurado(): bool
    {
        return trim($this->endpoint) !== '' && trim($this->bucket) !== '' && trim($this->chaveDeAcesso) !== '' && trim($this->segredo) !== '';
    }

    public function enviar(string $chave, mixed $zip, int $tamanhoBytes, string $sha256): void
    {
        ChaveNoDeposito::exigir($chave);
        self::exigirOrigem($zip, $tamanhoBytes, $sha256);

        $envio = $this->iniciarEnvio($chave);
        try {
            $partes = $this->enviarPartes($chave, $envio, $zip, $tamanhoBytes, $sha256);
            $this->concluirEConferir($chave, $envio, $partes, $tamanhoBytes);
        } catch (\Throwable $e) {
            $this->desfazer($chave, $envio);

            throw $e;
        }
    }

    public function tamanhoDe(string $chave): ?int
    {
        ChaveNoDeposito::exigir($chave);

        try {
            $resultado = $this->cliente()->headObject(['Bucket' => $this->bucket, 'Key' => $chave]);
            $resultado->resolve();
            $tamanho = $resultado->getContentLength();
        } catch (NoSuchKeyException) {
            return null;
        } catch (ExcecaoDoAsyncAws $e) {
            throw self::falha('consultar', $e);
        }

        return $tamanho ?? throw new FalhaNoDeposito('O depósito não informou o tamanho do ZIP.');
    }

    public function ler(string $chave, int $inicio, int $fim): iterable
    {
        ChaveNoDeposito::exigir($chave);
        if ($inicio < 0 || $fim < $inicio) {
            throw new \InvalidArgumentException('Intervalo de leitura inválido.');
        }

        return $this->lerEmBlocos($chave, $inicio, $fim);
    }

    public function excluir(string $chave): void
    {
        ChaveNoDeposito::exigir($chave);
        $this->insistir(fn () => $this->apagarEConferir($chave));
    }

    private function apagarEConferir(string $chave): void
    {
        try {
            // O R2 responde 204 também para chave que não existe: a exclusão é idempotente.
            $this->cliente()->deleteObject(['Bucket' => $this->bucket, 'Key' => $chave])->resolve();
        } catch (ExcecaoDoAsyncAws $e) {
            throw self::falha('apagar', $e);
        }

        if ($this->tamanhoDe($chave) !== null) {
            throw new FalhaNoDeposito('O ZIP continua no depósito depois da exclusão.');
        }
    }

    private static function exigirOrigem(mixed $zip, int $tamanhoBytes, string $sha256): void
    {
        if (!\is_resource($zip) || get_resource_type($zip) !== 'stream' || stream_get_meta_data($zip)['seekable'] !== true) {
            throw new \InvalidArgumentException('O ZIP tem de vir num stream aberto e rebobinável.');
        }
        if ($tamanhoBytes < 1 || preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new \InvalidArgumentException('Tamanho ou SHA-256 do ZIP inválido.');
        }
        if (!rewind($zip)) {
            throw new \InvalidArgumentException('Não foi possível rebobinar o ZIP.');
        }
    }

    private function iniciarEnvio(string $chave): string
    {
        try {
            $envio = $this->cliente()->createMultipartUpload([
                'Bucket'      => $this->bucket,
                'Key'         => $chave,
                'ContentType' => 'application/zip',
            ])->getUploadId();
        } catch (ExcecaoDoAsyncAws $e) {
            throw self::falha('iniciar o envio de', $e);
        }

        return $envio !== null && $envio !== '' ? $envio : throw new FalhaNoDeposito('O depósito não abriu o envio em partes.');
    }

    /**
     * @param resource $zip
     *
     * @return list<array{PartNumber: int, ETag: string}>
     */
    private function enviarPartes(string $chave, string $envio, mixed $zip, int $tamanhoBytes, string $sha256): array
    {
        $contexto = hash_init('sha256');
        $lidos    = 0;
        $partes   = [];

        while (($parte = (string) stream_get_contents($zip, $this->tamanhoDaParte)) !== '') {
            hash_update($contexto, $parte);
            $lidos   += \strlen($parte);
            $numero   = \count($partes) + 1;
            $partes[] = ['PartNumber' => $numero, 'ETag' => $this->insistir(fn (): string => $this->enviarParte($chave, $envio, $numero, $parte))];
        }

        if ($lidos !== $tamanhoBytes || !hash_equals($sha256, hash_final($contexto))) {
            throw new FalhaNoDeposito(sprintf('O ZIP lido não é o declarado (%d de %d bytes, ou SHA-256 diferente); o envio foi desfeito.', $lidos, $tamanhoBytes));
        }

        return $partes;
    }

    private function enviarParte(string $chave, string $envio, int $numero, string $parte): string
    {
        try {
            $etag = $this->cliente()->uploadPart([
                'Bucket'        => $this->bucket,
                'Key'           => $chave,
                'UploadId'      => $envio,
                'PartNumber'    => $numero,
                'Body'          => $parte,
                'ContentLength' => \strlen($parte),
                'ContentMD5'    => base64_encode(md5($parte, true)),
            ])->getEtag();
        } catch (ExcecaoDoAsyncAws $e) {
            throw self::falha('enviar uma parte de', $e);
        }

        return $etag !== null && $etag !== '' ? $etag : throw new FalhaNoDeposito('O depósito não confirmou uma parte do ZIP.');
    }

    /**
     * Conclusão com a resposta perdida (rede, 5xx) pode ter valido: quem decide é o tamanho do objeto, não a resposta.
     *
     * @param list<array{PartNumber: int, ETag: string}> $partes
     */
    private function concluirEConferir(string $chave, string $envio, array $partes, int $tamanhoBytes): void
    {
        $falha = null;
        try {
            $this->concluirEnvio($chave, $envio, $partes);
        } catch (FalhaNoDeposito $e) {
            $falha = $e->passageira ? $e : throw $e;
        }

        $gravado = $this->insistir(fn (): ?int => $this->tamanhoDe($chave));
        if ($gravado !== $tamanhoBytes) {
            throw $falha ?? new FalhaNoDeposito(sprintf('O ZIP no depósito não confere: esperados %d bytes, o destino diz %s.', $tamanhoBytes, $gravado ?? 'ausente'));
        }
    }

    /** @param list<array{PartNumber: int, ETag: string}> $partes */
    private function concluirEnvio(string $chave, string $envio, array $partes): void
    {
        try {
            $this->cliente()->completeMultipartUpload([
                'Bucket'          => $this->bucket,
                'Key'             => $chave,
                'UploadId'        => $envio,
                'MultipartUpload' => ['Parts' => $partes],
            ])->resolve();
        } catch (ExcecaoDoAsyncAws $e) {
            throw self::falha('concluir o envio de', $e);
        }
    }

    /**
     * Melhor esforço: solta as partes e apaga o objeto, porque a conclusão pode ter valido mesmo com a resposta perdida.
     * Nunca lança, para não encobrir a falha original. O que sobrar sai pela expiração do bucket.
     */
    private function desfazer(string $chave, string $envio): void
    {
        try {
            $this->cliente()->abortMultipartUpload(['Bucket' => $this->bucket, 'Key' => $chave, 'UploadId' => $envio])->resolve();
        } catch (ExcecaoDoAsyncAws) {
            // Envio já concluído (404) ou depósito fora do ar: o objeto é conferido abaixo.
        }

        try {
            $this->excluir($chave);
        } catch (FalhaNoDeposito $e) {
            $this->logger->error('Sobra de backup no depósito, a expiração do bucket a remove: {chave} ({erro})', ['chave' => $chave, 'erro' => $e->getMessage()]);
        }
    }

    /** @return \Generator<int, string> */
    private function lerEmBlocos(string $chave, int $inicio, int $fim): \Generator
    {
        for ($de = $inicio; $de <= $fim; $de += $this->tamanhoDoBloco) {
            $ate = min($de + $this->tamanhoDoBloco - 1, $fim);

            yield $this->insistir(fn (): string => $this->lerBloco($chave, $de, $ate));
        }
    }

    private function lerBloco(string $chave, int $de, int $ate): string
    {
        try {
            $bloco = $this->cliente()->getObject([
                'Bucket' => $this->bucket,
                'Key'    => $chave,
                'Range'  => sprintf('bytes=%d-%d', $de, $ate),
            ])->getBody()->getContentAsString();
        } catch (ExcecaoDoAsyncAws $e) {
            throw self::falha('ler', $e);
        } catch (ExcecaoDoHttpClient $e) {
            throw new FalhaNoDeposito('Não foi possível ler o ZIP no depósito: falha de rede ou de transporte.', true, $e);
        }

        if (\strlen($bloco) !== $ate - $de + 1) {
            throw new FalhaNoDeposito(sprintf('O depósito devolveu %d bytes onde eram esperados %d.', \strlen($bloco), $ate - $de + 1));
        }

        return $bloco;
    }

    /**
     * Repete uma parte, um bloco, a conferência ou a exclusão quando a falha pode passar (rede, 5xx, limite de requisições): um soluço não pode
     * derrubar um ZIP de centenas de partes. Recusa definitiva (403, 404) sobe na hora.
     *
     * @template T
     *
     * @param \Closure(): T $tentar
     *
     * @return T
     */
    private function insistir(\Closure $tentar): mixed
    {
        foreach (self::PAUSAS as $segundos) {
            try {
                return $tentar();
            } catch (FalhaNoDeposito $e) {
                if (!$e->passageira) {
                    throw $e;
                }
                $this->pausa->aguardar($segundos);
            }
        }

        return $tentar();
    }

    private function cliente(): S3Client
    {
        if (!$this->estaConfigurado()) {
            throw new FalhaNoDeposito('O depósito de backups não está configurado (ESPELHO_R2_*).');
        }

        return $this->cliente ??= ClienteR2::criar($this->endpoint, $this->chaveDeAcesso, $this->segredo, null, new NullLogger());
    }

    /** Status HTTP e código S3. Nada de mensagem crua: ela pode trazer URL assinada ou corpo. */
    private static function falha(string $operacao, ExcecaoDoAsyncAws $e): FalhaNoDeposito
    {
        if (!$e instanceof HttpException) {
            return new FalhaNoDeposito(sprintf('Não foi possível %s o ZIP no depósito: falha de rede ou de transporte (%s).', $operacao, (new \ReflectionClass($e))->getShortName()), true, $e);
        }

        $status = $e->getResponse()->getStatusCode();

        return new FalhaNoDeposito(
            sprintf('Não foi possível %s o ZIP no depósito: HTTP %d, código %s.', $operacao, $status, $e->getAwsCode() ?? 'desconhecido'),
            $status >= 500 || $status === 429 || $status === 408,
            $e,
        );
    }
}
