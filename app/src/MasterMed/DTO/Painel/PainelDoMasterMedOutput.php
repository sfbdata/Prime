<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** Tudo que as quatro abas do grupo 1 do /master/med mostram, montado pelo `MontarPainelDoMasterMedUseCase`. */
final readonly class PainelDoMasterMedOutput
{
    /** Domínio dos sites dos médicos, até a configuração global (PR 7) trazer o valor guardado. */
    public const DOMINIO_DOS_SITES = 'bluejus.com.br';

    /**
     * @param list<ContaDoPainel>        $contas
     * @param list<UsuarioDoPainel>      $usuarios
     * @param list<RevisaoDeCrmDoPainel> $revisaoDeCrm
     * @param list<AlertaDoPainel>       $alertas
     * @param list<ConsumoDaContaDoPainel>      $consumoPorConta     Planos, Financeiro e Desempenho (P7a)
     * @param list<LinhaDeAuditoriaDoPainel>    $auditoria           a trilha, da mais nova para a mais velha (P7a)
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
