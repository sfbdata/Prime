<?php

declare(strict_types=1);

namespace App\Pasta\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Quem pode ver o que o Drive do escritório guarda: um arquivo ou pasta do Drive que o sistema espelha de uma pasta do
 * BlueJus só serve a quem vê essa pasta (cadeado, acesso restrito, permissão no item). O token do Drive é do escritório
 * e enxerga tudo; a conferência da pessoa fica aqui, pelo vínculo que o sync e a importação já gravam
 * (`Pasta::driveFolderId`): vale a pasta do Drive do item ou a de qualquer ancestral dele.
 *
 * Arquivo e pasta comuns do Drive, sem pasta do sistema ligada, continuam livres. A busca é sempre do escritório da
 * pessoa. Memória por requisição: a árvore do Drive pergunta de muitas subpastas.
 */
final class VisibilidadeDoArquivoDoDrive implements ResetInterface
{
    /** @var array<string, Pasta|false> por "tenant:idDoDrive"; `false` = nenhuma pasta do sistema ligada */
    private array $donas = [];

    /** @var array<string, bool> por "user:pasta" */
    private array $decisoes = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AcessoAPasta $acessoAPasta,
    ) {
    }

    /**
     * O teste que o importador do Drive usa: recebe o id do item e os dos ancestrais e diz se a pessoa pode ver o que eles
     * guardam (`false` quando algum pertence a uma pasta do sistema que ela não vê).
     *
     * @return \Closure(list<string>): bool
     */
    public function paraPessoa(Tenant $tenant, User $pessoa): \Closure
    {
        return fn (array $idsDoDrive): bool => $this->pessoaVe($tenant, $pessoa, $idsDoDrive);
    }

    /** @param list<string> $idsDoDrive */
    public function pessoaVe(Tenant $tenant, User $pessoa, array $idsDoDrive): bool
    {
        foreach ($idsDoDrive as $id) {
            $dona = $this->donaDe($tenant, $id);
            if ($dona !== null && !$this->decidir($pessoa, $dona)) {
                return false;
            }
        }

        return true;
    }

    public function reset(): void
    {
        $this->donas = [];
        $this->decisoes = [];
    }

    private function donaDe(Tenant $tenant, string $idDoDrive): ?Pasta
    {
        $chave = $tenant->getId() . ':' . $idDoDrive;
        if (!array_key_exists($chave, $this->donas)) {
            $this->donas[$chave] = $this->pastaLigadaA($tenant, $idDoDrive) ?? false;
        }

        return $this->donas[$chave] ?: null;
    }

    private function pastaLigadaA(Tenant $tenant, string $idDoDrive): ?Pasta
    {
        return $this->em->getRepository(Pasta::class)->findOneBy(['driveFolderId' => $idDoDrive, 'tenant' => $tenant]);
    }

    private function decidir(User $pessoa, Pasta $pasta): bool
    {
        $chave = $pessoa->getId() . ':' . $pasta->getId();

        return $this->decisoes[$chave] ??= $this->acessoAPasta->podeVer($pessoa, $pasta);
    }
}
