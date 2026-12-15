<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** Tudo que as quatro abas do grupo 1 do /master/med mostram, montado pelo `MontarPainelDoMasterMedUseCase`. */
final readonly class PainelDoMasterMedOutput
{
    /**
     * Domínio dos sites dos médicos no indicador "Sites publicados". NÃO segue o domínio salvo nas Configurações
     * globais: pela regra 8 da spec, a mudança só vale depois que o Med confirmar (ordem `configuracao.definir`, ainda
     * desligada), então o indicador fica com este valor até lá.
     */
    public const DOMINIO_DOS_SITES = 'bluejus.com.br';

    /**
     * @param list<ContaDoPainel>        $contas
     * @param list<UsuarioDoPainel>      $usuarios
     * @param list<RevisaoDeCrmDoPainel> $revisaoDeCrm
     * @param list<AlertaDoPainel>       $alertas
     * @param list<ConsumoDaContaDoPainel>      $consumoPorConta     Planos, Financeiro e Desempenho (P7a)
     * @param list<LinhaDeAuditoriaDoPainel>    $auditoria           a trilha, da mais nova para a mais velha (P7a)
     * @param list<MetricaDaContaDoPainel>      $metricas            uma linha por conta viva não suspensa (P7b)
     * @param list<ChamadoDoPainel>             $chamados            os não concluídos de conta viva, do mais novo para o mais antigo (P8a)
     * @param list<IndicacaoDoPainel>           $indicacoes          as de conta viva, da mais nova para a mais velha (P8a)
     * @param list<PatrocinioDoPainel>          $patrocinios         do mais novo para o mais antigo (P8b)
     * @param list<AvisoDoPainel>               $avisos              os avisos da Central de Notificações, do mais novo para o mais antigo (P9b)
     * @param list<ArtigoDoPainel>              $artigos             os de conta viva, sem rascunho, do mais novo para o mais antigo (P9a)
     * @param list<CampanhaDoPainel>            $campanhas           as 100 campanhas mais novas da Central de envios do Med, sem testes (P9c)
     */
    public function __construct(
        public IndicadoresDoPainel $indicadores,
        public ?GraficoDeCrescimento $grafico,
        public array $alertas,
        public array $contas,
        public array $usuarios,
        public array $revisaoDeCrm,
        public int $pendentesDaRevisao,
        /** Há o mesmo CRM (UF e número) em mais de uma conta viva. */
        public bool $crmRepetido,
        /** O Med está conectado (ConexaoComOMed::configurada): sem isso, suspender, reativar e excluir ficam desligados. */
        public bool $medConectado = false,
        public array $consumoPorConta = [],
        public array $auditoria = [],
        public array $metricas = [],
        public ?ConfiguracaoDoPainel $configuracao = null,
        /** Soma dos lançamentos de custo da categoria Med no mês corrente, em centavos (Financeiro, P7b). */
        public int $custoDoMesEmCentavos = 0,
        public array $chamados = [],
        public array $indicacoes = [],
        /** Soma dos orçamentos aceitos no mês corrente nas contas vivas, em centavos (Financeiro, P8a). */
        public int $ajustesDoMesEmCentavos = 0,
        /** O mês corrente (dia 1), o mês escrito nos números do Financeiro. */
        public ?\DateTimeImmutable $mesCorrente = null,
        public array $patrocinios = [],
        /** Hoje (fuso do sistema, meia-noite): o início sugerido na janela "Novo patrocínio". */
        public ?\DateTimeImmutable $hoje = null,
        public array $artigos = [],
        public array $avisos = [],
        public array $campanhas = [],
    ) {
    }

    public function dominioDosSites(): string
    {
        return self::DOMINIO_DOS_SITES;
    }

    /** @return list<ContaDoPainel> */
    public function contasRetidas(): array
    {
        return array_values(array_filter($this->contas, static fn (ContaDoPainel $c): bool => $c->siteRetido));
    }
}
