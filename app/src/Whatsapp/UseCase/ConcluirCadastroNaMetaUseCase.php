<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ConexaoDoWhatsappOutput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\ConexaoConcedida;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\PassosDaConexaoNaMeta;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;

/**
 * O primário terminou o Embedded Signup na janela da Meta (spec whatsapp-api-oficial-1812, §2.1): o navegador manda o
 * `code`, o `waba_id`, o `phone_number_id` e o PIN de duas etapas que ele escolheu. Pré-condição: a conexão do
 * escritório em Conectando, com o aceite dos termos (o aceite do PR 1.1 a cria).
 *
 * Passos, nesta ordem: troca o `code` pelo token; lê o número (o token alcança o número); assina os webhooks (alcança a
 * conta); registra o número com o PIN; cifra o token com o escritório e o número; grava a conexão Conectada. Qualquer
 * falha da Meta para tudo: nada do token é gravado e a conexão segue em Conectando. O número já usado por outro
 * escritório é recusado antes de qualquer chamada. O token e o PIN nunca saem daqui (nem em log nem em resposta).
 */
final class ConcluirCadastroNaMetaUseCase
{
    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $primario,
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly ClienteDaMeta $meta,
        private readonly PassosDaConexaoNaMeta $passos,
    ) {
    }

    /**
     * @throws SoOPrimarioConfiguraOWhatsapp
     * @throws PedidoDaConexaoInvalido
     * @throws ConexaoNaoPermiteAAcao
     * @throws WhatsappNaoConfiguradoNoServidor
     * @throws MetaNaoConcluiuOPedido
     */
    public function executar(
        User $usuario,
        Tenant $tenant,
        #[\SensitiveParameter] string $codigo,
        string $wabaId,
        string $phoneNumberId,
        #[\SensitiveParameter] string $pin,
    ): ConexaoDoWhatsappOutput {
        $this->primario->exigir($usuario, $tenant);
        $this->exigirPedidoValido($codigo, $wabaId, $phoneNumberId, $pin);
        $conexao = $this->conexaoAguardandoOCadastro($tenant);
        $this->passos->exigirNumeroDisponivel($tenant, $conexao, $phoneNumberId, $wabaId);
        $this->passos->exigirCofre();

        $concedida = $this->passos->naMeta('trocarCodigoPorToken', fn (): ConexaoConcedida => $this->meta->trocarCodigoPorToken($codigo));
        $this->conectar($conexao, new AcessoAMeta($phoneNumberId, $wabaId, $concedida->token), $pin);

        return ConexaoDoWhatsappOutput::de($conexao);
    }

    private function exigirPedidoValido(#[\SensitiveParameter] string $codigo, string $wabaId, string $phoneNumberId, #[\SensitiveParameter] string $pin): void
    {
        if ('' === trim($codigo) || \strlen($codigo) > 2000) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.codigo_invalido');
        }
        $this->passos->exigirIdentificadores($wabaId, $phoneNumberId);
        if (1 !== preg_match('/^\d{6}\z/', $pin)) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.pin_invalido');
        }
    }

    /** A conexão que o aceite dos termos criou ou reiniciou: em Conectando e com o aceite. */
    private function conexaoAguardandoOCadastro(Tenant $tenant): ConexaoWhatsapp
    {
        $conexao = $this->conexoes->doEscritorio($tenant);
        if (null === $conexao || SituacaoDaConexao::Conectando !== $conexao->getSituacao() || null === $conexao->getAceite()) {
            throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.sem_aceite');
        }

        return $conexao;
    }

    /** Prova o token na Meta, registra o número com o PIN e só então grava. */
    private function conectar(ConexaoWhatsapp $conexao, AcessoAMeta $acesso, #[\SensitiveParameter] string $pin): void
    {
        $numero = $this->passos->provar($acesso);
        $this->passos->naMeta('registrarNumero', fn () => $this->meta->registrarNumero($acesso, $pin));
        $this->passos->gravarConectada($conexao, $acesso, $numero);
    }
}
