<?php

declare(strict_types=1);

namespace App\Integracao\Service;

use App\Integracao\Entity\EventoDaIntegracaoFinblue;
use App\Integracao\Entity\IntegracaoFinblue;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O "Histórico da integração" do modal (desenho bj-config.js: até 8 linhas, da mais nova para a mais antiga, "data ·
 * frase (quem)"), lido do registro de auditoria da integração (decisão do Samuel, 02/12/2026: sem tabela de evento).
 *
 * Cada linha da auditoria traz o `ultimoEvento` gravado (na criação, em `after`; na alteração, em `changes`) e a hora
 * em `ultimoEventoEm`. O código que venceu sem uso não grava nada (o vencimento é só a hora passar): a linha
 * "Código de vínculo expirou sem uso" nasce aqui, na hora do vencimento, quando depois do código gerado nada aconteceu
 * dentro dos 10 minutos. Quem agiu é a pessoa da auditoria; sem pessoa, foi o FinBlue.
 */
final class HistoricoDaIntegracaoFinblue
{
    public const MAXIMO = 8;
    private const CHAVE = 'menu.usuario.configuracoes.finblue.historico.';
    private const EXPIROU = 'codigo_expirou';

    public function __construct(
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @param list<array{changes: ?string, created_at: string, actor: ?string}> $linhas da mais nova para a mais antiga
     *
     * @return list<array{em: string, texto: string}>
     */
    public function montar(array $linhas, \DateTimeImmutable $agora): array
    {
        $eventos = $this->comVencimentos(array_reverse($this->eventos($linhas)), $agora);
        $recentes = array_slice(array_reverse($eventos), 0, self::MAXIMO);

        return array_map(fn (array $e): array => [
            'em' => self::dataEHora($e['em']),
            'texto' => $this->frase($e['evento'], $e['quem']),
        ], $recentes);
    }

    public static function dataEHora(\DateTimeImmutable $instante): string
    {
        return $instante->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d/m/Y, H:i');
    }

    /**
     * @param list<array{changes: ?string, created_at: string, actor: ?string}> $linhas
     *
     * @return list<array{evento: string, em: \DateTimeImmutable, quem: ?string}>
     */
    private function eventos(array $linhas): array
    {
        $eventos = [];
        foreach ($linhas as $linha) {
            $diff = json_decode((string) $linha['changes'], true)['diff'] ?? [];
            $evento = self::campo($diff, 'ultimoEvento');
            if (!is_string($evento) || EventoDaIntegracaoFinblue::tryFrom($evento) === null) {
                continue;
            }
            $em = self::campo($diff, 'ultimoEventoEm');
            $eventos[] = ['evento' => $evento, 'em' => new \DateTimeImmutable(is_string($em) ? $em : $linha['created_at']), 'quem' => $linha['actor']];
        }

        return $eventos;
    }

    /** @param array<string, mixed> $diff */
    private static function campo(array $diff, string $nome): mixed
    {
        return $diff['changes'][$nome]['to'] ?? $diff['after'][$nome] ?? null;
    }

    /**
     * @param list<array{evento: string, em: \DateTimeImmutable, quem: ?string}> $cronologicos
     *
     * @return list<array{evento: string, em: \DateTimeImmutable, quem: ?string}>
     */
    private function comVencimentos(array $cronologicos, \DateTimeImmutable $agora): array
    {
        $saida = [];
        foreach ($cronologicos as $i => $evento) {
            $saida[] = $evento;
            if ($evento['evento'] !== EventoDaIntegracaoFinblue::CodigoGerado->value) {
                continue;
            }
            $vence = $evento['em']->modify(IntegracaoFinblue::VALIDADE_DO_CODIGO);
            $seguinte = $cronologicos[$i + 1] ?? null;
            if ($seguinte === null ? $agora >= $vence : $seguinte['em'] > $vence) {
                $saida[] = ['evento' => self::EXPIROU, 'em' => $vence, 'quem' => null];
            }
        }

        return $saida;
    }

    private function frase(string $evento, ?string $quem): string
    {
        if ($evento === self::EXPIROU) {
            return $this->tradutor->trans(self::CHAVE . self::EXPIROU);
        }
        $nome = $quem !== null && trim($quem) !== '' ? $quem : $this->tradutor->trans(self::CHAVE . 'finblue');

        return $this->tradutor->trans(self::CHAVE . $evento, ['quem' => $nome]);
    }
}
