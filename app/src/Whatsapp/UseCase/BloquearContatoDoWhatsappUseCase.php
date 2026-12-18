<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\DestinoNaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * O primário bloqueia ou desbloqueia o contato de uma conversa (§5; desenho 22, "Bloquear contato").
 *
 * Bloquear: a Meta só aceita quem escreveu nas últimas 24 horas (fora disso, o texto do desenho explica e sugere o
 * descadastro). A Meta bloqueia primeiro; depois o contato fica bloqueado aqui, e a guarda de envio para de mandar.
 * Desbloquear: a Meta desbloqueia (sem regra de janela) e o contato volta. A trilha registra os dois, sem texto.
 */
final readonly class BloquearContatoDoWhatsappUseCase
{
    public const FORA_DA_JANELA = 'A Meta só permite bloquear quem escreveu ao escritório nas últimas 24 horas, e este contato não escreveu nesse período. Alternativa: registre o descadastramento e arquive a conversa.';

    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private ConexaoAtivaDoWhatsapp $conexao,
        private ClienteDaMeta $meta,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    public function bloquear(User $usuario, Tenant $tenant, int $conversaId): void
    {
        $this->primario->exigir($usuario, $tenant);
        $conversa = $this->conversas->doEscritorioPorId($tenant, $conversaId)
            ?? throw new PedidoRecusadoNoWhatsapp('Conversa não encontrada.');
        $contato = $conversa->getContato();
        if ($contato->estaBloqueado()) {
            return;
        }
        if (!$this->guarda->janelaAberta($conversa)) {
            throw new PedidoRecusadoNoWhatsapp(self::FORA_DA_JANELA);
        }
        try {
            $this->meta->bloquearUsuario($this->conexao->acessoDe($tenant), DestinoNaMeta::doContato($contato));
        } catch (FalhaNaMeta $e) {
            throw new PedidoRecusadoNoWhatsapp(131047 === $e->codigo ? self::FORA_DA_JANELA : \sprintf('A Meta não bloqueou o contato (código %d). Tente de novo em instantes.', $e->codigo), 0, $e);
        }
        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $contato): void {
            $contato->bloquear($usuario, \DateTimeImmutable::createFromInterface($this->relogio->now()));
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Bloqueio, 'contato_bloqueado', ['contato_id' => $contato->getId()], $usuario, conversaId: $conversa->getId());
            $this->em->flush();
        });
    }

    public function desbloquear(User $usuario, Tenant $tenant, int $conversaId): void
    {
        $this->primario->exigir($usuario, $tenant);
        $conversa = $this->conversas->doEscritorioPorId($tenant, $conversaId)
            ?? throw new PedidoRecusadoNoWhatsapp('Conversa não encontrada.');
        $contato = $conversa->getContato();
        if (!$contato->estaBloqueado()) {
            return;
        }
        try {
            $this->meta->desbloquearUsuario($this->conexao->acessoDe($tenant), DestinoNaMeta::doContato($contato));
        } catch (FalhaNaMeta $e) {
            throw new PedidoRecusadoNoWhatsapp(\sprintf('A Meta não desbloqueou o contato (código %d). Tente de novo em instantes.', $e->codigo), 0, $e);
        }
        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $contato): void {
            $contato->desbloquear();
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Bloqueio, 'contato_desbloqueado', ['contato_id' => $contato->getId()], $usuario, conversaId: $conversa->getId());
            $this->em->flush();
        });
    }
}
