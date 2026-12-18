<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Nota interna na conversa (F65): só a equipe vê, nunca vai para a Meta, não passa pela guarda de envio (vale fora da
 * janela de 24 horas) e não muda o "não respondida". A trilha registra a nota sem o texto (O4).
 */
final readonly class EscreverNotaInternaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws \InvalidArgumentException texto vazio ou longo demais
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, string $texto): MensagemDoWhatsapp
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        if ($this->visibilidade->ehDeOutro($usuario, $tenant, $conversa)) {
            throw new ConversaDeOutroResponsavel($conversa->getResponsavel()?->getFullName() ?? '');
        }
        MensagemDoWhatsapp::textoValido($texto); // fora da transação: a exceção não fecha o EntityManager

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $texto): MensagemDoWhatsapp {
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            $nota = MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), $texto, $usuario, $agora);
            $this->em->persist($nota);
            $this->em->flush();
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Geral,
                'nota_interna',
                ['mensagem_id' => $nota->getId()],
                $usuario,
                $this->papel->de($usuario, $tenant),
                $conversa->getId(),
            );
            $this->em->flush();

            return $nota;
        });
    }
}
