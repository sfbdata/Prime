<?php

declare(strict_types=1);

namespace App\Profile\Twig;

use App\Entity\Auth\User;
use App\Profile\Preferencia\AtalhosDoTopo;
use App\Profile\Preferencia\EstadoDoGuia;
use App\Profile\UseCase\ObterAtalhosDoTopoUseCase;
use App\Profile\UseCase\ObterEstadoDoGuiaUseCase;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `atalhos_do_topo()`: os 12 atalhos da barra do topo (ordem e marcas) do usuário logado no escritório da sessão;
 * `estado_do_guia()`: `{nao, fim, fonte}` do acesso guiado. Sem usuário ou sem escritório, o padrão. A leitura passa
 * pelo repositório de preferências, que lê todas as linhas da pessoa numa consulta só por requisição; a memória aqui
 * evita refazer a normalização e é zerada entre requisições (`ResetInterface`).
 */
final class ConfiguracoesDoUsuarioExtension extends AbstractExtension implements ResetInterface
{
    /** @var array<string, list<array{k: string, on: bool}>> */
    private array $atalhos = [];

    /** @var array<string, array{nao: bool, fim: bool, fonte: int}> */
    private array $guia = [];

    public function __construct(
        private readonly ObterAtalhosDoTopoUseCase $obterAtalhos,
        private readonly ObterEstadoDoGuiaUseCase $obterGuia,
        private readonly Security $security,
        private readonly TenantContext $tenantContext,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('atalhos_do_topo', $this->atalhosDoTopo(...)),
            new TwigFunction('estado_do_guia', $this->estadoDoGuia(...)),
        ];
    }

    /** @return list<array{k: string, on: bool}> */
    public function atalhosDoTopo(): array
    {
        $usuario = $this->security->getUser();
        $tenant  = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || $tenant === null) {
            return AtalhosDoTopo::padrao();
        }

        $chave = $usuario->getId() . ':' . $tenant->getId();

        return $this->atalhos[$chave] ??= $this->obterAtalhos->executar($tenant, $usuario);
    }

    /** @return array{nao: bool, fim: bool, fonte: int} */
    public function estadoDoGuia(): array
    {
        $usuario = $this->security->getUser();
        $tenant  = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || $tenant === null) {
            return EstadoDoGuia::padrao();
        }

        $chave = $usuario->getId() . ':' . $tenant->getId();

        return $this->guia[$chave] ??= $this->obterGuia->executar($tenant, $usuario);
    }

    public function reset(): void
    {
        $this->atalhos = [];
        $this->guia = [];
    }
}
