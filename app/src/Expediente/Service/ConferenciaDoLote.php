<?php

declare(strict_types=1);

namespace App\Expediente\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Repository\PastaRepository;
use App\Shared\Service\DigitoVerificador;

/**
 * Os avisos de cada linha do "Importar em lote" antes de importar (M7 e M8 de 11/12/2026,
 * docs/specs/importar-lote-avisos-cliente-e-origem.md): o cliente que já tem pastas (pelo CPF/CNPJ de um cadastro que a
 * pessoa vê, senão pelo nome sem acento) e a pasta de origem já importada (pelo código de origem). Só conta pasta que a
 * pessoa vê. Só informa: a criação da pasta não muda.
 */
final class ConferenciaDoLote
{
    public const LIMITE_DE_LINHAS = 500;
    public const NUPS_NA_ETIQUETA = 3;
    private const NOMES_POR_CONSULTA = 100;

    /** @var array<string, ?array{pastas: int, nups: list<string>}> documento (só dígitos) => resumo, dentro de uma conferência */
    private array $porDocumentoJaVisto = [];

    public function __construct(
        private readonly DocumentoDaNovaPasta $documentos,
        private readonly PastaRepository $pastas,
    ) {
    }

    /**
     * @param list<array{nome: string, documento: string, codigo: string}> $linhas
     *
     * @return list<array{cliente: ?array{pastas: int, nups: list<string>}, origem: ?string}>
     */
    public function conferir(array $linhas, User $pessoa, Tenant $escritorio): array
    {
        $this->porDocumentoJaVisto = [];
        $porDocumento = [];
        $nomesSemDocumento = [];
        foreach ($linhas as $i => $linha) {
            $porDocumento[$i] = $this->clientePeloDocumento($linha['documento'], $pessoa, $escritorio);
            if ($porDocumento[$i] === null && trim($linha['nome']) !== '') {
                $nomesSemDocumento[self::chave($linha['nome'])] = trim($linha['nome']);
            }
        }
        $porNome = $this->clientesPeloNome(array_values($nomesSemDocumento), $pessoa, $escritorio);
        $origens = $this->origensJaImportadas(array_column($linhas, 'codigo'), $pessoa, $escritorio);

        $resultado = [];
        foreach ($linhas as $i => $linha) {
            $resultado[] = [
                'cliente' => $porDocumento[$i] ?? $porNome[self::chave($linha['nome'])] ?? null,
                'origem' => $origens[mb_strtoupper(trim($linha['codigo']))] ?? null,
            ];
        }

        return $resultado;
    }

    /**
     * Documento válido de um cadastro que a pessoa vê, com pelo menos uma pasta que ela vê. Fora disso, nulo (e a linha
     * cai no nome, como no desenho).
     *
     * @return ?array{pastas: int, nups: list<string>}
     */
    private function clientePeloDocumento(string $documento, User $pessoa, Tenant $escritorio): ?array
    {
        $digitos = DigitoVerificador::digitos($documento);
        if ($digitos === '') {
            return null;
        }
        // O mesmo CPF em várias linhas consulta uma vez só.
        if (!\array_key_exists($digitos, $this->porDocumentoJaVisto)) {
            $this->porDocumentoJaVisto[$digitos] = $this->resumoDoDocumento($digitos, $pessoa, $escritorio);
        }

        return $this->porDocumentoJaVisto[$digitos];
    }

    /** @return ?array{pastas: int, nups: list<string>} */
    private function resumoDoDocumento(string $documento, User $pessoa, Tenant $escritorio): ?array
    {
        $analise = $this->documentos->analisar($documento, $pessoa, $escritorio);
        if (!$analise->valido || $analise->existente === null || !$analise->existenteVisivel) {
            return null;
        }
        $id = (int) $analise->existente->getId();
        $total = $this->pastas->resumoDasPastasDosClientes([$id], $escritorio, $pessoa)[$id]['pastas'] ?? 0;
        if ($total === 0) {
            return null;
        }

        return ['pastas' => $total, 'nups' => $this->pastas->nupsDasPastasDoCliente($id, $escritorio, $pessoa, self::NUPS_NA_ETIQUETA)];
    }

    /**
     * @param list<string> $nomes
     *
     * @return array<string, array{pastas: int, nups: list<string>}> chave do nome => resumo
     */
    private function clientesPeloNome(array $nomes, User $pessoa, Tenant $escritorio): array
    {
        $nupsPorChave = [];
        foreach (array_chunk($nomes, self::NOMES_POR_CONSULTA) as $bloco) {
            foreach ($this->pastas->nupsPorNomeDeCliente($bloco, $escritorio, $pessoa) as $linha) {
                $nupsPorChave[self::chave((string) $linha['nome'])][] = $linha['nup'];
            }
        }

        return array_map(
            static fn (array $nups): array => ['pastas' => \count($nups), 'nups' => \array_slice(array_values(array_filter($nups, static fn (?string $n): bool => $n !== null)), 0, self::NUPS_NA_ETIQUETA)],
            $nupsPorChave,
        );
    }

    /**
     * @param list<string> $codigos
     *
     * @return array<string, string> código em caixa alta => NUP da pasta mais recente
     */
    private function origensJaImportadas(array $codigos, User $pessoa, Tenant $escritorio): array
    {
        $codigos = array_values(array_filter(array_map('trim', $codigos), static fn (string $c): bool => $c !== ''));
        $nups = [];
        foreach ($this->pastas->nupsPorCodigoDeOrigem($codigos, $escritorio, $pessoa) as $linha) {
            if ($linha['nup'] !== null) {
                $nups[mb_strtoupper(trim((string) $linha['codigo']))] ??= $linha['nup'];
            }
        }

        return $nups;
    }

    /**
     * O nome sem acento, sem caixa e sem espaço nas pontas, como o banco casa com UNACCENT(LOWER(TRIM())). O Latin-ASCII
     * cobre também as letras que o UNACCENT troca sem serem acento (ø, ß, æ).
     */
    private static function chave(string $nome): string
    {
        static $transliterador = null;
        $transliterador ??= \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC; Latin-ASCII; Lower()');

        return (string) $transliterador?->transliterate(trim($nome));
    }
}
