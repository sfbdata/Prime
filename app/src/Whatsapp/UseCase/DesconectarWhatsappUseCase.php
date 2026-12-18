<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\DTO\ConexaoDoWhatsappOutput;
use App\Whatsapp\DTO\DesconectarWhatsappInput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\EscritorioDoPlanoBNaoEncontrado;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\TokenIlegivel;
use App\Whatsapp\Exception\WhatsappSemChave;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\EscritorioDoPlanoB;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * "Desconectar número" (aba Conexão, depois da confirmação; A15) ou o desconectar do Master no painel (plano B). Pede
 * à Meta para tirar a assinatura do app na conta e apaga o token. Se a Meta falhar (ou o token não abrir mais), fica só
 * o código do erro no log e a conexão é desconectada mesmo assim: o escritório não pode ficar preso a um número que quer
 * largar. O número, as conversas e o histórico ficam.
 */
final class DesconectarWhatsappUseCase
{
    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $guarda,
        private readonly EscritorioDoPlanoB $escritorios,
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly CofreDoWhatsapp $cofre,
        private readonly ClienteDaMeta $meta,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SoOPrimarioConfiguraOWhatsapp   o primário não é primário
     * @throws AccessDeniedException           pelo painel, quem pede não é o Master
     * @throws EscritorioDoPlanoBNaoEncontrado
     * @throws ConexaoNaoPermiteAAcao          nada a desconectar
     */
    public function executar(DesconectarWhatsappInput $input): ConexaoDoWhatsappOutput
    {
        $conexao = $this->conexaoDeQuemPede($input);
        if (null === $conexao || (SituacaoDaConexao::Desconectada === $conexao->getSituacao() && null === $conexao->getTokenCifrado())) {
            throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.nao_conectada');
        }

        $this->tirarAssinaturaNaMeta($conexao);
        $conexao->desconectar($input->usuario);
        $this->conexoes->salvar($conexao, flush: true);

        return ConexaoDoWhatsappOutput::de($conexao);
    }

    private function conexaoDeQuemPede(DesconectarWhatsappInput $input): ?ConexaoWhatsapp
    {
        if ($input->ehPeloMaster()) {
            $this->guarda->exigirMaster($input->usuario);

            return $this->conexoes->doEscritorioParaOMaster($this->escritorios->ativo((int) $input->tenantIdDoMaster));
        }
        $tenant = $input->tenant ?? throw new SoOPrimarioConfiguraOWhatsapp();
        $this->guarda->exigir($input->usuario, $tenant);

        return $this->conexoes->doEscritorio($tenant);
    }

    /** Melhor esforço: a falha vira só o código no log, nunca a mensagem nem o token. */
    private function tirarAssinaturaNaMeta(ConexaoWhatsapp $conexao): void
    {
        if (null === $conexao->getTokenCifrado()) {
            return;
        }
        try {
            $this->meta->removerAssinatura($this->cofre->acessoDe($conexao));
        } catch (FalhaNaMeta $e) {
            $this->logger->warning('WhatsApp: a Meta não tirou a assinatura ao desconectar; desconectado mesmo assim.', ['codigo' => $e->codigo, 'status' => $e->status]);
        } catch (TokenIlegivel|WhatsappSemChave $e) {
            $this->logger->warning('WhatsApp: o token guardado não abriu ao desconectar; desconectado mesmo assim.', ['erro' => $e::class]);
        }
    }
}
