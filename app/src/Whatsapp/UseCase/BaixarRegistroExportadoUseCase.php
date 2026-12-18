<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\RegistroExportadoNaoEncontrado;
use App\Whatsapp\Repository\RegistroExportadoDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Baixar de novo o PDF de um registro exportado (PR 2.6). As mesmas guardas da exportação: o registro do escritório e a
 * conversa dele visível para a pessoa (B4); senão, "não encontrado". Cada download entra na trilha (categoria
 * Download), sem texto de mensagem. Quem entrega o arquivo é o controller, pela chave. O arquivo é conferido no
 * armazenamento ANTES da trilha: PDF que sumiu é "não encontrado" e não vira registro de download.
 */
final readonly class BaixarRegistroExportadoUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private RegistroExportadoDoWhatsappRepository $registros,
        private VisibilidadeDasConversas $visibilidade,
        private ArmazenamentoDeArquivos $armazenamento,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
    ) {
    }

    /** @throws RegistroExportadoNaoEncontrado */
    public function executar(User $usuario, Tenant $tenant, int $registroId): RegistroExportadoDoWhatsapp
    {
        $registro = $this->registros->doEscritorio($tenant, $registroId);
        if (null === $registro || !$this->visibilidade->podeVer($usuario, $tenant, $registro->getConversa())) {
            throw new RegistroExportadoNaoEncontrado();
        }
        if (!$this->armazenamento->existe(ChavesDeWhatsapp::registroExportado($registro))) {
            throw new RegistroExportadoNaoEncontrado();
        }

        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $registro): void {
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Download,
                'registro_baixado',
                ['registro_id' => $registro->getId()],
                $usuario,
                $this->papel->de($usuario, $tenant),
                $registro->getConversa()->getId(),
            );
        });

        return $registro;
    }
}
