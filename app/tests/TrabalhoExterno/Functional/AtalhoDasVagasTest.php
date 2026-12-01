<?php

declare(strict_types=1);

namespace App\Tests\TrabalhoExterno\Functional;

use App\Tests\Functional\JusPrimeWebTestCase;
use App\TrabalhoExterno\Controller\AtalhoDasVagasController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Atalho `/vagas` (M5.3): 301 para a página pública de vagas, sem login, levando a query string.
 */
#[CoversClass(AtalhoDasVagasController::class)]
final class AtalhoDasVagasTest extends JusPrimeWebTestCase
{
    #[TestDox('/vagas sem login leva com 301 a /vagas-juridicas, e a página abre sem login')]
    public function testAtalhoSemLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', '/vagas');

        self::assertResponseStatusCodeSame(301);
        self::assertResponseRedirects('/vagas-juridicas', 301);

        $client->followRedirect();
        self::assertResponseIsSuccessful('a página de vagas é pública');

        $client->request('HEAD', '/vagas');
        self::assertResponseRedirects('/vagas-juridicas', 301, 'HEAD também (verificadores de link)');
    }

    #[TestDox('a query string vai junto (?p=esc abre em "Quero contratar"); barra no fim também funciona')]
    public function testQueryStringEBarraNoFim(): void
    {
        $client = static::createClient();
        $client->request('GET', '/vagas?p=esc');
        self::assertResponseRedirects('/vagas-juridicas?p=esc', 301);

        // `/vagas/` chega pelo redirecionamento de barra do próprio roteador do Symfony (301 para `/vagas`).
        $client->request('GET', '/vagas/');
        self::assertResponseStatusCodeSame(301);
        $client->followRedirects();
        $client->request('GET', '/vagas/');
        self::assertResponseIsSuccessful();
        self::assertStringEndsWith('/vagas-juridicas', $client->getRequest()->getPathInfo());
    }
}
