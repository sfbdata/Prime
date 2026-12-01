<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Controller\TenantController;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\JornadaColaboradorController;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\JornadaColaborador;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\UseCase\AlterarAssinaturaComSelfieUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Ponto\Support\CenarioDeJornadaPorEscritorioTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A chave "Assinatura da folha com selfie e localização" na aba Jornada Personalizada (spec
 * ponto-folha-code128-e-selfie, M16.1, §5; desenho 20, `assForte`): logo depois da chave do ponto, com a escolha da
 * pessoa ou, sem escolha, o padrão do escritório; grava na hora a escolha explícita na versão da jornada de hoje e nas
 * agendadas para depois de hoje (as passadas ficam como estão).
 */
#[CoversClass(TenantController::class)]
#[CoversClass(JornadaColaboradorController::class)]
#[CoversClass(AlterarAssinaturaComSelfieUseCase::class)]
final class ChaveDaAssinaturaComSelfieNaJornadaTest extends JusPrimeWebTestCase
{
    use CenarioDeJornadaPorEscritorioTrait;

    private const SEG_A_SEX = [[[1, 2, 3, 4, 5], '09:00', '12:00', '13:00', '18:00']];

    private KernelBrowser $client;
    private Tenant $a;
    private User $pessoa;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfFalso();
        $this->a = $this->escritorio('Escritório A');
        $this->pessoa = $this->pessoa('Pessoa da jornada');
        $this->vincular($this->pessoa, $this->a);
    }

    #[TestDox('A chave vem logo depois da do ponto, no mesmo .sc, com o título e a dica do desenho')]
    public function testPosicaoETextos(): void
    {
        $this->jornadaPessoal($this->pessoa, $this->a, self::SEG_A_SEX);
        $this->entrarComoAdmin();

        $chave = $this->chaveNaTela($this->pessoa);

        self::assertCount(1, $chave->filter('label.sw > input.sw-caixa#assinaturaComSelfieChave[type="checkbox"][role="switch"][data-url] + span.t > i'));
        self::assertSame('Assinatura da folha com selfie e localização', trim($chave->filter('label.sw > span > b')->text()));
        self::assertSame(
            'Ligada, a pessoa só assina a folha de ponto depois de tirar uma selfie e registrar a localização.',
            trim($chave->filter('label.sw > span > .sw-dica')->text()),
        );
        self::assertSame($this->urlDaChave($this->a), $chave->filter('#assinaturaComSelfieChave')->attr('data-url'));
        self::assertCount(1, $this->client->getCrawler()->filter('#tab-escala .sc > label.sw + #assinaturaComSelfieErro.pt-erro.d-none'));
    }

    #[TestDox('Sem escolha da pessoa e com o escritório desligado (o padrão), a chave vem desligada')]
    public function testSemEscolhaComOEscritorioDesligado(): void
    {
        $this->entrarComoAdmin();

        self::assertNull($this->chaveNaTela($this->pessoa)->filter('#assinaturaComSelfieChave')->attr('checked'), 'o escritório nasce desligado');
    }

    #[TestDox('Sem escolha da pessoa e com o escritório ligado, a chave vem ligada, com ou sem jornada')]
    public function testSemEscolhaComOEscritorioLigado(): void
    {
        $this->ligarNoEscritorio();
        $this->jornadaPessoal($this->pessoa, $this->a, self::SEG_A_SEX);
        $semJornada = $this->pessoa('Pessoa sem jornada');
        $this->vincular($semJornada, $this->a);
        $this->entrarComoAdmin();

        self::assertNotNull($this->chaveNaTela($this->pessoa)->filter('#assinaturaComSelfieChave')->attr('checked'), 'jornada sem escolha, segue o escritório');
        self::assertNotNull($this->chaveNaTela($semJornada)->filter('#assinaturaComSelfieChave')->attr('checked'), 'sem jornada, segue o escritório');
    }

    #[TestDox('A escolha da pessoa vale mais que o escritório na tela')]
    public function testEscolhaDaPessoaVenceOEscritorio(): void
    {
        $this->ligarNoEscritorio();
        $jornada = $this->jornadaPessoal($this->pessoa, $this->a, self::SEG_A_SEX);
        $jornada->setAssinaturaComSelfie(false);
        $this->em()->flush();
        $this->entrarComoAdmin();

        self::assertNull($this->chaveNaTela($this->pessoa)->filter('#assinaturaComSelfieChave')->attr('checked'));
    }

    #[TestDox('Ligar e desligar gravam a escolha explícita na versão da jornada de hoje, sem criar versão nova')]
    public function testGravarLigadaEDesligada(): void
    {
        $jornada = $this->jornadaPessoal($this->pessoa, $this->a, self::SEG_A_SEX);
        $this->entrarComoAdmin();

        self::assertSame(['ok' => true, 'assinaturaComSelfie' => true], $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), ['assinaturaComSelfie' => true]));
        self::assertTrue($this->escolhaNoBanco($jornada));

        self::assertSame(['ok' => true, 'assinaturaComSelfie' => false], $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), ['assinaturaComSelfie' => false]));
        self::assertFalse($this->escolhaNoBanco($jornada));
        self::assertSame(1, $this->versoesNoBanco());
    }

    #[TestDox('Grava na versão de hoje e na agendada; a versão passada fica como estava')]
    public function testGravaNaDeHojeENaAgendadaSemMexerNaPassada(): void
    {
        $passada = $this->versaoEm('-40 days', cobreDiasAnteriores: true);
        $deHoje = $this->versaoEm('-10 days');
        $agendada = $this->versaoEm('+30 days');
        $this->entrarComoAdmin();

        self::assertSame(['ok' => true, 'assinaturaComSelfie' => true], $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), ['assinaturaComSelfie' => true]));

        self::assertTrue($this->escolhaNoBanco($deHoje));
        self::assertTrue($this->escolhaNoBanco($agendada));
        self::assertNull($this->escolhaNoBanco($passada));
        self::assertSame(3, $this->versoesNoBanco());
    }

    #[TestDox('Pessoa só com versão agendada (começa depois de hoje): grava nela, sem criar versão, e a tela mostra a escolha')]
    public function testSoComVersaoAgendada(): void
    {
        $this->ligarNoEscritorio();
        $agendada = $this->versaoEm('+15 days');
        $this->entrarComoAdmin();

        self::assertSame(['ok' => true, 'assinaturaComSelfie' => false], $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), ['assinaturaComSelfie' => false]));

        self::assertFalse($this->escolhaNoBanco($agendada));
        self::assertSame(1, $this->versoesNoBanco());
        // O escritório está ligado; a chave mostra a escolha gravada na agendada, não o padrão do escritório.
        self::assertNull($this->chaveNaTela($this->pessoa)->filter('#assinaturaComSelfieChave')->attr('checked'));
    }

    #[TestDox('Pedido fora do formato (null ou texto) volta 400 e não grava')]
    public function testPayloadInvalido(): void
    {
        $jornada = $this->jornadaPessoal($this->pessoa, $this->a, self::SEG_A_SEX);
        $this->entrarComoAdmin();

        foreach ([['assinaturaComSelfie' => null], ['assinaturaComSelfie' => 'sim'], []] as $corpo) {
            $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), $corpo);
            self::assertResponseStatusCodeSame(400);
        }
        self::assertNull($this->escolhaNoBanco($jornada));
    }

    #[TestDox('Sem o token CSRF: 403 e não grava')]
    public function testCsrfInvalido(): void
    {
        $jornada = $this->jornadaPessoal($this->pessoa, $this->a, self::SEG_A_SEX);
        $this->entrarComoAdmin();

        $this->client->request('POST', $this->urlDaChave($this->a), [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => 'token-errado',
        ], (string) json_encode(['assinaturaComSelfie' => true]));

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->escolhaNoBanco($jornada));
    }

    #[TestDox('Sem admin.users.manage, pela URL de outro escritório ou sem vínculo da pessoa: recusa e não grava')]
    public function testGuardas(): void
    {
        $jornada = $this->jornadaPessoal($this->pessoa, $this->a, self::SEG_A_SEX);

        $semPermissao = $this->pessoa('Sem permissão');
        $this->vincular($semPermissao, $this->a);
        $this->logarComTenant($this->client, $semPermissao, $this->a);
        $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), ['assinaturaComSelfie' => true]);
        self::assertResponseStatusCodeSame(403);

        $b = $this->escritorio('Escritório B');
        $adminDeB = $this->pessoa('Admin de B');
        $this->vincular($adminDeB, $b, [], true);
        $this->logarComTenant($this->client, $adminDeB, $b);
        $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), ['assinaturaComSelfie' => true]);
        self::assertResponseStatusCodeSame(403, 'o admin de B não grava pela URL de A');
        $this->chamarJson($this->client, 'POST', $this->urlDaChave($b), ['assinaturaComSelfie' => true]);
        self::assertResponseStatusCodeSame(404, 'a pessoa não tem vínculo em B');

        self::assertNull($this->escolhaNoBanco($jornada));
    }

    #[TestDox('Sem a liberação do Master, a chave não aparece e a rota recusa com 422')]
    public function testSemLiberacaoDoMaster(): void
    {
        $jornada = $this->jornadaPessoal($this->pessoa, $this->a, self::SEG_A_SEX);
        $estado = new RecursoEstado(FuncoesDoPonto::ASSINATURA_COM_SELFIE);
        $estado->desativar(null, null, null, new \DateTimeImmutable('2026-11-01'));
        $this->em()->persist($estado);
        $this->em()->flush();

        $this->entrarComoAdmin();
        $tela = $this->client->request('GET', $this->urlDaPagina());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $tela->filter('#tab-escala #registraPontoChave'));
        self::assertCount(0, $tela->filter('#assinaturaComSelfieChave, #assinaturaComSelfieErro'));

        $resposta = $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), ['assinaturaComSelfie' => true]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('A assinatura da folha com selfie e localização não está liberada no sistema.', $resposta['erro']);
        self::assertNull($this->escolhaNoBanco($jornada));
    }

    #[TestDox('Pessoa sem jornada: a rota recusa com o aviso e não cria versão (até ter jornada, vale o escritório)')]
    public function testPessoaSemJornada(): void
    {
        $this->entrarComoAdmin();

        $resposta = $this->chamarJson($this->client, 'POST', $this->urlDaChave($this->a), ['assinaturaComSelfie' => true]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(
            'Para escolher só para esta pessoa, salve antes a jornada personalizada dela. Até lá, vale a escolha do escritório.',
            $resposta['erro'],
        );
        self::assertSame(0, $this->versoesNoBanco());
    }

    /** A chave na aba Jornada, pelo arranjo: filho direto do .sc, logo depois da chave do ponto e do erro dela. */
    private function chaveNaTela(User $pessoa): Crawler
    {
        $tela = $this->client->request('GET', $this->urlDaPagina($pessoa));
        self::assertResponseIsSuccessful();
        $chave = $tela->filter('#tab-escala > section.colab-card > .sc > label.sw:first-child + #registraPontoErro + label.sw');
        self::assertCount(1, $chave);
        self::assertCount(1, $chave->filter('label.sw > input#assinaturaComSelfieChave'));

        return $chave;
    }

    private function entrarComoAdmin(): void
    {
        $admin = $this->pessoa('Admin');
        $this->vincular($admin, $this->a, [], true);
        $this->logarComTenant($this->client, $admin, $this->a);
    }

    private function ligarNoEscritorio(): void
    {
        $configuracao = new ConfiguracaoDoPonto($this->a);
        $configuracao->definir(FuncoesDoPonto::ASSINATURA_COM_SELFIE, true, $this->pessoa, new \DateTimeImmutable('2026-11-01'));
        $this->em()->persist($configuracao);
        $this->em()->flush();
    }

    /** Uma versão da jornada da pessoa em A, valendo a partir de hoje deslocado por `$deslocamento`, sem escolha própria. */
    private function versaoEm(string $deslocamento, bool $cobreDiasAnteriores = false): JornadaColaborador
    {
        // Montada aqui, e não por jornadaPessoal(): cada versão precisa da data antes de gravar (uma por dia, por pessoa).
        $versao = (new JornadaColaborador())->setUser($this->pessoa)->setTenant($this->a)
            ->setCobreDiasAnteriores($cobreDiasAnteriores)
            ->setValeAPartirDe(new \DateTimeImmutable('today '.$deslocamento));
        $this->em()->persist($versao);
        $this->em()->flush();

        return $versao;
    }

    private function escolhaNoBanco(JornadaColaborador $jornada): ?bool
    {
        $valor = $this->em()->getConnection()->fetchOne('SELECT assinatura_com_selfie FROM jornada_colaborador WHERE id = ?', [$jornada->getId()]);

        return $valor === null ? null : (bool) $valor;
    }

    private function versoesNoBanco(): int
    {
        return (int) $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM jornada_colaborador WHERE user_id = ? AND tenant_id = ?',
            [$this->pessoa->getId(), $this->a->getId()],
        );
    }

    private function urlDaPagina(?User $pessoa = null): string
    {
        return sprintf('/tenant/%d/user/%d/edit-role', $this->a->getId(), ($pessoa ?? $this->pessoa)->getId());
    }

    private function urlDaChave(Tenant $tenant): string
    {
        return sprintf('/tenant/%d/user/%d/assinatura-com-selfie', $tenant->getId(), $this->pessoa->getId());
    }
}
