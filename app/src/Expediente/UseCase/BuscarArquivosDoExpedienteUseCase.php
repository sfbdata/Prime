<?php

declare(strict_types=1);

namespace App\Expediente\UseCase;

use App\Cobranca\Service\ResolvedorIdentificadorDaPasta;
use App\Entity\Auth\User;
use App\Entity\Permission\AccessRequest;
use App\Entity\Tenant\Tenant;
use App\Expediente\DTO\ArquivoAchadoOutput;
use App\Expediente\DTO\ArquivosAchadosOutput;
use App\Expediente\DTO\FamiliaDoArquivo;
use App\Pasta\DTO\AlcanceDosArquivos;
use App\Pasta\Entity\AbaDaPasta;
use App\Pasta\Entity\Pasta;
use App\Pasta\Repository\ArquivosPorNomeRepository;
use App\Pasta\Repository\PastaCompartilhamentoRepository;
use App\Pasta\Service\AcessoAPasta;
use App\Pasta\Service\VisibilidadeDasAbasDaPasta;
use App\Repository\ResourceAccessRepository;
use App\Service\PermissionChecker;
use Psr\Clock\ClockInterface;

/**
 * Arquivos com esse nome (busca do Expediente, desenho 03 VS 09.12.26).
 *
 * Quem: a pessoa do escritório que digita na busca do Acervo geral. O que quer: achar o arquivo pelo nome, sem saber em
 * que pasta ele está. As pastas vêm primeiro, pela busca de sempre; os arquivos vêm depois, separados. Não muda nada.
 *
 * O que entra: só o que a aba Documentos da pasta mostra para ESTA pessoa. Fica de fora o arquivo na lixeira, o de pasta
 * excluída, de pasta com cadeado fechado para ela, fora do acesso restrito, de perfil que não vê a pasta, e o da aba
 * oculta (Documentos inteira; com o Financeiro oculto, o contrato de honorários).
 *
 * Os filtros de responsável, prioridade, situação e datas são das pastas e não valem aqui (decisão do desenho).
 */
final class BuscarArquivosDoExpedienteUseCase
{
    /** Menos do que isto casaria com quase todo arquivo. Só para os arquivos: a busca de pastas não tem mínimo. */
    public const MINIMO_DE_LETRAS = 2;

    public const POR_VEZ = 40;

    /** Acima disto o total aparece como "1000+". */
    public const TETO_DA_CONTAGEM = 1000;

    /** A página mais funda que a tela pede; um `desde` digitado à mão não vira consulta sem fim. */
    private const TETO_DO_INICIO = 100000;

    private const TAMANHO_MAXIMO_DO_TERMO = 100;

    public function __construct(
        private readonly ArquivosPorNomeRepository $arquivos,
        private readonly PermissionChecker $permissionChecker,
        private readonly ResourceAccessRepository $resourceAccessRepository,
        private readonly PastaCompartilhamentoRepository $compartilhamentos,
        private readonly VisibilidadeDasAbasDaPasta $abas,
        private readonly AcessoAPasta $acessoAPasta,
        private readonly ResolvedorIdentificadorDaPasta $identificador,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(string $busca, int $desde, User $user, Tenant $tenant): ArquivosAchadosOutput
    {
        $termo = self::termo($busca);
        $desde = min(max(0, $desde), self::TETO_DO_INICIO);
        $alcance = mb_strlen($termo) >= self::MINIMO_DE_LETRAS ? $this->alcance($user, $tenant) : null;
        if ($alcance === null || $alcance->somentePastas === []) {
            return new ArquivosAchadosOutput();
        }

        $linhas = $this->arquivos->pagina($termo, $user, $tenant, $alcance, $desde, self::POR_VEZ + 1);
        $haMais = \count($linhas) > self::POR_VEZ;
        $linhas = \array_slice($linhas, 0, self::POR_VEZ);
        $mostrados = $desde + \count($linhas);
        // Sem outra página, o total é o que já está na tela: não precisa contar.
        $total = $haMais ? $this->arquivos->contarAte(self::TETO_DA_CONTAGEM + 1, $termo, $user, $tenant, $alcance) : $mostrados;
        $passou = $haMais && $total > self::TETO_DA_CONTAGEM;

        return new ArquivosAchadosOutput(
            $this->montar($linhas, $user, $tenant),
            $mostrados,
            $passou ? self::TETO_DA_CONTAGEM : $total,
            $passou,
            $haMais ? $desde + self::POR_VEZ : null,
        );
    }

    private static function termo(string $busca): string
    {
        // Texto com byte inválido derrubaria o banco; o navegador nunca manda.
        return mb_check_encoding($busca, 'UTF-8') ? mb_substr(trim(str_replace("\0", '', $busca)), 0, self::TAMANHO_MAXIMO_DO_TERMO) : '';
    }

    /** O que o perfil e as abas ocultas deixam de fora. O cadeado e o acesso restrito, a consulta aplica sozinha. */
    private function alcance(User $user, Tenant $tenant): AlcanceDosArquivos
    {
        $semDocumentos = [];
        $semFinanceiro = [];
        foreach ($this->abas->abasOcultasPorPasta($user, $tenant) as $pastaId => $ocultas) {
            if (\in_array(AbaDaPasta::Documentos, $ocultas, true)) {
                $semDocumentos[] = $pastaId;
            } elseif (\in_array(AbaDaPasta::Financeiro, $ocultas, true)) {
                $semFinanceiro[] = $pastaId;
            }
        }

        return new AlcanceDosArquivos($this->somentePastas($user, $tenant), $semDocumentos, $semFinanceiro);
    }

    /**
     * Quem não tem "Ver pasta" no perfil alcança as liberadas uma a uma e as compartilhadas com ele, as mesmas camadas do
     * `PermissionChecker::canAccessResource`.
     *
     * @return list<int>|null
     */
    private function somentePastas(User $user, Tenant $tenant): ?array
    {
        if ($this->permissionChecker->hasPermission($user, $tenant, sprintf('resources.%s.%s', AccessRequest::RESOURCE_PASTA, AccessRequest::ACTION_VIEW))) {
            return null;
        }

        return array_values(array_unique([
            ...$this->resourceAccessRepository->idsComAcesso($user, $tenant, AccessRequest::RESOURCE_PASTA, AccessRequest::ACTION_VIEW),
            ...$this->compartilhamentos->idsDasPastasCompartilhadasCom($user, $tenant, $this->relogio->now()->setTime(0, 0)),
        ]));
    }

    /**
     * @param list<array{id: int, nome: string, bytes: int, enviadoEm: \DateTimeImmutable, modificadoEm: ?\DateTimeImmutable, pastaId: int, secaoId: ?int}> $linhas
     *
     * @return list<ArquivoAchadoOutput>
     */
    private function montar(array $linhas, User $user, Tenant $tenant): array
    {
        $pastas = $this->pastasQueAbrem(array_values(array_unique(array_column($linhas, 'pastaId'))), $user, $tenant);
        $this->identificador->primeParaPastas($pastas);
        $comSubpasta = array_column(array_filter($linhas, static fn (array $l): bool => $l['secaoId'] !== null), 'pastaId');
        $caminhos = $this->arquivos->caminhosDasSubpastas(array_values(array_unique($comSubpasta)), $tenant);

        $arquivos = [];
        foreach ($linhas as $linha) {
            $pasta = $pastas[$linha['pastaId']] ?? null;
            if ($pasta !== null) {
                $arquivos[] = $this->linha($linha, $pasta, $caminhos[$linha['secaoId'] ?? 0] ?? '');
            }
        }

        return $arquivos;
    }

    /**
     * Última barreira: a mesma pergunta da rota da pasta, em lote. A consulta já filtrou; se um dia as duas discordarem,
     * a linha some daqui em vez de mostrar o nome de um arquivo que a pessoa não pode ver.
     *
     * @param list<int> $ids
     *
     * @return array<int, Pasta>
     */
    private function pastasQueAbrem(array $ids, User $user, Tenant $tenant): array
    {
        $pastas = $this->arquivos->pastas($ids, $tenant);
        $this->acessoAPasta->niveisEmLote($user, $pastas);
        $abrem = $this->permissionChecker->idsPermitidos($user, $tenant, AccessRequest::RESOURCE_PASTA, array_keys($pastas), AccessRequest::ACTION_VIEW);

        return array_intersect_key($pastas, array_flip($abrem));
    }

    /** @param array{id: int, nome: string, bytes: int, enviadoEm: \DateTimeImmutable, modificadoEm: ?\DateTimeImmutable, pastaId: int, secaoId: ?int} $linha */
    private function linha(array $linha, Pasta $pasta, string $caminho): ArquivoAchadoOutput
    {
        return new ArquivoAchadoOutput(
            $linha['id'],
            $linha['pastaId'],
            $linha['nome'],
            $caminho,
            (string) $pasta->getNup(),
            (string) $this->identificador->para($pasta),
            FamiliaDoArquivo::doNome($linha['nome']),
            ArquivoAchadoOutput::tamanhoDe($linha['bytes']),
            $linha['modificadoEm'] ?? $linha['enviadoEm'],
        );
    }
}
