<?php

declare(strict_types=1);

namespace App\Djen\Twig;

use App\Djen\Service\JanelaDaOabMonitorada;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Produto\Enum\Produto;
use App\Produto\Service\ModulosDoEscritorio;
use App\Produto\Service\ProdutosNaTela;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Http\AccessMapInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `pedir_oab_monitorada()`: o parcial `layout/_globais/janela_oab_monitorada.html.twig` pergunta se desenha a janela
 * que pede o cadastro da OAB no Push Processual (decisão A38). Só para quem vê o item "Push Processual" no menu (a
 * mesma condição do `_sidebar`: produto Expediente, módulo djen e módulo push ligado), na página principal, em GET,
 * nas telas do sistema (fora das rotas públicas do access_control e fora da própria tela de cadastro das OABs).
 * Uma falha aqui some com a janela, nunca com a página.
 */
final class JanelaDaOabMonitoradaExtension extends AbstractExtension implements ResetInterface
{
    private const MODULO = 'djen';
    private const TELA_DO_CADASTRO = 'push_processual_oabs';

    private bool $montado = false;

    /** @var array{numero: ?string, uf: ?string, eu: string}|null */
    private ?array $pedido = null;

    public function __construct(
        private readonly Security $security,
        private readonly RequestStack $requests,
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly ProdutosNaTela $produtosNaTela,
        private readonly ModulosDoEscritorio $modulos,
        private readonly JanelaDaOabMonitorada $janela,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'security.access_map')]
        private readonly AccessMapInterface $mapaDeAcesso,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('pedir_oab_monitorada', $this->pedir(...)),
        ];
    }

    /** @return array{numero: ?string, uf: ?string, eu: string}|null */
    public function pedir(): ?array
    {
        if (!$this->montado) {
            $this->pedido = $this->montarSemDerrubar();
            $this->montado = true;
        }

        return $this->pedido;
    }

    public function reset(): void
    {
        $this->montado = false;
        $this->pedido = null;
    }

    /** @return array{numero: ?string, uf: ?string, eu: string}|null */
    private function montarSemDerrubar(): ?array
    {
        $usuario = $this->security->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        $request = $this->paginaPrincipal();
        if (!$usuario instanceof User || $tenant === null || $request === null || !$this->telaDoSistema($request)) {
            return null;
        }

        try {
            return $this->montar($usuario, $tenant);
        } catch (\Throwable $e) {
            $this->logger->error('Janela da OAB monitorada não montada: {erro}', ['erro' => $e::class]);

            return null;
        }
    }

    /** @return array{numero: ?string, uf: ?string, eu: string}|null */
    private function montar(User $usuario, Tenant $tenant): ?array
    {
        if (!$this->veOPushNoMenu($usuario, $tenant)) {
            return null;
        }
        $pedido = $this->janela->pedido($usuario, $tenant);

        return $pedido === null ? null : $pedido + ['eu' => $usuario->getId() . ':' . $tenant->getId()];
    }

    /** A condição do item "Push Processual" no `_sidebar.html.twig`. */
    private function veOPushNoMenu(User $usuario, Tenant $tenant): bool
    {
        return $this->produtosNaTela->inclui([Produto::Expediente])
            && $this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)
            && $this->modulos->estaLigado('push');
    }

    /** A requisição principal em GET, com sessão; null numa sub-requisição (fragmento), num POST ou sem sessão. */
    private function paginaPrincipal(): ?Request
    {
        $principal = $this->requests->getMainRequest();
        if ($principal === null || $this->requests->getCurrentRequest() !== $principal || !$principal->hasSession()) {
            return null;
        }

        return $principal->isMethod('GET') ? $principal : null;
    }

    /** Fora da tela de cadastro das OABs e fora das rotas que o access_control abre ao público (PUBLIC_ACCESS). */
    private function telaDoSistema(Request $request): bool
    {
        if (str_starts_with((string) $request->attributes->get('_route'), self::TELA_DO_CADASTRO)) {
            return false;
        }
        [$papeis] = $this->mapaDeAcesso->getPatterns($request);

        return $papeis !== null && $papeis !== [] && !\in_array('PUBLIC_ACCESS', $papeis, true);
    }
}
