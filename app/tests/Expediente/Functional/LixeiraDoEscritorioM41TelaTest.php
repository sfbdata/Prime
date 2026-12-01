<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ExpedienteController;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaUsuarioComPermissoesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * M4.1, etapa 4 (B5, B6, J4, J8, J9): a estrutura do botão e da janela da Lixeira, com combinador de filho direto.
 */
#[CoversClass(ExpedienteController::class)]
final class LixeiraDoEscritorioM41TelaTest extends JusPrimeWebTestCase
{
    use CriaUsuarioComPermissoesTrait;

    #[TestDox('botão com classe própria e a dica do desenho; janela com cabeçalho, nota, corpo (lista, vazio) e rodapé (aviso e Fechar)')]
    public function testEstrutura(): void
    {
        $client = static::createClient();
        $tenant = new Tenant();
        $tenant->setName('Lixeira M41 ' . uniqid());
        $this->em()->persist($tenant);
        $this->em()->flush();
        $quem = $this->criarUsuarioComPermissoes($tenant, ['modules.expediente.view', 'resources.pasta.view', 'resources.pasta.edit']);
        $this->logarComTenant($client, $quem, $tenant);

        $crawler = $client->request('GET', '/expediente');
        self::assertResponseIsSuccessful();

        $botao = $crawler->filter('.content-header > .container-fluid > button#expLixeiraAbrir.exp-lix-abrir');
        self::assertCount(1, $botao);
        self::assertStringNotContainsString('exp-nova-pasta', (string) $botao->attr('class'));
        self::assertSame('Pastas com itens na lixeira que você pode restaurar', $botao->attr('data-tip'));

        $janela = '#expLixeira > .exp-modal--lixeira';
        self::assertCount(1, $crawler->filter($janela . ' > .exp-modal-cab > button.exp-lix-x.js-lix-fechar'));
        self::assertCount(1, $crawler->filter($janela . ' > p.exp-lix-nota'));
        self::assertCount(1, $crawler->filter($janela . ' > .exp-lix-corpo > ul#expLixeiraLista'));
        self::assertCount(1, $crawler->filter($janela . ' > .exp-lix-corpo > p#expLixeiraVazia.exp-lix-vazia[hidden] > i.bi-trash3'));
        self::assertSame('A lixeira está vazia.', trim($crawler->filter('#expLixeiraVazia')->text()));
        self::assertCount(1, $crawler->filter($janela . ' > .exp-lix-rodape > span#expLixeiraAviso.exp-lix-aviso[hidden]'));
        self::assertCount(1, $crawler->filter($janela . ' > .exp-lix-rodape > button.exp-lix-fechar.js-lix-fechar'));
        // O aviso deixou de ser uma faixa no topo do corpo.
        self::assertCount(0, $crawler->filter($janela . ' > .exp-lix-corpo > #expLixeiraAviso'));
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
