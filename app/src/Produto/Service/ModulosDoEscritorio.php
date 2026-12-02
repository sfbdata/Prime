<?php

declare(strict_types=1);

namespace App\Produto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Service\RecursosDoSistema;
use App\Master\Service\RegraDosMasters;
use App\Produto\Repository\ModuloDoEscritorioRepository;
use App\Repository\UserTenantRepository;
use App\Service\Tenant\TenantContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Leitura dos Módulos do escritório (spec configuracoes-m8-secoes-e-finblue §3): quais estão desligados, quais o
 * escritório tem para mostrar na lista e quem pode alterar. Memória por requisição (zerada por `ResetInterface`).
 */
final class ModulosDoEscritorio implements ResetInterface
{
    /** @var array<int, list<string>> */
    private array $desligados = [];

    public function __construct(
        private readonly ModuloDoEscritorioRepository $modulos,
        private readonly ChaveDoMultiproduto $chave,
        private readonly ProdutosDoEscritorio $produtos,
        private readonly RecursosDoSistema $recursos,
        private readonly RegraDosMasters $regraDosMasters,
        private readonly UserTenantRepository $vinculos,
        private readonly TenantContext $tenantContext,
    ) {
    }

    /** @return list<string> os módulos desligados pelo primário neste escritório */
    public function desligados(Tenant $tenant): array
    {
        $id = (int) $tenant->getId();

        return $this->desligados[$id] ??= $this->modulos->desligadosDoEscritorio($id);
    }

    /**
     * O módulo está ligado no escritório da sessão? Sem escritório ou chave fora do catálogo: ligado (esta regra
     * só esconde; o resto é das outras travas).
     */
    public function estaLigado(string $chave): bool
    {
        $tenant = $this->tenantContext->getCurrentTenant();
        if ($tenant === null || !CatalogoDeModulos::existe($chave)) {
            return true;
        }

        return !in_array($chave, $this->desligados($tenant), true);
    }

    /**
     * Os módulos que o escritório TEM (produto contratado e, quando há, a tela ligada pelo Master), na ordem do
     * desenho. Só esses aparecem na lista: ligar um módulo que o escritório não tem não liberaria nada.
     *
     * @return list<string>
     */
    public function disponiveis(Tenant $tenant): array
    {
        return array_values(array_filter(CatalogoDeModulos::chaves(), function (string $chave) use ($tenant): bool {
            $recurso = CatalogoDeModulos::recurso($chave);

            return (!$this->chave->ligada() || $this->produtos->inclui($tenant, CatalogoDeModulos::produto($chave)))
                && ($recurso === null || $this->recursos->estaAtivo($recurso));
        }));
    }

    /** Quem altera: o usuário primário do escritório (vínculo ativo com o perfil de sistema) e o Master. */
    public function podeAlterar(User $usuario, Tenant $tenant): bool
    {
        if ($this->regraDosMasters->ehMaster($usuario)) {
            return true;
        }

        return $this->vinculos->findAtivoPorUserETenant($usuario, $tenant)?->getTenantRole()?->isSystem() === true;
    }

    public function reset(): void
    {
        $this->desligados = [];
    }
}
