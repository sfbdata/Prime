<?php

declare(strict_types=1);

namespace App\Profile\Twig;

use App\Entity\Auth\User;
use App\Profile\Preferencia\AtalhosDoTopo;
use App\Profile\Preferencia\CoresEContraste;
use App\Profile\Preferencia\EstadoDoGuia;
use App\Profile\UseCase\ObterAtalhosDoTopoUseCase;
use App\Profile\UseCase\ObterCoresEContrasteUseCase;
use App\Profile\UseCase\ObterEstadoDoGuiaUseCase;
use App\Profile\UseCase\ObterNomesDasColunasUseCase;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `atalhos_do_topo()`: os 12 atalhos da barra do topo (ordem e marcas) do usuário logado no escritório da sessão;
 * `estado_do_guia()`: o estado do acesso guiado ({@see EstadoDoGuia}: nao, fim, fonte, trat, níveis e sessão); `cores_e_contraste()`: `{cor, dalt}`;
 * `nomes_das_colunas()`: `{coluna: nome}` só das colunas do Expediente renomeadas. Sem usuário ou sem escritório, o padrão. A leitura passa
 * pelo repositório de preferências, que lê todas as linhas da pessoa numa consulta só por requisição; a memória aqui
 * evita refazer a normalização e é zerada entre requisições (`ResetInterface`).
 *
 * @phpstan-import-type Estado from EstadoDoGuia
 */
final class ConfiguracoesDoUsuarioExtension extends AbstractExtension implements ResetInterface
{
    /** @var array<string, list<array{k: string, on: bool}>> */
    private array $atalhos = [];

    /** @var array<string, Estado> */
    private array $guia = [];

    /** @var array<string, array{cor: string, dalt: string}> */
    private array $cores = [];

    /** @var array<string, array<string, string>> */
    private array $colunas = [];

    public function __construct(
        private readonly ObterAtalhosDoTopoUseCase $obterAtalhos,
        private readonly ObterEstadoDoGuiaUseCase $obterGuia,
        private readonly ObterCoresEContrasteUseCase $obterCores,
        private readonly ObterNomesDasColunasUseCase $obterColunas,
        private readonly Security $security,
        private readonly TenantContext $tenantContext,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('atalhos_do_topo', $this->atalhosDoTopo(...)),
            new TwigFunction('estado_do_guia', $this->estadoDoGuia(...)),
            new TwigFunction('cores_e_contraste', $this->coresEContraste(...)),
            new TwigFunction('nomes_das_colunas', $this->nomesDasColunas(...)),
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

    /** @return Estado */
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

    /** @return array{cor: string, dalt: string} */
    public function coresEContraste(): array
    {
        $usuario = $this->security->getUser();
        $tenant  = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || $tenant === null) {
            return CoresEContraste::padrao();
        }

        $chave = $usuario->getId() . ':' . $tenant->getId();

        return $this->cores[$chave] ??= $this->obterCores->executar($tenant, $usuario);
    }

    /** @return array<string, string> */
    public function nomesDasColunas(): array
    {
        $usuario = $this->security->getUser();
        $tenant  = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || $tenant === null) {
            return [];
        }

        $chave = $usuario->getId() . ':' . $tenant->getId();

        return $this->colunas[$chave] ??= $this->obterColunas->executar($tenant, $usuario);
    }

    public function reset(): void
    {
        $this->atalhos = [];
        $this->guia = [];
        $this->cores = [];
        $this->colunas = [];
    }
}
