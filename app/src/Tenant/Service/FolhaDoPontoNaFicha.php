<?php

declare(strict_types=1);

namespace App\Tenant\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\BatidaDesconsideradaOutput;
use App\Ponto\Entity\JornadaColaborador;
use App\Ponto\Entity\JornadaTenant;
use App\Ponto\Repository\FeriadoRepository;
use App\Ponto\Repository\JornadaColaboradorRepository;
use App\Ponto\Repository\JustificativaPontoRepository;
use App\Ponto\Repository\LancamentoHorasPagasRepository;
use App\Ponto\Repository\RegistroPontoRepository;
use App\Ponto\Service\AssinaturaComSelfie;
use App\Ponto\Service\EstadoDoAceiteDaFolha;
use App\Ponto\Service\FolhaPontoBuilder;
use App\Ponto\Service\InicioContagemResolver;

/**
 * O ponto da ficha do colaborador (abas Jornada, Batidas, Justificativas e Horas pagas da edição do colaborador,
 * desenho 20): a lista de competências, a folha do mês escolhido, as horas pagas, o saldo, a jornada, as
 * justificativas, os lançamentos, as desconsideradas e o selo do aceite. Saiu de `TenantController::editUserRole` sem
 * mudar regra (M8.2, etapa 3) para servir também a tela "Ver" do desligado, que mostra o histórico de ponto guardado
 * depois da saída. Quem chama já escopou o filtro de tenant no escritório da URL.
 */
final class FolhaDoPontoNaFicha
{
    public function __construct(
        private readonly RegistroPontoRepository $registros,
        private readonly FeriadoRepository $feriados,
        private readonly JustificativaPontoRepository $justificativas,
        private readonly LancamentoHorasPagasRepository $lancamentos,
        private readonly JornadaColaboradorRepository $jornadas,
        private readonly FolhaPontoBuilder $folhaPontoBuilder,
        private readonly InicioContagemResolver $inicioContagemResolver,
        private readonly EstadoDoAceiteDaFolha $estadoDoAceite,
        private readonly AssinaturaComSelfie $assinaturaComSelfie,
    ) {
    }

    /**
     * As variáveis do ponto que o template da ficha espera, com os mesmos nomes de antes.
     *
     * `mesCompetenciaPonto` e `anoCompetenciaPonto` alimentam SÓ o título do card ("Batidas de ponto - MM/AAAA"). Eram
     * preenchidas apenas dentro do `if` de "competência com batida"; agora que a ficha pode abrir num mês com LANÇAMENTO
     * e sem batida nenhuma (rescisão, afastamento), o card saía como "Batidas de ponto", sem mês, com a linha "Horas
     * pagas -10h00m" logo abaixo: dinheiro exibido sob um card que não diz de que competência é. A competência
     * selecionada é conhecida sempre, então o título passa a nomeá-la sempre.
     *
     * Bloco de totais do rodapé da folha (spec §7): o partial é o MESMO do /ponto do colaborador, e toda variável nova
     * tem de sair dos DOIS renders, senão o outro quebra. "Saldo do mês" = a conta do banco para a competência, sem as
     * horas pagas (E17), como a /ponto, o PDF e o XLSX: também na competência sem batida, em que a ficha não mostra
     * linha e as faltas contam. O bloco só aparece com horas pagas no mês, então o banco só é calculado nesse caso.
     * E10: as batidas que o gestor tirou da conta no mês, por dia, para a linha "Desconsideradas" (Restaurar).
     * E16, decisão 10: só o selo do aceite da folha do mês já fechado, sem o botão.
     * M16.1 (§5): a chave "Assinatura da folha com selfie e localização" da aba Jornada; null sem a liberação do Master.
     *
     * @param string $competenciaPedida o `?competencia=` da URL ('' quando não veio)
     *
     * @return array<string, mixed>
     */
    public function montar(User $user, Tenant $tenant, string $competenciaPedida): array
    {
        $jornada = $this->jornadas->findByUserETenant($user, $tenant);
        $jornadaTenant = $tenant->getJornadaTenant();
        $competenciasComRegistro = $this->competenciasDaFolha($user, $tenant);
        // Lista de competências que REALMENTE têm batida (ou batida desconsiderada, E10): só ela decide se a tabela é
        // montada. Guardada antes de qualquer injeção/mescla para não virar um proxy falso.
        $competenciasComBatida = array_column($competenciasComRegistro, 'valor');
        $competenciasComLancamento = $this->lancamentos->listarCompetenciasComLancamento($user, $tenant);
        $competenciaAtualPonto = (new \DateTimeImmutable())->format('Y-m');
        $competenciaSelecionada = $this->competenciaEscolhida($competenciaPedida, $competenciasComBatida, $competenciasComLancamento, $competenciaAtualPonto);
        [$anoSelecionado, $mesSelecionado] = array_map('intval', explode('-', $competenciaSelecionada));
        $horasPagasMinutosPonto = $this->folhaPontoBuilder->somarHorasPagasDaCompetencia($user, $tenant, $anoSelecionado, $mesSelecionado);

        return [
            'userHasCustomEscala'    => $jornada !== null && !$jornada->getBlocos()->isEmpty(),
            'assinaturaComSelfieNaJornada' => $this->assinaturaComSelfie->naAbaDaJornada($this->versaoDaChave($jornada, $user, $tenant), $tenant),
            'competenciasPonto'      => $this->competenciasParaSelecao($competenciasComRegistro, $competenciasComLancamento, $competenciaAtualPonto),
            'competenciaSelecionada' => $competenciaSelecionada,
            'folhaRowsPonto'         => in_array($competenciaSelecionada, $competenciasComBatida, true)
                ? $this->folhaDaCompetencia($user, $tenant, $anoSelecionado, $mesSelecionado, $jornadaTenant)
                : [],
            'mesCompetenciaPonto'    => $mesSelecionado,
            'anoCompetenciaPonto'    => $anoSelecionado,
            'horasPagasMinutosPonto' => $horasPagasMinutosPonto,
            'saldoMesMinutosPonto'   => $horasPagasMinutosPonto === 0 ? null : ($this->folhaPontoBuilder->saldosDoBancoPorCompetencia($user, $tenant, $this->feriados->findByTenant($tenant), $jornadaTenant, $this->inicioContagemResolver->resolver($user, $tenant))[$competenciaSelecionada] ?? 0) - $horasPagasMinutosPonto,
            'jornadaInfo'            => $this->jornadaInfo($jornada, $jornadaTenant),
            'justificativas'         => $this->justificativas->findByTenantUser($user, $tenant),
            'lancamentosHorasPagas'  => $this->lancamentos->listarPorUser($user, $tenant),
            'desconsideradasPorDia'  => BatidaDesconsideradaOutput::porDia($this->registros->desconsideradasDaCompetencia($user, $tenant, $anoSelecionado, $mesSelecionado)),
            'aceiteDaFolhaPonto'     => $competenciaSelecionada < $competenciaAtualPonto
                ? $this->estadoDoAceite->daCompetencia($tenant, $user, $anoSelecionado, $mesSelecionado)
                : null,
        ];
    }

    /**
     * O seletor só listava meses com BATIDA. Dois lançamentos de horas pagas ficavam inalcançáveis pelo dropdown (só
     * editando a URL na mão): o do mês corrente sem nenhuma batida ainda, e qualquer lançamento num mês PASSADO sem
     * batida nenhuma (ex.: ajuste retroativo). `listarCompetenciasComLancamento` cobre o segundo caso; o mês corrente
     * cobre o primeiro. A lista de opções mescla as três fontes, sem duplicar, mais recente primeiro: mesma ordem que o
     * `PontoController::index()` usa (mês corrente sempre no topo). As competências com batida ficam intocadas: só elas
     * decidem se a tabela é montada.
     *
     * @param list<array{valor: string, label: string, ano: int, mes: int}> $competenciasComRegistro
     * @param list<string>                                                $competenciasComLancamento
     *
     * @return list<array{valor: string, label: string}>
     */
    private function competenciasParaSelecao(array $competenciasComRegistro, array $competenciasComLancamento, string $competenciaAtualPonto): array
    {
        $competenciasParaSelecao = [];
        foreach ($competenciasComRegistro as $c) {
            $competenciasParaSelecao[$c['valor']] = $c['label'];
        }
        foreach ($competenciasComLancamento as $valorLancamento) {
            if (!isset($competenciasParaSelecao[$valorLancamento])) {
                [$anoLancamento, $mesLancamento] = array_map('intval', explode('-', $valorLancamento));
                $competenciasParaSelecao[$valorLancamento] = sprintf('%02d/%04d', $mesLancamento, $anoLancamento);
            }
        }
        if (!isset($competenciasParaSelecao[$competenciaAtualPonto])) {
            $competenciasParaSelecao[$competenciaAtualPonto] = (new \DateTimeImmutable())->format('m/Y');
        }
        krsort($competenciasParaSelecao);

        $competenciasPonto = [];
        foreach ($competenciasParaSelecao as $valor => $label) {
            $competenciasPonto[] = ['valor' => (string) $valor, 'label' => $label];
        }

        return $competenciasPonto;
    }

    /**
     * Mês em que a ficha ABRE quando não vem `?competencia=` na URL: o mais recente COM DADO (batida OU lançamento de
     * horas pagas). NÃO pode sair da lista de OPÇÕES, que recebe o mês corrente injetado só para ficar selecionável e,
     * depois do `krsort`, quase sempre o deixa no índice 0. Tirar o padrão de lá fazia a ficha de quem tem a última
     * batida em 03/2026 abrir em julho, vazia ("Não há batidas para a competência selecionada"): atinge afastado,
     * férias, desligado e todo dia 1º antes da primeira batida. O mês corrente só vira padrão quando ele PRÓPRIO é o
     * mais recente com dado, ou quando não há dado nenhum (colaborador recém-cadastrado).
     *
     * Só o FORMATO é validado (não mais o pertencimento à lista): o cálculo de horas pagas é seguro para qualquer
     * ano/mês (devolve zero) e a tabela fica vazia sem erro para uma competência sem batida. Exigir pertencimento fazia
     * a ficha SALTAR de mês sozinha ao excluir a última batida de uma competência (ela some da lista de "com batida" e
     * o `in_array` rejeitava o valor que o próprio redirect da exclusão mandava de volta). Formato inválido (ex.:
     * "julho", vindo de querystring adulterada) não pode chegar ao `explode`: sem hífen, o destructuring deixa o mês
     * `null` e estoura TypeError em `somarHorasPagasDaCompetencia`. Mesma validação de formato que o
     * `PontoController::index()` já faz antes de destructurar.
     *
     * @param list<string> $competenciasComBatida
     * @param list<string> $competenciasComLancamento
     */
    private function competenciaEscolhida(string $competenciaPedida, array $competenciasComBatida, array $competenciasComLancamento, string $competenciaAtualPonto): string
    {
        $competenciasComDado = array_unique(array_merge($competenciasComBatida, $competenciasComLancamento));
        rsort($competenciasComDado); // 'YYYY-MM' zero-padded: ordem lexicográfica == cronológica
        $competenciaSelecionada = $competenciaPedida === '' ? ($competenciasComDado[0] ?? $competenciaAtualPonto) : $competenciaPedida;

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $competenciaSelecionada)) {
            return $competenciaAtualPonto;
        }

        return $competenciaSelecionada;
    }

    /**
     * A folha da competência na ficha do colaborador. Cada dia usa a versão da jornada que valia nele
     * (spec ponto-jornada-vigencia §3.2) e, sem versão no dia, a do escritório: a jornada da folha da /ponto
     * e do banco de horas (E17, `FolhaPontoBuilder::jornadaDaFolha`).
     *
     * @return array<int, array<string, mixed>>
     */
    private function folhaDaCompetencia(User $user, Tenant $tenant, int $ano, int $mes, ?JornadaTenant $jornadaTenant): array
    {
        $batidas = $this->registros->findByUserAndCompetencia($user, $tenant, $ano, $mes);
        $inicioMes = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $ano, $mes));
        $fimMes = $inicioMes->modify('last day of this month')->setTime(23, 59, 59);

        return $this->folhaPontoBuilder->buildRows(
            $inicioMes,
            $fimMes,
            $batidas,
            true,
            false,
            $this->folhaPontoBuilder->jornadaDaFolha($user, $tenant),
            $this->feriados->findByTenant($tenant),
            $this->justificativas->findByUserAndCompetenciaIndexed($user, $tenant, $ano, $mes),
            $jornadaTenant,
            $this->inicioContagemResolver->resolver($user, $tenant),
        );
    }

    /**
     * Os meses da folha na ficha: os com batida efetiva e, desde a E10, os que só têm batida desconsiderada. O mês que
     * perdeu a última batida efetiva continua com folha, para a linha "Desconsideradas" do dia trazer o Restaurar; sem
     * ela, a batida tirada da conta ficava sem volta pela tela.
     *
     * @return list<array{valor: string, label: string, ano: int, mes: int}> do mais novo para o mais antigo
     */
    private function competenciasDaFolha(User $user, Tenant $tenant): array
    {
        $competencias = [];
        foreach ($this->registros->findCompetenciasComRegistroPorUsuario($user, $tenant) as $competencia) {
            $competencias[$competencia['valor']] = $competencia;
        }
        foreach ($this->registros->competenciasComDesconsideracao($user, $tenant) as $valor) {
            [$ano, $mes] = array_map('intval', explode('-', $valor));
            $competencias[$valor] ??= ['valor' => $valor, 'label' => sprintf('%02d/%04d', $mes, $ano), 'ano' => $ano, 'mes' => $mes];
        }
        krsort($competencias, SORT_STRING);

        return array_values($competencias);
    }

    /**
     * A versão que a chave da assinatura com selfie mostra: a que vale hoje ou, sem ela, a primeira agendada (a chave
     * grava em hoje e nas futuras, então quem só tem versão agendada vê a própria escolha ao recarregar).
     */
    private function versaoDaChave(?JornadaColaborador $vigenteHoje, User $user, Tenant $tenant): ?JornadaColaborador
    {
        return $vigenteHoje ?? $this->jornadas->historicoDe($user, $tenant)?->versoes()[0];
    }

    /** @return array{cargaHorariaSemanal: int, fonte: string}|null */
    private function jornadaInfo(?JornadaColaborador $jornada, ?JornadaTenant $jornadaTenant): ?array
    {
        if ($jornada !== null && !$jornada->getBlocos()->isEmpty()) {
            $carga = $jornada->getCargaHorariaSemanal()
                ?? $jornadaTenant?->getCargaHorariaSemanal()
                ?? 0;

            return ['cargaHorariaSemanal' => $carga, 'fonte' => 'personalizada'];
        }

        if ($jornadaTenant !== null && !$jornadaTenant->getBlocos()->isEmpty()) {
            return ['cargaHorariaSemanal' => $jornadaTenant->getCargaHorariaSemanal(), 'fonte' => 'escritorio'];
        }

        return null;
    }
}
