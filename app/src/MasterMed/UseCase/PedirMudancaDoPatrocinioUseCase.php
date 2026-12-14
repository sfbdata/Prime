<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeMudancaDoPatrocinioInput;
use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\Entity\MedPatrocinio;
use App\MasterMed\Enum\AcaoSobreOPatrocinio;
use App\MasterMed\Exception\MudancaDoPatrocinioRecusada;
use App\MasterMed\Repository\MedPatrocinioRepository;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\InstanteDoMed;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * O Master liga ou desliga um patrocínio (bi-power da aba Patrocínio e publicidade), e o BlueJus PEDE ao Med (spec
 * master-med 4 regra 17 e 7.3: `patrocinio.publicar` e `patrocinio.pausar`, sem conta). O espelho (`noAr`) não muda aqui:
 * só a confirmação do Med o muda ({@see \App\MasterMed\Service\ConfirmadorDaOrdemDoMed}).
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, pelo POST da tela. Objetivo: uma ordem no Med, sem duplicar.
 * Pré-condições: o Med está conectado; o patrocínio existe; a ação cabe nele ({@see AcaoSobreOPatrocinio::cabeEm()}: ligar o
 * desligado e ainda não encerrado, desligar o que está no ar); nenhum pedido anterior ainda o segura
 * ({@see \App\MasterMed\Entity\MedOrdem::seguraOPatrocinio()}).
 * Fluxo principal: pega a trava do patrocínio, lê o patrocínio e o último pedido já dentro dela e entrega o pedido ao
 * {@see PedirOrdemAoMedUseCase}, que grava a ordem pendente e a liga ao patrocínio no mesmo flush, e tenta mandar na hora.
 * Fluxos alternativos: qualquer pré-condição falsa é {@see MudancaDoPatrocinioRecusada} e nada é gravado. Dois cliques ao
 * mesmo tempo: o segundo não pega a trava (ou a pega depois e vê o pedido aberto) e é recusado como `pedido_aberto`.
 * Pós-condições: uma ordem aberta ligada ao patrocínio; a linha mostra "Pedido enviado, aguardando o Med".
 */
final class PedirMudancaDoPatrocinioUseCase
{
    public const TRAVA = 'master-med-patrocinio-';

    /** Folga sobre o envio na hora (teto de 15 s do envio); a trava é solta no fim. */
    public const VIDA_DA_TRAVA = 60.0;

    public function __construct(
        private readonly ConexaoComOMed $conexao,
        private readonly MedPatrocinioRepository $patrocinios,
        private readonly PedirOrdemAoMedUseCase $pedirOrdem,
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(PedidoDeMudancaDoPatrocinioInput $input): OrdemPedidaOutput
    {
        if (!$this->conexao->configurada()) {
            throw new MudancaDoPatrocinioRecusada(MudancaDoPatrocinioRecusada::MED_NAO_CONECTADO);
        }
        $trava = $this->travas->createLock(self::TRAVA . $input->id, self::VIDA_DA_TRAVA);
        if (!$trava->acquire(false)) {
            throw new MudancaDoPatrocinioRecusada(MudancaDoPatrocinioRecusada::PEDIDO_ABERTO);
        }
        try {
            $agora = InstanteDoMed::noFusoDoSistema(\DateTimeImmutable::createFromInterface($this->relogio->now()));
            $patrocinio = $this->patrocinioQueAceita($input, $agora);
            $this->exigirSemPedidoAberto($patrocinio, $agora);

            return $this->pedirOrdem->executar(new PedidoDeOrdemInput(
                $input->acao->tipoDaOrdem(),
                null,
                $this->dados($input->acao, $patrocinio),
                $input->pedidaPor,
                patrocinio: $patrocinio,
            ));
        } finally {
            $trava->release();
        }
    }

    private function patrocinioQueAceita(PedidoDeMudancaDoPatrocinioInput $input, \DateTimeImmutable $agora): MedPatrocinio
    {
        $patrocinio = $this->patrocinios->porId($input->id) ?? throw new MudancaDoPatrocinioRecusada(MudancaDoPatrocinioRecusada::PATROCINIO_DESCONHECIDO);
        if (!$input->acao->cabeEm($patrocinio, $agora->setTime(0, 0))) {
            throw new MudancaDoPatrocinioRecusada(MudancaDoPatrocinioRecusada::SITUACAO_NAO_PERMITE);
        }

        return $patrocinio;
    }

    private function exigirSemPedidoAberto(MedPatrocinio $patrocinio, \DateTimeImmutable $agora): void
    {
        if ($patrocinio->getUltimaOrdem()?->seguraOPatrocinio($agora) === true) {
            throw new MudancaDoPatrocinioRecusada(MudancaDoPatrocinioRecusada::PEDIDO_ABERTO);
        }
    }

    /**
     * Os `dados` da ordem: ligar leva o cadastro inteiro (o Med cria ou atualiza pelo `id`); desligar só o `id`.
     *
     * @return array<string, mixed>
     */
    private function dados(AcaoSobreOPatrocinio $acao, MedPatrocinio $patrocinio): array
    {
        if ($acao === AcaoSobreOPatrocinio::Pausar) {
            return ['id' => (int) $patrocinio->getId()];
        }

        return [
            'id' => (int) $patrocinio->getId(),
            'patrocinador' => $patrocinio->getPatrocinador(),
            'segmento' => $patrocinio->getSegmento(),
            'peca' => $patrocinio->getPeca(),
            'inicio' => $patrocinio->getInicio()->format('Y-m-d'),
            'fim' => $patrocinio->getFim()?->format('Y-m-d'),
            'ufs' => $patrocinio->getUfs(),
        ];
    }
}
