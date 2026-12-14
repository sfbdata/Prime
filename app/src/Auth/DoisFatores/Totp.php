<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use OTPHP\TOTP as Otp;
use ParagonIE\ConstantTime\Base32;
use Psr\Clock\ClockInterface;

/**
 * Código de seis dígitos que muda a cada 30 s (TOTP, RFC 6238, SHA-1), o mesmo dos aplicativos autenticadores.
 * Portado do Med (spec duas-etapas, "Núcleo"). Aceita o passo anterior e o seguinte (relógio do celular um pouco
 * fora) e nunca um passo igual ou anterior ao último já usado: o mesmo código não entra duas vezes.
 */
final class Totp
{
    public const PERIODO = 30;
    public const EMISSOR = 'BlueJus';
    private const BYTES_DO_SEGREDO = 20;
    private const DIGITOS = 6;

    public function __construct(
        private readonly ClockInterface $relogio,
    ) {
    }

    /** Segredo novo em base32: 20 bytes, 32 letras. */
    public function novoSegredo(): string
    {
        return Base32::encodeUpperUnpadded(random_bytes(self::BYTES_DO_SEGREDO));
    }

    /** O endereço de configuração (`otpauth://`) que o aplicativo lê. */
    public function endereco(#[\SensitiveParameter] string $segredo, string $email): string
    {
        return \sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode(self::EMISSOR),
            rawurlencode($email),
            $segredo,
            rawurlencode(self::EMISSOR),
            self::DIGITOS,
            self::PERIODO,
        );
    }

    /** Passo do código aceito, ou null. Espaços e outros sinais no meio do código não atrapalham. */
    public function conferir(#[\SensitiveParameter] string $segredo, string $digitado, ?int $ultimoPassoUsado): ?int
    {
        $codigo = preg_replace('/\D/', '', $digitado) ?? '';
        if (self::DIGITOS !== \strlen($codigo)) {
            return null;
        }

        $otp = Otp::createFromSecret($segredo, $this->relogio);
        $agora = intdiv($this->relogio->now()->getTimestamp(), self::PERIODO);
        $aceito = null;
        // Confere os três passos sempre, sem parar no primeiro: o tempo não conta qual deles bateu. Vale o mais novo
        // que bater, para o passo guardado como usado nunca ficar atrás do código aceito.
        foreach ([$agora - 1, $agora, $agora + 1] as $passo) {
            $bateu = hash_equals($otp->at($passo * self::PERIODO), $codigo);
            if ($bateu && (null === $ultimoPassoUsado || $passo > $ultimoPassoUsado)) {
                $aceito = $passo;
            }
        }

        return $aceito;
    }

    /** Código de um instante, para os testes. */
    public function codigoEm(#[\SensitiveParameter] string $segredo, int $timestamp): string
    {
        return Otp::createFromSecret($segredo, $this->relogio)->at($timestamp);
    }
}
