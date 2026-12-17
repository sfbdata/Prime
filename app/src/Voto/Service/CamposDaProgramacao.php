<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lê do formulário os campos de horário e de grupos, iguais na etapa "Regras e prazo" (para todas as pautas) e em cada
 * pauta: `abre_em`, `encerra_em` e `grupos`.
 */
final class CamposDaProgramacao
{
    /**
     * "Programados no horário": os dois horários são obrigatórios.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable} abertura e encerramento
     */
    public static function horario(Request $request): array
    {
        $abreEm = self::dataEHora($request, 'abre_em');
        $encerraEm = self::dataEHora($request, 'encerra_em');
        if (null === $abreEm || null === $encerraEm) {
            throw new OperacaoInvalidaNaAssembleiaException('Informe a abertura e o encerramento, ou deixe os dois vazios.');
        }

        return [$abreEm, $encerraEm];
    }

    /** @return list<string> separados por vírgula no campo; vazio = todos os grupos */
    public static function grupos(Request $request): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $request->request->get('grupos', ''))), static fn (string $g): bool => '' !== $g));
    }

    /** Campo `datetime-local` (AAAA-MM-DDTHH:MM) no fuso do servidor; vazio é nulo e outro formato é recusa. */
    private static function dataEHora(Request $request, string $campo): ?\DateTimeImmutable
    {
        $valor = trim((string) $request->request->get($campo, ''));
        if ('' === $valor) {
            return null;
        }
        $data = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $valor);
        if (false === $data || $data->format('Y-m-d\TH:i') !== $valor) {
            throw new OperacaoInvalidaNaAssembleiaException('Confira a data e a hora da programação.');
        }

        return $data;
    }
}
