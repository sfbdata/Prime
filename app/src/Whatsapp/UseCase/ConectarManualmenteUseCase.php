<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ConexaoDoWhatsappOutput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\EscritorioDoPlanoBNaoEncontrado;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\EscritorioDoPlanoB;
use App\Whatsapp\Service\PassosDaConexaoNaMeta;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Plano B (spec whatsapp-api-oficial-1812, §2.2): o Master da plataforma cola, no painel, o token permanente de usuário
 * de sistema, o `waba_id` e o `phone_number_id` que o escritório criou no próprio app da Meta. Serve para ligar e para
 * ligar de novo o mesmo número.
 *
 * Mesma prova do Embedded Signup (lê o número e assina os webhooks), sem o registro com PIN: o número do plano B já foi
 * registrado pelo escritório. Sem conexão, ela nasce aqui (origem manual, sem aceite, conectada pelo Master); com
 * conexão, recomeça como manual e conclui. Falha da Meta não grava nada. O Master nunca vê conteúdo (B5).
 */
final class ConectarManualmenteUseCase
{
    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $guarda,
        private readonly EscritorioDoPlanoB $escritorios,
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly PassosDaConexaoNaMeta $passos,
    ) {
    }

    /**
     * @throws AccessDeniedException
     * @throws EscritorioDoPlanoBNaoEncontrado
     * @throws PedidoDaConexaoInvalido
     * @throws ConexaoNaoPermiteAAcao
     * @throws WhatsappNaoConfiguradoNoServidor
     * @throws MetaNaoConcluiuOPedido
     */
    public function executar(User $master, int $tenantId, #[\SensitiveParameter] string $token, string $wabaId, string $phoneNumberId): ConexaoDoWhatsappOutput
    {
        $this->guarda->exigirMaster($master);
        $this->exigirPedidoValido($token, $wabaId, $phoneNumberId);
        $tenant = $this->escritorios->ativo($tenantId);
        $conexao = $this->conexoes->doEscritorioParaOMaster($tenant);
        $this->passos->exigirNumeroDisponivel($tenant, $conexao, $phoneNumberId, $wabaId);
        $this->passos->exigirCofre();

        $acesso = new AcessoAMeta($phoneNumberId, $wabaId, $token);
        $numero = $this->passos->provar($acesso);
        $conexao = $this->conexaoManual($tenant, $conexao, $master);
        $this->passos->gravarConectada($conexao, $acesso, $numero);

        return ConexaoDoWhatsappOutput::de($conexao);
    }

    /** O token da Meta é uma sequência longa sem espaço; os identificadores, só dígitos. */
    private function exigirPedidoValido(#[\SensitiveParameter] string $token, string $wabaId, string $phoneNumberId): void
    {
        if (1 !== preg_match('/^[A-Za-z0-9\-._~+\/=|]{20,1000}\z/', $token)) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.token_da_meta_invalido');
        }
        $this->passos->exigirIdentificadores($wabaId, $phoneNumberId);
    }

    private function conexaoManual(Tenant $tenant, ?ConexaoWhatsapp $conexao, User $master): ConexaoWhatsapp
    {
        if (null === $conexao) {
            return new ConexaoWhatsapp($tenant, OrigemDaConexao::Manual, null, $master);
        }
        // O aceite que o escritório já deu continua valendo: o Master só troca a forma de ligar.
        $conexao->recomecar(OrigemDaConexao::Manual, $conexao->getAceite(), $master);

        return $conexao;
    }
}
