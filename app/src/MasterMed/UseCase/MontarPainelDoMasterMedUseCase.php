<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\Painel\AlertaDoPainel;
use App\Master\Enum\CategoriaDeCusto;
use App\Master\Repository\LancamentoDeCustoRepository;
use App\MasterMed\DTO\ConfiguracaoDoMed;
use App\MasterMed\DTO\Painel\ConfiguracaoDoPainel;
use App\MasterMed\DTO\Painel\ConsumoDaContaDoPainel;
use App\MasterMed\DTO\Painel\MetricaDaContaDoPainel;
use App\MasterMed\DTO\Painel\ContaDoPainel;
use App\MasterMed\DTO\Painel\GraficoDeCrescimento;
use App\MasterMed\DTO\Painel\IndicadoresDoPainel;
use App\MasterMed\DTO\Painel\PainelDoMasterMedOutput;
use App\MasterMed\DTO\Painel\PedidoDaContaDoPainel;
use App\MasterMed\DTO\Painel\RevisaoDeCrmDoPainel;
use App\MasterMed\DTO\Painel\UsuarioDoPainel;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\AcaoSobreAConta;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\OrigemDaVisita;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\Repository\MedConfiguracaoRepository;
use App\MasterMed\Repository\MedConsumoDoMesRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedInscricaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Repository\MedSiteDoDiaRepository;
use App\MasterMed\Repository\MedUsuarioRepository;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\DominioDosSites;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\MontadorDaTrilhaDeAuditoria;
use App\MasterMed\Service\MontadorDoGraficoDeCrescimento;
use App\MasterMed\Service\MontadorDasCampanhasDoPainel;
use App\MasterMed\Service\MontadorDosArtigosDoPainel;
use App\MasterMed\Service\MontadorDosAvisosDoPainel;
use App\MasterMed\Service\MontadorDosChamadosEIndicacoesDoPainel;
use App\MasterMed\Service\MontadorDosPatrociniosDoPainel;
use App\MasterMed\Service\TradutorDosMotivosDaOrdem;
use App\MasterMed\Service\TradutorDosMotivosDoSite;

/**
 * Monta, só para leitura, o que as quatro abas do grupo 1 do /master/med mostram (spec master-med seções 3 a 6): os 8
 * indicadores, o gráfico "Crescimento", os alertas, as contas, os usuários e a Revisão de CRM.
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, ao abrir a central. Sem transação e sem gravar nada.
 *
 * Universo: conta "viva" é a `ativa`, `em_teste` ou `suspensa`; a `excluida_em_quarentena` e a `eliminada` ficam fora
 * de tudo. Usuário listado é o de conta viva que não foi removido. O painel só enxerga metadados do espelho (sem
 * tenant): o espelho do Med não tem escritório.
 *
 * Poucas consultas para a página inteira: contas, usuários, inscrições, três agregações de consumo e o último pedido
 * (suspender, reativar ou excluir) de cada conta viva, numa consulta só (P5b). Planos, Financeiro e Desempenho reaproveitam
 * essas mesmas leituras (sem consulta por linha); a trilha de Auditoria (P7a) tem as próprias consultas, todas com teto
 * (`MontadorDaTrilhaDeAuditoria`). Métricas (P7b) é uma consulta agregada de visitas; Configurações e o custo Med do mês
 * são uma consulta cada. Chamados, indicações e os ajustes aprovados do mês (P8a) são uma consulta cada, no
 * `MontadorDosChamadosEIndicacoesDoPainel`. Os patrocínios, a receita do mês e o A5 (P8b) são uma consulta, no
 * `MontadorDosPatrociniosDoPainel`; as concessões de recompensa que o prêmio das indicações mostra, outra. Os artigos (P9a) são
 * uma consulta, no `MontadorDosArtigosDoPainel`, e os avisos (P9b), outra, no `MontadorDosAvisosDoPainel`. As campanhas do Med (P9c), duas, no `MontadorDasCampanhasDoPainel`.
 */
final class MontarPainelDoMasterMedUseCase
{
    /** Tamanho máximo da série do gráfico. */
    private const MESES_DO_GRAFICO = 12;
    private const BYTES_POR_GB = 1073741824;
    /** A janela das Métricas: 30 dias terminados hoje. */
    private const DIAS_DAS_METRICAS = 30;

    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedUsuarioRepository $usuarios,
        private readonly MedInscricaoRepository $inscricoes,
        private readonly MedConsumoDoMesRepository $consumo,
        private readonly TradutorDosMotivosDoSite $motivos,
        private readonly MontadorDoGraficoDeCrescimento $grafico,
        private readonly MedOrdemRepository $ordens,
        private readonly TradutorDosMotivosDaOrdem $motivosDaOrdem,
        private readonly ConexaoComOMed $conexao,
        private readonly MontadorDaTrilhaDeAuditoria $trilha,
        private readonly MedSiteDoDiaRepository $visitas,
        private readonly MedConfiguracaoRepository $configuracoes,
        private readonly LancamentoDeCustoRepository $custos,
        private readonly MontadorDosChamadosEIndicacoesDoPainel $chamadosEIndicacoes,
        private readonly MontadorDosPatrociniosDoPainel $patrocinios,
        private readonly MontadorDosArtigosDoPainel $artigos,
        private readonly MontadorDosAvisosDoPainel $avisos,
        private readonly MontadorDasCampanhasDoPainel $campanhas,
    ) {
    }

    /** `$masterId` é quem abre o painel: a aba Comercial respeita o que ele removeu do Relatório (sem id, nada foi removido). */
    public function executar(\DateTimeImmutable $agora, int $masterId = 0): PainelDoMasterMedOutput
    {
        $contas = $this->contas->vivas();
        $usuarios = $this->usuarios->listadosDeContasVivas();
        $inscricoesPorConta = $this->agruparInscricoes($this->inscricoes->deContasVivas());
        $totais = $this->consumo->totaisPorContaViva();
        $armazenamento = $this->consumo->armazenamentoMaisRecentePorContaViva();

        $chamados = $this->chamadosEIndicacoes->chamados($agora);
        $mesCorrente = InstanteDoMed::noFusoDoSistema($agora)->modify('first day of this month')->setTime(0, 0);
        $ajustes = $this->chamadosEIndicacoes->ajustesDoMesPorConta($mesCorrente);
        $patrocinios = $this->patrocinios->montar($agora, $mesCorrente);
        $revisao = $this->revisao($contas, $inscricoesPorConta);

        return new PainelDoMasterMedOutput(
            indicadores: $this->indicadores($contas, $usuarios, $inscricoesPorConta, $totais, $armazenamento, $patrocinios->receitaDoMesEmCentavos),
            grafico: $contas === [] ? null : $this->graficoDeCrescimento($contas, $agora),
            alertas: [...$this->alertas($contas, $inscricoesPorConta), ...$this->chamadosEIndicacoes->alertasDosChamados($chamados), ...$patrocinios->alertas],
            contas: $this->linhasDasContas($contas, $inscricoesPorConta, $totais, $this->ordens->ultimaDeContaDaTelaPorContaViva(), $agora),
            usuarios: $this->linhasDosUsuarios($usuarios, $inscricoesPorConta),
            revisaoDeCrm: $revisao,
            pendentesDaRevisao: \count(array_filter($revisao, static fn (RevisaoDeCrmDoPainel $r): bool => $r->pendente)),
            crmRepetido: $this->haCrmRepetido($inscricoesPorConta),
            medConectado: $this->conexao->configurada(),
            consumoPorConta: $this->consumoPorConta($contas, $usuarios, $inscricoesPorConta, $armazenamento, $ajustes),
            auditoria: $this->trilha->montar($agora),
            metricas: $this->metricas($contas, $inscricoesPorConta, $agora),
            configuracao: $this->configuracao(),
            custoDoMesEmCentavos: $this->custos->totalDoMesDaCategoria($mesCorrente->format('Y-m'), CategoriaDeCusto::Med),
            chamados: $chamados,
            indicacoes: $this->chamadosEIndicacoes->indicacoes(),
            ajustesDoMesEmCentavos: (int) round(array_sum($ajustes)),
            mesCorrente: $mesCorrente,
            patrocinios: $patrocinios->linhas,
            hoje: InstanteDoMed::noFusoDoSistema($agora)->setTime(0, 0),
            artigos: $this->artigos->artigos($agora),
            avisos: $this->avisos->avisos($agora),
            campanhas: $this->campanhas->campanhas($masterId),
        );
    }

    /**
     * @param list<MedUsuario>               $usuarios
     * @param array<int, list<MedInscricao>> $inscricoesPorConta
     *
     * @return list<UsuarioDoPainel>
     */
    private function linhasDosUsuarios(array $usuarios, array $inscricoesPorConta): array
    {
        return array_map(fn (MedUsuario $usuario): UsuarioDoPainel => $this->linhaDoUsuario($usuario, $inscricoesPorConta[(int) $usuario->getConta()->getId()] ?? []), $usuarios);
    }

    /**
     * @param list<MedConta>                                        $contas
     * @param array<int, list<MedInscricao>>                        $inscricoesPorConta
     * @param array<int, array{atendimentos: int, documentos: int}> $totais
     * @param array<int, MedOrdem>                                  $pedidos            o último pedido de cada conta, por id interno
     *
     * @return list<ContaDoPainel>
     */
    private function linhasDasContas(array $contas, array $inscricoesPorConta, array $totais, array $pedidos, \DateTimeImmutable $agora): array
    {
        $linhas = [];
        foreach ($contas as $conta) {
            $linhas[] = $this->linhaDaConta($conta, $inscricoesPorConta[(int) $conta->getId()] ?? [], $totais, $this->pedidoDaConta($conta, $pedidos[(int) $conta->getId()] ?? null, $agora));
        }

        return $linhas;
    }

    /**
     * Métricas e cookies (P7b): uma linha por conta viva NÃO suspensa, com a soma dos 30 dias terminados hoje (dia a
     * partir de hoje menos 29), vinda de uma consulta agregada por conta e origem. Conversão é contatos sobre visitas,
     * uma casa; com zero visita fica nula, e uma visita com dois contatos não passa de 100%. Origem: as duas maiores por visitas, empate na ordem fixa do enum.
     *
     * @param list<MedConta>                 $contas
     * @param array<int, list<MedInscricao>> $inscricoesPorConta
     *
     * @return list<MetricaDaContaDoPainel>
     */
    private function metricas(array $contas, array $inscricoesPorConta, \DateTimeImmutable $agora): array
    {
        $somas = $this->visitas->somaPorContaVivaEOrigemEntre($agora->modify('-' . (self::DIAS_DAS_METRICAS - 1) . ' days'), $agora);
        $linhas = [];
        foreach ($contas as $conta) {
            if ($conta->getSituacao() === SituacaoDaConta::Suspensa) {
                continue;
            }
            $id = (int) $conta->getId();
            $principal = $this->principal($inscricoesPorConta[$id] ?? []);
            $porOrigem = $somas[$id] ?? [];
            $visitas = array_sum(array_column($porOrigem, 'visitas'));
            $contatos = array_sum(array_column($porOrigem, 'contatos'));
            $linhas[] = new MetricaDaContaDoPainel(
                nome: $conta->getNomeDoMedico(),
                iniciais: self::iniciais($conta->getNomeDoMedico()),
                crm: self::crm($principal),
                rqe: self::rqe($principal),
                temRegistro: $porOrigem !== [],
                visitas: $visitas,
                conversao: $visitas > 0 ? min(100.0, round($contatos / $visitas * 100, 1)) : null,
                origens: self::duasMaioresOrigens($porOrigem),
            );
        }

        return $linhas;
    }

    /**
     * @param array<string, array{visitas: int, contatos: int}> $porOrigem
     *
     * @return list<OrigemDaVisita>
     */
    private static function duasMaioresOrigens(array $porOrigem): array
    {
        $candidatas = [];
        foreach (OrigemDaVisita::cases() as $posicao => $origem) {
            $visitas = $porOrigem[$origem->value]['visitas'] ?? 0;
            if ($visitas > 0) {
                $candidatas[] = [$origem, $visitas, $posicao];
            }
        }
        usort($candidatas, static fn (array $a, array $b): int => [$b[1], $a[2]] <=> [$a[1], $b[2]]);

        return array_map(static fn (array $c): OrigemDaVisita => $c[0], \array_slice($candidatas, 0, 2));
    }

    /** O salvamento vigente das Configurações globais; sem nenhum, o padrão sugerido. */
    private function configuracao(): ConfiguracaoDoPainel
    {
        $vigente = $this->configuracoes->vigente();
        if ($vigente === null) {
            return new ConfiguracaoDoPainel(ConfiguracaoDoMed::padrao(), false);
        }

        return new ConfiguracaoDoPainel(ConfiguracaoDoMed::daEntidade($vigente), true, $vigente->getSalvaEm(), $vigente->getSalvaPorNome());
    }

    /**
     * Uma linha por conta viva, na ordem de `vivas()`, para Planos, Financeiro e Desempenho. Usuário contado é o ativo
     * (o removido já vem fora da lista; o inativo não conta). Limite nulo ou zero vira "sem limite informado".
     *
     * @param list<MedConta>                    $contas
     * @param list<MedUsuario>                  $usuarios
     * @param array<int, list<MedInscricao>>    $inscricoesPorConta
     * @param array<int, int>                   $armazenamento
     * @param array<int, float>                 $ajustes            orçamentos aceitos no mês corrente, em centavos, por id interno da conta
     *
     * @return list<ConsumoDaContaDoPainel>
     */
    private function consumoPorConta(array $contas, array $usuarios, array $inscricoesPorConta, array $armazenamento, array $ajustes): array
    {
        $ativosPorConta = [];
        foreach ($usuarios as $usuario) {
            if ($usuario->getSituacao() === SituacaoDoUsuario::Ativo) {
                $id = (int) $usuario->getConta()->getId();
                $ativosPorConta[$id] = ($ativosPorConta[$id] ?? 0) + 1;
            }
        }

        $linhas = [];
        foreach ($contas as $conta) {
            $id = (int) $conta->getId();
            $principal = $this->principal($inscricoesPorConta[$id] ?? []);
            $usado = $armazenamento[$id] ?? 0;
            $limite = $conta->getLimiteDeArmazenamento();
            $temLimite = $limite !== null && $limite > 0;

            $linhas[] = new ConsumoDaContaDoPainel(
                nome: $conta->getNomeDoMedico(),
                iniciais: self::iniciais($conta->getNomeDoMedico()),
                crm: self::crm($principal),
                rqe: self::rqe($principal),
                situacao: $conta->getSituacao()->value,
                usadoEmGb: $usado / self::BYTES_POR_GB,
                limiteEmGb: $temLimite ? $limite / self::BYTES_POR_GB : null,
                percentual: $temLimite ? min(100, (int) round($usado / $limite * 100)) : null,
                usuariosAtivos: $ativosPorConta[$id] ?? 0,
                limiteDeUsuarios: $conta->getLimiteDeUsuarios(),
                modalidade: $conta->getModalidade()?->value,
                agenda: $conta->getAgenda()?->value,
                ajustesDoMesEmCentavos: $ajustes[$id] ?? 0.0,
            );
        }

        return $linhas;
    }

    /**
     * @param list<MedInscricao> $inscricoes
     *
     * @return array<int, list<MedInscricao>> id interno da conta => inscrições, da menor para a maior id
     */
    private function agruparInscricoes(array $inscricoes): array
    {
        $saida = [];
        foreach ($inscricoes as $inscricao) {
            $saida[(int) $inscricao->getConta()->getId()][] = $inscricao;
        }

        return $saida;
    }

    /** @param list<MedInscricao> $inscricoes */
    private function principal(array $inscricoes): ?MedInscricao
    {
        foreach ($inscricoes as $inscricao) {
            if ($inscricao->getTipo() === TipoDaInscricao::Principal) {
                return $inscricao;
            }
        }

        return null;
    }

    /** @param list<MedInscricao> $inscricoes */
    private function secundaria(array $inscricoes): ?MedInscricao
    {
        foreach ($inscricoes as $inscricao) {
            if ($inscricao->getTipo() === TipoDaInscricao::Secundaria) {
                return $inscricao;
            }
        }

        return null;
    }

    private static function crm(?MedInscricao $inscricao): ?string
    {
        return $inscricao === null ? null : 'CRM/' . $inscricao->getUf() . ' ' . $inscricao->getNumero();
    }

    private static function rqe(?MedInscricao $inscricao): ?string
    {
        $rqe = $inscricao?->getRqe();

        return $rqe === null || trim($rqe) === '' ? null : trim($rqe);
    }

    private static function iniciais(?string $nome): string
    {
        $palavras = preg_split('/\s+/u', trim((string) $nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return mb_strtoupper(implode('', array_map(static fn (string $p): string => mb_substr($p, 0, 1), \array_slice($palavras, 0, 2))));
    }

    /**
     * @param list<MedInscricao>                                          $inscricoes
     * @param array<int, array{atendimentos: int, documentos: int}> $totais
     */
    private function linhaDaConta(MedConta $conta, array $inscricoes, array $totais, PedidoDaContaDoPainel $pedido): ContaDoPainel
    {
        $principal = $this->principal($inscricoes);
        $consumo = $totais[(int) $conta->getId()] ?? ['atendimentos' => 0, 'documentos' => 0];
        $retido = $conta->getSituacaoDoSite() === SituacaoDoSite::Retido && $conta->getSituacao() !== SituacaoDaConta::Suspensa;
        $crm = self::crm($principal);

        return new ContaDoPainel(
            idNoMed: $conta->getIdNoMed(),
            nome: $conta->getNomeDoMedico(),
            iniciais: self::iniciais($conta->getNomeDoMedico()),
            crm: $crm,
            rqe: self::rqe($principal),
            especialidade: $conta->getEspecialidade(),
            cidade: $conta->getCidade(),
            modalidade: $conta->getModalidade()?->value,
            agenda: $conta->getAgenda()?->value,
            enderecoDoSite: $conta->getEnderecoDoSite(),
            nomeCurtoDoSite: DominioDosSites::nomeCurto($conta->getEnderecoDoSite()),
            situacao: $conta->getSituacao()->value,
            siteRetido: $retido,
            motivosDoSite: $retido ? $this->motivos->traduzir($conta->getMotivosDoSite(), $conta->getQuestionario()) : [],
            questionario: $conta->getQuestionario(),
            atendimentos: $consumo['atendimentos'],
            documentos: $consumo['documentos'],
            criadaEm: $conta->getCriadaEm(),
            ultimoAcessoEm: $conta->getUltimoAcessoEm(),
            busca: mb_strtolower(implode(' ', array_filter([
                $conta->getNomeDoMedico(),
                $conta->getEspecialidade(),
                $conta->getCidade(),
                $conta->getEnderecoDoSite(),
                $crm,
            ], static fn (?string $parte): bool => $parte !== null && $parte !== ''))),
            pedido: $pedido,
        );
    }

    /**
     * O estado do último pedido da conta: enquanto ele segura a conta (MedOrdem::seguraAConta) é "aguardando";
     * recusado e sem resposta (expirou) aparecem até
     * o próximo pedido ou até a situação da conta mudar (a ação já não cabe nela); confirmado e já no espelho não mostra nada.
     */
    private function pedidoDaConta(MedConta $conta, ?MedOrdem $ordem, \DateTimeImmutable $agora): PedidoDaContaDoPainel
    {
        if ($ordem === null) {
            return new PedidoDaContaDoPainel();
        }
        if ($ordem->seguraAConta($agora)) {
            return new PedidoDaContaDoPainel(PedidoDaContaDoPainel::AGUARDANDO);
        }
        $acao = AcaoSobreAConta::doTipoDaOrdem($ordem->getTipo());
        if ($acao === null || !$acao->cabeEm($conta->getSituacao())) {
            return new PedidoDaContaDoPainel();
        }

        return match ($ordem->getEstado()) {
            EstadoDaOrdem::Recusada => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::RECUSADO, $this->motivosDaOrdem->traduzir($ordem->getMotivoDaRecusa())),
            EstadoDaOrdem::Confirmada => new PedidoDaContaDoPainel(),
            default => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::SEM_RESPOSTA),
        };
    }

    /** @param list<MedInscricao> $inscricoes */
    private function linhaDoUsuario(MedUsuario $usuario, array $inscricoes): UsuarioDoPainel
    {
        $conta = $usuario->getConta();
        $titular = $usuario->getPapel() === PapelDoUsuario::Titular;
        $principal = $this->principal($inscricoes);
        $secundaria = $this->secundaria($inscricoes);
        $rqe = self::rqe($principal);
        // Só a secundária não basta: sem a principal, a inscrição do médico ainda está "a conferir".
        $temInscricao = $principal !== null;

        $estado = match (true) {
            !$titular => UsuarioDoPainel::ESTADO_APOIO,
            $rqe !== null => UsuarioDoPainel::ESTADO_PODE_ANUNCIAR,
            $temInscricao => UsuarioDoPainel::ESTADO_SEM_RQE,
            default => UsuarioDoPainel::ESTADO_A_CONFERIR,
        };

        return new UsuarioDoPainel(
            nome: $usuario->getNome(),
            iniciais: self::iniciais($usuario->getNome()),
            titular: $titular,
            comInscricao: $titular && $temInscricao,
            enderecoDoSite: $conta->getEnderecoDoSite(),
            nomeDoMedico: $conta->getNomeDoMedico(),
            crmPrincipal: $titular ? self::crm($principal) : null,
            crmSecundaria: $titular ? self::crm($secundaria) : null,
            rqe: $titular ? $rqe : null,
            especialidade: $titular && $principal !== null ? ($principal->getEspecialidade() ?? $conta->getEspecialidade()) : null,
            estado: $estado,
            busca: mb_strtolower(implode(' ', array_filter([
                $usuario->getNome(),
                $titular ? self::crm($principal) : null,
                $titular ? $rqe : null,
            ], static fn (?string $parte): bool => $parte !== null && $parte !== ''))),
        );
    }

    /**
     * @param list<MedConta>                    $contas
     * @param array<int, list<MedInscricao>> $inscricoesPorConta
     *
     * @return list<RevisaoDeCrmDoPainel>
     */
    private function revisao(array $contas, array $inscricoesPorConta): array
    {
        $linhas = [];
        foreach ($contas as $conta) {
            $inscricoes = $inscricoesPorConta[(int) $conta->getId()] ?? [];
            if ($inscricoes === []) {
                continue;
            }
            $principal = $this->principal($inscricoes);
            $secundaria = $this->secundaria($inscricoes);
            $rqe = self::rqe($principal);
            $conferida = $principal?->getConferidaEm() !== null;
            $pendente = !$conferida && ($rqe === null || $secundaria !== null || $conta->getSituacao() === SituacaoDaConta::EmTeste);

            $linhas[] = new RevisaoDeCrmDoPainel(
                idNoMed: $conta->getIdNoMed(),
                nome: $conta->getNomeDoMedico(),
                iniciais: self::iniciais($conta->getNomeDoMedico()),
                crmPrincipal: self::crm($principal),
                crmSecundaria: self::crm($secundaria),
                rqe: $rqe,
                especialidade: $principal?->getEspecialidade() ?? $conta->getEspecialidade(),
                contaSuspensa: $conta->getSituacao() === SituacaoDaConta::Suspensa,
                conferida: $conferida,
                pendente: $pendente,
            );
        }

        return $linhas;
    }

    /**
     * @param list<MedConta>                                          $contas
     * @param list<MedUsuario>                                        $usuarios
     * @param array<int, list<MedInscricao>>                          $inscricoesPorConta
     * @param array<int, array{atendimentos: int, documentos: int}>   $totais
     * @param array<int, int>                                         $armazenamento
     */
    private function indicadores(array $contas, array $usuarios, array $inscricoesPorConta, array $totais, array $armazenamento, int $receitaDoMesEmCentavos): IndicadoresDoPainel
    {
        $porSituacao = [SituacaoDaConta::Ativa->value => 0, SituacaoDaConta::EmTeste->value => 0, SituacaoDaConta::Suspensa->value => 0];
        $publicados = 0;
        foreach ($contas as $conta) {
            ++$porSituacao[$conta->getSituacao()->value];
            if ($conta->getSituacaoDoSite() === SituacaoDoSite::Publicado) {
                ++$publicados;
            }
        }
        $limite = $this->limiteTotalEmBytes($contas);
        [$crmsUnicos, $comSecundaria] = $this->contarCrms($contas, $inscricoesPorConta);

        return new IndicadoresDoPainel(
            medicos: \count($contas),
            ativas: $porSituacao[SituacaoDaConta::Ativa->value],
            emTeste: $porSituacao[SituacaoDaConta::EmTeste->value],
            suspensas: $porSituacao[SituacaoDaConta::Suspensa->value],
            sitesPublicados: $publicados,
            secretarias: $this->contarSecretarias($usuarios),
            crmsUnicos: $crmsUnicos,
            contasComSecundaria: $comSecundaria,
            atendimentos: array_sum(array_column($totais, 'atendimentos')),
            documentos: array_sum(array_column($totais, 'documentos')),
            armazenamentoEmGb: array_sum($armazenamento) / self::BYTES_POR_GB,
            limiteEmGb: $limite === null ? null : $limite / self::BYTES_POR_GB,
            receitaEmCentavos: $receitaDoMesEmCentavos,
        );
    }

    /** @param list<MedUsuario> $usuarios */
    private function contarSecretarias(array $usuarios): int
    {
        return \count(array_filter(
            $usuarios,
            static fn (MedUsuario $u): bool => $u->getPapel() === PapelDoUsuario::Secretaria && $u->getSituacao() === SituacaoDoUsuario::Ativo,
        ));
    }

    /**
     * Soma dos limites de armazenamento quando TODAS as contas vivas têm limite maior que zero; senão `null`
     * ("sem limite definido"). Sem nenhuma conta a soma é zero.
     *
     * @param list<MedConta> $contas
     */
    private function limiteTotalEmBytes(array $contas): ?int
    {
        $soma = 0;
        foreach ($contas as $conta) {
            $limite = $conta->getLimiteDeArmazenamento();
            if ($limite === null || $limite <= 0) {
                return null;
            }
            $soma += $limite;
        }

        return $soma;
    }

    /**
     * @param list<MedConta>                    $contas
     * @param array<int, list<MedInscricao>> $inscricoesPorConta
     *
     * @return array{int, int} CRMs únicos (pares UF e número) e contas com inscrição secundária
     */
    private function contarCrms(array $contas, array $inscricoesPorConta): array
    {
        $crms = [];
        $comSecundaria = 0;
        foreach ($contas as $conta) {
            $temSecundaria = false;
            foreach ($inscricoesPorConta[(int) $conta->getId()] ?? [] as $inscricao) {
                $crms[mb_strtoupper($inscricao->getUf()) . '/' . trim($inscricao->getNumero())] = true;
                $temSecundaria = $temSecundaria || $inscricao->getTipo() === TipoDaInscricao::Secundaria;
            }
            if ($temSecundaria) {
                ++$comSecundaria;
            }
        }

        return [\count($crms), $comSecundaria];
    }

    /**
     * Todos os A1, depois todos os A2, depois todos os A3 (spec seção 6); os A4 (chamados) entram depois, pelo
     * {@see MontadorDosChamadosEIndicacoesDoPainel}, e os A5 (patrocínio no ar que encerra em até 15 dias) por último, pelo
     * {@see MontadorDosPatrociniosDoPainel}.
     *
     * @param list<MedConta>                    $contas
     * @param array<int, list<MedInscricao>> $inscricoesPorConta
     *
     * @return list<AlertaDoPainel>
     */
    private function alertas(array $contas, array $inscricoesPorConta): array
    {
        $a1 = $a2 = $a3 = [];
        foreach ($contas as $conta) {
            $suspensa = $conta->getSituacao() === SituacaoDaConta::Suspensa;
            $questionario = $conta->getQuestionario();
            if (!$suspensa && $questionario !== null && $questionario < 100) {
                $a1[] = new AlertaDoPainel(AlertaDoPainel::TIPO_QUESTIONARIO, 'bi-clipboard-check', 'contas', $conta->getNomeDoMedico(), $questionario);
            }

            $principal = $this->principal($inscricoesPorConta[(int) $conta->getId()] ?? []);
            if ($principal !== null && self::rqe($principal) === null && $conta->getEspecialidade() !== null) {
                $a2[] = new AlertaDoPainel(AlertaDoPainel::TIPO_SEM_RQE, 'bi-patch-exclamation', 'rcrm', $conta->getNomeDoMedico());
            }

            if (!$suspensa && $conta->getSituacaoDoSite() === SituacaoDoSite::Retido) {
                $a3[] = new AlertaDoPainel(
                    AlertaDoPainel::TIPO_SITE_RETIDO,
                    'bi-globe2',
                    'contas',
                    $conta->getNomeDoMedico(),
                    motivos: $this->motivos->traduzir($conta->getMotivosDoSite(), $questionario),
                );
            }
        }

        return [...$a1, ...$a2, ...$a3];
    }

    /** @param array<int, list<MedInscricao>> $inscricoesPorConta */
    private function haCrmRepetido(array $inscricoesPorConta): bool
    {
        $contasPorCrm = [];
        foreach ($inscricoesPorConta as $contaId => $inscricoes) {
            foreach ($inscricoes as $inscricao) {
                $contasPorCrm[mb_strtoupper($inscricao->getUf()) . '/' . trim($inscricao->getNumero())][$contaId] = true;
            }
        }

        foreach ($contasPorCrm as $contasDoCrm) {
            if (\count($contasDoCrm) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Meses do mais antigo entre a criação das contas e o consumo até o mês corrente (no máximo os últimos 12);
     * contas acumuladas pela data de criação e atendimentos somados no mês.
     *
     * @param non-empty-list<MedConta> $contas
     */
    private function graficoDeCrescimento(array $contas, \DateTimeImmutable $agora): GraficoDeCrescimento
    {
        $atendimentosPorMes = $this->consumo->atendimentosPorMesDasContasVivas();
        $mesCorrente = $agora->format('Y-m');

        $criacoes = array_map(static fn (MedConta $c): string => $c->getCriadaEm()->format('Y-m'), $contas);
        $maisAntigo = min([...$criacoes, ...array_keys($atendimentosPorMes)]);
        $maisAntigo = min($maisAntigo, $mesCorrente);

        $meses = [];
        $cursor = new \DateTimeImmutable($maisAntigo . '-01');
        while ($cursor->format('Y-m') <= $mesCorrente) {
            $meses[] = $cursor->format('Y-m');
            $cursor = $cursor->modify('+1 month');
        }
        $meses = \array_slice($meses, -self::MESES_DO_GRAFICO);

        $acumuladas = [];
        $atendimentos = [];
        foreach ($meses as $mes) {
            $acumuladas[] = \count(array_filter($criacoes, static fn (string $criada): bool => $criada <= $mes));
            $atendimentos[] = $atendimentosPorMes[$mes] ?? 0;
        }

        return $this->grafico->montar($meses, $acumuladas, $atendimentos);
    }
}
