<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\FatoRecebidoInput;
use App\MasterMed\DTO\ResultadoDoRecebimento;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedFatoRecebido;
use App\MasterMed\Entity\MedIntegracao;
use App\MasterMed\Enum\ResultadoDoFato;
use App\MasterMed\Enum\SentidoDaIntegracao;
use App\MasterMed\Exception\FatoRecusado;
use App\MasterMed\Repository\MedFatoRecebidoRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Service\AplicadorDosFatosDoMed;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\LeitorDoFatoDoMed;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * O Med manda um fato ao BlueJus pela API 1 (spec master-med 7.1), com a assinatura já conferida pelo controller.
 *
 * Quem dispara: o servidor do Med, a cada fato (conta criada, usuário removido, consumo do mês, resposta de ordem).
 * Objetivo: manter o espelho do painel do Master Med igual ao Med, sem dado de paciente.
 * Fluxo: mensagem já vista responde "repetido" sem mexer em nada; senão o corpo passa pelo envelope e pela lista
 * fechada, o fato vai ao espelho e o recibo `aceito` é gravado, tudo numa transação só, e a ligação da chave fica
 * ativa. Fora do contrato: a mensagem inteira é recusada (nada do espelho muda) e o recibo `recusado` guarda o código
 * e o NOME do campo, nunca o valor. Duas entregas simultâneas da mesma mensagem: a segunda bate na chave única do
 * recibo e também responde "repetido".
 */
final class ReceberFatoDoMedUseCase
{
    private const CHAVE_UNICA_DA_MENSAGEM = 'uniq_med_fato_recebido_id_da_mensagem';

    public function __construct(
        private readonly MedFatoRecebidoRepository $fatos,
        private readonly MedIntegracaoRepository $integracoes,
        private readonly LeitorDoFatoDoMed $leitor,
        private readonly AplicadorDosFatosDoMed $aplicador,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(FatoRecebidoInput $input): ResultadoDoRecebimento
    {
        if ($this->fatos->porIdDaMensagem($input->idDaMensagem) !== null) {
            return ResultadoDoRecebimento::repetido();
        }
        try {
            $fato = $this->leitor->ler($input->corpo, $input->idDaMensagem);
        } catch (FatoRecusado $recusa) {
            return $this->gravarUmaVez(fn () => $this->gravarRecusa($input, $recusa))
                ?? ResultadoDoRecebimento::recusado($recusa->codigo, $recusa->campoSeguro());
        }

        return $this->gravarUmaVez(fn () => $this->aplicarEGravar($input, $fato)) ?? ResultadoDoRecebimento::aceito();
    }

    /**
     * Grava numa transação só. A corrida com outra entrega da mesma mensagem devolve "repetido"; qualquer outra
     * violação sobe (o Med recebe erro e manda de novo).
     */
    private function gravarUmaVez(callable $gravacao): ?ResultadoDoRecebimento
    {
        try {
            $this->em->wrapInTransaction($gravacao);
        } catch (UniqueConstraintViolationException $violacao) {
            if (!str_contains($violacao->getMessage(), self::CHAVE_UNICA_DA_MENSAGEM)) {
                throw $violacao;
            }

            return ResultadoDoRecebimento::repetido();
        }

        return null;
    }

    private function aplicarEGravar(FatoRecebidoInput $input, FatoDoMed $fato): void
    {
        $agora = $this->relogio->now();
        $aplicacao = $this->aplicador->aplicar($fato, $agora);
        $this->em->persist($this->recibo($input, $fato->tipo, ResultadoDoFato::Aceito, $agora, $fato->aconteceuEm, $aplicacao->motivo, $aplicacao->conta, $fato->versao));
        $this->registrarNaIntegracao($input->idDaChave, $agora);
    }

    private function gravarRecusa(FatoRecebidoInput $input, FatoRecusado $recusa): void
    {
        [$tipo, $aconteceuEm] = $this->leitor->legivelParaORecibo($input->corpo);
        $motivo = mb_substr($recusa->codigo . ':' . $recusa->campoSeguro(), 0, 60);
        $this->em->persist($this->recibo($input, $tipo, ResultadoDoFato::Recusado, $this->relogio->now(), $aconteceuEm, $motivo, null, 1));
    }

    private function recibo(
        FatoRecebidoInput $input,
        string $tipo,
        ResultadoDoFato $resultado,
        \DateTimeImmutable $agora,
        ?\DateTimeImmutable $aconteceuEm,
        ?string $motivo,
        ?MedConta $conta,
        int $versao,
    ): MedFatoRecebido {
        return new MedFatoRecebido(
            $input->idDaMensagem,
            $input->idDaChave,
            $tipo,
            $agora,
            $resultado,
            hash('sha256', $input->corpo),
            $versao,
            $aconteceuEm === null ? null : InstanteDoMed::noFusoDoSistema($aconteceuEm),
            $motivo,
            $conta,
        );
    }

    /** A ligação desta chave no sentido dos fatos: criada no primeiro fato aceito, ativa a cada um. */
    private function registrarNaIntegracao(string $idDaChave, \DateTimeImmutable $agora): void
    {
        $integracao = $this->integracoes->daChaveENoSentido($idDaChave, SentidoDaIntegracao::Fatos);
        if ($integracao === null) {
            $integracao = new MedIntegracao($idDaChave, SentidoDaIntegracao::Fatos, $agora, $agora);
            $this->em->persist($integracao);
        }
        $integracao->registrarFatoRecebido($agora);
    }
}
