<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Master\Service\RegraDosMasters;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\AcessoAoWhatsappNaTela;
use App\Tests\Whatsapp\Apoio\CenarioDaExportacao;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Controller\ExportacaoDoWhatsappController;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\LinkDeDownloadDoWhatsapp;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\Service\ApresentacaoDaAuditoria;
use App\Whatsapp\UseCase\ObterAuditoriaDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * Rotas autenticadas do PR 2.6 (exportar, PDF, pacote e auditoria): travas, B4, B5, CSRF no cabeçalho e o JSON de
 * cada resposta. A tela da central entra depois (com o 2.2); aqui só o servidor.
 */
#[CoversClass(ExportacaoDoWhatsappController::class)]
#[CoversClass(ObterAuditoriaDoWhatsappUseCase::class)]
#[CoversClass(ApresentacaoDaAuditoria::class)]
final class ExportacaoDoWhatsappTest extends JusPrimeWebTestCase
{
    use AcessoAoWhatsappNaTela;
    use CenarioDaExportacao;
    use CenarioDoWhatsapp;
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private ConversaDoWhatsapp $conversa;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->tenant] = $this->escritorioConectado('PN-EXPF', 'WABA-EXPF');
        $this->ligarAChave();
        $this->liberarOEscritorio();
        $this->instalarTokensFalsos();
        $this->conversa = $this->conversaComOCliente();
        $this->recebida($this->conversa, 'Preciso da segunda via');
    }

    #[TestDox('Exportar: 201 com código, URL do PDF e link de validação; o PDF abre inline e começa com %PDF')]
    public function testExportarEBaixarOPdf(): void
    {
        $this->entrar($this->usuario(primario: true));

        $json = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/exportar', ['notas' => true]);

        self::assertResponseStatusCodeSame(201);
        self::assertTrue($json['ok']);
        self::assertMatchesRegularExpression('/^WA-\d{4}-[A-HJ-NP-Z2-9]{8}$/', $json['codigo']);
        self::assertMatchesRegularExpression('#^/whatsapp/exportacoes/\d+/pdf$#', $json['url']);
        self::assertMatchesRegularExpression('#^https?://[^/]+/validar/whatsapp/[a-f0-9]{64}$#', $json['validacao']);

        $this->client->request('GET', $json['url']);
        self::assertResponseIsSuccessful();
        $resposta = $this->client->getInternalResponse();
        self::assertSame('application/pdf', strtok((string) $resposta->getHeader('Content-Type'), ';'));
        self::assertStringContainsString('inline', (string) $resposta->getHeader('Content-Disposition'));
        self::assertStringContainsString('registro-atendimento-' . $json['codigo'] . '.pdf', (string) $resposta->getHeader('Content-Disposition'));
        self::assertStringStartsWith('%PDF', $this->conteudoDaResposta());
    }

    #[TestDox('Exportar: sem CSRF 403; "notas" ausente 422; nada gravado')]
    public function testExportarPedidoRuim(): void
    {
        $this->entrar($this->usuario(primario: true));
        $rota = '/whatsapp/conversas/' . $this->conversa->getId() . '/exportar';

        $this->postar($rota, ['notas' => true], token: 'errado');
        self::assertResponseStatusCodeSame(403);
        $json = $this->postar($rota, ['notas' => 'sim']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ok' => false, 'erro' => 'Escolha se o documento leva as notas internas.'], $json);
        self::assertSame([], $this->em->getRepository(RegistroExportadoDoWhatsapp::class)->findBy(['conversa' => $this->conversa]));
    }

    #[TestDox('B4: colaborador que não vê a conversa recebe 404, no exportar, no PDF e no pacote')]
    public function testColaboradorQueNaoVe(): void
    {
        $primario = $this->usuario(primario: true);
        $this->entrar($primario);
        $url = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/exportar', ['notas' => false])['url'];
        $this->conversa->assumirSeLivre($primario, new \DateTimeImmutable());
        $this->em->flush();
        $anexo = $this->anexoGuardado($this->conversa, 'rg.pdf', 'rg');

        $this->entrar($this->usuario(primario: false));
        $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/exportar', ['notas' => false]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
        $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/pacote', ['anexos' => [(int) $anexo->getId()]]);
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('B5: o Master sem vínculo com o escritório (a seleção não o deixa entrar) recebe 403, sem consulta')]
    public function testMasterSemVinculo(): void
    {
        $master = UserFactory::createOne(['roles' => [RegraDosMasters::PAPEL_MASTER]])->_real();
        $this->client->loginUser($master);
        $this->marcarTermosAceitos($this->client);

        $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/exportar', ['notas' => false]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/whatsapp/auditoria?escopo=equipe');
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->em->getRepository(RegistroExportadoDoWhatsapp::class)->findBy(['conversa' => $this->conversa]));
    }

    #[TestDox('Pacote: 201 com a URL pública; 422 com o texto do erro; fora da janela 409 e nenhum link')]
    public function testPacote(): void
    {
        $this->entrar($this->usuario(primario: true));
        $anexo = $this->anexoGuardado($this->conversa, 'rg.pdf', 'rg');

        $json = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/pacote', ['anexos' => [(int) $anexo->getId()]]);
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($json['ok']);
        self::assertMatchesRegularExpression('#/pacote/whatsapp/[a-f0-9]{64}$#', $json['url']);
        self::assertIsInt($json['mensagemId']);

        $erro = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/pacote', ['anexos' => []]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Escolha pelo menos um arquivo da conversa.', $erro['erro']);

        $antiga = $this->conversaComOCliente('-25 hours', '5561988887777');
        $deLa = $this->anexoGuardado($antiga, 'cpf.pdf', 'cpf');
        $this->postar('/whatsapp/conversas/' . $antiga->getId() . '/pacote', ['anexos' => [(int) $deLa->getId()]]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->em->getRepository(LinkDeDownloadDoWhatsapp::class)->findBy(['conversa' => $antiga]));
    }

    #[TestDox('Auditoria: primário vê "meu" e "equipe" com 8 KPIs e o texto traduzido; colaborador só "meu" (equipe 403)')]
    public function testAuditoria(): void
    {
        $primario = $this->usuario(primario: true, nome: 'Dra. Primária');
        $this->entrar($primario);
        $codigo = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/exportar', ['notas' => false])['codigo'];

        $equipe = $this->auditoria('equipe');
        self::assertResponseIsSuccessful();
        self::assertSame('primario', $equipe['papel']);
        self::assertSame('Equipe inteira', $equipe['quem']);
        self::assertSame(ApresentacaoDaAuditoria::KPIS, array_column($equipe['kpis'], 'categoria'));
        self::assertSame(1, $equipe['kpis'][2]['valor']);
        self::assertSame('Registro exportado · ' . $codigo, $equipe['linhas'][0]['texto']);
        self::assertSame('Dra. Primária', $equipe['linhas'][0]['quem']);
        self::assertMatchesRegularExpression('#^\d{2}/\d{2} \d{2}:\d{2}$#', $equipe['linhas'][0]['quando']);
        self::assertSame('Dra. Primária', $this->auditoria('meu')['quem']);

        $this->entrar($this->usuario(primario: false, nome: 'Colaborador'));
        $meu = $this->auditoria('meu');
        self::assertResponseIsSuccessful();
        self::assertSame('colaborador', $meu['papel']);
        self::assertSame(0, $meu['total']);
        self::assertSame([], $meu['linhas']);
        $this->auditoria('equipe');
        self::assertResponseStatusCodeSame(403);
        $this->auditoria('todos');
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('Chave do Master desligada: as rotas whatsapp_* fecham')]
    public function testChaveDesligada(): void
    {
        $this->entrar($this->usuario(primario: true));
        $this->desligarAChave();

        $this->client->request('GET', '/whatsapp/auditoria');

        self::assertResponseStatusCodeSame(503);
    }

    #[TestDox('Sem login: as rotas whatsapp_* mandam para o login')]
    public function testSemLogin(): void
    {
        $this->client->request('GET', '/whatsapp/auditoria');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        $this->client->request('GET', '/whatsapp/exportacoes/1/pdf');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function postar(string $rota, array $corpo, string $token = 'TOKEN_' . ExportacaoDoWhatsappController::CSRF): array
    {
        $this->client->request('POST', $rota, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: (string) json_encode($corpo));
        $this->reancorar();

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @return array<string, mixed> */
    private function auditoria(string $escopo): array
    {
        $this->client->request('GET', '/whatsapp/auditoria?escopo=' . $escopo);
        $this->reancorar();

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** Cada requisição limpa o EntityManager: o escritório e a conversa do teste voltam a ser gerenciados. */
    private function reancorar(): void
    {
        $this->tenant = $this->em->find(Tenant::class, $this->tenant->getId()) ?? $this->tenant;
        $this->conversa = $this->em->find(ConversaDoWhatsapp::class, $this->conversa->getId()) ?? $this->conversa;
    }

    private function conteudoDaResposta(): string
    {
        ob_start();
        $this->client->getResponse()->sendContent();

        return (string) ob_get_clean();
    }

    private function entrar(User $usuario): void
    {
        $this->logarComTenant($this->client, $usuario, $this->tenant);
    }
}
