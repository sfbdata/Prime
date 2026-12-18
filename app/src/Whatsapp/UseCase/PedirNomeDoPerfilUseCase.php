<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\DTO\ConexaoDoWhatsappOutput;
use App\Whatsapp\DTO\PedirNomeDoPerfilInput;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\PassosDaConexaoNaMeta;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;

/**
 * "Alterar" o nome exibido no WhatsApp (aba Conexão; A5 da spec whatsapp-api-oficial-1812): vira um pedido à Meta, que
 * analisa antes de aprovar. O nome pedido fica "em análise" (`nome_em_analise`) e o nome exibido continua o antigo até a
 * Meta avisar. Se a Meta recusar o pedido, nada muda.
 */
final class PedirNomeDoPerfilUseCase
{
    public const MINIMO = 3;
    public const MAXIMO = 120;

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
    public function executar(PedirNomeDoPerfilInput $input): ConexaoDoWhatsappOutput
    {
        $this->primario->exigir($input->usuario, $input->tenant);
        $nome = trim($input->nome);
        if (mb_strlen($nome) < self::MINIMO || mb_strlen($nome) > self::MAXIMO) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.nome_tamanho');
        }
        $conexao = $this->conexoes->doEscritorio($input->tenant) ?? throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.nao_conectada');
        $acesso = $this->passos->acessoDaConectada($conexao);

        $this->passos->naMeta('pedirNomeExibido', fn () => $this->meta->pedirNomeExibido($acesso, $nome));
        $conexao->pedirNome($nome);
        $this->conexoes->salvar($conexao, flush: true);

        return ConexaoDoWhatsappOutput::de($conexao);
    }
}
