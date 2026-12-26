<?php

declare(strict_types=1);

namespace App\Whatsapp\Envio;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Enum\MotivoForaDoEnvio;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Quem entra e quem fica fora do envio em massa ("Destinatários elegíveis" e "Fora da lista", desenho 22). Um lugar só
 * para a regra, usado pela prévia, pela criação da campanha, pelo worker (que confere de novo na hora) e pelas
 * planilhas de elegíveis e excluídos.
 *
 * Fica fora quem está bloqueado, pediu descadastramento (B15: só tira daqui), não tem número nem identificador do
 * WhatsApp, ou tem a conversa arquivada. Consentimento não tira ninguém (B14). O público é sempre "todos os contatos";
 * a etiqueta entra com o PR 2.3.
 */
final readonly class PublicoDoEnvio
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** O motivo para ficar fora, na ordem do desenho; nulo é elegível. */
    public static function motivoFora(ContatoDoWhatsapp $contato, bool $conversaArquivada): ?MotivoForaDoEnvio
    {
        return match (true) {
            $contato->estaBloqueado() => MotivoForaDoEnvio::Bloqueado,
            $contato->estaDescadastrado() => MotivoForaDoEnvio::Descadastrado,
            null === $contato->getTelefoneE164() && null === $contato->getBsuid() => MotivoForaDoEnvio::SemNumero,
            $conversaArquivada => MotivoForaDoEnvio::ConversaArquivada,
            default => null,
        };
    }

    /**
     * Todos os contatos do escritório, cada um com o motivo de ficar fora (nulo = elegível), na ordem de cadastro.
     *
     * @return list<array{contato: ContatoDoWhatsapp, motivo: ?MotivoForaDoEnvio}>
     */
    public function avaliar(Tenant $tenant): array
    {
        /** @var list<array{0: ContatoDoWhatsapp, arquivada: ?bool}> $linhas */
        $linhas = $this->em->createQueryBuilder()
            ->select('c', 'conversa.arquivada AS arquivada')
            ->from(ContatoDoWhatsapp::class, 'c')
            ->leftJoin(ConversaDoWhatsapp::class, 'conversa', 'WITH', 'conversa.contato = c')
            ->andWhere('c.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $linha): array => [
            'contato' => $linha[0],
            'motivo' => self::motivoFora($linha[0], true === $linha['arquivada']),
        ], $linhas);
    }

    /**
     * A contagem para os KPIs: elegíveis e fora por motivo (só os motivos com alguém).
     *
     * @return array{elegiveis: int, fora: int, fora_por_motivo: array<string, int>, primeiro_elegivel: ?ContatoDoWhatsapp}
     */
    public function contar(Tenant $tenant): array
    {
        $contagem = ['elegiveis' => 0, 'fora' => 0, 'fora_por_motivo' => [], 'primeiro_elegivel' => null];
        foreach ($this->avaliar($tenant) as ['contato' => $contato, 'motivo' => $motivo]) {
            if (null === $motivo) {
                ++$contagem['elegiveis'];
                $contagem['primeiro_elegivel'] ??= $contato;
                continue;
            }
            ++$contagem['fora'];
            $contagem['fora_por_motivo'][$motivo->value] = ($contagem['fora_por_motivo'][$motivo->value] ?? 0) + 1;
        }

        return $contagem;
    }
}
