<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Whatsapp\Repository\RegistroExportadoDoWhatsappRepository;

/**
 * O código de validação do registro exportado: `WA-<ano>-<8 caracteres>`. O ano é o da emissão no horário de Brasília;
 * os 8 caracteres saem de `random_bytes` no alfabeto do selo do Ponto (sem 0, 1, I e O, que se confundem ao digitar):
 * 32 símbolos, então cada byte com `& 31` dá um símbolo sem viés. Repete enquanto o código já existir; o índice único
 * do banco é a garantia final.
 */
final class CodigoDoRegistroExportado
{
    public const ALFABETO = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const FORMATO = '/^WA-\d{4}-[A-HJ-NP-Z2-9]{8}$/';
    public const TENTATIVAS = 10;
    private const FUSO = 'America/Sao_Paulo';

    /** @var \Closure(int): string */
    private readonly \Closure $aleatorio;

    /** @param (\Closure(int): string)|null $aleatorio a fonte dos bytes; o padrão é `random_bytes` (o teste troca) */
    public function __construct(
        private readonly RegistroExportadoDoWhatsappRepository $registros,
        ?\Closure $aleatorio = null,
    ) {
        $this->aleatorio = $aleatorio ?? static fn (int $quantos): string => random_bytes($quantos);
    }

    public function novo(\DateTimeImmutable $emitidoEm): string
    {
        $ano = $emitidoEm->setTimezone(new \DateTimeZone(self::FUSO))->format('Y');
        for ($tentativa = 0; $tentativa < self::TENTATIVAS; ++$tentativa) {
            $codigo = 'WA-' . $ano . '-' . $this->sorteio();
            if (!$this->registros->existeCodigo($codigo)) {
                return $codigo;
            }
        }

        throw new \RuntimeException('Não foi possível gerar um código de validação livre.');
    }

    /** O que a pessoa digitou, pronto para buscar: sem espaços nas pontas e em maiúsculas; null fora do formato. */
    public static function normalizar(string $digitado): ?string
    {
        $codigo = strtoupper(trim($digitado));

        return 1 === preg_match(self::FORMATO, $codigo) ? $codigo : null;
    }

    private function sorteio(): string
    {
        $bytes = ($this->aleatorio)(8);
        $saida = '';
        for ($i = 0; $i < 8; ++$i) {
            $saida .= self::ALFABETO[\ord($bytes[$i]) & 31];
        }

        return $saida;
    }
}
