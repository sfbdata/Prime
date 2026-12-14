<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\Painel\LinhaDeAuditoriaDoPainel;
use App\MasterMed\DTO\ConfiguracaoDoMed;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\AcaoDeExportacao;
use App\MasterMed\Repository\AuditoriaDasExportacoesDoMedRepository;
use App\MasterMed\Repository\MedAvisoRepository;
use App\MasterMed\Repository\MedConfiguracaoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedFatoRecebidoRepository;
use App\MasterMed\Repository\MedInscricaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Repository\MedPatrocinioRepository;
use App\MasterMed\Repository\MedRecompensaConcedidaRepository;
use App\MasterMed\UseCase\PedirOrdemAoMedUseCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Monta a trilha da aba "Segurança e auditoria" (spec master-med seção 9) só com o que o BlueJus guarda do Med: as
 * ordens do Master e as respostas do Med, as conferências de CRM, a criação das contas e as mensagens do Med recusadas.
 * Do `audit_log` lê só as três exportações do painel (dados da conta, lista de contas e Relatório, P10), numa consulta
 * filtrada pelas ações delas. Não decifra o `dados` da ordem.
 *
 * Janela de 12 meses e no máximo 1000 linhas, da mais nova para a mais velha. Cada consulta tem teto próprio (as
 * mensagens recusadas, 200) para que uma enxurrada delas não esconda as ações do Master. A janela da ordem é pela data
 * do pedido: a resposta acompanha o pedido dela.
 */
final class MontadorDaTrilhaDeAuditoria
{
    public const MESES_DA_JANELA = 12;
    public const TETO_DE_LINHAS = 1000;
    public const TETO_DAS_MENSAGENS_RECUSADAS = 200;

    /** Tipos de ordem sem conta: valem para todas as contas. */
    private const PREFIXOS_SEM_CONTA = ['aviso.', 'patrocinio.', 'configuracao.'];

    public function __construct(
        private readonly MedOrdemRepository $ordens,
        private readonly MedInscricaoRepository $inscricoes,
        private readonly MedContaRepository $contas,
        private readonly MedFatoRecebidoRepository $fatos,
        private readonly TradutorDosMotivosDaOrdem $motivosDaOrdem,
        private readonly TranslatorInterface $tradutor,
        private readonly MedConfiguracaoRepository $configuracoes,
        private readonly MedPatrocinioRepository $patrocinios,
        private readonly MedRecompensaConcedidaRepository $recompensas,
        private readonly MedAvisoRepository $avisos,
        private readonly AuditoriaDasExportacoesDoMedRepository $exportacoes,
    ) {
    }

    /** @return list<LinhaDeAuditoriaDoPainel> */
    public function montar(\DateTimeImmutable $agora): array
    {
        $desde = $agora->modify('-' . self::MESES_DA_JANELA . ' months');
        $linhas = [];

        $ordens = $this->ordens->pedidasDesde($desde, self::TETO_DE_LINHAS);
        $detalhes = $this->detalhesDasOrdens($ordens);
        foreach ($ordens as $ordem) {
            array_push($linhas, ...$this->linhasDaOrdem($ordem, $agora, $detalhes[(int) $ordem->getId()] ?? null));
        }
        foreach ($this->linhasDasConferencias($this->inscricoes->conferidasDesde($desde, self::TETO_DE_LINHAS)) as $linha) {
            $linhas[] = $linha;
        }
        array_push($linhas, ...$this->linhasDasContasEDasMensagens($desde));
        array_push($linhas, ...$this->linhasDasConfiguracoes($desde));
        array_push($linhas, ...$this->linhasDosPatrociniosCadastrados($desde));
        array_push($linhas, ...$this->linhasDasExportacoes($desde));

        // Da mais nova para a mais velha; empate mantém a ordem em que as linhas foram montadas.
        $indexadas = array_map(null, array_keys($linhas), $linhas);
        usort($indexadas, static fn (array $a, array $b): int => [$b[1]->quando, $a[0]] <=> [$a[1]->quando, $b[0]]);

        return \array_slice(array_map(static fn (array $par): LinhaDeAuditoriaDoPainel => $par[1], $indexadas), 0, self::TETO_DE_LINHAS);
    }

    /** @return list<LinhaDeAuditoriaDoPainel> contas criadas e mensagens do Med recusadas */
    private function linhasDasContasEDasMensagens(\DateTimeImmutable $desde): array
    {
        $linhas = [];
        foreach ($this->contas->criadasDesde($desde, self::TETO_DE_LINHAS) as $conta) {
            $linhas[] = $this->linha(
                $conta->getCriadaEm(),
                true,
                $this->t('responsavel.sistema'),
                $this->t('acao.conta_criada'),
                $this->nomeDaConta($conta),
                null,
            );
        }
        foreach ($this->fatos->recusadosDesde($desde, self::TETO_DAS_MENSAGENS_RECUSADAS) as $fato) {
            $linhas[] = $this->linha(
                $fato->getRecebidoEm(),
                false,
                $this->t('responsavel.sistema'),
                $this->t('acao.mensagem_recusada'),
                $fato->getConta() === null ? $this->t('conta.nao_identificada') : $this->nomeDaConta($fato->getConta()),
                $this->t('detalhe.mensagem_recusada'),
            );
        }

        return $linhas;
    }

    /**
     * O pedido e, se houve, a resposta (ou a falta dela). `$detalhe` é o do registro a que a ordem se liga (o patrocinador,
     * o título do aviso ou o nome da recompensa), achado pela ligação e nunca decifrando a ordem; nulo nas outras.
     *
     * @return list<LinhaDeAuditoriaDoPainel>
     */
    private function linhasDaOrdem(MedOrdem $ordem, \DateTimeImmutable $agora, ?string $detalhe): array
    {
        $tipo = $this->tipoDaAcao($ordem->getTipo());
        $conta = $this->contaDaOrdem($ordem);
        $doSistema = $ordem->getPedidaPor() === null && $ordem->getPedidaPorNome() === PedirOrdemAoMedUseCase::NOME_DO_SISTEMA;
        $linhas = [$this->linha(
            $ordem->getPedidaEm(),
            false,
            $doSistema ? $this->t('responsavel.sistema') : $ordem->getPedidaPorNome(),
            $this->t('acao.' . $tipo . '_pedida'),
            $conta,
            $detalhe,
        )];

        $estado = $ordem->getEstado();
        if ($estado === EstadoDaOrdem::Confirmada && $ordem->getRespondidaEm() !== null) {
            $linhas[] = $this->linha($ordem->getRespondidaEm(), false, $this->t('responsavel.med'), $this->t('acao.' . $tipo . '_confirmada'), $conta, $detalhe);
        } elseif ($estado === EstadoDaOrdem::Recusada && $ordem->getRespondidaEm() !== null) {
            $motivo = $this->motivosDaOrdem->traduzir($ordem->getMotivoDaRecusa());
            $linhas[] = $this->linha($ordem->getRespondidaEm(), false, $this->t('responsavel.med'), $this->t('acao.' . $tipo . '_recusada'), $conta, $detalhe === null ? $motivo : $detalhe . ' · ' . $motivo);
        } elseif ($estado === EstadoDaOrdem::Expirada || ($ordem->estaAberta() && $ordem->getExpiraEm() <= $agora)) {
            $linhas[] = $this->linha($ordem->getExpiraEm(), false, $this->t('responsavel.sistema'), $this->t('acao.' . $tipo . '_sem_resposta'), $conta, $detalhe);
        }

        return $linhas;
    }

    /**
     * O detalhe das ordens de patrocínio (o patrocinador), de aviso (o título) e de recompensa (o nome da recompensa), pela
     * ligação do registro com a última ordem dele: uma consulta para cada tipo, nunca uma por ordem. A ordem que o registro já substituiu por
     * outra mais nova fica sem detalhe.
     *
     * @param list<MedOrdem> $ordens
     *
     * @return array<int, string> id da ordem => detalhe
     */
    private function detalhesDasOrdens(array $ordens): array
    {
        $doPatrocinio = array_values(array_filter($ordens, static fn (MedOrdem $o): bool => str_starts_with($o->getTipo(), 'patrocinio.')));
        $doAviso = array_values(array_filter($ordens, static fn (MedOrdem $o): bool => $o->getTipo() === ConfirmadorDaOrdemDoMed::TIPO_DO_AVISO));
        $daRecompensa = array_values(array_filter($ordens, static fn (MedOrdem $o): bool => $o->getTipo() === ConfirmadorDaOrdemDoMed::TIPO_DA_RECOMPENSA));
        $detalhes = [];
        foreach ($this->patrocinios->porUltimaOrdemDe($doPatrocinio) as $idDaOrdem => $patrocinio) {
            $detalhes[$idDaOrdem] = $patrocinio->getPatrocinador();
        }
        foreach ($this->avisos->porUltimaOrdemDe($doAviso) as $idDaOrdem => $aviso) {
            $detalhes[$idDaOrdem] = $aviso->getTitulo();
        }
        foreach ($this->recompensas->porUltimaOrdemDe($daRecompensa) as $idDaOrdem => $concessao) {
            $detalhes[$idDaOrdem] = $this->t('recompensa.' . $concessao->getRecompensa()->value);
        }

        return $detalhes;
    }

    /** @return list<LinhaDeAuditoriaDoPainel> "Patrocínio cadastrado": quem cadastrou, para todas as contas, com o patrocinador */
    private function linhasDosPatrociniosCadastrados(\DateTimeImmutable $desde): array
    {
        $linhas = [];
        foreach ($this->patrocinios->cadastradosDesde($desde, self::TETO_DE_LINHAS) as $patrocinio) {
            $linhas[] = $this->linha($patrocinio->getCriadoEm(), false, $patrocinio->getCriadoPorNome(), $this->t('acao.patrocinio_cadastrado'), $this->t('conta.todas'), $patrocinio->getPatrocinador());
        }

        return $linhas;
    }

    /**
     * As três exportações do painel: quem exportou (ou "não identificado" se a pessoa já não existe), a conta (pelo nome que
     * a trilha usa hoje, mesmo da conta excluída depois) ou "todas as contas", e a quantidade na lista e no Relatório.
     *
     * @return list<LinhaDeAuditoriaDoPainel>
     */
    private function linhasDasExportacoes(\DateTimeImmutable $desde): array
    {
        $registros = $this->exportacoes->desde($desde, self::TETO_DE_LINHAS);
        $contas = $this->contas->porIds(array_values(array_filter(array_map(static fn (array $r): ?int => $r['idDaConta'], $registros))));
        $linhas = [];
        foreach ($registros as $registro) {
            $acao = AcaoDeExportacao::from($registro['acao']);
            $conta = $registro['idDaConta'] === null ? null : ($contas[$registro['idDaConta']] ?? null);
            $linhas[] = $this->linha(
                $registro['quando'],
                false,
                $registro['autor'] ?? $this->t('responsavel.nao_identificado'),
                $this->t('acao.' . $acao->value),
                $acao === AcaoDeExportacao::Conta ? ($conta === null ? $this->t('conta.nao_identificada') : $this->nomeDaConta($conta)) : $this->t('conta.todas'),
                $acao === AcaoDeExportacao::Conta ? $this->t('detalhe.portabilidade') : $this->tradutor->trans('master.med.audit.detalhe.quantidade', ['n' => $registro['linhas'] ?? 0]),
            );
        }

        return $linhas;
    }

    /**
     * Suspensão, reativação, exclusão, orçamento e conclusão de chamado, liberação e bloqueio de artigo, criação de aviso,
     * ativação e pausa de patrocínio e concessão de recompensa têm texto próprio; qualquer outro tipo vira "pedido", nunca o código cru. A
     * ordem do chamado e a do artigo não são decifradas: a linha mostra a conta e nunca o assunto nem o título.
     */
    private function tipoDaAcao(string $tipoDaOrdem): string
    {
        return match ($tipoDaOrdem) {
            'conta.suspender' => 'suspender',
            'conta.reativar' => 'reativar',
            'conta.excluir' => 'excluir',
            'chamado.orcar' => 'orcar',
            'chamado.concluir' => 'concluir',
            'artigo.liberar' => 'artigo_liberar',
            'artigo.bloquear' => 'artigo_bloquear',
            'aviso.publicar' => 'aviso',
            'patrocinio.publicar' => 'patrocinio_ativar',
            'patrocinio.pausar' => 'patrocinio_pausar',
            ConfirmadorDaOrdemDoMed::TIPO_DA_RECOMPENSA => 'recompensa',
            default => 'pedido',
        };
    }

    private function contaDaOrdem(MedOrdem $ordem): string
    {
        if ($ordem->getConta() !== null) {
            return $this->nomeDaConta($ordem->getConta());
        }
        foreach (self::PREFIXOS_SEM_CONTA as $prefixo) {
            if (str_starts_with($ordem->getTipo(), $prefixo)) {
                return $this->t('conta.todas');
            }
        }

        return $this->t('conta.nao_identificada');
    }

    private function nomeDaConta(MedConta $conta): string
    {
        return $conta->getNomeDoMedico() ?? $this->tradutor->trans('master.med.sem_nome');
    }

    /**
     * Uma linha por conferência: o mesmo ato marca a principal e as secundárias da conta, com o mesmo instante e o
     * mesmo responsável. O teto da consulta conta inscrições: passando dele, a conferência mais antiga da lista pode
     * mostrar só parte dos CRMs.
     *
     * @param list<MedInscricao> $inscricoes
     *
     * @return list<LinhaDeAuditoriaDoPainel>
     */
    private function linhasDasConferencias(array $inscricoes): array
    {
        $atos = [];
        foreach ($inscricoes as $inscricao) {
            $quando = $inscricao->getConferidaEm();
            if ($quando === null) {
                continue;
            }
            $chave = $inscricao->getConta()->getId() . '|' . $quando->format('Y-m-d H:i:s.u') . '|' . ($inscricao->getConferidaPor()?->getId() ?? 0);
            $atos[$chave]['quando'] = $quando;
            $atos[$chave]['inscricoes'][] = $inscricao;
        }

        $linhas = [];
        foreach ($atos as $ato) {
            /** @var non-empty-list<MedInscricao> $grupo */
            $grupo = $ato['inscricoes'];
            $primeira = $grupo[0];
            $crms = array_map(static fn (MedInscricao $i): string => 'CRM/' . $i->getUf() . ' ' . $i->getNumero(), $grupo);
            $nome = $primeira->getConferidaPor()?->getFullName();
            $linhas[] = $this->linha(
                $ato['quando'],
                false,
                $nome !== null && $nome !== '' ? $nome : $this->t('responsavel.nao_identificado'),
                $this->t('acao.crm_conferido'),
                $this->nomeDaConta($primeira->getConta()),
                implode(' · ', $crms),
            );
        }

        return $linhas;
    }

    /**
     * Uma linha por salvamento das Configurações globais, com o que mudou em relação ao salvamento anterior. O mais
     * antigo da lista compara com o anterior a ele, mesmo fora da janela ou do teto; o primeiro de todos, com o padrão.
     *
     * @return list<LinhaDeAuditoriaDoPainel>
     */
    private function linhasDasConfiguracoes(\DateTimeImmutable $desde): array
    {
        $salvas = $this->configuracoes->salvasDesde($desde, self::TETO_DE_LINHAS);
        $linhas = [];
        foreach ($salvas as $i => $salva) {
            $anterior = $salvas[$i + 1] ?? $this->configuracoes->anteriorA($salva);
            $linhas[] = $this->linha(
                $salva->getSalvaEm(),
                false,
                $salva->getSalvaPorNome(),
                $this->t('acao.configuracao_salva'),
                $this->t('conta.todas'),
                $this->detalheDaConfiguracao(ConfiguracaoDoMed::daEntidade($salva), $anterior === null ? ConfiguracaoDoMed::padrao() : ConfiguracaoDoMed::daEntidade($anterior)),
            );
        }

        return $linhas;
    }

    /** "Armazenamento padrão: 2 GB → 5 GB", um por campo mudado, separados por " · ". Sem mudança: o padrão foi confirmado. */
    private function detalheDaConfiguracao(ConfiguracaoDoMed $nova, ConfiguracaoDoMed $anterior): string
    {
        $mudancas = [];
        $campos = [
            'dominio' => [$anterior->dominio, $nova->dominio],
            'modelo' => [$this->t('config.modelo_' . $anterior->modelo->value), $this->t('config.modelo_' . $nova->modelo->value)],
            'armazenamento' => [$this->tradutor->trans('master.med.audit.config.gb', ['n' => $anterior->armazenamentoEmGb]), $this->tradutor->trans('master.med.audit.config.gb', ['n' => $nova->armazenamentoEmGb])],
            'usuarios' => [(string) $anterior->usuariosPorConta, (string) $nova->usuariosPorConta],
            'agenda' => [$this->t('config.agenda_' . $anterior->agenda->value), $this->t('config.agenda_' . $nova->agenda->value)],
            'questionario' => [$this->t($anterior->exigeQuestionario ? 'config.ligada' : 'config.desligada'), $this->t($nova->exigeQuestionario ? 'config.ligada' : 'config.desligada')],
            'crm' => [$this->t($anterior->exigeConferenciaDeCrm ? 'config.ligada' : 'config.desligada'), $this->t($nova->exigeConferenciaDeCrm ? 'config.ligada' : 'config.desligada')],
        ];
        foreach ($campos as $campo => [$antes, $depois]) {
            if ($antes !== $depois) {
                $mudancas[] = $this->tradutor->trans('master.med.audit.config.mudanca', ['campo' => $this->t('config.campo_' . $campo), 'antes' => $antes, 'depois' => $depois]);
            }
        }

        return $mudancas === [] ? $this->t('config.padrao_confirmado') : implode(' · ', $mudancas);
    }

    private function t(string $chave): string
    {
        return $this->tradutor->trans('master.med.audit.' . $chave);
    }

    private function linha(\DateTimeImmutable $quando, bool $somenteData, string $responsavel, string $acao, string $conta, ?string $detalhe): LinhaDeAuditoriaDoPainel
    {
        return new LinhaDeAuditoriaDoPainel(
            $quando,
            $somenteData,
            $responsavel,
            $acao,
            $conta,
            $detalhe,
            mb_strtolower(implode(' ', array_filter([$acao, $conta, $detalhe, $responsavel], static fn (?string $p): bool => $p !== null && $p !== ''))),
        );
    }
}
