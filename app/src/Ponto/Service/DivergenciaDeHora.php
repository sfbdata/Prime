<?php

declare(strict_types=1);

namespace App\Ponto\Service;

/**
 * A divergência entre a hora do aparelho e a hora ancorada no servidor, na batida guardada sem internet (spec
 * `docs/specs/ponto-gps-melhor-leitura.md` §4.2): lida por {@see EnvioDaBatida} e registrada na trilha do Ponto pelo
 * controller quando a batida é gravada (§4.3). Nunca recusa e não muda a resposta ao aparelho.
 *
 * As horas ficam em milissegundos desde a época, como vieram do aparelho. `caso` é o da tabela da spec: H1 (o aparelho
 * corrigido bate com a ancorada, mas o relógio dele estava errado desde a abertura), H2 (o relógio do aparelho foi
 * atrasado depois da abertura) ou H3 (o aparelho corrigido está à frente da ancorada: relógio adiantado, ou o tempo
 * decorrido parou com o aparelho dormindo). `valeu` diz qual hora virou a hora da batida, e `momentoMs` é essa hora:
 * no H1, a maior entre a corrigida e a ancorada (`corrigida` quando a corrigida passa da ancorada); no H2, a ancorada;
 * no H3, a do aparelho.
 */
final readonly class DivergenciaDeHora
{
    public const CASO_H1 = 'H1';
    public const CASO_H2 = 'H2';
    public const CASO_H3 = 'H3';

    public const VALEU_ANCORADA = 'ancorada';
    public const VALEU_APARELHO = 'aparelho';
    public const VALEU_CORRIGIDA = 'corrigida';

    public function __construct(
        public int $horaAparelhoMs,
        public int $horaAncoradaMs,
        public int $deslocamentoMs,
        public string $caso,
        public string $valeu,
        public int $momentoMs,
    ) {
    }

    /** Quanto o relógio do aparelho estava à frente (positivo) ou atrás (negativo) da hora ancorada, em segundos. */
    public function diferencaDoAparelhoEmSegundos(): int
    {
        return (int) round(($this->horaAparelhoMs - $this->horaAncoradaMs) / 1000);
    }

    /** O mesmo, com o relógio do aparelho trazido para a hora do servidor pelo deslocamento medido na abertura. */
    public function diferencaCorrigidaEmSegundos(): int
    {
        return (int) round(($this->horaAparelhoMs + $this->deslocamentoMs - $this->horaAncoradaMs) / 1000);
    }

    public function horaAparelho(): \DateTimeImmutable
    {
        return self::instante($this->horaAparelhoMs);
    }

    public function horaAncorada(): \DateTimeImmutable
    {
        return self::instante($this->horaAncoradaMs);
    }

    /** A hora que virou a hora da batida, antes dos limites da chegada (§4.2). */
    public function momento(): \DateTimeImmutable
    {
        return self::instante($this->momentoMs);
    }

    /** Quanto o relógio do aparelho estava à frente (positivo) ou atrás (negativo) da hora escolhida, em segundos. */
    public function diferencaDoAparelhoParaOMomentoEmSegundos(): int
    {
        return (int) round(($this->horaAparelhoMs - $this->momentoMs) / 1000);
    }

    /** O epoch em milissegundos no fuso padrão do PHP (o mesmo de {@see EnvioDaBatida}). */
    private static function instante(int $ms): \DateTimeImmutable
    {
        $segundos = intdiv($ms, 1000);
        $resto = $ms % 1000;
        if ($resto < 0) {
            $segundos--;
            $resto += 1000;
        }
        $instante = \DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', $segundos, $resto * 1000));
        if ($instante === false) {
            throw new \LogicException(sprintf('Hora em milissegundos ilegível: %d.', $ms));
        }

        return $instante->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
