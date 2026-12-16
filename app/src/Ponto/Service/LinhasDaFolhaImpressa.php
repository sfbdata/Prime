<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Ponto\DTO\IntervalosDaFolha;
use App\Ponto\DTO\LinhaDaFolhaImpressa;
use App\Ponto\Entity\JustificativaPonto;

/**
 * Das linhas do {@see FolhaPontoBuilder} para o que a folha em PDF desenha (spec ponto-desenho-0811, E16, P35 e seção 8;
 * desenho 16 L606 a L630 e L667 a L693). Só formata e conta o que o motor da folha já decidiu: nenhuma regra de saldo
 * mora aqui.
 *
 * As observações do dia seguem a ordem do desenho (L622), unidas por " · ": os ajustes da batida (E10, decisão 20:
 * "<Batida> ajustada em dd/mm/aaaa", na ordem Entrada, Repouso, Retorno e Saída), "Feriado: <nome>", "Horário fora de
 * sequência: revisar" OU "Registro incompleto", e cada justificativa do dia: "<Tipo>" (abonada, com o horário do abono parcial, decisão 7), "<Tipo>: em análise" e
 * "<Tipo>: recusada". Ficam fora, como o desenho: "a conferir", "registro em outro escritório" e as marcas de home
 * office, sem internet e trabalho externo.
 *
 * A folha limpa (16/12/2026) desenha só o feriado e as justificativas (`observacaoLimpa`). A observação inteira continua
 * montada igual: é dela que sai a impressão dos registros, que diz se a folha mudou depois do aceite.
 *
 * "Fora de sequência" é a regra da célula "Saldo dia" da tela (`ponto/_folha_saldo_dia.html.twig`): um horário menor
 * que o anterior que existe. As duas ficam iguais (teste de paridade). A marca "incompleto" da linha é a do dia que
 * mostra "Registro incompleto": o motor marca também o dia com as quatro batidas e um par invertido, que aqui mostra
 * "Horário fora de sequência: revisar" e conta só como "a revisar" (desenho L616, L618 e L626).
 *
 * O reconhecimento facial do dia (M19.1) é a última coluna: "Sim", "Não (Entrada, Saída)" com as batidas sem a facial,
 * ou vazio sem batida com facial ({@see self::textoDoFacial()}, o mesmo texto do XLSX), com a legenda do vazio abaixo
 * da tabela ({@see self::LEGENDA_DO_FACIAL}).
 *
 * O feriado é o de TODO dia de feriado do mês (desenho L612, L622 e L678), que quem monta a folha passa em
 * `$feriadosDoMes`: o motor só marca o feriado no dia que ele apura (com jornada, não futuro, depois do início da
 * contagem). As horas continuam as do motor.
 */
final class LinhasDaFolhaImpressa
{
    public const FORA_DE_SEQUENCIA = 'Horário fora de sequência: revisar';
    public const INCOMPLETO = 'Registro incompleto';
    public const SEPARADOR = ' · ';
    public const FERIADO_SEM_BATIDA = 'FERIADO';
    /** O título da coluna do reconhecimento facial e a legenda do vazio (M19.1), no PDF e no XLSX. */
    public const TITULO_DO_FACIAL = 'Reconhecimento facial';
    public const LEGENDA_DO_FACIAL = 'Reconhecimento facial vazio: sem reconhecimento facial.';
    public const FACIAL_SIM = 'Sim';
    public const FACIAL_NAO = 'Não';
    /**
     * As iniciais das batidas sem a facial, no PDF, quando os nomes inteiros não cabem na coluna ("Não (E, S)"; o
     * Repouso é o "I" do início do intervalo, porque o "R" é do Retorno), e a legenda delas, abaixo da tabela do PDF.
     */
    public const INICIAIS_DAS_BATIDAS = ['entrada' => 'E', 'repouso' => 'I', 'retorno' => 'R', 'saida' => 'S'];
    public const LEGENDA_DAS_INICIAIS = 'Iniciais das batidas: E = Entrada, I = Repouso (início do intervalo), R = Retorno, S = Saída.';

    private const BATIDAS = ['entrada', 'repouso', 'retorno', 'saida'];
    /** Os rótulos das batidas do desenho (`TIPOS`, L400), na ordem em que os ajustes aparecem na observação. */
    private const NOMES_DAS_BATIDAS = ['entrada' => 'Entrada', 'repouso' => 'Repouso', 'retorno' => 'Retorno', 'saida' => 'Saída'];
    private const SEMANA = [1 => 'Segunda', 2 => 'Terça', 3 => 'Quarta', 4 => 'Quinta', 5 => 'Sexta', 6 => 'Sábado', 7 => 'Domingo'];
    private const UM_DIA = 86400;

    /**
     * @param array<int, array<string, mixed>> $linhas         as de `FolhaPontoBuilder::buildRows`, um dia por linha
     * @param JustificativaPonto[]             $justificativas todas as do mês, na ordem da consulta (id crescente no dia)
     * @param array<string, string>            $feriadosDoMes  'AAAA-MM-DD' => o nome do feriado, em todo dia de feriado
     *
     * @return list<LinhaDaFolhaImpressa>
     */
    public function imprimir(array $linhas, array $justificativas, array $feriadosDoMes = []): array
    {
        $porDia = [];
        foreach ($justificativas as $justificativa) {
            $porDia[$justificativa->getData()?->format('Y-m-d') ?? ''][] = $justificativa;
        }

        return array_values(array_map(fn (array $linha): LinhaDaFolhaImpressa => $this->linha($linha, $porDia[(string) $linha['chaveDia']] ?? [], $feriadosDoMes[(string) $linha['chaveDia']] ?? null), $linhas));
    }

    /**
     * @param array<string, mixed>     $linha
     * @param list<JustificativaPonto> $justificativasDoDia
     * @param ?string                  $feriadoDoDia        o nome do feriado do dia; sem ele, o que o motor marcou
     */
    public function linha(array $linha, array $justificativasDoDia, ?string $feriadoDoDia = null): LinhaDaFolhaImpressa
    {
        $fora = self::foraDeSequencia($linha);
        $batidas = self::batidas($linha);
        $feriado = $feriadoDoDia ?? (empty($linha['isFeriado']) ? null : (string) ($linha['nomeFeriado'] ?? ''));
        $semBatida = $feriado !== null && !self::temBatida($linha);
        $ajustes = $this->ajustesDoDia($linha);
        $doFeriado = $feriado === null ? [] : ['Feriado: ' . $feriado];
        $dasJustificativas = array_map(self::textoDaJustificativa(...), $justificativasDoDia);

        return new LinhaDaFolhaImpressa(
            (string) $linha['chaveDia'],
            sprintf('%02d', (int) $linha['diaMes']),
            $semBatida ? self::FERIADO_SEM_BATIDA : self::semana((string) $linha['chaveDia']),
            $semBatida,
            $batidas,
            self::horas($linha['minutosTrabalhadosDia'] ?? null),
            self::extras($linha['saldoDia'] ?? null),
            self::saldo(self::saldoDoMes($linha)),
            (self::saldoDoMes($linha) ?? 0) < 0,
            implode(self::SEPARADOR, [...$ajustes, ...$doFeriado, ...self::pendencia($linha, $fora), ...$dasJustificativas]),
            $fora,
            !$fora && !empty($linha['registroIncompleto']),
            $feriado,
            array_map(static fn (JustificativaPonto $justificativa): string => (string) $justificativa->getStatus(), $justificativasDoDia),
            implode(self::SEPARADOR, $ajustes),
            self::textoDoFacial($linha),
            implode(self::SEPARADOR, [...$doFeriado, ...$dasJustificativas]),
        );
    }

    /**
     * O reconhecimento facial do dia no PDF e no XLSX (M19.1): "Sim"; "Não (<Batidas>)" com as batidas sem a facial, na
     * ordem Entrada, Repouso, Retorno e Saída ("Não (Saída)", "Não (Entrada, Saída)"); vazio sem batida com facial. Lê
     * `facial` e `facialPorBatida` da linha do {@see FolhaPontoBuilder}; a linha sem elas (de antes da coluna) fica vazia.
     *
     * @param array<string, mixed> $linha
     */
    public static function textoDoFacial(array $linha): string
    {
        $facial = $linha['facial'] ?? null;
        if ($facial === FolhaPontoBuilder::FACIAL_SIM) {
            return self::FACIAL_SIM;
        }
        if ($facial !== FolhaPontoBuilder::FACIAL_NAO) {
            return '';
        }
        $porBatida = is_array($linha['facialPorBatida'] ?? null) ? $linha['facialPorBatida'] : [];
        $semFacial = [];
        foreach (self::NOMES_DAS_BATIDAS as $campo => $nome) {
            if (($porBatida[$campo] ?? null) === false) {
                $semFacial[] = $nome;
            }
        }

        return $semFacial === [] ? self::FACIAL_NAO : self::FACIAL_NAO . ' (' . implode(', ', $semFacial) . ')';
    }

    /**
     * O texto do facial com as iniciais das batidas no lugar dos nomes ("Não (Entrada, Saída)" vira "Não (E, S)"), para
     * a coluna do PDF quando os nomes inteiros não cabem. "Sim", "Não" e o vazio voltam iguais. Os dados assinados
     * guardam sempre o texto inteiro ({@see LinhaDaFolhaImpressa::paraAImpressao()}).
     */
    public static function facialComIniciais(string $texto): string
    {
        $prefixo = self::FACIAL_NAO . ' (';
        if (!str_starts_with($texto, $prefixo) || !str_ends_with($texto, ')')) {
            return $texto;
        }
        $porNome = [];
        foreach (self::NOMES_DAS_BATIDAS as $campo => $nome) {
            $porNome[$nome] = self::INICIAIS_DAS_BATIDAS[$campo];
        }
        $nomes = explode(', ', substr($texto, strlen($prefixo), -1));

        return $prefixo . implode(', ', array_map(static fn (string $nome): string => $porNome[$nome] ?? $nome, $nomes)) . ')';
    }

    /**
     * O "Saldo mês" da linha. No dia em andamento (hoje sem saída, E17) o motor não fecha o acumulado e grava o de
     * até ontem; a folha impressa mostra esse, como a tela (desenho L157). No dia 1º não há nenhum: célula vazia.
     *
     * @param array<string, mixed> $linha
     */
    private static function saldoDoMes(array $linha): ?int
    {
        $acumulado = $linha['saldoAcumulado'] ?? $linha['saldoAcumuladoAteOntem'] ?? null;

        return $acumulado === null ? null : (int) $acumulado;
    }

    /**
     * O quadro "CONTROLE DE INTERVALOS" (L689 a L693), com as regras do desenho: o intervalo do dia completo abaixo do
     * mínimo, o descanso desde a saída do dia anterior abaixo do mínimo (o dia fora de sequência não entra), a maior
     * sequência de dias com batida, os feriados com horas e os fins de semana com batida.
     *
     * @param array<int, array<string, mixed>> $linhas
     */
    public function intervalos(array $linhas, int $minimoIntrajornada, int $minimoInterjornada): IntervalosDaFolha
    {
        return new IntervalosDaFolha(
            $minimoIntrajornada,
            $this->diasDeIntrajornada($linhas, $minimoIntrajornada),
            $minimoInterjornada,
            $this->diasDeInterjornada($linhas, $minimoInterjornada),
            $this->maiorSequencia($linhas),
            count(array_filter($linhas, static fn (array $linha): bool => !empty($linha['isFeriado']) && ($linha['minutosTrabalhadosDia'] ?? 0) > 0)),
            count(array_filter($linhas, static fn (array $linha): bool => !empty($linha['fimSemana']) && self::temBatida($linha))),
        );
    }

    /**
     * Um horário menor que o anterior que existe (a regra da célula "Saldo dia" da tela e do `ruim` do desenho, L621).
     *
     * @param array<string, mixed> $linha
     */
    public static function foraDeSequencia(array $linha): bool
    {
        $anterior = null;
        foreach (self::BATIDAS as $campo) {
            $hora = (string) ($linha[$campo] ?? '');
            if ($hora === '') {
                continue;
            }
            if ($anterior !== null && strcmp($hora, $anterior) < 0) {
                return true;
            }
            $anterior = $hora;
        }

        return false;
    }

    /**
     * A pendência do dia na observação inteira: fora de sequência vence o registro incompleto.
     *
     * @param array<string, mixed> $linha
     *
     * @return list<string>
     */
    private static function pendencia(array $linha, bool $fora): array
    {
        if ($fora) {
            return [self::FORA_DE_SEQUENCIA];
        }

        return empty($linha['registroIncompleto']) ? [] : [self::INCOMPLETO];
    }

    /**
     * Os ajustes do dia (E10; decisão 20 da E16): "<Batida> ajustada em dd/mm/aaaa" de cada batida efetiva ajustada,
     * a primeira das observações (L622), na ordem Entrada, Repouso, Retorno e Saída. A data é a do ajuste, a mesma da
     * marca "*" da tela; lida das chaves `{tipo}Ajuste` da linha (`FolhaPontoBuilder::ajusteDe`), nula na batida como
     * foi batida.
     *
     * @param array<string, mixed> $linha
     *
     * @return list<string>
     */
    private function ajustesDoDia(array $linha): array
    {
        $ajustes = [];
        foreach (self::NOMES_DAS_BATIDAS as $campo => $nome) {
            $ajuste = $linha[$campo . 'Ajuste'] ?? null;
            if (is_array($ajuste) && isset($ajuste['em'])) {
                $ajustes[] = $nome . ' ajustada em ' . $ajuste['em'];
            }
        }

        return $ajustes;
    }

    private static function textoDaJustificativa(JustificativaPonto $justificativa): string
    {
        $tipo = $justificativa->getLabelTipo() ?? 'Justificativa';

        return match ($justificativa->getStatus()) {
            'abonado'  => $tipo . self::abonoParcial($justificativa),
            'pendente' => $tipo . ': em análise',
            default    => $tipo . ': recusada',
        };
    }

    /** " (parcial: 09:00 às 12:00)" (decisão 7: o horário do abono parcial é função do sistema e fica). */
    private static function abonoParcial(JustificativaPonto $justificativa): string
    {
        $inicio = $justificativa->getHoraInicioAbono();
        $fim = $justificativa->getHoraFimAbono();
        if (!$justificativa->isAbonoParcial() || $inicio === null || $fim === null) {
            return '';
        }

        return sprintf(' (parcial: %s às %s)', $inicio->format('H:i'), $fim->format('H:i'));
    }

    /**
     * @param array<int, array<string, mixed>> $linhas
     *
     * @return list<string>
     */
    private function diasDeIntrajornada(array $linhas, int $minimo): array
    {
        $dias = [];
        foreach ($linhas as $linha) {
            $completo = !in_array('', self::batidas($linha), true);
            if ($completo && !self::foraDeSequencia($linha) && self::segundos($linha['retorno']) - self::segundos($linha['repouso']) < $minimo * 60) {
                $dias[] = sprintf('%02d', (int) $linha['diaMes']);
            }
        }

        return $dias;
    }

    /**
     * O descanso entre a saída de um dia e a entrada do dia seguinte (L624): só entre dias vizinhos, e nenhum dos dois
     * fora de sequência.
     *
     * @param array<int, array<string, mixed>> $linhas
     *
     * @return list<string>
     */
    private function diasDeInterjornada(array $linhas, int $minimo): array
    {
        $dias = [];
        $saidaAnterior = null;
        foreach ($linhas as $linha) {
            $fora = self::foraDeSequencia($linha);
            $entrada = (string) ($linha['entrada'] ?? '');
            if (!$fora && $saidaAnterior !== null && $entrada !== '' && self::UM_DIA - $saidaAnterior + self::segundos($entrada) < $minimo * 60) {
                $dias[] = sprintf('%02d', (int) $linha['diaMes']);
            }
            $saida = (string) ($linha['saida'] ?? '');
            $saidaAnterior = !$fora && $saida !== '' ? self::segundos($saida) : null;
        }

        return $dias;
    }

    /** @param array<int, array<string, mixed>> $linhas */
    private function maiorSequencia(array $linhas): int
    {
        $maior = 0;
        $sequencia = 0;
        foreach ($linhas as $linha) {
            $sequencia = self::temBatida($linha) ? $sequencia + 1 : 0;
            $maior = max($maior, $sequencia);
        }

        return $maior;
    }

    /**
     * @param array<string, mixed> $linha
     *
     * @return list<string>
     */
    private static function batidas(array $linha): array
    {
        return array_map(static fn (string $campo): string => substr((string) ($linha[$campo] ?? ''), 0, 5), self::BATIDAS);
    }

    /** @param array<string, mixed> $linha */
    private static function temBatida(array $linha): bool
    {
        return implode('', self::batidas($linha)) !== '';
    }

    private static function semana(string $data): string
    {
        return self::SEMANA[(int) (new \DateTimeImmutable($data))->format('N')];
    }

    private static function segundos(mixed $hora): int
    {
        $partes = array_map('intval', explode(':', (string) $hora)) + [0, 0, 0];

        return $partes[0] * 3600 + $partes[1] * 60 + $partes[2];
    }

    /** Horas do dia; vazio quando o dia não tem conta (o dia futuro, seção 8 da spec). */
    private static function horas(mixed $minutos): string
    {
        return $minutos === null ? '' : self::hhmm((int) $minutos);
    }

    private static function extras(mixed $saldoDoDia): string
    {
        return $saldoDoDia === null ? '' : self::hhmm(max(0, (int) $saldoDoDia));
    }

    private static function saldo(mixed $acumulado): string
    {
        return $acumulado === null ? '' : ((int) $acumulado < 0 ? '-' : '+') . self::hhmm((int) $acumulado);
    }

    /** "7:20", o `fHm` do desenho (L603) e o formato do PDF de hoje. */
    private static function hhmm(int $minutos): string
    {
        $absoluto = abs($minutos);

        return sprintf('%d:%02d', intdiv($absoluto, 60), $absoluto % 60);
    }
}
