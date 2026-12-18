<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Exception\TokenIlegivel;
use App\Whatsapp\Exception\WhatsappSemChave;
use App\Whatsapp\Meta\AcessoAMeta;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Cifra do token da Meta de cada escritório (spec whatsapp-api-oficial-1812, §3.3), no molde do
 * {@see \App\AssinaturaEletronica\Service\CofreDaSelfie}, com a chave própria `WHATSAPP_CRYPTO_KEY` (64 hexadecimais).
 *
 * Blob: `BJWA` (4 bytes) + versão da chave (1 byte) + nonce (24 bytes) + XChaCha20-Poly1305-IETF do token, guardado em
 * base64. Dados associados: o cabeçalho e `|escritorio:{id}|whatsapp:{phone_number_id}`: o token de um escritório não
 * abre como se fosse de outro, nem de outro número. Troca da chave: entra a versão nova sem apagar a antiga.
 */
final readonly class CofreDoWhatsapp
{
    public const VERSAO = 1;
    private const MARCA = 'BJWA';
    private const CABECALHO = 5;

    public function __construct(
        #[Autowire(env: 'default::WHATSAPP_CRYPTO_KEY')]
        #[\SensitiveParameter]
        private ?string $chaveEmHex,
    ) {
    }

    public function configurado(): bool
    {
        return 1 === preg_match('/^[0-9a-fA-F]{64}\z/', (string) $this->chaveEmHex);
    }

    /**
     * O token cifrado (base64) para gravar em {@see ConexaoWhatsapp::concluir()}.
     *
     * @throws WhatsappSemChave
     */
    public function cifrar(#[\SensitiveParameter] string $token, int $escritorioId, string $phoneNumberId): string
    {
        $chave = $this->chave();
        $cabecalho = self::MARCA . \chr(self::VERSAO);
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        try {
            $cifrado = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($token, $cabecalho . self::contexto($escritorioId, $phoneNumberId), $nonce, $chave);
        } finally {
            sodium_memzero($chave);
        }

        return base64_encode($cabecalho . $nonce . $cifrado);
    }

    /**
     * As credenciais para uma chamada à Meta em nome desta conexão.
     *
     * @throws TokenIlegivel    desconectada, outro escritório, outro número, byte trocado ou outra chave
     * @throws WhatsappSemChave
     */
    public function acessoDe(ConexaoWhatsapp $conexao): AcessoAMeta
    {
        $phoneNumberId = $conexao->getPhoneNumberId();
        $wabaId = $conexao->getWabaId();
        $blob = $conexao->getTokenCifrado();
        $escritorioId = $conexao->getTenant()->getId();
        if (null === $phoneNumberId || null === $wabaId || null === $blob || null === $escritorioId) {
            throw new TokenIlegivel();
        }

        return new AcessoAMeta($phoneNumberId, $wabaId, $this->decifrar($blob, $escritorioId, $phoneNumberId));
    }

    /** @throws TokenIlegivel|WhatsappSemChave */
    public function decifrar(string $blob, int $escritorioId, string $phoneNumberId): string
    {
        $bruto = base64_decode($blob, true);
        $minimo = self::CABECALHO + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
        $cabecalho = self::MARCA . \chr(self::VERSAO);
        if (false === $bruto || \strlen($bruto) < $minimo || !str_starts_with($bruto, $cabecalho)) {
            throw new TokenIlegivel();
        }
        $nonce = substr($bruto, self::CABECALHO, \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $chave = $this->chave();
        try {
            $token = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($bruto, self::CABECALHO + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
                $cabecalho . self::contexto($escritorioId, $phoneNumberId),
                $nonce,
                $chave,
            );
        } finally {
            sodium_memzero($chave);
        }

        return \is_string($token) ? $token : throw new TokenIlegivel();
    }

    private function chave(): string
    {
        if (!$this->configurado()) {
            throw new WhatsappSemChave();
        }

        return (string) hex2bin((string) $this->chaveEmHex);
    }

    private static function contexto(int $escritorioId, string $phoneNumberId): string
    {
        return sprintf('|escritorio:%d|whatsapp:%s', $escritorioId, $phoneNumberId);
    }
}
