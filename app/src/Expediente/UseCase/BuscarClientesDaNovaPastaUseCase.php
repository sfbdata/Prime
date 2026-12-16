<?php

declare(strict_types=1);

namespace App\Expediente\UseCase;

use App\Cliente\Entity\Cliente;
use App\Cliente\Repository\ClienteRepository;
use App\Cliente\Service\DocumentoParcial;
use App\Cliente\Service\NomeNormalizado;
use App\Cliente\Service\PendenciasDoCadastro;
use App\Entity\Auth\User;
use App\Entity\Permission\AccessRequest;
use App\Entity\Tenant\Tenant;
use App\Expediente\DTO\ClienteDaNovaPastaOutput;
use App\Pasta\Repository\PastaRepository;
use App\Service\PermissionChecker;

/**
 * A lista de clientes da Nova Pasta (M1 do Farlei, 10/12/2026: cliente único pelo CPF/CNPJ).
 *
 * História: quem abre uma pasta digita o nome do cliente. A partir de {@see MINIMO_DE_CARACTERES} letras, a lista
 * mostra os CADASTROS do escritório cujo nome contém o trecho, sem acento e sem diferença de caixa, até
 * {@see LIMITE}. Ordem do desenho: quanto mais cedo o trecho aparece no nome, antes; no empate, quem tem mais pastas.
 * Cada linha traz o documento sem o final ({@see DocumentoParcial}), quantas pastas a pessoa vê e a
 * última delas, quantos campos da qualificação faltam e o selo de nome repetido (dois cadastros com o mesmo nome no
 * resultado: o que os separa é o documento).
 *
 * Acha os clientes que a pessoa tem permissão de ver, inclusive quem tem acesso restrito e cujas pastas do cliente estão
 * fora do escopo dela ou com cadeado (regra do dono de 11/12/2026: a pasta nova é um novo contrato). O número de pastas
 * conta só as que ela vê (cadeado e acesso restrito): as pastas seguem protegidas. Os nomes que só existem como texto nas pastas, sem cadastro, vêm à parte
 * ({@see nomesSemCadastro()}), para a sugestão de nome de hoje não sumir.
 */
final class BuscarClientesDaNovaPastaUseCase
{
    public const MINIMO_DE_CARACTERES = 2;
    public const LIMITE = 7;

    public function __construct(
        private readonly ClienteRepository $clientes,
        private readonly PastaRepository $pastas,
        private readonly PendenciasDoCadastro $pendencias,
        private readonly PermissionChecker $permissoes,
    ) {
    }

    /** @return list<ClienteDaNovaPastaOutput> */
    public function executar(string $termo, User $quemBusca, Tenant $escritorio): array
    {
        $trecho = NomeNormalizado::de($termo);
        if (mb_strlen($trecho) < self::MINIMO_DE_CARACTERES) {
            return [];
        }

        $achados = $this->achadosPeloNome($trecho, $quemBusca, $escritorio);
        if ($achados === []) {
            return [];
        }

        $mesmoNome = array_count_values(array_column($achados, 'nome'));
        // A posição manda: quem está depois da posição do último que cabe não entra, e não precisa contar pastas.
        $corte = $achados[min(self::LIMITE, \count($achados)) - 1]['posicao'];
        $achados = array_values(array_filter($achados, static fn (array $a): bool => $a['posicao'] <= $corte));
        $resumo = $this->pastas->resumoDasPastasDosClientes(array_column($achados, 'id'), $escritorio, $quemBusca);

        // Posição do trecho, depois mais pastas; no empate, nome e id, para o corte de 7 não variar entre chamadas.
        usort($achados, static function (array $a, array $b) use ($resumo): int {
            return [$a['posicao'], $resumo[$b['id']]['pastas'] ?? 0, $a['nome'], $a['id']]
                <=> [$b['posicao'], $resumo[$a['id']]['pastas'] ?? 0, $b['nome'], $b['id']];
        });

        return $this->linhas(\array_slice($achados, 0, self::LIMITE), $escritorio, $resumo, $mesmoNome);
    }

    /**
     * Os nomes só em texto (pasta sem cadastro ligado) parecidos com o termo, com quantas pastas cada um tem.
     *
     * @return list<array{nome: string, pastas: int}>
     */
    public function nomesSemCadastro(string $termo, User $quemBusca, Tenant $escritorio): array
    {
        if (mb_strlen(NomeNormalizado::de($termo)) < self::MINIMO_DE_CARACTERES) {
            return [];
        }
        $nomes = $this->pastas->nomesSoEmTextoParecidos($termo, $escritorio, self::LIMITE, $quemBusca);

        return array_map(
            static fn (string $nome, int $total): array => ['nome' => $nome, 'pastas' => $total],
            array_map('strval', array_keys($nomes)),
            array_values($nomes),
        );
    }

    /**
     * Os clientes do escritório cujo nome normalizado contém o trecho e que a pessoa pode escolher: a permissão de ver
     * cliente, sem o teto do acesso restrito (o mesmo de `ClienteDaNovaPasta::alcanca`). Quem não pode ver o cliente não o
     * encontra: ele sai antes de contar homônimos e de cortar em {@see LIMITE}. O banco filtra o nome; só os que
     * aparecem na lista viram entidade.
     *
     * @return list<array{id: int, nome: string, posicao: int}> em ordem de posição
     */
    private function achadosPeloNome(string $trecho, User $quemBusca, Tenant $escritorio): array
    {
        $achados = $this->clientes->idsPeloTrechoDoNome($trecho, $escritorio);
        $permitidos = array_flip($this->permissoes->idsPermitidosIgnoringPastaLock($quemBusca, $escritorio, AccessRequest::RESOURCE_CLIENTE, array_column($achados, 'id'), AccessRequest::ACTION_VIEW));

        return array_values(array_filter($achados, static fn (array $a): bool => isset($permitidos[$a['id']])));
    }

    /**
     * @param list<array{id: int, nome: string, posicao: int}>   $achados
     * @param array<int, array{pastas: int, ultima: ?string}>    $resumo
     * @param array<string, int>                                 $mesmoNome
     *
     * @return list<ClienteDaNovaPastaOutput> na ordem de `$achados`
     */
    private function linhas(array $achados, Tenant $escritorio, array $resumo, array $mesmoNome): array
    {
        $porId = [];
        foreach ($this->clientes->findBy(['id' => array_column($achados, 'id'), 'tenant' => $escritorio]) as $cliente) {
            $porId[(int) $cliente->getId()] = $cliente;
        }
        $linhas = [];
        foreach ($achados as $a) {
            if (isset($porId[$a['id']])) {
                $linhas[] = $this->linha($porId[$a['id']], $resumo, $mesmoNome[$a['nome']] > 1);
            }
        }

        return $linhas;
    }

    /** @param array<int, array{pastas: int, ultima: ?string}> $resumo */
    private function linha(Cliente $cliente, array $resumo, bool $homonimo): ClienteDaNovaPastaOutput
    {
        $documento = $cliente->getDocumento();
        $doCliente = $resumo[(int) $cliente->getId()] ?? ['pastas' => 0, 'ultima' => null];

        return new ClienteDaNovaPastaOutput(
            (int) $cliente->getId(),
            $cliente->getNomeExibicao(),
            DocumentoParcial::tipo($documento),
            DocumentoParcial::de($documento),
            $doCliente['pastas'],
            $doCliente['ultima'],
            \count($this->pendencias->camposQueFaltam($cliente)),
            $homonimo,
        );
    }
}
