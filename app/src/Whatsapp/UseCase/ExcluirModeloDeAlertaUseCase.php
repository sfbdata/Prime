<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\AlertaRecusado;
use App\Whatsapp\Repository\ModeloDeAlertaRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A lixeira de um modelo no menu Modelos da aba Alerta (C28), só do primário (§5). Só modelo do próprio escritório:
 * o de outro dá "não encontrado", igual ao que não existe. Apaga e registra na trilha (o nome) na mesma transação.
 */
final readonly class ExcluirModeloDeAlertaUseCase
{
    public function __construct(
        private PrimarioDoWhatsapp $primario,
        private ModeloDeAlertaRepository $modelos,
        private TrilhaDoWhatsapp $trilha,
        private EntityManagerInterface $em,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant, int $id): void
    {
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            throw AlertaRecusado::soPrimario();
        }
        $modelo = $this->modelos->doEscritorioPorId($tenant, $id);
        if (null === $modelo) {
            throw AlertaRecusado::modeloNaoEncontrado();
        }

        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $modelo, $id): void {
            $nome = $modelo->getNome();
            $this->modelos->remover($modelo);
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'modelo_de_alerta_removido', [
                'modelo_id' => $id,
                'nome' => $nome,
            ], $usuario);
        });
    }
}
