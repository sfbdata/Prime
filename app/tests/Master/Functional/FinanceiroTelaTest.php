<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Entity\RecursoEstado;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * Seção "Financeiro" do /master (pedido do Farlei de 01/12/2026, M10; desenho "05 - Perfis 1.2 - VS 03.11.26", finAbas
 * e finVals): sub-abas, Visão e projeção, Custos, Campanhas e Pagamentos e atalhos, por filho direto.
 */
final class FinanceiroTelaTest extends JusPrimeWebTestCase
{
    use Factories;

    private const FIN = '.mp-secao-externa[data-sec-externa="custos"] > [data-fin]';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('UPDATE contribua_campanha SET ligada = false');
        $master = UserFactory::createOne(['fullName' => 'Master', 'roles' => ['ROLE_SUPER_ADMIN'], 'isActive' => true])->_real();
        $conta = (new Tenant())->setName('Conta ' . uniqid())->setCriadoPor($master);
        $em->persist($conta);
        $perfil = (new TenantRole())->setTenant($conta)->setName('Administrador do Escritório')->setIsSystem(true);
        $em->persist($perfil);
        $em->persist((new UserTenant($master, $conta))->setTenantRole($perfil));
        $em->flush();
        $this->logarComTenant($this->client, $master, $conta);
    }

    #[TestDox('as sub-abas do desenho, na ordem, com a primeira ativa e cada painel como filho direto')]
    public function testSubAbas(): void
    {
        $crawler = $this->client->request('GET', '/master');

        self::assertResponseIsSuccessful();
        $abas = $crawler->filter(self::FIN . ' > .fin-abas > button.fin-aba[data-fin-aba]');
        self::assertSame(['visao', 'custos', 'sd', 'camp', 'ctb', 'pag'], $abas->each(fn ($b) => $b->attr('data-fin-aba')));
        self::assertSame(['Visão e projeção', 'Custos e infraestrutura', 'Service Desk', 'Campanhas', 'Tela Contribuição', 'Pagamentos e atalhos'], $abas->each(fn ($b) => trim($b->text())));
        self::assertSame('visao', $crawler->filter(self::FIN . ' > .fin-abas > .fin-aba.on')->attr('data-fin-aba'));
        self::assertSame(1, $crawler->filter(self::FIN . ' > .fin-painel[data-fin-painel="visao"]:not([hidden])')->count());
        foreach (['custos', 'sd', 'camp', 'ctb', 'pag'] as $aba) {
            self::assertSame(1, $crawler->filter(self::FIN . ' > .fin-painel[data-fin-painel="' . $aba . '"][hidden]')->count(), $aba);
        }
    }

    #[TestDox('Visão e projeção: cartões e resultados por script, as 6 premissas, a tabela de 12 meses e a legenda')]
    public function testVisaoEProjecao(): void
    {
        $crawler = $this->client->request('GET', '/master');

        $visao = self::FIN . ' > .fin-painel[data-fin-painel="visao"]';
        self::assertSame(1, $crawler->filter($visao . ' > .fin-kpis[data-fin-kpis]')->count());
        self::assertSame(1, $crawler->filter($visao . ' > .fin-caixa > .fin-cabeca > button[data-fin-restaurar]')->count());
        self::assertSame(
            ['novas', 'conv', 'ticket', 'churn', 'fixo', 'porConta'],
            $crawler->filter($visao . ' > .fin-caixa > .fin-premissas > label.fin-premissa > input[data-fin-prem]')->each(fn ($i) => $i->attr('data-fin-prem')),
        );
        self::assertSame(1, $crawler->filter($visao . ' > .fin-caixa > .fin-resultados[data-fin-resultados]')->count());
        self::assertSame(6, $crawler->filter($visao . ' > .fin-caixa > .fin-rolar > .fin-tabela > .fin-linha-cab > span')->count());
        self::assertSame(1, $crawler->filter($visao . ' > .fin-caixa > .fin-rolar > .fin-tabela > [data-fin-meses]')->count());
        self::assertStringContainsString('Projeção de rentabilidade em 12 meses', $crawler->filter($visao . ' .fin-cabeca-texto > b')->text());
        self::assertSame('/master/dados/custos', parse_url((string) $crawler->filter(self::FIN)->attr('data-url-dados'), PHP_URL_PATH));
    }

    #[TestDox('Custos, Campanhas e Pagamentos: o parcial dos custos, o modo campanha e, abaixo dos 5 atalhos, as configurações que vieram do Contribua')]
    public function testOutrasSubAbas(): void
    {
        $crawler = $this->client->request('GET', '/master');

        self::assertSame(1, $crawler->filter(self::FIN . ' > .fin-painel[data-fin-painel="custos"] > .cst')->count());
        self::assertSame(1, $crawler->filter(self::FIN . ' > .fin-painel[data-fin-painel="camp"] > section#campanha[data-cp-painel]')->count());
        $pag = self::FIN . ' > .fin-painel[data-fin-painel="pag"]';
        self::assertSame(5, $crawler->filter($pag . ' > .fin-atalhos > .fin-atalho')->count());
        self::assertSame(['planos', 'recomp', 'ind', 'com'], $crawler->filter($pag . ' > .fin-atalhos > .fin-atalho > button[data-fin-ir]')->each(fn ($b) => $b->attr('data-fin-ir')));
        self::assertSame(1, $crawler->filter($pag . ' > .fin-atalhos > .fin-atalho > button[data-fin-rolar]')->count());
        self::assertSame(1, $crawler->filter($pag . ' > .mp-contribua[data-mp-contribua]:not([hidden]) > section.cc-integ')->count());
        self::assertSame(0, $crawler->filter('[data-sec="planos"] [data-mp-contribua], [data-sec-externa="com"] #campanha')->count(), 'saíram de Planos e do Comercial');
        self::assertSame(1, $crawler->filter('script[src*="js/master/financeiro.js"]')->count());
        self::assertSame(1, $crawler->filter('link[href*="css/master-financeiro.css"]')->count());
    }

    #[TestDox('Tela Contribuição (M1): os 9 interruptores do desenho, na ordem, com o estado de cada chave, o resumo e o link da tela')]
    public function testTelaContribuicao(): void
    {
        $estado = new RecursoEstado('ctb-faq');
        $estado->desativar('teste', null, null, new \DateTimeImmutable());
        $this->em->persist($estado);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/master');

        $caixa = self::FIN . ' > .fin-painel[data-fin-painel="ctb"] > section.fin-caixa[data-fin-ctb]';
        self::assertSame(1, $crawler->filter($caixa)->count());
        self::assertSame('/master/recursos/CHAVE', $crawler->filter($caixa)->attr('data-url'));
        self::assertNotEmpty($crawler->filter($caixa)->attr('data-token'));
        self::assertSame('Blocos da tela Contribuição', $crawler->filter($caixa . ' > .fin-cabeca > .fin-cabeca-texto > b')->text());
        self::assertSame('8 de 9 ativos', $crawler->filter($caixa . ' > .fin-cabeca > [data-fin-ctb-resumo]')->text());
        self::assertSame('/contribua', $crawler->filter($caixa . ' > .fin-cabeca > a.fin-botao')->attr('href'));
        self::assertSame(1, $crawler->filter($caixa . ' > [data-fin-ctb-aviso][hidden]')->count());

        $chaves = $crawler->filter($caixa . ' > button.fin-chave[role="switch"]');
        self::assertSame(
            ['ctb-black', 'ctb-convenio', 'ctb-faq', 'ctb-quem', 'ctb-espaco', 'indique', 'ctb-sug', 'ctb-apoie', 'ctb-suporte'],
            $chaves->each(fn ($b) => $b->attr('data-fin-ctb-chave')),
        );
        self::assertSame('false', $chaves->eq(2)->attr('aria-checked'));
        self::assertSame('Desativado', trim($chaves->eq(2)->filter('[data-fin-ctb-estado]')->text()));
        self::assertSame('true', $chaves->eq(5)->attr('aria-checked'));
        self::assertSame('Indique e ganhe', $chaves->eq(5)->filter('.fin-chave-texto > b')->text());
        self::assertSame('Ativado', trim($chaves->eq(5)->filter('[data-fin-ctb-estado]')->text()));
    }

    #[TestDox('Service Desk: cartão Serviços oferecidos, as 5 chaves do desenho e a tabela com os 5 serviços, por filho direto')]
    public function testServiceDesk(): void
    {
        $crawler = $this->client->request('GET', '/master');

        $sd = self::FIN . ' > .fin-painel[data-fin-painel="sd"]';
        self::assertSame(1, $crawler->filter($sd . '[hidden][data-fsd]')->count());
        self::assertNotEmpty($crawler->filter($sd)->attr('data-token'));
        self::assertSame('/master/service-desk/cobranca/CHAVE', $crawler->filter($sd)->attr('data-url-cobranca'));
        self::assertSame('/master/service-desk/servicos', $crawler->filter($sd)->attr('data-url-servicos'));

        // KPI: só "Serviços oferecidos" por enquanto, na grade que recebe mais cartões.
        $kpis = $sd . ' > .fin-kpis[data-fsd-kpis] > .fin-kpi';
        self::assertSame(1, $crawler->filter($kpis)->count());
        self::assertSame('SERVIÇOS OFERECIDOS', $crawler->filter($kpis . ' > .fin-kpi-rotulo')->text());
        self::assertSame('5 de 5', $crawler->filter($kpis . ' > .fin-kpi-valor')->text());
        self::assertSame('cobrança desligada', $crawler->filter($kpis . ' > .fin-kpi-detalhe')->text());

        // Cobrança: 5 chaves, na ordem e com o texto do desenho; só "cobrar" desligada.
        $cobranca = $sd . ' > section.fin-caixa[data-fsd-cobranca]';
        self::assertSame('Cobrança do Service Desk', $crawler->filter($cobranca . ' > .fin-cabeca > .fin-cabeca-texto > b')->text());
        self::assertStringContainsString('O uso do sistema continua gratuito.', $crawler->filter($cobranca . ' > .fin-cabeca')->text());
        $chaves = $crawler->filter($cobranca . ' > button.fin-chave[role="switch"]');
        self::assertSame(['cobrar', 'pedirAceite', 'cartao', 'pix', 'saldo'], $chaves->each(fn ($b) => $b->attr('data-fsd-chave')));
        self::assertSame(['false', 'true', 'true', 'true', 'true'], $chaves->each(fn ($b) => $b->attr('aria-checked')));
        self::assertSame(
            ['Cobrar o Service Desk', 'Pedir o aceite do cliente antes de cobrar', 'Cartão de crédito', 'Pix', 'Saldo pré-pago'],
            $chaves->each(fn ($b) => $b->filter('.fin-chave-texto > b')->text()),
        );
        self::assertSame('Desativado', trim($chaves->eq(0)->filter('[data-fsd-estado]')->text()));
        self::assertSame('Ativado', trim($chaves->eq(1)->filter('[data-fsd-estado]')->text()));
        self::assertStringContainsString('Desligado, a assistência volta a ser sem custo e os valores abaixo ficam guardados.', $chaves->eq(0)->text());

        // Serviços e valores.
        $servicos = $sd . ' > section.fin-caixa[data-fsd-servicos]';
        self::assertSame('Serviços e valores', $crawler->filter($servicos . ' > .fin-cabeca > .fin-cabeca-texto > b')->text());
        self::assertStringContainsString('Os valores iniciais são exemplos: ajuste antes de usar.', $crawler->filter($servicos . ' > .fin-cabeca')->text());
        self::assertSame('Novo serviço', trim($crawler->filter($servicos . ' > .fin-cabeca > button[data-fsd-novo]')->text()));
        $tabela = $servicos . ' > .fin-rolar > .fsd-tabela';
        self::assertSame(['SERVIÇO', 'VALOR (R$)', 'COBRADO POR', 'OFERTA', ''], $crawler->filter($tabela . ' > .fsd-linha-cab > span')->each(fn ($c) => $c->text()));
        $linhas = $crawler->filter($tabela . ' > [data-fsd-lista] > .fsd-linha[data-fsd-servico]');
        self::assertSame(5, $linhas->count());
        self::assertSame(
            ['Atendimento por chamado', 'Hora técnica', 'Importação de pastas e clientes', 'Treinamento da equipe', 'Configuração assistida do escritório'],
            $linhas->each(fn ($l) => $l->filter('input[data-fsd-nome]')->attr('value')),
        );
        self::assertSame(['49.90', '120.00', '290.00', '190.00', '150.00'], $linhas->each(fn ($l) => $l->filter('input[data-fsd-valor]')->attr('value')));
        $primeira = $linhas->eq(0);
        self::assertSame(['chamado', 'hora', 'servico', 'mes'], $primeira->filter('select[data-fsd-un] > option')->each(fn ($o) => $o->attr('value')));
        self::assertSame(['chamado', 'hora', 'serviço fechado', 'mês'], $primeira->filter('select[data-fsd-un] > option')->each(fn ($o) => $o->text()));
        self::assertSame('chamado', $primeira->filter('select[data-fsd-un] > option[selected]')->attr('value'));
        self::assertSame('true', $primeira->filter('button[data-fsd-oferta]')->attr('aria-checked'));
        self::assertSame('Oferecido', $primeira->filter('button[data-fsd-oferta] > .fsd-oferta-txt')->text());
        self::assertSame(1, $primeira->filter('button[data-fsd-excluir]')->count());

        self::assertSame(1, $crawler->filter('script[src*="js/master/financeiro-service-desk.js"]')->count());
    }
}
