<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * O primário exclui um modelo (B8): sai da conta na Meta e do BlueJus. As mensagens já enviadas com ele continuam na
 * conversa, com o texto que o cliente recebeu (a ligação com o modelo fica vazia).
 *
 * A Meta apaga primeiro. Modelo que a Meta já não tem (erro 100 ou 404) sai do BlueJus do mesmo jeito.
 */
final readonly class ExcluirModeloDoWhatsappUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ModeloDoWhatsappRepository $modelos,
        private ConexaoAtivaDoWhatsapp $conexao,
        private ClienteDaMeta $meta,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant, int $modeloId): void
    {
        $this->primario->exigir($usuario, $tenant);
        $modelo = $this->modelos->doEscritorioPorId($tenant, $modeloId)
            ?? throw new PedidoRecusadoNoWhatsapp('Modelo não encontrado.');

        $metaId = $modelo->getMetaId();
        if (null !== $metaId) {
            $acesso = $this->conexao->acessoDe($tenant);
            try {
                $this->meta->excluirModelo($acesso, $metaId, $modelo->getNome());
            } catch (FalhaNaMeta $e) {
                if (100 !== $e->codigo && 404 !== $e->status) {
                    throw new PedidoRecusadoNoWhatsapp('A Meta não excluiu o modelo: ' . $e->getMessage(), 0, $e);
                }
            }
        }

        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $modelo): void {
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Apagamento, 'modelo_excluido', [
                'modelo_id' => $modelo->getId(),
                'nome' => $modelo->getNome(),
            ], $usuario);
            $this->em->remove($modelo);
            $this->em->flush();
        });
    }
}
