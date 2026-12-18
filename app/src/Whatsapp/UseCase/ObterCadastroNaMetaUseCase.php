<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\CadastroNaMetaOutput;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\ClienteDaMetaHttp;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\ConfiguracaoDoCadastroNaMeta;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;

/**
 * O primário vai abrir o Embedded Signup (F13, spec whatsapp-api-oficial-1812, §2.1): o navegador pede o App ID, o ID
 * da configuração e a versão da Graph API para o SDK da Meta. Sem os identificadores ou sem a chave de cifra no
 * servidor, a janela nem abre (503): o cadastro terminaria sem onde guardar o token.
 */
final class ObterCadastroNaMetaUseCase
{
    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $primario,
        private readonly ConfiguracaoDoCadastroNaMeta $configuracao,
        private readonly CofreDoWhatsapp $cofre,
    ) {
    }

    /**
     * @throws SoOPrimarioConfiguraOWhatsapp
     * @throws WhatsappNaoConfiguradoNoServidor
     */
    public function executar(User $usuario, Tenant $tenant): CadastroNaMetaOutput
    {
        $this->primario->exigir($usuario, $tenant);
        if (!$this->configuracao->configurado() || !$this->cofre->configurado()) {
            throw new WhatsappNaoConfiguradoNoServidor();
        }

        return new CadastroNaMetaOutput($this->configuracao->appId(), $this->configuracao->configId(), ClienteDaMetaHttp::VERSAO);
    }
}
