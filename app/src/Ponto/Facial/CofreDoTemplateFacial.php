<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Exception\TemplateFacialIlegivelException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A cifra do template facial do Ponto (M19.1, spec facial-sem-fornecedor-m19-1, seção 4), no molde do
 * {@see \App\AssinaturaEletronica\Service\CofreDaSelfie}, com a chave própria `PONTO_FACIAL_CHAVE` (64 hexadecimais =
 * 32 bytes; nunca o `APP_SECRET`, a chave da selfie nem o token do serviço facial).
 *
 * O template é o vetor de 128 números do SFace, empacotado em float32 little-endian (512 bytes), nunca a foto.
 * Cifrado: `BJFACIAL` (8 bytes) + versão da chave (1 byte) + nonce aleatório (24 bytes) + XChaCha20-Poly1305-IETF do
 * vetor (com a etiqueta de 16 bytes). Os dados associados são o cabeçalho de 9 bytes e
 * `|escritorio:{id}|pessoa:{id}`: um template copiado para a linha de outra pessoa ou de outro escritório, um byte
 * trocado ou outra chave fazem a decifração falhar. Troca futura da chave: entra a versão nova (mapa versão para
 * chave) sem apagar a antiga; até lá, template com outra versão não abre.
 *
 * Sem a chave, `configurado()` é falso: a facial fica indisponível e nada quebra. A chave e o vetor nunca vão para log.
 * Só a cópia binária da chave e o vetor empacotado (o texto de 512 bytes) são zerados (`sodium_memzero`) depois de cada
 * uso; o array de números recebido não é zerado (o PHP não permite), e quem chama não deve guardá-lo.
 */
final readonly class CofreDoTemplateFacial
{
    public const VERSAO = 1;
    public const MARCA = 'BJFACIAL';
    private const CABECALHO = 9;
    private const BYTES_DO_VETOR = ResultadoFacial::TAMANHO_DO_VETOR * 4;

    public function __construct(
        #[Autowire(param: 'ponto.facial_chave')]
        #[\SensitiveParameter]
        private string $chaveEmHex,
    ) {
    }

    /**
     * 64 caracteres hexadecimais; vazia, com outro tamanho ou com outro caractere: não configurada. Âncora `\z`, não
     * `$`: o `$` aceita uma quebra de linha no fim.
     */
    public function configurado(): bool
    {
        return preg_match('/^[0-9a-fA-F]{64}\z/', $this->chaveEmHex) === 1;
    }

    public function versaoDaChave(): int
    {
        return self::VERSAO;
    }

    /**
     * O template cifrado do vetor do rosto da pessoa no escritório (os dois já gravados, com id). Zera a cópia binária
     * da chave e o vetor empacotado; o array `$vetor` em si continua com quem chamou.
     *
     * @param list<float> $vetor os 128 números do SFace
     *
     * @throws \LogicException           sem a chave configurada (quem chama confere `configurado()` antes)
     * @throws \InvalidArgumentException vetor sem 128 números finitos
     */
    public function cifrar(#[\SensitiveParameter] array $vetor, Tenant $escritorio, User $pessoa): string
    {
        $this->exigirConfigurado();
        $empacotado = self::empacotar($vetor);
        $cabecalho = self::MARCA . \chr(self::VERSAO);
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $chave = $this->chaveBinaria();
        try {
            $cifrado = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($empacotado, self::dadosAssociados($cabecalho, $escritorio, $pessoa), $nonce, $chave);
        } finally {
            sodium_memzero($chave);
            sodium_memzero($empacotado);
        }

        return $cabecalho . $nonce . $cifrado;
    }

    /**
     * O vetor do template cifrado, conferido contra o dono (escritório e pessoa).
     *
     * @return list<float>
     *
     * @throws \LogicException                   sem a chave configurada
     * @throws TemplateFacialIlegivelException cabeçalho, versão, dono, byte ou chave que não conferem
     */
    public function decifrar(string $cifrado, Tenant $escritorio, User $pessoa): array
    {
        $minimo = self::CABECALHO + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
        $cabecalho = substr($cifrado, 0, self::CABECALHO);
        if (\strlen($cifrado) < $minimo || $cabecalho !== self::MARCA . \chr(self::VERSAO)) {
            throw new TemplateFacialIlegivelException();
        }

        $chave = $this->chaveBinaria();
        try {
            $empacotado = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($cifrado, self::CABECALHO + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
                self::dadosAssociados($cabecalho, $escritorio, $pessoa),
                substr($cifrado, self::CABECALHO, \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
                $chave,
            );
        } finally {
            sodium_memzero($chave);
        }

        return \is_string($empacotado) ? self::desempacotar($empacotado) : throw new TemplateFacialIlegivelException();
    }

    private function exigirConfigurado(): void
    {
        if (!$this->configurado()) {
            throw new \LogicException('Cofre do template facial sem PONTO_FACIAL_CHAVE configurada.');
        }
    }

    private function chaveBinaria(): string
    {
        $this->exigirConfigurado();

        return (string) hex2bin($this->chaveEmHex);
    }

    /** @param array<mixed> $vetor o que veio de quem chama: conferido aqui, número a número */
    private static function empacotar(#[\SensitiveParameter] array $vetor): string
    {
        if (\count($vetor) !== ResultadoFacial::TAMANHO_DO_VETOR || !array_is_list($vetor)) {
            throw new \InvalidArgumentException(sprintf('O vetor do rosto precisa de %d números.', ResultadoFacial::TAMANHO_DO_VETOR));
        }
        foreach ($vetor as $numero) {
            if ((!\is_float($numero) && !\is_int($numero)) || !is_finite((float) $numero)) {
                throw new \InvalidArgumentException('O vetor do rosto só aceita números finitos.');
            }
        }

        return pack('g*', ...$vetor);
    }

    /** @return list<float> */
    private static function desempacotar(#[\SensitiveParameter] string $empacotado): array
    {
        if (\strlen($empacotado) !== self::BYTES_DO_VETOR) {
            sodium_memzero($empacotado);

            throw new TemplateFacialIlegivelException();
        }
        $numeros = unpack('g*', $empacotado);
        sodium_memzero($empacotado);

        return array_values(array_map(static fn (mixed $numero): float => (float) $numero, $numeros === false ? [] : $numeros));
    }

    private static function dadosAssociados(string $cabecalho, Tenant $escritorio, User $pessoa): string
    {
        return sprintf(
            '%s|escritorio:%d|pessoa:%d',
            $cabecalho,
            $escritorio->getId() ?? throw new \LogicException('Template facial de escritório não gravado.'),
            $pessoa->getId() ?? throw new \LogicException('Template facial de pessoa não gravada.'),
        );
    }
}
