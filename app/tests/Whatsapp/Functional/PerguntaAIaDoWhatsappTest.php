<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Inteligencia\Entity\ConfiguracaoDeInteligencia;
use App\Inteligencia\Enum\VersaoDoAceiteDaIa;
use App\Master\Entity\RecursoEstado;
use App\Master\Service\RegraDosMasters;
use App\Shared\Telefone\TelefoneE164;
use App\Tenant\Enum\SituacaoNaEquipe;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Inteligencia\Support\CriaFixturesInteligenciaTrait;
use App\Tests\Inteligencia\Support\ProvedorFalso;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Controller\PerguntaAIaDoWhatsappController;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * A rota do "Perguntar ao Claude" (PR 2.7, spec whatsapp-api-oficial-1812, B12): CSRF da central, resposta em JSON e as
 * recusas traduzidas em status (403 sem o token ou para o Master de fora, 409 com o aceite antigo).
 */
#[CoversClass(PerguntaAIaDoWhatsappController::class)]
final class PerguntaAIaDoWhatsappTest extends JusPrimeWebTestCase
{
    use CenarioDoWhatsapp;
    use CriaFixturesInteligenciaTrait;
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private User $primario;
    private ConfiguracaoDeInteligencia $ia;
    private ConversaDoWhatsapp $conversa;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->escritorio] = $this->escritorioConectado('PN-IA-' . uniqid(), 'WABA-IA-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp'])?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
        $this->primario = $this->usuario(primario: true);
        $this->ia = $this->ligarIaNoTenant($this->escritorio, $this->primario);
        $this->conversa = $this->conversa();
        static::getContainer()->get(ProvedorFalso::class)->limpar();
    }

    #[TestDox('O primário pergunta e recebe a resposta e os pontos em JSON')]
    public function testPerguntaRespondida(): void
    {
        static::getContainer()->get(ProvedorFalso::class)->responderCom('{"resposta":"Ela pediu o boleto.","pontos":[]}');
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $resposta = $this->perguntar(['_token' => $this->token(), 'pergunta' => 'O que ela pediu?']);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['ok']);
        self::assertSame('Ela pediu o boleto.', $resposta['resposta']);
        self::assertSame(1, $resposta['mensagensLidas']);
    }

    #[TestDox('Sem o token da central: 403 e o provedor não é chamado')]
    public function testSemToken(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $resposta = $this->perguntar(['_token' => 'errado', 'pergunta' => 'Oi']);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($resposta['ok']);
        self::assertFalse(static::getContainer()->get(ProvedorFalso::class)->foiChamado());
    }

    #[TestDox('B13: pergunta ou token que não são texto (lista no JSON) respondem 422, nunca 500, e o provedor não é chamado')]
    public function testCorpoQueNaoETexto(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);
        $token = $this->token();

        foreach ([['_token' => $token, 'pergunta' => ['O que ela pediu?']], ['_token' => [$token], 'pergunta' => 'Oi'], ['_token' => $token, 'pergunta' => ['a' => 'b']]] as $corpo) {
            $resposta = $this->perguntar($corpo);

            self::assertResponseStatusCodeSame(422);
            self::assertFalse($resposta['ok']);
            self::assertSame(PerguntaAIaDoWhatsappController::ENTRADA_INVALIDA, $resposta['motivo']);
        }
        self::assertFalse(static::getContainer()->get(ProvedorFalso::class)->foiChamado());
    }

    #[TestDox('Aceite antigo do escritório: 409 com o motivo')]
    public function testAceiteAntigo(): void
    {
        (new \ReflectionProperty(ConfiguracaoDeInteligencia::class, 'consentimentoVersao'))->setValue($this->ia, VersaoDoAceiteDaIa::ComDocumentos->value);
        $this->em->flush();
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $resposta = $this->perguntar(['_token' => $this->token(), 'pergunta' => 'Oi']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('aceite_desatualizado', $resposta['motivo']);
    }

    #[TestDox('B5: o Master que não é membro do escritório recebe 403')]
    public function testMasterDeFora(): void
    {
        $master = $this->usuario(primario: false, papeis: [RegraDosMasters::PAPEL_MASTER]);
        $vinculo = $this->em->getRepository(UserTenant::class)->findOneBy(['user' => $master, 'tenant' => $this->escritorio]);
        self::assertNotNull($vinculo);
        $vinculo->alterarSituacao(SituacaoNaEquipe::Suspenso);
        $this->em->flush();
        $this->logarComTenant($this->client, $master, $this->escritorio);

        $this->client->request('POST', '/whatsapp/central/conversas/' . $this->conversa->getId() . '/ia', [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{"pergunta":"Oi"}');

        self::assertResponseStatusCodeSame(403);
        self::assertFalse(static::getContainer()->get(ProvedorFalso::class)->foiChamado());
    }

    private function conversa(): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-1 minute');
        $contato = new ContatoDoWhatsapp($this->escritorio, TelefoneE164::deDigitos('5561955554444'), null, $momento);
        $contato->atualizarDoWhatsapp('Maria Souza', null, null);
        $conversa = new ConversaDoWhatsapp($this->escritorio, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->escritorio, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Preciso do boleto');
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, 'Preciso do boleto', $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        $this->em->flush();

        return $conversa;
    }

    /** @param list<string> $papeis */
    private function usuario(bool $primario, array $papeis = ['ROLE_USER']): User
    {
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => $papeis])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function token(): string
    {
        $tela = $this->client->request('GET', '/whatsapp');

        return (string) $tela->filter('[data-whatsapp-central]')->attr('data-csrf');
    }

    /**
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function perguntar(array $corpo): array
    {
        $this->client->request('POST', '/whatsapp/central/conversas/' . $this->conversa->getId() . '/ia', [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($corpo, \JSON_THROW_ON_ERROR));
        $resposta = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($resposta) ? $resposta : [];
    }
}
