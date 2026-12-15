<?php

declare(strict_types=1);

namespace App\Tests\Comercial\Functional;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * PR 9c: a seção Comercial do /master aberta com `central=med` (a variável `centralMed` do painel) vira a Central do Med.
 * Sem ela, nenhum traço do Med no HTML. As duas seções (Comercial e Indicações) são montadas como no painel.html.twig.
 */
#[CoversNothing]
final class CentralDoMedNaTelaTest extends KernelTestCase
{
    private function montar(bool $med): Crawler
    {
        self::bootKernel();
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
        $html = static::getContainer()->get(Environment::class)->createTemplate(
            '<div data-sec-externa="com">{% include "master/_comercial.html.twig" %}</div><div data-sec-externa="ind">{% include "master/_indicacoes.html.twig" %}</div>',
        )->render(['centralMed' => $med]);

        return new Crawler('<!doctype html><html><body>' . $html . '</body></html>');
    }

    #[TestDox('Sem o parâmetro: nenhum traço de Med na Central, e o Relatório é o `com`')]
    public function testSemOParametro(): void
    {
        $tela = $this->montar(false);

        self::assertCount(0, $tela->filter('[data-central]'));
        self::assertCount(0, $tela->filter('[data-mc-central-med]'));
        self::assertCount(0, $tela->filter('[data-mc-relatorio="med"]'));
        self::assertSame(['com', 'ind'], $tela->filter('[data-mc-relatorio]')->each(static fn (Crawler $n): string => (string) $n->attr('data-mc-relatorio')));
    }

    #[TestDox('Com o parâmetro: a faixa no alto da seção, a raiz marcada, o Relatório `med` e as Indicações ainda `ind`')]
    public function testComOParametro(): void
    {
        $tela = $this->montar(true);

        $raiz = $tela->filter('[data-sec-externa="com"] > .mc[data-mc][data-modo="com"][data-central="med"]');
        self::assertCount(1, $raiz);
        $faixa = $raiz->filter(':scope > .mc-msg[data-mc-central-med]');
        self::assertCount(1, $faixa);
        self::assertStringContainsString('Campanha do Med BlueJus. O que for criado aqui aparece no Master Med, e o relatório abaixo mostra só as campanhas do Med. Os contatos, os modelos e as automações são os mesmos do BlueJus.', $faixa->text());
        $voltar = $faixa->filter('a[data-mc-central-med-voltar]');
        self::assertSame('Voltar ao Comercial do BlueJus', trim($voltar->text()));
        self::assertSame('/master#sec=com', $voltar->attr('href'));
        self::assertCount(1, $raiz->filter(':scope > section[data-mc-relatorio="med"]'));
        self::assertCount(0, $tela->filter('[data-mc-relatorio="com"]'));
        self::assertCount(1, $tela->filter('[data-sec-externa="ind"] [data-mc-relatorio="ind"]'));
        self::assertCount(0, $tela->filter('[data-sec-externa="ind"] [data-central]'), 'o modo venda nunca é do Med');
        self::assertStringNotContainsString('—', $faixa->text());
        self::assertStringNotContainsString('–', $faixa->text());
    }

    #[TestDox('Em inglês a faixa sai traduzida por inteiro')]
    public function testFaixaEmIngles(): void
    {
        self::bootKernel();
        $tradutor = static::getContainer()->get(TranslatorInterface::class);

        self::assertSame(
            'Med BlueJus campaign. What you create here shows up in the Med Master, and the report below shows only the Med campaigns. Contacts, templates and automations are the same as BlueJus.',
            $tradutor->trans('comercial.campanha.med_faixa', [], null, 'en'),
        );
        self::assertSame('Back to BlueJus Commercial', $tradutor->trans('comercial.campanha.med_voltar', [], null, 'en'));
    }
}
