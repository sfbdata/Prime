<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\UserRepository;
use App\Service\PermissionChecker;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * "Ver como colaborador" da engrenagem (F41, desenho L1308; spec whatsapp-api-oficial-1812 §5: só o primário). O
 * primário escolhe um colaborador e a central passa a mostrar o que ESSA pessoa vê: a lista, a conversa e o anexo pela
 * {@see VisibilidadeDasConversas} dela, e a tela sem os itens do primário. Só leitura: enquanto dura, o
 * {@see \App\Whatsapp\EventListener\SoLeituraNoVerComoListener} recusa toda escrita do WhatsApp.
 *
 * Fica na sessão, por escritório (o desenho guarda a escolha no navegador, `bj-wa-vercolab`). Conferido a cada uso: se
 * quem pediu deixou de ser primário, ou o colaborador saiu do escritório, virou primário ou perdeu o WhatsApp, a visão
 * acaba sozinha e a central volta a ser a da própria pessoa.
 */
final readonly class VerComoColaborador
{
    private const SESSAO = 'whatsapp_ver_como';
    private const MODULO = 'whatsapp';

    public function __construct(
        private RequestStack $requests,
        private PrimarioDoWhatsapp $primario,
        private PermissionChecker $permissionChecker,
        private UserRepository $usuarios,
    ) {
    }

    /**
     * Quem a central mostra: o colaborador escolhido, se a visão vale; senão, a própria pessoa.
     */
    public function quemVe(User $ator, Tenant $tenant): User
    {
        return $this->colaboradorVisto($ator, $tenant) ?? $ator;
    }

    /** O colaborador da visão em curso, ou nulo (sem visão, ou a visão deixou de valer e foi encerrada). */
    public function colaboradorVisto(User $ator, Tenant $tenant): ?User
    {
        $visoes = $this->sessao()?->get(self::SESSAO);
        $id = \is_array($visoes) ? ($visoes[(int) $tenant->getId()] ?? null) : null;
        if (!\is_int($id)) {
            return null;
        }
        $colaborador = $this->primario->ehPrimario($ator, $tenant) ? $this->usuarios->findColaboradorAtivoPorIdETenant($id, $tenant) : null;
        if (null === $colaborador || !$this->podeSerVisto($ator, $colaborador, $tenant)) {
            $this->sair($tenant);

            return null;
        }

        return $colaborador;
    }

    /**
     * Começa a ver a central como o colaborador (ou troca de colaborador).
     *
     * @throws AccessDeniedException quem pede não é primário
     * @throws \InvalidArgumentException o colaborador não pode ser escolhido
     */
    public function entrar(User $ator, Tenant $tenant, int $colaboradorId): User
    {
        $this->exigirPrimario($ator, $tenant);
        $colaborador = $this->usuarios->findColaboradorAtivoPorIdETenant($colaboradorId, $tenant);
        if (null === $colaborador || !$this->podeSerVisto($ator, $colaborador, $tenant)) {
            throw new \InvalidArgumentException('Escolha um colaborador do escritório que usa o WhatsApp.');
        }
        $sessao = $this->sessao() ?? throw new \LogicException('Ver como colaborador precisa da sessão.');
        $visoes = $sessao->get(self::SESSAO);
        $visoes = \is_array($visoes) ? $visoes : [];
        $visoes[(int) $tenant->getId()] = (int) $colaborador->getId();
        $sessao->set(self::SESSAO, $visoes);

        return $colaborador;
    }

    public function sair(Tenant $tenant): void
    {
        $sessao = $this->sessao();
        $visoes = $sessao?->get(self::SESSAO);
        if (null === $sessao || !\is_array($visoes)) {
            return;
        }
        unset($visoes[(int) $tenant->getId()]);
        if ([] === $visoes) {
            $sessao->remove(self::SESSAO);

            return;
        }
        $sessao->set(self::SESSAO, $visoes);
    }

    /**
     * A sessão tem alguma visão em curso (em qualquer escritório): a guarda de só leitura não precisa do usuário.
     */
    public static function haVisaoNaSessao(SessionInterface $sessao): bool
    {
        $visoes = $sessao->get(self::SESSAO);

        return \is_array($visoes) && [] !== $visoes;
    }

    /**
     * Os colaboradores que o primário pode escolher: ativos no escritório, com o WhatsApp, que não são primários.
     *
     * @return list<array{id: int, nome: string}>
     *
     * @throws AccessDeniedException quem pede não é primário
     */
    public function colaboradores(User $ator, Tenant $tenant): array
    {
        $this->exigirPrimario($ator, $tenant);
        $lista = [];
        foreach ($this->usuarios->findColaboradoresAtivosPorTenant($tenant) as $usuario) {
            if ($this->podeSerVisto($ator, $usuario, $tenant)) {
                $lista[] = ['id' => (int) $usuario->getId(), 'nome' => (string) $usuario->getFullName()];
            }
        }

        return $lista;
    }

    private function podeSerVisto(User $ator, User $colaborador, Tenant $tenant): bool
    {
        return $colaborador->getId() !== $ator->getId()
            && $this->permissionChecker->canAccessModule($colaborador, $tenant, self::MODULO)
            && !$this->primario->ehPrimario($colaborador, $tenant);
    }

    private function exigirPrimario(User $ator, Tenant $tenant): void
    {
        if (!$this->primario->ehPrimario($ator, $tenant)) {
            throw new AccessDeniedException('Só o usuário primário vê a central como um colaborador.');
        }
    }

    private function sessao(): ?SessionInterface
    {
        $request = $this->requests->getMainRequest();

        return null !== $request && $request->hasSession() ? $request->getSession() : null;
    }
}
