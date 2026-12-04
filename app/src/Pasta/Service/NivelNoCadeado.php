<?php

declare(strict_types=1);

namespace App\Pasta\Service;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\AcessoAPastaTrancada;
use App\Pasta\Entity\CadeadoDaPasta;
use App\Pasta\Entity\ModoDoCadeado;
use App\Pasta\Entity\NivelDeAcesso;
use App\Pasta\Entity\Pasta;
use App\Pasta\Repository\CadeadoDaPastaRepository;
use App\Repository\UserTenantRepository;
use App\Service\Tenant\TenantContext;
use App\Tenant\Service\RegraDosPrimarios;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

/**
 * O nível de uma pessoa numa pasta pelo cadeado, SEM as outras camadas de permissão (spec pasta-cadeado
 * §3). É o teto que o `PermissionChecker::canAccessResource` aplica; fora dele, use o `AcessoAPasta`,
 * que é o ponto único (este serviço existe separado só para o `PermissionChecker` não depender de quem
 * depende dele).
 *
 * A regra, nesta ordem:
 *  1. Master, ou primário com vínculo ativo no escritório da pasta → `Editar` (K1: quem configura nunca
 *     é restringido; é o mesmo critério do `RegraDosPrimarios::podeGerirPrimarios`);
 *  2. sem vínculo ativo com o escritório da pasta → `Oculto`;
 *  2b. perfil com acesso restrito e pasta fora do escopo dele → `Oculto` (`EscopoDePastas`, spec
 *      acesso-restrito-e-compartilhar §5.1);
 *  3. pasta sem cadeado → `Editar` (as outras camadas, módulo e recurso, decidem o resto);
 *  4. cadeado `Todos` → `Oculto`; `PorPessoa` → o nível da pessoa na lista, ou `Oculto`.
 *
 * O nível é TETO, não permissão: `Editar` aqui não dá acesso nenhum que o `PermissionChecker` não dê.
 * Quem aplica o teto nas rotas de pasta é o `canAccessResource` (que chama este serviço) e a
 * `BarreiraDoCadeadoListener`.
 *
 * Memória por request (o serviço é zerado entre requisições pelo `ResetInterface`): uma consulta por
 * pasta, uma por vínculo e uma de pastas ocultas por pessoa e escritório. A pergunta "Master ou primário?"
 * reaproveita o vínculo guardado (spec memoria-do-layout). Quem grava um cadeado chama `esquecer()`.
 */
#[AsEntityListener(event: Events::postPersist, method: 'aoGravarCadeado', entity: CadeadoDaPasta::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'aoGravarCadeado', entity: CadeadoDaPasta::class)]
#[AsEntityListener(event: Events::postRemove, method: 'aoGravarCadeado', entity: CadeadoDaPasta::class)]
#[AsEntityListener(event: Events::postPersist, method: 'aoGravarCadeado', entity: AcessoAPastaTrancada::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'aoGravarCadeado', entity: AcessoAPastaTrancada::class)]
#[AsEntityListener(event: Events::postRemove, method: 'aoGravarCadeado', entity: AcessoAPastaTrancada::class)]
final class NivelNoCadeado implements ResetInterface
{
    /** @var array<int, CadeadoDaPasta|false> por id de pasta; `false` = sem cadeado */
    private array $cadeados = [];

    /** @var array<string, UserTenant|false> por "user:tenant"; `false` = sem vínculo ativo */
    private array $vinculos = [];

    /** @var array<string, list<int>> processos ocultos por "user:tenant" */
    private array $processosOcultos = [];

    /** @var array<string, list<int>> pastas ocultas por "user:tenant" (só de quem não é Master nem primário) */
    private array $pastasOcultas = [];

    /** Sufixo dos parâmetros do critério de DQL: dois critérios no mesmo QueryBuilder não colidem. */
    private int $criterios = 0;

    public function __construct(
        private readonly CadeadoDaPastaRepository $cadeadoRepository,
        private readonly UserTenantRepository $userTenantRepository,
        private readonly RegraDosPrimarios $regraDosPrimarios,
        private readonly TenantContext $tenantContext,
        private readonly ?Security $security = null,
        private readonly ?EscopoDePastas $escopo = null,
    ) {
    }

    public function nivel(User $pessoa, Pasta $pasta): NivelDeAcesso
    {
        $tenant = $pasta->getTenant();
        if ($tenant === null || $pasta->getId() === null) {
            return NivelDeAcesso::Editar;
        }

        return $this->nivelPorId($pessoa, $tenant, (int) $pasta->getId());
    }

    /** O mesmo `nivel()`, para quem só tem o id da pasta e o escritório da sessão (o `canAccessResource`). */
    public function nivelPorId(User $pessoa, Tenant $tenant, int $pastaId): NivelDeAcesso
    {
        if ($this->regraDosPrimarios->ehMaster($pessoa)) {
            return NivelDeAcesso::Editar;
        }

        $vinculo = $this->vinculoAtivo($pessoa, $tenant);
        if ($vinculo === null) {
            return NivelDeAcesso::Oculto;
        }

        return $this->nivelComVinculo($pessoa, $vinculo, $pastaId);
    }

    /**
     * O mesmo `nivelPorId()`, para quem já tem o vínculo ativo da pessoa no escritório da pasta (o
     * `canAccessResource`, que acabou de resolvê-lo): poupa a consulta do vínculo.
     */
    public function nivelComVinculo(User $pessoa, UserTenant $vinculoAtivo, int $pastaId): NivelDeAcesso
    {
        if ($this->regraDosPrimarios->ehMaster($pessoa) || $this->regraDosPrimarios->ehPrimario($vinculoAtivo)) {
            return NivelDeAcesso::Editar;
        }
        if ($this->escopo?->foraDoEscopo($pessoa, $vinculoAtivo, $pastaId) === true) {
            return NivelDeAcesso::Oculto;
        }
        $nivel = $this->cadeadoPorId($pastaId, $vinculoAtivo->getTenant())?->nivelDe($pessoa) ?? NivelDeAcesso::Editar;
        // Compartilhamento sem "Abrir e movimentar" (spec acesso-restrito-e-compartilhar §4.4): o restrito só vê.
        if ($nivel === NivelDeAcesso::Editar && $this->escopo?->compartilhamentoSemMovimentar($pessoa, $vinculoAtivo, $pastaId) === true) {
            return NivelDeAcesso::Visualizar;
        }

        return $nivel;
    }

    /**
     * Só o cadeado, sem o teto do compartilhamento: a barreira deixa o restrito com "Enviar documentos" enviar numa
     * pasta compartilhada sem "Abrir e movimentar", desde que o cadeado permita editar (o teto continua teto).
     */
    public function nivelSoDoCadeado(User $pessoa, Pasta $pasta): NivelDeAcesso
    {
        $tenant = $pasta->getTenant();
        if ($tenant === null || $pasta->getId() === null) {
            return NivelDeAcesso::Editar;
        }

        return $this->cadeadoPorId((int) $pasta->getId(), $tenant)?->nivelDe($pessoa) ?? NivelDeAcesso::Editar;
    }

    /** Quem abre, altera e remove o cadeado e decide os pedidos (K1): o Master e o primário ativo. */
    public function podeConfigurar(User $pessoa, Tenant $tenant): bool
    {
        return $this->podeGerirPrimarios($pessoa, $tenant);
    }

    public function cadeadoDe(Pasta $pasta): ?CadeadoDaPasta
    {
        $tenant = $pasta->getTenant();
        if ($tenant === null || $pasta->getId() === null) {
            return null;
        }

        return $this->cadeadoPorId((int) $pasta->getId(), $tenant);
    }

    /**
     * Carrega de uma vez os cadeados de uma página de pastas (Lista do Expediente, busca), para o
     * `nivel()` de cada linha não fazer uma consulta por pasta.
     *
     * @param iterable<Pasta> $pastas
     */
    public function carregar(iterable $pastas, Tenant $tenant): void
    {
        $ids = [];
        foreach ($pastas as $pasta) {
            $id = $pasta->getId();
            if ($id !== null && !array_key_exists($id, $this->cadeados)) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return;
        }

        $achados = $this->cadeadoRepository->dasPastas($ids, $tenant);
        foreach ($ids as $id) {
            $this->cadeados[$id] = $achados[$id] ?? false;
        }
    }

    /**
     * O nível da pessoa em cada pasta de um lote, por id de pasta. Uma consulta de cadeados para as N
     * pastas (mais a do vínculo, uma vez por escritório). Para listas e buscas.
     *
     * @param iterable<Pasta> $pastas
     *
     * @return array<int, NivelDeAcesso>
     */
    public function niveisEmLote(User $pessoa, iterable $pastas): array
    {
        $porTenant = [];
        foreach ($pastas as $pasta) {
            if ($pasta->getId() !== null && $pasta->getTenant() !== null) {
                $porTenant[(int) $pasta->getTenant()->getId()][] = $pasta;
            }
        }

        $niveis = [];
        foreach ($porTenant as $doEscritorio) {
            $this->carregar($doEscritorio, $doEscritorio[0]->getTenant());
            foreach ($doEscritorio as $pasta) {
                $niveis[(int) $pasta->getId()] = $this->nivel($pessoa, $pasta);
            }
        }

        return $niveis;
    }

    /**
     * Uso (a): o QueryBuilder passa a devolver só as pastas que a pessoa VÊ (sem cadeado, ou com ela em
     * `Visualizar`/`Editar`). Master e primário do escritório da sessão veem tudo: nada é acrescentado.
     */
    public function restringirAoVisivel(QueryBuilder $qb, string $aliasPasta, User $pessoa): void
    {
        $criterio = $this->criterioDeVisivel($qb, $aliasPasta, $pessoa);
        if ($criterio !== null) {
            $qb->andWhere($criterio);
        }
    }

    /**
     * Uso (b): o critério de "a pessoa vê esta pasta", em DQL, com os parâmetros já postos no
     * QueryBuilder, para quem precisa combiná-lo (a busca do Expediente: pasta oculta continua listada,
     * mas só casa por número, cliente e CPF, spec D1). `null` quando a pessoa vê tudo (Master, primário).
     *
     * Bate com `nivel()`: o cadeado `Todos` não tem lista; no `PorPessoa` a lista só guarda quem vê.
     */
    public function criterioDeVisivel(QueryBuilder $qb, string $aliasPasta, User $pessoa): ?string
    {
        return $this->criterio($qb, $aliasPasta, $pessoa, false);
    }

    /**
     * As pastas em que a pessoa EDITA pelo cadeado (sem cadeado, ou `Editar` na lista): para quem vai escrever
     * na pasta escolhida (a sugestão de vínculo da Cobrança). Master e primário: nada muda. Com `$tenant`, o primário é
     * o do escritório da consulta; sem ele, o da sessão.
     */
    public function restringirAoEditavel(QueryBuilder $qb, string $aliasPasta, User $pessoa, ?Tenant $tenant = null): void
    {
        $criterio = $this->criterio($qb, $aliasPasta, $pessoa, true, $tenant);
        if ($criterio !== null) {
            $qb->andWhere($criterio);
        }
    }

    private function criterio(QueryBuilder $qb, string $aliasPasta, User $pessoa, bool $soQuemEdita, ?Tenant $tenant = null): ?string
    {
        $tenant ??= $this->tenantContext->getCurrentTenant();
        if ($tenant !== null && $this->podeGerirPrimarios($pessoa, $tenant)) {
            return null;
        }
        if ($tenant === null && $this->regraDosPrimarios->ehMaster($pessoa)) {
            return null;
        }

        $n = ++$this->criterios;
        $qb->setParameter('cad_pessoa_' . $n, $pessoa)
            ->setParameter('cad_modo_' . $n, ModoDoCadeado::PorPessoa);
        $doNivel = '';
        if ($soQuemEdita) {
            $qb->setParameter('cad_nivel_' . $n, NivelDeAcesso::Editar);
            $doNivel = sprintf(' AND av%d.nivel = :cad_nivel_%d', $n, $n);
        }

        return sprintf(
            '(NOT EXISTS (SELECT cv%1$d.id FROM %2$s cv%1$d WHERE cv%1$d.pasta = %3$s)'
            . ' OR EXISTS (SELECT av%1$d.id FROM %4$s av%1$d JOIN av%1$d.cadeado ca%1$d'
            . ' WHERE ca%1$d.pasta = %3$s AND ca%1$d.modo = :cad_modo_%1$d AND av%1$d.pessoa = :cad_pessoa_%1$d%5$s))',
            $n,
            CadeadoDaPasta::class,
            $aliasPasta,
            AcessoAPastaTrancada::class,
            $doNivel,
        );
    }

    /**
     * Os processos (só os dígitos do número) que a pessoa não abre, isto é, cujas pastas são TODAS ocultas
     * para ela (a mesma regra do processo, K3): o Push global some com eles (D3). Master e primário: nada.
     *
     * @return list<string>
     */
    public function numerosDeProcessoOcultos(User $pessoa, Tenant $tenant): array
    {
        if ($this->podeGerirPrimarios($pessoa, $tenant)) {
            return [];
        }

        $digitos = [];
        foreach ($this->cadeadoRepository->numerosDosProcessos($this->idsDosProcessosOcultos($pessoa, $tenant)) as $numero) {
            $so = preg_replace('/\D/', '', $numero) ?? '';
            if ($so !== '') {
                $digitos[$so] = true;
            }
        }

        return array_map('strval', array_keys($digitos));
    }

    /**
     * Ids das pastas ocultas para a pessoa (metas em /tarefas, auditoria). Master e primário: nenhuma.
     *
     * @return list<int>
     */
    public function idsDasPastasOcultas(User $pessoa, Tenant $tenant): array
    {
        if ($this->podeGerirPrimarios($pessoa, $tenant)) {
            return [];
        }

        return $this->pastasOcultas[$pessoa->getId() . ':' . $tenant->getId()] ??= $this->ocultasPeloCadeadoEPeloEscopo($pessoa, $tenant);
    }

    /** @return list<int> as do cadeado e, no acesso restrito, as fora do escopo da pessoa */
    private function ocultasPeloCadeadoEPeloEscopo(User $pessoa, Tenant $tenant): array
    {
        $doCadeado = $this->cadeadoRepository->idsDasPastasOcultasPara($pessoa, $tenant);
        $foraDoEscopo = $this->escopo?->idsForaDoEscopo($pessoa, $tenant) ?? [];

        return $foraDoEscopo === [] ? $doCadeado : array_values(array_unique([...$doCadeado, ...$foraDoEscopo]));
    }

    /**
     * Acesso restrito: o QueryBuilder passa a devolver só as pastas do escopo de quem busca. Diferente do cadeado, a
     * pasta fora do escopo não aparece nem por número e cliente. Para quem não é restrito, nada muda. `$tenant` como no
     * `restringirAoEditavel()`.
     */
    public function restringirAoEscopo(QueryBuilder $qb, string $aliasPasta, User $pessoa, ?Tenant $tenant = null): void
    {
        $this->escopo?->restringir($qb, $aliasPasta, $pessoa, $tenant);
    }

    /**
     * Os processos que a pessoa não abre (K3): todas as pastas vinculadas a eles estão ocultas para ela.
     *
     * @return list<int>
     */
    public function idsDosProcessosOcultos(User $pessoa, Tenant $tenant): array
    {
        $chave = $pessoa->getId() . ':' . $tenant->getId();

        return $this->processosOcultos[$chave] ??= array_values(array_unique([
            ...$this->cadeadoRepository->processosSoDestasPastas($this->idsDasPastasOcultas($pessoa, $tenant)),
            // Acesso restrito: também o processo sem nenhuma pasta sob a responsabilidade da pessoa (inclusive sem pasta).
            ...($this->escopo?->idsDosProcessosForaDoEscopo($pessoa, $tenant) ?? []),
        ]));
    }

    /** Acesso restrito: o cliente que não está em nenhuma pasta sob a responsabilidade da pessoa (Master e primário: nunca). */
    public function clienteForaDoEscopoComVinculo(User $pessoa, UserTenant $vinculoAtivo, int $clienteId): bool
    {
        return $this->escopo !== null && $this->escopo->ehRestrito($pessoa, $vinculoAtivo)
            && $this->escopo->clienteForaDoEscopo($pessoa, $vinculoAtivo->getTenant(), $clienteId);
    }

    /** O mesmo, para o `canAccessResource`, que já tem o vínculo ativo (Master e primário: nenhum). */
    public function processoOcultoComVinculo(User $pessoa, UserTenant $vinculoAtivo, int $processoId): bool
    {
        if ($this->regraDosPrimarios->ehMaster($pessoa) || $this->regraDosPrimarios->ehPrimario($vinculoAtivo)) {
            return false;
        }

        return in_array($processoId, $this->idsDosProcessosOcultos($pessoa, $vinculoAtivo->getTenant()), true);
    }

    /**
     * As pastas ocultas para quem está logado, no escritório da sessão. Para as consultas que não recebem a
     * pessoa (o número do Dashboard que leva a "pastas criadas por X"). Sem login ou sem escritório: nenhuma.
     *
     * @return list<int>
     */
    public function idsDasPastasOcultasDeQuemEstaLogado(): array
    {
        $pessoa = $this->security?->getUser();

        return $pessoa instanceof User ? $this->idsDasPastasOcultasNaSessao($pessoa) : [];
    }

    /** @return list<int> o mesmo `idsDasPastasOcultas()`, no escritório da sessão (sem sessão: nenhuma) */
    public function idsDasPastasOcultasNaSessao(User $pessoa): array
    {
        $tenant = $this->tenantContext->getCurrentTenant();

        return $tenant !== null ? $this->idsDasPastasOcultas($pessoa, $tenant) : [];
    }

    /** @return list<int> o mesmo `idsDasPastasOcultas()`, para quem só tem o id do escritório */
    public function idsDasPastasOcultasPorTenantId(User $pessoa, int $tenantId): array
    {
        return $this->idsDasPastasOcultas($pessoa, $this->cadeadoRepository->escritorioPorId($tenantId));
    }

    /**
     * Ouvinte de entidade: qualquer cadeado ou acesso à pasta trancada gravado no mesmo processo (UseCase, comando,
     * worker, teste) esquece a memória, sem depender de quem grava lembrar de chamar `esquecer()`.
     */
    public function aoGravarCadeado(): void
    {
        $this->esquecer();
    }

    /** Depois de gravar um cadeado na mesma requisição. */
    public function esquecer(): void
    {
        $this->cadeados = [];
        $this->processosOcultos = [];
        $this->pastasOcultas = [];
    }

    public function reset(): void
    {
        $this->cadeados = [];
        $this->vinculos = [];
        $this->processosOcultos = [];
        $this->pastasOcultas = [];
    }

    /**
     * O mesmo `RegraDosPrimarios::podeGerirPrimarios()` (Master, ou vínculo ativo com o perfil de sistema), lendo o
     * vínculo da memória: o critério, as pastas ocultas e o `podeConfigurar` perguntam isso várias vezes por página.
     * O perfil e o "ativo" são lidos do vínculo na hora (a entidade gerenciada), então a troca de perfil feita na
     * mesma requisição vale aqui como valia na consulta.
     */
    private function podeGerirPrimarios(User $pessoa, Tenant $tenant): bool
    {
        if ($this->regraDosPrimarios->ehMaster($pessoa)) {
            return true;
        }
        $vinculo = $this->vinculoAtivo($pessoa, $tenant);

        return $vinculo !== null && $this->regraDosPrimarios->ehPrimario($vinculo);
    }

    private function cadeadoPorId(int $pastaId, Tenant $tenant): ?CadeadoDaPasta
    {
        if (!array_key_exists($pastaId, $this->cadeados)) {
            $this->cadeados[$pastaId] = $this->cadeadoRepository->daPastaPorId($pastaId, $tenant) ?? false;
        }
        $cadeado = $this->cadeados[$pastaId];

        return $cadeado instanceof CadeadoDaPasta && $cadeado->getTenant()->getId() === $tenant->getId() ? $cadeado : null;
    }

    private function vinculoAtivo(User $pessoa, Tenant $tenant): ?UserTenant
    {
        $chave = $pessoa->getId() . ':' . $tenant->getId();
        if (!array_key_exists($chave, $this->vinculos)) {
            $this->vinculos[$chave] = $this->userTenantRepository->findAtivoPorUserETenant($pessoa, $tenant) ?? false;
        }
        $vinculo = $this->vinculos[$chave];

        return $vinculo instanceof UserTenant ? $vinculo : null;
    }
}
