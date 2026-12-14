<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedRecompensaConcedida;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\RecompensaDoMed;
use App\MasterMed\Repository\MedIndicacaoRepository;
use App\MasterMed\Repository\MedRecompensaConcedidaRepository;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\InstanteDoMed;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * Concede as recompensas de indicação automaticamente (spec master-med 4 regra 12; 7.3, `recompensa.conceder`): quando a
 * conta atinge 1, 3 ou 5 indicações em `conta_criada`, ganha o destaque na vitrine, a fila prioritária e a identidade
 * visual revisada, uma vez cada ({@see RecompensaDoMed}).
 *
 * Quem dispara: a tarefa que já processa as ordens ({@see \App\MasterMed\MessageHandler\ProcessarOrdensDoMedHandler}), a
 * cada minuto, ANTES do reenvio; nunca dentro da recepção do fato. Quem pede é o Sistema, sem usuário.
 * Pré-condições: o Med está conectado (senão não faz nada); a conta está viva e não suspensa (ativa ou em teste).
 * Fluxo principal: uma consulta agregada traz as contas com indicação convertida e outra as concessões já gravadas
 * (nunca uma consulta por conta). Para cada recompensa que a conta já merece e ainda não tem, grava a concessão e pede a
 * ordem ligada a ela no MESMO flush ({@see PedirOrdemAoMedUseCase}), com a trava da concessão: duas execuções ao mesmo
 * tempo não duplicam (o índice único conta e recompensa é a última defesa).
 * Fluxos alternativos: ordem RECUSADA: a concessão fica "aguardando o Med" e NÃO sai outra ordem; ordem EXPIRADA sem
 * resposta (Med fora do ar): pede de novo, até {@see RecompensaDoMed::MAXIMO_DE_PEDIDOS} pedidos no total, depois fica
 * aguardando; ordem aberta ou confirmada: nada. A concessão não volta atrás se a indicação sumir ou a conta for suspensa
 * depois. Falha ao gravar uma concessão (o índice único ou outro erro do banco) vai ao log só com a classe do erro, o
 * EntityManager volta aberto e limpo e a volta segue com a próxima: uma conta com problema não segura as outras nem o
 * reenvio das ordens, que roda em seguida. Até {@see self::POR_VOLTA} pedidos por volta; o resto fica para a próxima.
 * Pós-condições: cada concessão tem no máximo uma ordem aberta.
 */
final class ConcederRecompensasDoMedUseCase
{
    public const POR_VOLTA = 50;

    /** O tempo de uma volta: passou disso, os pedidos que faltam ficam para a próxima (cada envio pode levar até 15 s). */
    public const ORCAMENTO_EM_SEGUNDOS = 60;

    public const TRAVA = 'master-med-recompensa-';
    public const VIDA_DA_TRAVA = 60.0;

    public function __construct(
        private readonly ConexaoComOMed $conexao,
        private readonly MedIndicacaoRepository $indicacoes,
        private readonly MedRecompensaConcedidaRepository $concessoes,
        private readonly PedirOrdemAoMedUseCase $pedirOrdem,
        private readonly EntityManagerInterface $em,
        private readonly ManagerRegistry $doctrine,
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ClockInterface $relogio,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Quantas ordens pediu nesta volta. */
    public function executar(): int
    {
        if (!$this->conexao->configurada()) {
            return 0;
        }
        $candidatas = $this->indicacoes->convertidasPorContaElegivel();
        if ($candidatas === []) {
            return 0;
        }
        $gravadas = $this->gravadasPorContaERecompensa();
        $fim = $this->relogio->now()->getTimestamp() + self::ORCAMENTO_EM_SEGUNDOS;
        $pedidos = 0;
        foreach ($candidatas as $candidata) {
            foreach (RecompensaDoMed::cases() as $recompensa) {
                if ($pedidos >= self::POR_VOLTA || $this->relogio->now()->getTimestamp() >= $fim) {
                    return $pedidos;
                }
                if ($candidata['total'] < $recompensa->indicacoesNecessarias()) {
                    continue;
                }
                $idDaConta = (int) $candidata['conta']->getId();
                $existente = $gravadas[$idDaConta][$recompensa->value] ?? null;
                if ($this->precisaPedir($existente, $this->agoraSemFracao()) && $this->pedir($idDaConta, $recompensa)) {
                    ++$pedidos;
                }
            }
        }

        return $pedidos;
    }

    /** @return array<int, array<string, MedRecompensaConcedida>> id interno da conta => recompensa => concessão */
    private function gravadasPorContaERecompensa(): array
    {
        $mapa = [];
        foreach ($this->concessoes->todas() as $concessao) {
            $mapa[(int) $concessao->getConta()->getId()][$concessao->getRecompensa()->value] = $concessao;
        }

        return $mapa;
    }

    /**
     * Sem concessão: pede. Com concessão: só se a última ordem expirou sem resposta (estado expirada, ou ainda aberta mas
     * com o prazo vencido, que a volta de expiração encerra logo depois) e ainda não chegou ao máximo de pedidos.
     */
    private function precisaPedir(?MedRecompensaConcedida $concessao, \DateTimeImmutable $agora): bool
    {
        if ($concessao === null) {
            return true;
        }
        $ultima = $concessao->getUltimaOrdem();
        if ($concessao->foiConfirmada() || $concessao->getPedidos() >= RecompensaDoMed::MAXIMO_DE_PEDIDOS) {
            return false;
        }

        return $ultima === null || $ultima->getEstado() === EstadoDaOrdem::Expirada || ($ultima->estaAberta() && $ultima->getExpiraEm() <= $agora);
    }

    /**
     * Falso quando não pediu (outra execução pegou a trava ou já pediu no intervalo, ou a gravação falhou). Recebe o id, e
     * não a conta: depois de uma falha o EntityManager é outro e a conta lida no começo da volta não serve mais.
     */
    private function pedir(int $idDaConta, RecompensaDoMed $recompensa): bool
    {
        $trava = $this->travas->createLock(self::TRAVA . $idDaConta . '-' . $recompensa->value, self::VIDA_DA_TRAVA);
        if (!$trava->acquire(false)) {
            return false;
        }
        try {
            return $this->pedirDentroDaTrava($idDaConta, $recompensa);
        } catch (UniqueConstraintViolationException) {
            // A última defesa: o índice único decidiu. A próxima volta vê a concessão gravada.
            $this->logger->warning('med_api.recompensa_ja_concedida', ['recompensa' => $recompensa->value]);
            $this->esquecerOQueFalhou();

            return false;
        } catch (\Throwable $falha) {
            $this->logger->error('med_api.recompensa_falhou', ['recompensa' => $recompensa->value, 'erro' => $falha::class]);
            $this->esquecerOQueFalhou();

            return false;
        } finally {
            $trava->release();
        }
    }

    /** Falso quando a conta sumiu ou outra execução já pediu no intervalo. */
    private function pedirDentroDaTrava(int $idDaConta, RecompensaDoMed $recompensa): bool
    {
        $conta = $this->em->find(MedConta::class, $idDaConta);
        if ($conta === null) {
            return false;
        }
        // Já dentro da trava: relê do banco o que outra execução pode ter gravado entre a leitura da volta e agora.
        $concessao = $this->concessoes->findOneBy(['conta' => $conta, 'recompensa' => $recompensa]);
        if ($concessao !== null) {
            $this->em->refresh($concessao);
        }
        $agora = $this->agoraSemFracao();
        if (!$this->precisaPedir($concessao, $agora)) {
            return false;
        }
        $concessao ??= new MedRecompensaConcedida($conta, $recompensa, $agora);
        $this->pedirOrdem->executar(new PedidoDeOrdemInput(
            'recompensa.conceder',
            $conta->getIdNoMed(),
            ['recompensa' => $recompensa->value],
            null,
            recompensa: $concessao,
        ));

        // O envio engole o próprio erro (a ordem já está gravada), mas pode ter fechado o EntityManager.
        $this->reabrirSeFechou();

        return true;
    }

    /** O erro de gravação fecha o EntityManager: reabre, ou limpa o que ficou na memória, para o resto da tarefa. */
    private function esquecerOQueFalhou(): void
    {
        if ($this->em->isOpen()) {
            $this->em->clear();
        }
        $this->reabrirSeFechou();
    }

    private function reabrirSeFechou(): void
    {
        if (!$this->em->isOpen()) {
            $this->doctrine->resetManager();
        }
    }

    /** Agora no fuso do sistema e sem fração de segundo (a coluna é TIMESTAMP(0)). */
    private function agoraSemFracao(): \DateTimeImmutable
    {
        $agora = InstanteDoMed::noFusoDoSistema(\DateTimeImmutable::createFromInterface($this->relogio->now()));

        return $agora->setTime((int) $agora->format('H'), (int) $agora->format('i'), (int) $agora->format('s'));
    }
}
