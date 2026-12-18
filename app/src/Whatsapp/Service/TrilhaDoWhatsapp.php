<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Repository\EventoDaTrilhaDoWhatsappRepository;
use Psr\Clock\ClockInterface;

/**
 * Acrescenta um evento à trilha de auditoria do WhatsApp do escritório (O4), encadeado ao anterior pelo hash.
 *
 * Chame DENTRO da transação da ação que está sendo registrada: a trava da corrente vale até o COMMIT, e se a ação
 * desfizer, o evento desfaz junto. O que entra em `dados` são ids, contagens e nomes de arquivo, nunca o texto de
 * uma mensagem.
 */
final readonly class TrilhaDoWhatsapp
{
    public const PAPEL_DO_SISTEMA = 'Sistema';

    public function __construct(
        private EventoDaTrilhaDoWhatsappRepository $eventos,
        private ClockInterface $relogio,
    ) {
    }

    /** @param array<string, mixed> $dados */
    public function acrescentar(
        Tenant $tenant,
        CategoriaDaTrilha $categoria,
        string $acao,
        array $dados = [],
        ?User $usuario = null,
        ?string $papel = null,
        ?int $conversaId = null,
    ): EventoDaTrilhaDoWhatsapp {
        $evento = new EventoDaTrilhaDoWhatsapp(
            $tenant,
            $categoria,
            $acao,
            $papel ?? (null === $usuario ? self::PAPEL_DO_SISTEMA : 'Usuário'),
            $dados,
            \DateTimeImmutable::createFromInterface($this->relogio->now()),
            $this->eventos->ultimoHashTravando($tenant),
            $usuario,
            $conversaId,
        );
        $this->eventos->salvar($evento);

        return $evento;
    }
}
