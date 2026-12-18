<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

/**
 * A versão do aceite dos termos do WhatsApp gravada em `aceite_termo.versao` (decisão A21 do Coordenador, spec
 * whatsapp-api-oficial-1812): a versão base dos termos do desenho mais o escritório, `whatsapp-v1.0-17-12-2026-e{id}`.
 *
 * O escritório entra na versão porque o índice único do aceite é usuário + versão + origem: sem ele, o primário que já
 * aceitou num escritório não conseguiria aceitar no outro. Só esta classe monta e lê esse texto.
 */
final readonly class VersaoDoAceiteDoWhatsapp
{
    /** "Termos BlueJus WhatsApp v1.0 · 17/12/2026" do desenho, no formato curto. */
    public const BASE_VIGENTE = 'whatsapp-v1.0-17-12-2026';

    /** Tamanho da coluna `aceite_termo.versao`. */
    public const TAMANHO_MAXIMO = 40;

    private const FORMATO = '/^(whatsapp-v\d+\.\d+-\d{2}-\d{2}-\d{4})-e([1-9]\d*)\z/';

    private function __construct(
        public string $base,
        public int $escritorioId,
    ) {
    }

    /** A versão vigente para o escritório. */
    public static function vigente(int $escritorioId): self
    {
        if ($escritorioId < 1) {
            throw new \InvalidArgumentException('O escritório do aceite precisa de id.');
        }

        return new self(self::BASE_VIGENTE, $escritorioId);
    }

    /** Lê uma versão gravada; devolve null se o texto não é uma versão do aceite do WhatsApp. */
    public static function ler(string $versao): ?self
    {
        if (preg_match(self::FORMATO, $versao, $partes) !== 1) {
            return null;
        }

        return new self($partes[1], (int) $partes[2]);
    }

    public function texto(): string
    {
        $texto = sprintf('%s-e%d', $this->base, $this->escritorioId);
        if (\strlen($texto) > self::TAMANHO_MAXIMO) {
            throw new \LengthException('A versão do aceite do WhatsApp não cabe na coluna.');
        }

        return $texto;
    }

    public function ehVigente(): bool
    {
        return $this->base === self::BASE_VIGENTE;
    }
}
