<?php

declare(strict_types=1);

namespace App\Integracao\Service;

use App\Integracao\DTO\IntegracaoFinblueOutput;
use App\Integracao\Entity\EstadoDaIntegracaoFinblue;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Monta o que a seção INTEGRAÇÕES mostra a partir da integração gravada (ou da falta dela): estado do momento (o
 * código vencido já aparece como "não vinculado"), segundos até o código vencer, dados do vínculo, última consulta do
 * FinBlue e o histórico.
 */
final class VisaoDaIntegracaoFinblue
{
    private const CHAVE = 'menu.usuario.configuracoes.finblue.';

    public function __construct(
        private readonly IntegracaoFinblueRepository $repository,
        private readonly HistoricoDaIntegracaoFinblue $historico,
        private readonly TranslatorInterface $tradutor,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @param ?string $codigo o código recém-gerado, sem hífen; só na resposta de quem o gerou */
    public function montar(?IntegracaoFinblue $integracao, ?string $codigo = null): IntegracaoFinblueOutput
    {
        $agora = $this->relogio->now();
        if ($integracao === null) {
            return new IntegracaoFinblueOutput(EstadoDaIntegracaoFinblue::Desligado->value, null, null, null, null, null, $this->consulta(null), []);
        }
        $estado = $integracao->estadoEm($agora);
        $vinculado = $estado === EstadoDaIntegracaoFinblue::Vinculado;

        return new IntegracaoFinblueOutput(
            $estado->value,
            $estado === EstadoDaIntegracaoFinblue::Aguardando && $codigo !== null ? CodigoDeVinculo::paraExibir($codigo) : null,
            $estado === EstadoDaIntegracaoFinblue::Aguardando ? $this->segundosAte($integracao->getCodigoValidoAte(), $agora) : null,
            $vinculado ? $integracao->getOrganizacaoNome() : null,
            $vinculado && $integracao->getVinculadoEm() !== null ? HistoricoDaIntegracaoFinblue::dataEHora($integracao->getVinculadoEm()) : null,
            $vinculado ? $this->por($integracao) : null,
            $this->consulta($vinculado ? $integracao : null),
            $this->historico->montar($this->repository->linhasDaAuditoria($integracao, HistoricoDaIntegracaoFinblue::MAXIMO * 2), $agora),
            [
                'contrato' => $integracao->enviaContrato(),
                'identificacao' => $integracao->enviaIdentificacao(),
                'modo' => $integracao->getModoDosDocumentos()->value,
            ],
        );
    }

    private function segundosAte(?\DateTimeImmutable $validade, \DateTimeImmutable $agora): int
    {
        return $validade === null ? 0 : max(0, $validade->getTimestamp() - $agora->getTimestamp());
    }

    private function por(IntegracaoFinblue $integracao): string
    {
        $nome = trim((string) $integracao->getVinculadoPor()?->getFullName());

        return $nome !== '' ? $nome : $this->tradutor->trans(self::CHAVE . 'por_desconhecido');
    }

    /** "02/12/2026, 10:15, 50 pastas" ou "Ainda não consultou" (desenho bj-config.js). */
    private function consulta(?IntegracaoFinblue $integracao): string
    {
        $em = $integracao?->getUltimaConsultaEm();
        if ($integracao === null || $em === null) {
            return $this->tradutor->trans(self::CHAVE . 'ainda_nao_consultou');
        }

        return $this->tradutor->trans(self::CHAVE . 'consulta_valor', [
            'em' => HistoricoDaIntegracaoFinblue::dataEHora($em),
            'n' => (int) $integracao->getUltimaConsultaPastas(),
        ]);
    }
}
