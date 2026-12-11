<?php

declare(strict_types=1);

namespace App\Cliente\Service;

use App\Cliente\Entity\Cliente;
use App\Cliente\UseCase\CriarClienteDaPastaUseCase;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * O cadastro que a Nova Pasta cria junto com a pasta quando a pessoa digita um CPF/CNPJ que o escritório ainda não tem
 * (M1). Mesmo cadastro em branco do {@see CriarClienteDaPastaUseCase}: só o nome (ou razão social) e o documento vêm
 * preenchidos, o resto a pessoa completa depois. Não grava: quem chama persiste e dá o flush na transação da pasta.
 */
final class ClienteNovoDaNovaPasta
{
    public function __construct(
        private readonly CamposDoCadastro $campos,
        private readonly HistoricoDoCliente $historico,
    ) {
    }

    /**
     * @param string $documento só dígitos: 11 = pessoa física, 14 = empresa
     *
     * @throws \App\Cliente\Exception\CadastroInvalidoException
     * @throws \App\Cliente\Exception\DocumentoJaCadastradoException
     */
    public function montar(string $nome, string $documento, User $criadoPor, Tenant $tenant): Cliente
    {
        $empresa = \strlen($documento) === 14;
        $cliente = $empresa ? CriarClienteDaPastaUseCase::pjEmBranco() : CriarClienteDaPastaUseCase::pfEmBranco();
        $cliente->setTenant($tenant);
        $cliente->setCriadoPor($criadoPor);
        $this->campos->aplicar($cliente, $empresa ? ['razao_social' => $nome, 'cnpj' => $documento] : ['nome' => $nome, 'cpf' => $documento], $tenant);

        return $cliente;
    }

    public function registrarCriacao(Cliente $cliente, User $criadoPor, Tenant $tenant): void
    {
        $this->historico->cadastroCriado($cliente, $criadoPor, $tenant);
    }
}
