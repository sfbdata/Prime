<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\ArquivoCsvDoMed;
use App\MasterMed\DTO\ContaExportada;
use App\Shared\Formato\CelulaDeCsv;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Monta os dois CSVs do painel do Master Med (desenho 21, `baixarCsv`, L304-310): a lista de contas (uma linha por conta) e
 * os dados de uma conta (duas colunas, Campo e Valor). UTF-8 com BOM e `;`, na língua da tela, com a célula segura contra
 * fórmula de planilha. Só metadados: nunca e-mail, telefone nem dado de paciente.
 */
final class MontadorDoCsvDasContasDoMed
{
    private const BOM = "\u{FEFF}";

    public function __construct(private readonly TranslatorInterface $tradutor)
    {
    }

    /** @param list<ContaExportada> $contas */
    public function lista(array $contas): ArquivoCsvDoMed
    {
        $cabecalho = array_map($this->t(...), [
            'master.med.rotulo.medico', 'master.med.exportar.crm', 'master.med.rotulo.rqe', 'master.med.rotulo.especialidade',
            'master.med.exportar.cidade', 'master.med.rotulo.modalidade', 'master.med.rotulo.site', 'master.med.rotulo.situacao',
            'master.med.rotulo.atendimentos', 'master.med.exportar.documentos', 'master.med.rotulo.armazenamento',
        ]);
        $linhas = array_map(fn (ContaExportada $c): array => [
            $c->nome ?? $this->t('master.med.sem_nome'),
            $c->crm ?? $this->t('master.med.nao_informado'),
            $this->rqe($c),
            $c->especialidade ?? $this->t('master.med.nao_informado'),
            $c->cidade ?? $this->t('master.med.nao_informado'),
            $this->modalidade($c),
            $c->enderecoDoSite ?? $this->t('master.med.nao_informado'),
            $this->t('master.med.situacao.' . $c->situacao),
            (string) $c->atendimentos,
            (string) $c->documentos,
            $this->armazenamento($c),
        ], $contas);

        return new ArquivoCsvDoMed('med-contas.csv', $this->csv([$cabecalho, ...$linhas]));
    }

    public function daConta(ContaExportada $c): ArquivoCsvDoMed
    {
        $naoInformado = $this->t('master.med.nao_informado');
        $campos = [
            ['master.med.rotulo.medico', $c->nome ?? $this->t('master.med.sem_nome')],
            ['master.med.exportar.crm', $c->crm ?? $naoInformado],
            ['master.med.rotulo.rqe', $this->rqe($c)],
            ['master.med.rotulo.especialidade', $c->especialidade ?? $naoInformado],
            ['master.med.exportar.cidade', $c->cidade ?? $naoInformado],
            ['master.med.rotulo.modalidade', $this->modalidade($c)],
            ['master.med.rotulo.agenda', $c->agenda === null ? $naoInformado : $this->t('master.med.agenda.' . $c->agenda)],
            ['master.med.rotulo.site', $c->enderecoDoSite ?? $naoInformado],
            ['master.med.janela.criada', $c->criadaEm->format('d/m/Y')],
            ['master.med.janela.acesso', $c->ultimoAcessoEm?->format('d/m/Y') ?? $this->t('master.med.sem_acesso')],
            ['master.med.exportar.questionario', $c->questionario === null ? $naoInformado : $c->questionario . '%'],
            ['master.med.rotulo.atendimentos', (string) $c->atendimentos],
            ['master.med.exportar.documentos', (string) $c->documentos],
            ['master.med.rotulo.armazenamento', $this->armazenamento($c)],
        ];
        $linhas = array_map(fn (array $campo): array => [$this->t($campo[0]), $campo[1]], $campos);
        $cabecalho = [$this->t('master.med.exportar.campo'), $this->t('master.med.exportar.valor')];

        return new ArquivoCsvDoMed('med-conta-' . $c->idNoMed . '.csv', $this->csv([$cabecalho, ...$linhas]));
    }

    /** O RQE da conta, ou "sem RQE" (L691-694). */
    private function rqe(ContaExportada $c): string
    {
        return $c->rqe ?? $this->t('master.med.exportar.sem_rqe');
    }

    private function modalidade(ContaExportada $c): string
    {
        return $c->modalidade === null ? $this->t('master.med.nao_informado') : $this->t('master.med.modalidade.' . $c->modalidade);
    }

    /** "1,5 GB" (`gb()` do desenho, L162), no formato da língua da tela. */
    private function armazenamento(ContaExportada $c): string
    {
        return $this->tradutor->trans('master.med.indicador.armazenamento_valor', ['gb' => $c->armazenamentoEmGb]);
    }

    private function t(string $chave): string
    {
        return $this->tradutor->trans($chave);
    }

    /** @param list<list<string>> $linhas */
    private function csv(array $linhas): string
    {
        return self::BOM . implode("\n", array_map(static fn (array $l): string => implode(';', array_map(CelulaDeCsv::segura(...), $l)), $linhas)) . "\n";
    }
}
