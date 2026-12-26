<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Http\RedeDoCliente;
use App\Tests\Auth\Doubles\RateLimiterFactoryEspiao;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\AcessoAoWhatsappNaTela;
use App\Tests\Whatsapp\Apoio\CenarioDaExportacao;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Controller\PacotePublicoDoWhatsappController;
use App\Whatsapp\Controller\ValidacaoPublicaDoWhatsappController;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\LinkDeDownloadDoWhatsapp;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\EventListener\PublicoDoWhatsappListener;
use App\Whatsapp\UseCase\CriarPacoteDoWhatsappUseCase;
use App\Whatsapp\UseCase\ExportarConversaDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * Rotas públicas do PR 2.6 (sem login): validação do registro exportado (página, consulta JSON e o endereço do QR) e o
 * download do pacote. Mostram só o necessário, nunca redirecionam ao login, têm limite por IP e não fecham com a chave
 * do Master desligada (documento emitido continua verificável).
 */
#[CoversClass(ValidacaoPublicaDoWhatsappController::class)]
#[CoversClass(PacotePublicoDoWhatsappController::class)]
#[CoversClass(PublicoDoWhatsappListener::class)]
final class RotasPublicasDoWhatsappTest extends JusPrimeWebTestCase
{
    use AcessoAoWhatsappNaTela;
    use CenarioDaExportacao;
    use CenarioDoWhatsapp;
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private ConversaDoWhatsapp $conversa;
    private User $primario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->tenant] = $this->escritorioConectado('PN-PUB', 'WABA-PUB');
        $this->ligarAChave();
        $this->liberarOEscritorio();
        $this->conversa = $this->conversaComOCliente('-1 hour', '5561912345678', 'Joana Sigilosa');
        $this->recebida($this->conversa, 'Texto que ninguém de fora pode ver');
        $this->primario = $this->usuario(primario: true, nome: 'Dr. Emissor');
    }

    #[TestDox('Validar por código e pelo endereço do QR: só código, data, escritório, os dois SHA-256 e as notas')]
    public function testValidacaoMostraSoONecessario(): void
    {
        $this->limites(aceita: true);
        $registro = $this->exportar();

        foreach (['/validar/whatsapp?codigo=' . strtolower($registro->getCodigo()), '/validar/whatsapp/' . $registro->getTokenValidacao()] as $endereco) {
            $crawler = $this->client->request('GET', $endereco);
            self::assertResponseIsSuccessful();
            self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
            $quadro = $crawler->filter('.pv-ok');
            self::assertCount(1, $quadro);
            $texto = $quadro->text();
            foreach ([$registro->getCodigo(), $registro->getSha256(), $registro->getSha256Conteudo(), (string) $this->tenant->getName()] as $esperado) {
                self::assertStringContainsString($esperado, $texto);
            }
            $pagina = (string) $this->client->getResponse()->getContent();
            foreach (['Joana Sigilosa', '5561912345678', '91234-5678', 'ninguém de fora', 'Dr. Emissor', (string) $this->conversa->getAtendimentoAtual()?->getProtocolo()] as $proibido) {
                self::assertStringNotContainsString($proibido, $pagina);
            }
        }
    }

    #[TestDox('Código inexistente: página diz que não encontrou; página vazia não consulta nem gasta cota')]
    public function testCodigoInexistenteEPaginaVazia(): void
    {
        $espiao = new RateLimiterFactoryEspiao(aceita: true);
        static::getContainer()->set('limiter.whatsapp_validacao', $espiao);

        $this->client->request('GET', '/validar/whatsapp');
        self::assertResponseIsSuccessful();
        self::assertSame([], $espiao->chavesConsumidas);

        $crawler = $this->client->request('GET', '/validar/whatsapp?codigo=WA-2026-AAAAAAAA');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.pv-ok'));
        self::assertCount(1, $crawler->filter('.pv-erro'));
        self::assertCount(1, $espiao->chavesConsumidas);
    }

    #[TestDox('Consulta JSON: {encontrado, registro} só com os campos públicos; desconhecido {encontrado: false}')]
    public function testConsultaJson(): void
    {
        $this->limites(aceita: true);
        $registro = $this->exportar();

        $this->client->request('GET', '/validar/whatsapp/consulta?codigo=' . $registro->getCodigo());
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($json['encontrado']);
        self::assertSame(['codigo', 'emitidoEm', 'escritorio', 'sha256', 'sha256Conteudo', 'comNotasInternas'], array_keys($json['registro']));
        self::assertSame($registro->getSha256(), $json['registro']['sha256']);

        $this->client->request('GET', '/validar/whatsapp/consulta?codigo=nada');
        self::assertSame(['encontrado' => false], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    #[TestDox('Limite por IP estourado: 429 na página, na consulta e no pacote')]
    public function testLimite(): void
    {
        $this->limites(aceita: false);

        $this->client->request('GET', '/validar/whatsapp?codigo=WA-2026-AAAAAAAA');
        self::assertResponseStatusCodeSame(429);
        $this->client->request('GET', '/validar/whatsapp/consulta?codigo=WA-2026-AAAAAAAA');
        self::assertResponseStatusCodeSame(429);
        self::assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['encontrado']);
        $this->client->request('GET', '/pacote/whatsapp/' . str_repeat('a', 64));
        self::assertResponseStatusCodeSame(429);
    }

    #[TestDox('Limite por IP: a chave consumida é a RedeDoCliente::chaveDoPedido do pedido (IPv6 vira a rede), na validação e no pacote')]
    public function testChaveDoLimiteEhARedeDoCliente(): void
    {
        [$validacao, $pacote] = $this->limites(aceita: true);
        $ip = '2001:db8:abcd:12:1:2:3:4';
        $esperada = RedeDoCliente::chave($ip);
        self::assertNotSame($ip, $esperada, 'o IPv6 inteiro não é a chave');
        $registro = $this->exportar();

        $this->client->request('GET', '/validar/whatsapp?codigo=' . $registro->getCodigo(), server: ['REMOTE_ADDR' => $ip]);
        $this->client->request('GET', '/validar/whatsapp/consulta?codigo=' . $registro->getCodigo(), server: ['REMOTE_ADDR' => $ip]);
        $this->client->request('GET', '/validar/whatsapp/' . $registro->getTokenValidacao(), server: ['REMOTE_ADDR' => $ip]);
        $this->client->request('GET', '/pacote/whatsapp/' . str_repeat('d', 64), server: ['REMOTE_ADDR' => $ip]);

        self::assertSame([$esperada, $esperada, $esperada], $validacao->chavesConsumidas);
        self::assertSame([$esperada], $pacote->chavesConsumidas);
    }

    #[TestDox('Logado no escritório A, a pessoa valida (código e token) e baixa o pacote de um registro e de um link do escritório B')]
    public function testLogadoEmOutroEscritorioUsaAsRotasPublicas(): void
    {
        $this->limites(aceita: true);
        $registro = $this->exportar();
        $token = $this->tokenDoPacote();
        [$escritorioA] = $this->escritorioConectado('PN-PUB-A', 'WABA-PUB-A');
        $this->logarComTenant($this->client, $this->usuario(primario: true, tenant: $escritorioA, nome: 'Pessoa do A'), $escritorioA);

        foreach (['/validar/whatsapp?codigo=' . $registro->getCodigo(), '/validar/whatsapp/' . $registro->getTokenValidacao()] as $endereco) {
            $crawler = $this->client->request('GET', $endereco);
            self::assertResponseIsSuccessful($endereco);
            self::assertCount(1, $crawler->filter('.pv-ok'), $endereco);
            self::assertStringContainsString($registro->getSha256(), $crawler->filter('.pv-ok')->text());
        }
        $this->client->request('GET', '/validar/whatsapp/consulta?codigo=' . $registro->getCodigo());
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['encontrado']);
        $this->client->request('GET', '/pacote/whatsapp/' . $token);
        self::assertResponseIsSuccessful();
        self::assertSame('application/zip', $this->client->getInternalResponse()->getHeader('Content-Type'));
    }

    #[TestDox('Pacote: dois downloads dão o ZIP, downloads=2 e dois eventos pacote_baixado')]
    public function testPacoteDoisDownloads(): void
    {
        $this->limites(aceita: true);
        $anexo = $this->anexoGuardado($this->conversa, 'rg.pdf', 'conteudo-rg');
        $url = static::getContainer()->get(CriarPacoteDoWhatsappUseCase::class)->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), [(int) $anexo->getId()])->url;
        $token = substr($url, -64);
        $caminho = '/pacote/whatsapp/' . $token;

        foreach ([1, 2] as $vez) {
            $this->client->request('GET', $caminho);
            self::assertResponseIsSuccessful('download ' . $vez);
            $resposta = $this->client->getInternalResponse();
            self::assertSame('application/zip', $resposta->getHeader('Content-Type'));
            self::assertStringContainsString('pacote-' . $this->conversa->getAtendimentoAtual()?->getProtocolo() . '.zip', (string) $resposta->getHeader('Content-Disposition'));
        }

        $this->em->clear();
        $link = $this->em->getRepository(LinkDeDownloadDoWhatsapp::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        self::assertSame(2, $link?->getDownloads());
        self::assertCount(2, $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['tenant' => $this->tenant->getId(), 'acao' => 'pacote_baixado']));
    }

    #[TestDox('Pacote vencido: 410 com o texto literal; token desconhecido: 404; nenhum redireciona ao login')]
    public function testPacoteExpiradoENaoEncontrado(): void
    {
        $this->limites(aceita: true);
        $anexo = $this->anexoGuardado($this->conversa, 'rg.pdf', 'conteudo-rg');
        $url = static::getContainer()->get(CriarPacoteDoWhatsappUseCase::class)->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), [(int) $anexo->getId()])->url;
        $token = substr($url, -64);
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_link_de_download SET expira_em = ? WHERE token_hash = ?', [(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), hash('sha256', $token)]);
        $this->em->clear();

        $crawler = $this->client->request('GET', '/pacote/whatsapp/' . $token);
        self::assertResponseStatusCodeSame(410);
        self::assertSame('Este link expirou. Peça ao escritório um novo envio.', trim($crawler->filter('.pv-aviso')->text()));

        $this->client->request('GET', '/pacote/whatsapp/' . str_repeat('b', 64));
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('Sem login e com a chave do Master desligada: as rotas públicas abrem e nunca vão ao login')]
    public function testPublicasSemLoginEComChaveDesligada(): void
    {
        $this->limites(aceita: true);
        $registro = $this->exportar();
        $this->desligarAChave();

        $enderecos = [
            '/validar/whatsapp' => 200,
            '/validar/whatsapp?codigo=' . $registro->getCodigo() => 200,
            '/validar/whatsapp/consulta?codigo=' . $registro->getCodigo() => 200,
            '/validar/whatsapp/' . $registro->getTokenValidacao() => 200,
            '/pacote/whatsapp/' . str_repeat('c', 64) => 404,
        ];
        foreach ($enderecos as $endereco => $status) {
            $this->client->request('GET', $endereco);
            self::assertResponseStatusCodeSame($status, $endereco);
            self::assertFalse($this->client->getResponse()->isRedirection(), $endereco);
        }
    }

    /** Os dois limitadores por IP trocados por dublês antes da primeira requisição (a cota real é de todos os testes). */
    /** @return array{RateLimiterFactoryEspiao, RateLimiterFactoryEspiao} o da validação e o do pacote */
    private function limites(bool $aceita): array
    {
        $validacao = new RateLimiterFactoryEspiao($aceita);
        $pacote = new RateLimiterFactoryEspiao($aceita);
        static::getContainer()->set('limiter.whatsapp_validacao', $validacao);
        static::getContainer()->set('limiter.whatsapp_pacote', $pacote);

        return [$validacao, $pacote];
    }

    private function tokenDoPacote(): string
    {
        $anexo = $this->anexoGuardado($this->conversa, 'rg.pdf', 'conteudo-rg');

        return substr(static::getContainer()->get(CriarPacoteDoWhatsappUseCase::class)->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), [(int) $anexo->getId()])->url, -64);
    }

    private function exportar(): RegistroExportadoDoWhatsapp
    {
        return static::getContainer()->get(ExportarConversaDoWhatsappUseCase::class)->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), false);
    }
}
