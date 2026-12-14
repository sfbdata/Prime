<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\Entity\Auth\User;
use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Exception\ContaDoMedDesconhecida;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Service\AplicadorDosFatosDoMed;
use App\MasterMed\Service\CofreDasOrdensDoMed;
use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * O Master pede uma ordem ao Med pela API 2 (spec master-med 7.2(b) e 7.3): suspender conta, reter site, responder
 * chamado, publicar patrocínio.
 *
 * Quem dispara: o Master Med, num clique do painel (a tela chega do P5 em diante; o controller confere o papel).
 * Objetivo: que o Med execute a ação; o espelho só muda quando o Med confirma (resposta, fato ou conferência).
 * Pré-condições: o tipo e os `dados` estão na lista fechada ({@see ListaFechadaDasOrdens}); a conta, quando o tipo pede,
 * está no espelho.
 * Fluxo principal: confere a lista fechada, acha a conta, grava a ordem pendente (identificador UUID v4 novo, prazo de
 * 24 h, `dados` cifrados num envelope com a conta do pedido) no escopo de plataforma e tenta mandar na hora
 * ({@see EnviadorDeOrdensAoMed}).
 * Fluxos alternativos: fora da lista, {@see \App\MasterMed\Exception\OrdemInvalida}; conta fora do espelho,
 * {@see ContaDoMedDesconhecida}; nos dois, nada é gravado. Falha no envio não desfaz a ordem: ela fica pendente e a
 * tarefa de reenvio ({@see ProcessarOrdensDoMedUseCase}) tenta de novo com espera crescente.
 * Pós-condições: a ordem existe (pendente, entregue, confirmada ou recusada) e o painel mostra "aguardando o Med".
 * Ordem sobre um chamado, um artigo, um patrocínio, um aviso ou uma recompensa: o pedido leva o registro e ele guarda a ordem como a última dele
 * no MESMO flush (a ordem não diz de que registro é, porque os dados dela são cifrados). Sem `pedidaPor`, o pedido é do
 * Sistema.
 * Auditoria: MedOrdem é Auditavel; o pedido é um registro e a resposta do Med outro, os dois sem escritório (spec 9).
 */
final class PedirOrdemAoMedUseCase
{
    public const PRAZO = '+24 hours';

    /**
     * A primeira vez da tarefa de reenvio: o envio na hora é dono da ordem nesse intervalo, então a volta de 60 s não
     * a manda de novo enquanto a chamada daqui ainda corre. Se a chamada falhar, o Enviador agenda a espera normal.
     */
    public const PRIMEIRO_REENVIO = '+2 minutes';

    private const NOME_SEM_CADASTRO = 'Master';

    /** O nome do pedido sem usuário (a concessão automática de recompensa). */
    public const NOME_DO_SISTEMA = 'Sistema';

    public function __construct(
        private readonly ListaFechadaDasOrdens $lista,
        private readonly MedContaRepository $contas,
        private readonly CofreDasOrdensDoMed $cofre,
        private readonly EnviadorDeOrdensAoMed $enviador,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function executar(PedidoDeOrdemInput $input): OrdemPedidaOutput
    {
        $dados = $this->lista->validar($input->tipo, $input->idDaContaNoMed, $input->dados);
        $conta = $this->contaDoEspelho($input->idDaContaNoMed);
        $ordem = $this->novaOrdem($input, $conta, $dados);
        $this->escopoDePlataforma->executar(function () use ($ordem, $input): void {
            $this->em->persist($ordem);
            $input->chamado?->ligarAOrdem($ordem);
            $input->artigo?->ligarAOrdem($ordem);
            $input->patrocinio?->ligarAOrdem($ordem, $ordem->getPedidaEm());
            $this->ligarOAviso($input, $ordem);
            if ($input->recompensa !== null) {
                $input->recompensa->registrarPedido($ordem);
                $this->em->persist($input->recompensa);
            }
            $this->em->flush();
        });
        $this->enviarSemDesfazer($ordem);

        return OrdemPedidaOutput::fromEntity($ordem);
    }

    /** O aviso novo nasce junto da ordem: o mesmo flush grava os dois e o aviso já guarda a ordem. */
    private function ligarOAviso(PedidoDeOrdemInput $input, MedOrdem $ordem): void
    {
        if ($input->aviso === null) {
            return;
        }
        $input->aviso->ligarAOrdem($ordem);
        $this->em->persist($input->aviso);
    }

    private function contaDoEspelho(?int $idNoMed): ?MedConta
    {
        if ($idNoMed === null) {
            return null;
        }

        return $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $idNoMed) ?? throw new ContaDoMedDesconhecida($idNoMed);
    }

    private function novaOrdem(PedidoDeOrdemInput $input, ?MedConta $conta, string $dados): MedOrdem
    {
        $agora = $this->agoraSemFracao();

        return new MedOrdem(
            idDaOrdem: self::uuid(),
            tipo: $input->tipo,
            pedidaPorNome: $input->pedidaPor === null ? self::NOME_DO_SISTEMA : self::nomeDe($input->pedidaPor),
            pedidaEm: $agora,
            expiraEm: $agora->modify(self::PRAZO),
            conta: $conta,
            dados: $this->cofre->cifrar(ListaFechadaDasOrdens::envelope($input->idDaContaNoMed, $dados)),
            pedidaPor: $input->pedidaPor,
            proximaTentativaEm: $agora->modify(self::PRIMEIRO_REENVIO),
        );
    }

    /** A ordem já está gravada: qualquer falha no envio fica para o reenvio, sem levar o pedido junto. */
    private function enviarSemDesfazer(MedOrdem $ordem): void
    {
        try {
            $this->enviador->enviar($ordem);
        } catch (\Throwable $falha) {
            $this->logger->error('med_api.envio_da_ordem_falhou', ['idDaOrdem' => $ordem->getIdDaOrdem(), 'erro' => $falha::class]);
        }
    }

    /** Agora no fuso do sistema, sem a fração de segundo: o `pedidaEm` do corpo é o mesmo antes e depois de gravar. */
    private function agoraSemFracao(): \DateTimeImmutable
    {
        $agora = InstanteDoMed::noFusoDoSistema($this->relogio->now());

        return $agora->setTime((int) $agora->format('H'), (int) $agora->format('i'), (int) $agora->format('s'));
    }

    /** O nome do Master que vai no `pedidaPor` (até 120 caracteres). */
    private static function nomeDe(User $usuario): string
    {
        $nome = trim(mb_scrub((string) $usuario->getFullName(), 'UTF-8'));

        return mb_substr($nome !== '' ? $nome : self::NOME_SEM_CADASTRO, 0, 120);
    }

    /** UUID v4 em minúsculas (o `X-Bluejus-Mensagem` e o `id` do corpo). */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
