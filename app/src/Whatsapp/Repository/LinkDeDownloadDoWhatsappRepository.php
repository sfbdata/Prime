<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Whatsapp\Entity\LinkDeDownloadDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Os links do "Pacote com link seguro". O link é achado pelo sha256 do token (único no banco inteiro): a rota pública
 * não tem escritório na sessão, e o escritório sai do próprio link.
 *
 * @extends ServiceEntityRepository<LinkDeDownloadDoWhatsapp>
 */
class LinkDeDownloadDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LinkDeDownloadDoWhatsapp::class);
    }

    public function porTokenHash(string $tokenHash): ?LinkDeDownloadDoWhatsapp
    {
        return $this->findOneBy(['tokenHash' => $tokenHash]);
    }

    public function salvar(LinkDeDownloadDoWhatsapp $link, bool $flush = false): void
    {
        $this->getEntityManager()->persist($link);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /** Conta um download no banco, sem ler e regravar: dois downloads ao mesmo tempo não se perdem. */
    public function contarDownload(LinkDeDownloadDoWhatsapp $link): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE whatsapp_link_de_download SET downloads = downloads + 1 WHERE id = ? AND tenant_id = ?',
            [$link->getId(), $link->getTenant()?->getId()],
        );
    }
}
