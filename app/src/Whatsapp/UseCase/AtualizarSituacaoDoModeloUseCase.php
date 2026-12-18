<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Webhook\SituacaoDeModeloRecebida;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Aplica o aviso `message_template_status_update` da Meta (B8; roda no worker, sem sessão).
 *
 * 1. O modelo é achado pelo id da Meta, só no escritório cuja conexão é da conta que mandou o aviso. Modelo que o
 *    BlueJus ainda não tem fica para a próxima sincronização.
 * 2. Excluído na Meta (DELETED, PENDING_DELETION): sai do BlueJus. FLAGGED é só aviso de qualidade e não muda nada.
 *    REINSTATED volta a aprovado. O resto vira a situação da Meta, com o motivo quando rejeitado.
 * 3. A trilha registra a mudança, sem texto.
 *
 * Reenvio do mesmo aviso dá o mesmo resultado: nada se duplica.
 */
final readonly class AtualizarSituacaoDoModeloUseCase
{
    private const EXCLUIDO = ['DELETED', 'PENDING_DELETION'];
    private const SO_AVISO = ['FLAGGED'];

    public function __construct(
        private EntityManagerInterface $em,
        private ModeloDoWhatsappRepository $modelos,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    public function executar(SituacaoDeModeloRecebida $aviso): void
    {
        if (\in_array($aviso->evento, self::SO_AVISO, true)) {
            return;
        }
        $this->em->wrapInTransaction(function () use ($aviso): void {
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            foreach ($this->modelos->daContaPorMetaId($aviso->wabaId, $aviso->metaId) as $modelo) {
                $tenant = $modelo->getTenant();
                \assert(null !== $tenant);
                if (\in_array($aviso->evento, self::EXCLUIDO, true)) {
                    $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'modelo_excluido_na_meta', ['modelo_id' => $modelo->getId(), 'nome' => $modelo->getNome()]);
                    $this->em->remove($modelo);
                    continue;
                }
                $nova = 'REINSTATED' === $aviso->evento ? SituacaoDoModelo::Aprovado : SituacaoDoModelo::daMeta($aviso->evento);
                if ($nova === $modelo->getSituacao()) {
                    continue;
                }
                $modelo->mudarSituacao($nova, $aviso->motivo, $agora);
                $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'modelo_avaliado', [
                    'modelo_id' => $modelo->getId(),
                    'nome' => $modelo->getNome(),
                    'situacao' => $nova->value,
                ]);
            }
            $this->em->flush();
        });
    }
}
