<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\DTO\PacoteParaEntregaOutput;
use App\Whatsapp\Entity\LinkDeDownloadDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\PacoteIndisponivel;
use App\Whatsapp\Repository\AnexoDoWhatsappRepository;
use App\Whatsapp\Repository\LinkDeDownloadDoWhatsappRepository;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\ZipDoPacote;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * O contato baixa o "Pacote com link seguro" (rota pública, sem login; PR 2.6, spec §4.5).
 *
 * 1. O link é achado pelo sha256 do token; não existe: "não encontrado".
 * 2. Passou dos 7 dias: expirado. Os arquivos entram só se ainda estão `disponivel` (o apagado depois do link, B6, fica
 *    de fora); se não sobrou nenhum, expirado também.
 * 3. Cada download conta em `downloads` e entra na trilha (categoria Download, sem usuário, papel "Contato").
 */
final readonly class BaixarPacoteDoWhatsappUseCase
{
    public const PAPEL_DO_CONTATO = 'Contato';

    public function __construct(
        private EntityManagerInterface $em,
        private LinkDeDownloadDoWhatsappRepository $links,
        private AnexoDoWhatsappRepository $anexos,
        private ZipDoPacote $zip,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    /** @throws PacoteIndisponivel */
    public function executar(string $token): PacoteParaEntregaOutput
    {
        $link = $this->links->porTokenHash(LinkDeDownloadDoWhatsapp::hashDo($token));
        if (null === $link || null === $link->getTenant()) {
            throw PacoteIndisponivel::naoEncontrado();
        }
        if ($link->expirouEm(\DateTimeImmutable::createFromInterface($this->relogio->now()))) {
            throw PacoteIndisponivel::expirado();
        }
        $anexos = $this->anexos->disponiveisDaConversa($link->getTenant(), $link->getConversa(), $link->getAnexos());
        $arquivo = [] === $anexos ? null : $this->zip->montar($anexos);
        if (null === $arquivo) {
            throw PacoteIndisponivel::expirado();
        }

        try {
            $this->registrar($link);
        } catch (\Throwable $e) {
            // Sem rastro não há download: o ZIP gerado não fica esperando ninguém.
            $arquivo->descartar();

            throw $e;
        }
        $protocolo = $link->getConversa()->getAtendimentoAtual()?->getProtocolo() ?? (string) $link->getId();

        return new PacoteParaEntregaOutput($arquivo, 'pacote-' . $protocolo . '.zip', \count($anexos));
    }

    private function registrar(LinkDeDownloadDoWhatsapp $link): void
    {
        $tenant = $link->getTenant();
        \assert(null !== $tenant);
        $this->em->wrapInTransaction(function () use ($link, $tenant): void {
            $this->links->contarDownload($link);
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Download,
                'pacote_baixado',
                ['link_id' => $link->getId()],
                null,
                self::PAPEL_DO_CONTATO,
                $link->getConversa()->getId(),
            );
        });
    }
}
