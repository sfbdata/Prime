<?php

declare(strict_types=1);

namespace App\Expediente\Service;

use App\Cliente\Entity\Cliente;
use App\Cliente\Repository\ClientePFRepository;
use App\Cliente\Repository\ClientePJRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\DTO\AnaliseDoDocumento;
use App\Expediente\DTO\ClienteResolvidoDaNovaPasta;
use App\Expediente\Exception\ClienteForaDoAlcanceException;
use App\Expediente\Exception\DocumentoDaNovaPastaRecusadoException;
use App\Pasta\Repository\PastaRepository;
use App\Shared\Service\DigitoVerificador;

/**
 * Cliente novo pelo documento na Nova Pasta (M1): consulta o CPF/CNPJ digitado (existe no escritório? a pessoa o vê?) e
 * decide como a pasta liga o cliente. Só dígitos entram (11 = CPF, 14 = CNPJ); o servidor valida de novo os dígitos
 * verificadores. O documento do cadastro que já existe nunca sai daqui.
 */
final class DocumentoDaNovaPasta
{
    public const AVISO_SEM_CLIENTE_NO_LOTE = 'Criada sem cliente: o documento é de um cliente que você não vê.';

    public function __construct(
        private readonly ClientePFRepository $pessoasFisicas,
        private readonly ClientePJRepository $pessoasJuridicas,
        private readonly ClienteDaNovaPasta $clienteDaNovaPasta,
        private readonly PastaRepository $pastas,
    ) {
    }

    public function analisar(string $texto, User $pessoa, Tenant $escritorio): AnaliseDoDocumento
    {
        $digitos = DigitoVerificador::digitos($texto);
        $tipo = match (\strlen($digitos)) {
            11 => 'CPF',
            14 => 'CNPJ',
            default => '',
        };
        $valido = $tipo === 'CPF' ? DigitoVerificador::cpfValido($digitos) : ($tipo === 'CNPJ' && DigitoVerificador::cnpjValido($digitos));
        if (!$valido) {
            return new AnaliseDoDocumento($tipo, $digitos, false);
        }

        $existente = $tipo === 'CPF'
            ? $this->pessoasFisicas->findOneByCpfDoTenant($digitos, $escritorio)
            : $this->pessoasJuridicas->findOneByCnpjDoTenant($digitos, $escritorio);

        return new AnaliseDoDocumento($tipo, $digitos, true, $existente, $existente !== null && $this->veOCliente($existente, $pessoa, $escritorio));
    }

    /**
     * A resposta da rota de consulta: `{tipo, valido, existe}` com `existe` nulo, `{id, nome, pastas}` (cadastro que a pessoa
     * vê, com as pastas que ela vê) ou `{oculto: true}`.
     *
     * @return array{tipo: string, valido: bool, existe: null|array<string, mixed>}
     */
    public function consultar(string $texto, User $pessoa, Tenant $escritorio): array
    {
        $analise = $this->analisar($texto, $pessoa, $escritorio);

        return ['tipo' => $analise->tipo, 'valido' => $analise->valido, 'existe' => $this->existe($analise, $pessoa, $escritorio)];
    }

    /**
     * Decide o cliente da pasta nova a partir do documento digitado.
     *
     * @throws DocumentoDaNovaPastaRecusadoException documento inválido, de cliente que a pessoa não vê, ou sem a confirmação
     */
    public function resolver(string $documento, bool $mesmaPessoa, ?string $nomeDigitado, User $pessoa, Tenant $escritorio): ClienteResolvidoDaNovaPasta
    {
        $analise = $this->analisar($documento, $pessoa, $escritorio);
        if (!$analise->valido) {
            throw new DocumentoDaNovaPastaRecusadoException('Informe um CPF ou CNPJ válido.');
        }
        if ($analise->existente !== null) {
            return $this->ligarAoExistente($analise, $mesmaPessoa);
        }
        if ($nomeDigitado === null) {
            throw new DocumentoDaNovaPastaRecusadoException('Informe o nome do cliente.');
        }

        return new ClienteResolvidoDaNovaPasta(nomeCliente: $nomeDigitado, documentoNovo: $analise->digitos, clienteNovo: $analise->rotulo());
    }

    /**
     * O cliente de uma pasta do "Importar em lote" que trouxe CPF/CNPJ no nome. Sem confirmação por pasta (o documento
     * válido basta): cadastro que a pessoa vê = liga; documento que não existe = cria o cadastro (nome + documento);
     * documento inválido = ignora e segue só pelo nome (como sem documento, `vinculado` falso e sem `documentoNovo`).
     *
     * @throws DocumentoDaNovaPastaRecusadoException documento de cliente que a pessoa não vê (a mensagem é o aviso da linha)
     */
    public function resolverNoLote(string $documento, string $nome, User $pessoa, Tenant $escritorio): ClienteResolvidoDaNovaPasta
    {
        $analise = $this->analisar($documento, $pessoa, $escritorio);
        if (!$analise->valido) {
            return new ClienteResolvidoDaNovaPasta(nomeCliente: $nome);
        }
        if ($analise->existente === null) {
            return new ClienteResolvidoDaNovaPasta(nomeCliente: $nome, documentoNovo: $analise->digitos, clienteNovo: $analise->rotulo());
        }
        if (!$analise->existenteVisivel) {
            throw new DocumentoDaNovaPastaRecusadoException(self::AVISO_SEM_CLIENTE_NO_LOTE);
        }

        return new ClienteResolvidoDaNovaPasta(
            clienteId: $analise->existente->getId(),
            nomeCliente: mb_strtoupper($analise->existente->getNomeExibicao()),
            vinculado: true,
        );
    }

    private function ligarAoExistente(AnaliseDoDocumento $analise, bool $mesmaPessoa): ClienteResolvidoDaNovaPasta
    {
        if (!$analise->existenteVisivel) {
            throw new DocumentoDaNovaPastaRecusadoException('Este documento já está cadastrado num cliente que você não vê.');
        }
        if (!$mesmaPessoa) {
            throw new DocumentoDaNovaPastaRecusadoException('Marque a confirmação de que é a mesma pessoa.');
        }

        return new ClienteResolvidoDaNovaPasta(
            clienteId: $analise->existente?->getId(),
            nomeCliente: mb_strtoupper((string) $analise->existente?->getNomeExibicao()),
            vinculado: true,
        );
    }

    /** @return null|array<string, mixed> */
    private function existe(AnaliseDoDocumento $analise, User $pessoa, Tenant $escritorio): ?array
    {
        $cliente = $analise->existente;
        if ($cliente === null) {
            return null;
        }
        if (!$analise->existenteVisivel) {
            return ['oculto' => true];
        }
        $id = (int) $cliente->getId();

        return [
            'id' => $id,
            'nome' => mb_strtoupper($cliente->getNomeExibicao()),
            'pastas' => $this->pastas->resumoDasPastasDosClientes([$id], $escritorio, $pessoa)[$id]['pastas'] ?? 0,
        ];
    }

    private function veOCliente(Cliente $cliente, User $pessoa, Tenant $escritorio): bool
    {
        try {
            $this->clienteDaNovaPasta->doEscritorio((int) $cliente->getId(), $pessoa, $escritorio);

            return true;
        } catch (ClienteForaDoAlcanceException) {
            return false;
        }
    }
}
