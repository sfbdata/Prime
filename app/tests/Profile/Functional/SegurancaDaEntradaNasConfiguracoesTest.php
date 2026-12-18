<?php

declare(strict_types=1);

namespace App\Tests\Profile\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Tests\Auth\Cenario\ContaComDuasEtapas;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * SEGURANÇA DA ENTRADA no modal Configurações e as janelas da verificação em duas etapas (spec duas-etapas, desenho
 * bj-config.js `dfUi` e bj-2fa.js): os dois estados do cartão, os textos e o arranjo do desenho. O comportamento do
 * script está em tests/js/duas-etapas-config.test.cjs; posição e cor são do smoke.
 */
#[CoversNothing]
final class SegurancaDaEntradaNasConfiguracoesTest extends JusPrimeWebTestCase
{
    use ContaComDuasEtapas;

    #[TestDox('Desligada: o cartão diz que a entrada pede só a senha e oferece Ativar; nada dos códigos aparece')]
    public function testDesligada(): void
    {
        $secao = $this->abrir(false)->filter('#bjcf-ov > .bjcf-caixa > .bjcf-grade > .bjcf-painel > [data-bjcf-pagina="conta"] > [data-bjcf-sec="entrada"]');

        self::assertSame('SEGURANÇA DA ENTRADA', $secao->filter('.bjcf-sec > .bjcf-t')->text());
        self::assertSame(
            'Um código de seis dígitos pedido na entrada junto com a senha: do aplicativo autenticador, que troca a cada trinta segundos, ou enviado ao seu e-mail. Serve para a senha sozinha não abrir a conta.',
            $secao->filter('.bjcf-sec > .bjcf-fb-texto')->text(),
        );
        $cartao = $secao->filter('.bjcf-sec > [data-df-cartao][data-estado="desativada"]');
        self::assertSame(['Verificação em duas etapas', 'Desativada: a entrada pede somente a senha.', 'Ativar verificação em duas etapas'], $this->visiveis($cartao));
        self::assertSame(
            'Vale para a sua conta de acesso. No sistema, a chave fica no servidor e a conferência acontece no momento da entrada.',
            $secao->filter('.bjcf-sec > .bjcf-fb-info > span')->text(),
        );
    }

    #[TestDox('Ligada: mostra desde quando, quantos códigos de recuperação restam, Desativar e Gerar novos códigos')]
    public function testLigada(): void
    {
        $cartao = $this->abrir(true)->filter('[data-df-cartao][data-estado="ativa"]');

        self::assertSame(
            ['Verificação em duas etapas', 'Ativada em 01/12/2026 (aplicativo autenticador)', 'Desativar', 'Códigos de recuperação disponíveis: 8. Cada um serve uma vez, para entrar sem o celular.', 'Gerar novos códigos'],
            $this->visiveis($cartao),
        );
        self::assertCount(0, $cartao->filter('.bjcf-df-poucos'));
    }

    #[TestDox('Com dois códigos de recuperação ou menos, o número muda de cor')]
    public function testPoucosCodigos(): void
    {
        $client = $this->cliente();
        $user = $this->conta(true);
        $user->trocarCodigosDeRecuperacao(['a', 'b']);
        $this->em()->flush();

        self::assertSame('2', $this->perfilDe($client, $user)->filter('.bjcf-df-restam > b.bjcf-df-poucos')->text());
    }

    #[TestDox('As três janelas nascem fechadas, fora do modal, com os passos e os textos do desenho e sem segredo nenhum')]
    public function testJanelasDoDesenho(): void
    {
        $crawler = $this->abrir(true);

        self::assertCount(3, $crawler->filter('#dfAtivar.bj2f[hidden], #dfConfirmar.bj2f[hidden], #dfNovos.bj2f[hidden]'));
        self::assertCount(0, $crawler->filter('#bjcf-ov .bj2f'), 'fora do modal: o fundo dele não as recorta');

        $ativar = $crawler->filter('#dfAtivar > .bj2f__janela[role="dialog"][aria-modal="true"]');
        self::assertSame('Ativar a verificação em duas etapas', $ativar->filter('.bj2f__titulo')->text());
        self::assertSame('Depois de ativada, a entrada passa a pedir um código de seis dígitos, além da senha.', $ativar->filter('.bj2f__sub')->text());
        self::assertSame(['0', 'email', '1', '2', '3'], $ativar->filter('.bj2f__janela > [data-df-passo]')->each(static fn (Crawler $p): string => (string) $p->attr('data-df-passo')));
        $passos = [
            0 => [[], ['Cancelar', 'Continuar']],
            'email' => [['CÓDIGO DE SEIS DÍGITOS'], ['Reenviar código', 'Voltar', 'Conferir e ativar']],
            1 => [['NOME DA CONTA', 'CHAVE'], ['Copiar a chave', 'Copiar o endereço de configuração', 'Cancelar', 'Já cadastrei, continuar']],
            2 => [['CÓDIGO DE SEIS DÍGITOS'], ['Voltar', 'Conferir e ativar']],
            3 => [[], ['Copiar', 'Baixar', 'Concluir']],
        ];
        foreach ($passos as $n => [$rotulos, $botoes]) {
            $passo = $ativar->filter('[data-df-passo="' . $n . '"]');
            self::assertSame($rotulos, $passo->filter('.bj2f__rotulo')->each(static fn (Crawler $r): string => $r->text()), 'rótulos do passo ' . $n);
            self::assertSame($botoes, $passo->filter('button')->each(static fn (Crawler $b): string => $b->text()), 'botões do passo ' . $n);
        }
        self::assertSame(['aplicativo', 'email'], $ativar->filter('[data-df-passo="0"] input[name="dfForma"]')->each(static fn (Crawler $r): string => (string) $r->attr('value')));
        self::assertCount(3, $ativar->filter('[data-df-passo="1"] ol > li'));
        self::assertSame(
            'Guarde estes códigos de recuperação. Cada um serve uma vez e é a única forma de entrar se você perder o aparelho. Eles não voltam a ser exibidos.',
            $ativar->filter('[data-df-passo="3"] .bj2f__guarde')->text(),
        );

        $confirmar = $crawler->filter('#dfConfirmar');
        self::assertSame('Desativar a verificação em duas etapas', $confirmar->attr('data-desativar-titulo'));
        self::assertSame('Confirme com o código do aplicativo. Depois disso, a entrada volta a pedir só a senha.', $confirmar->attr('data-desativar-sub'));
        self::assertSame('Gerar novos códigos de recuperação', $confirmar->attr('data-novos-titulo'));
        self::assertSame('Confirme com o código do aplicativo. Os códigos antigos deixam de valer.', $confirmar->attr('data-novos-sub'));
        self::assertCount(2, $confirmar->filter('form [data-2f-modo] input'));

        $novos = $crawler->filter('#dfNovos > .bj2f__janela--codigos');
        self::assertSame('Novos códigos de recuperação', $novos->filter('.bj2f__titulo')->text());
        self::assertSame('Guarde estes códigos. Cada um serve uma vez e é a única forma de entrar sem o celular. Os códigos anteriores deixaram de valer.', $novos->filter('.bj2f__guarde')->text());

        self::assertCount(0, $crawler->filter('.bj2f input[value]:not([type="radio"])'), 'a chave só vem pela resposta do servidor');
        self::assertSame(['', ''], $crawler->filter('[data-df-codigos]')->each(static fn (Crawler $c): string => $c->html()));
        self::assertStringNotContainsString($this->segredo, (string) $crawler->html());
        self::assertCount(1, $crawler->filter('script[src*="/js/duas-etapas-config.js"][defer]'));
        self::assertCount(1, $crawler->filter('link[href*="/css/duas-etapas.css"]'));
    }

    #[TestDox('Os textos do script chegam ao navegador prontos para a troca simples de {x}')]
    public function testTextosDoScript(): void
    {
        $textos = [];
        foreach ($this->abrir(false)->filter('script[data-bj-t]') as $no) {
            $textos += json_decode($no->textContent, true, 512, \JSON_THROW_ON_ERROR);
        }
        preg_match_all("/\\bT\\('([a-z_]+)'/", (string) file_get_contents(__DIR__ . '/../../../public/js/duas-etapas-config.js'), $usadas);
        self::assertNotEmpty($usadas[1]);
        // As duas de `copiar` são escolhidas na hora, então a busca acima não as vê.
        foreach (array_map(static fn (string $c): string => 'menu.usuario.configuracoes.duas_etapas.js.' . $c, [...$usadas[1], 'copiado', 'copiados']) as $chave) {
            self::assertArrayHasKey($chave, $textos);
            self::assertStringNotContainsString('plural', $textos[$chave]);
        }
        foreach (['troca_em', 'troca_em_um', 'usar_recuperacao', 'voltar_ao_codigo'] as $chave) {
            self::assertArrayHasKey('entrada.js.duas_etapas.' . $chave, $textos);
        }
    }

    private function abrir(bool $ligada): Crawler
    {
        $client = $this->cliente();

        return $this->perfilDe($client, $this->conta($ligada));
    }

    private function perfilDe(KernelBrowser $client, User $user): Crawler
    {
        $escritorio = $this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $user])?->getTenant();
        \assert(null !== $escritorio);
        $this->logarComTenant($client, $user, $escritorio);
        $crawler = $client->request('GET', '/perfil');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** @return list<string> os textos do cartão que não estão escondidos, na ordem da tela */
    private function visiveis(Crawler $cartao): array
    {
        return array_values(array_filter($cartao->filter('.bjcf-fb-nome > b, .bjcf-fb-estado > span, button, .bjcf-df-restam')->each(
            static fn (Crawler $no): string => null === $no->closest('[data-df-mostra][hidden]') ? $no->text() : '',
        )));
    }
}
