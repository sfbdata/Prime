<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\EtiquetaOutput;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Exception\EtiquetaCriadaAoMesmoTempoException;
use App\Whatsapp\Repository\EtiquetaDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "+ Criar etiqueta" (C23, prompt "Nome da etiqueta:"): qualquer pessoa com o módulo cria. O nome vai sem espaço nas
 * pontas, de 1 a 40 caracteres. Nome que já existe no escritório, sem diferença de maiúscula, devolve a etiqueta que já
 * existe (sem erro e sem linha nova). A criação vai para a trilha, na categoria geral, só com o id. Duas criações do
 * mesmo nome ao mesmo tempo: o índice único decide, e a que perdeu vira recusa (409), não erro 500.
 */
final readonly class CriarEtiquetaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private EtiquetaDoWhatsappRepository $etiquetas,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws DadoInvalidoNoWhatsappException      nome vazio ou longo demais
     * @throws EtiquetaCriadaAoMesmoTempoException outra pessoa criou o mesmo nome entre a consulta e a gravação
     */
    public function executar(User $usuario, Tenant $tenant, string $nome): EtiquetaOutput
    {
        $nome = EtiquetaDoWhatsapp::normalizarNome($nome);
        $existente = $this->etiquetas->peloNome($tenant, $nome);
        if (null !== $existente) {
            return EtiquetaOutput::daEtiqueta($existente);
        }

        try {
            return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $nome): EtiquetaOutput {
                $etiqueta = new EtiquetaDoWhatsapp($tenant, $nome, $usuario, \DateTimeImmutable::createFromInterface($this->relogio->now()));
                $this->etiquetas->salvar($etiqueta, flush: true);
                $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Geral, 'etiqueta_criada', ['etiqueta_id' => $etiqueta->getId()], $usuario, $this->papel->de($usuario, $tenant));
                $this->em->flush();

                return EtiquetaOutput::daEtiqueta($etiqueta);
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new EtiquetaCriadaAoMesmoTempoException($e);
        }
    }
}
