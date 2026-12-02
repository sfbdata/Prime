<?php

declare(strict_types=1);

namespace App\Produto\Twig;

use App\Produto\Service\ModulosDoEscritorio;
use App\Service\Tenant\TenantContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Módulos do escritório nas telas (spec configuracoes-m8-secoes-e-finblue §3):
 *  - `modulo_ligado('voto')`: o menu lateral, a barra do topo e os botões soltos somem quando o primário desligou;
 *  - `modulos_do_escritorio()`: a lista do modal Configurações, `[{k, ligado}]` só com o que o escritório tem.
 * Quem altera (primário ou Master) o modal tira de `eh_usuario_primario()` e do papel, que o base já calculou.
 * Sem escritório na sessão: tudo ligado e lista vazia.
 */
final class ModulosExtension extends AbstractExtension
{
    public function __construct(
        private readonly ModulosDoEscritorio $modulos,
        private readonly TenantContext $tenantContext,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('modulo_ligado', $this->modulos->estaLigado(...)),
            new TwigFunction('modulos_do_escritorio', $this->modulosDoEscritorio(...)),
        ];
    }

    /** @return list<array{k: string, ligado: bool}> */
    public function modulosDoEscritorio(): array
    {
        $tenant = $this->tenantContext->getCurrentTenant();
        if ($tenant === null) {
            return [];
        }
        $desligados = $this->modulos->desligados($tenant);

        return array_map(
            static fn (string $k): array => ['k' => $k, 'ligado' => !in_array($k, $desligados, true)],
            $this->modulos->disponiveis($tenant),
        );
    }
}
