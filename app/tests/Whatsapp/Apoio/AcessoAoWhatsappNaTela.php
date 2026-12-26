<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Apoio;

use App\Master\Entity\RecursoEstado;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Chave `whatsapp` do Master, liberação do escritório e token CSRF previsível, para os testes funcionais do PR 2.6.
 * Quem usa tem `$this->em` e `$this->tenant` (molde: ConectarWhatsappTelaTest e AvisoDeFalhaAgendadaTest).
 */
trait AcessoAoWhatsappNaTela
{
    protected function liberarOEscritorio(): void
    {
        $configuracao = new ConfiguracaoDoWhatsapp($this->tenant);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->flush();
    }

    protected function ligarAChave(): void
    {
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        if (null !== $estado) {
            $estado->reativar(null, new \DateTimeImmutable());
            $this->em->flush();
        }
    }

    protected function desligarAChave(): void
    {
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']) ?? new RecursoEstado('whatsapp');
        $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em->persist($estado);
        $this->em->flush();
    }

    /** O token de cada id vira `TOKEN_<id>`: o teste manda o cabeçalho sem abrir tela nenhuma. */
    protected function instalarTokensFalsos(): void
    {
        static::getContainer()->set('security.csrf.token_storage', new class () implements ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }

            public function setToken(string $tokenId, string $token): void
            {
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return true;
            }

            public function clear(): void
            {
            }
        });
    }
}
