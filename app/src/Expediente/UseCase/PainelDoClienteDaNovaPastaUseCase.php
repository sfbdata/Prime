<?php

declare(strict_types=1);

namespace App\Expediente\UseCase;

use App\Cliente\Entity\Cliente;
use App\Cliente\Entity\ClientePJ;
use App\Cliente\Service\DocumentoParcial;
use App\Cliente\Service\PendenciasDoCadastro;
use App\Cliente\Service\QualificacaoDoCliente;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\DTO\PainelDoClienteDaNovaPastaOutput;
use App\Expediente\Exception\ClienteForaDoAlcanceException;
use App\Expediente\Service\ClienteDaNovaPasta;
use App\Pasta\Repository\PastaRepository;

/**
 * O painel do cliente escolhido na Nova Pasta (M1). A qualificação é a do cadastro (cadastro único): o texto pronto de
 * {@see QualificacaoDoCliente}, com o CPF/CNPJ do cliente trocado pelo documento sem o final, em qualquer forma em que
 * apareça, porque o documento inteiro nunca vai ao navegador.
 */
final class PainelDoClienteDaNovaPastaUseCase
{
    public function __construct(
        private readonly ClienteDaNovaPasta $clienteDaNovaPasta,
        private readonly PastaRepository $pastas,
        private readonly PendenciasDoCadastro $pendencias,
        private readonly QualificacaoDoCliente $qualificacao,
    ) {
    }

    /** @throws ClienteForaDoAlcanceException */
    public function executar(int $clienteId, User $quemPede, Tenant $escritorio): PainelDoClienteDaNovaPastaOutput
    {
        $cliente = $this->clienteDaNovaPasta->doEscritorio($clienteId, $quemPede, $escritorio);
        $documento = $cliente->getDocumento();
        $resumo = $this->pastas->resumoDasPastasDosClientes([$clienteId], $escritorio, $quemPede)[$clienteId] ?? ['pastas' => 0];

        return new PainelDoClienteDaNovaPastaOutput(
            $clienteId,
            $cliente->getNomeExibicao(),
            DocumentoParcial::tipo($documento),
            DocumentoParcial::de($documento),
            $resumo['pastas'],
            $this->pastas->nupsDasPastasDoCliente($clienteId, $escritorio, $quemPede, PainelDoClienteDaNovaPastaOutput::MAXIMO_DE_NUPS),
            $this->qualificacaoSemDocumento($cliente),
            $this->pendencias->camposQueFaltam($cliente),
        );
    }

    private function qualificacaoSemDocumento(Cliente $cliente): string
    {
        $texto = $this->escondido($this->qualificacao->de($cliente), $cliente->getDocumento(), $this->documentoGravado($cliente));

        // O CPF do representante da empresa também não vai inteiro ao navegador.
        if ($cliente instanceof ClientePJ) {
            $cpf = Cliente::documentoDoCpf($cliente->getRepresentanteCpf());
            $texto = $this->escondido($texto, $cpf, $cliente->getRepresentanteCpf());
        }

        return $texto;
    }

    /** Troca o documento, em qualquer das formas, pela forma parcial (DocumentoParcial). */
    private function escondido(string $texto, ?string $chave, string $gravado): string
    {
        $parcial = DocumentoParcial::de($chave);
        if ($parcial === '') {
            // Cadastro com documento de tamanho estranho: esconde os 4 últimos dígitos do que está gravado.
            return $gravado === '' ? $texto : str_replace($gravado, self::semOFinal($gravado), $texto);
        }

        // Do mais longo para o mais curto, para a forma sem máscara não quebrar a que tem pontos.
        $formas = array_values(array_filter(array_unique([$gravado, (string) $chave, $this->comMascara((string) $chave)]), static fn (string $f): bool => $f !== ''));
        usort($formas, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return str_replace($formas, $parcial, $texto);
    }

    /** Troca os 4 últimos dígitos por "*", mantendo pontos e traços. */
    private static function semOFinal(string $gravado): string
    {
        $faltam = DocumentoParcial::ESCONDIDOS;
        for ($i = \strlen($gravado) - 1; $i >= 0 && $faltam > 0; --$i) {
            if (ctype_digit($gravado[$i])) {
                $gravado[$i] = '*';
                --$faltam;
            }
        }

        return $gravado;
    }

    private function documentoGravado(Cliente $cliente): string
    {
        return $cliente instanceof ClientePJ ? (string) $cliente->getCnpj() : (method_exists($cliente, 'getCpf') ? (string) $cliente->getCpf() : '');
    }

    /** A chave (só dígitos) na forma com pontos: 000.000.000-00 ou 00.000.000/0000-00. */
    private function comMascara(string $chave): string
    {
        return \strlen($chave) === 11
            ? sprintf('%s.%s.%s-%s', substr($chave, 0, 3), substr($chave, 3, 3), substr($chave, 6, 3), substr($chave, 9, 2))
            : sprintf('%s.%s.%s/%s-%s', substr($chave, 0, 2), substr($chave, 2, 3), substr($chave, 5, 3), substr($chave, 8, 4), substr($chave, 12, 2));
    }
}
