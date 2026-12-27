<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Entity\RecursoEstado;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Auth\Doubles\RateLimiterFactoryEspiao;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Controller\CentralDoWhatsappController;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\CodigoDoDia;
use App\Whatsapp\UseCase\EnviarMensagemDeSegurancaUseCase;
use App\Whatsapp\UseCase\ResponderConversaUseCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * O código do dia ligado à central (desenho 22: F09 no topo, F54 no cabeçalho da conversa, F64 no balão do cliente e
 * os dois envios do modal F120): o botão e o escudo abrem o modal, o balão traz o resultado do código que o cliente
 * escreveu, e "Enviar nesta conversa" e "Enviar aviso ao cliente" mandam o texto montado no servidor, marcado como de
 * segurança.
 */
#[CoversClass(CentralDoWhatsappController::class)]
#[CoversClass(EnviarMensagemDeSegurancaUseCase::class)]
#[CoversClass(ResponderConversaUseCase::class)]
#[CoversClass(ApresentacaoDaCentral::class)]
final class CodigoDoDiaNaCentralTest extends JusPrimeWebTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->escritorio] = $this->escritorioConectado('PN-COD-' . uniqid(), 'WABA-COD-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('Arranjo: botão "Código do dia" no topo, escudo no cabeçalho da conversa, o modal com os dois envios; o código não vem no HTML')]
    public function testArranjo(): void
    {
        $this->entrar($this->usuario());

        $tela = $this->client->request('GET', '/whatsapp');

        self::assertResponseIsSuccessful();
        $botao = $tela->filter('.wa-tela > .waTopo > button.waAud.waCod[data-wa-seg-abrir]');
        self::assertCount(1, $botao);
        self::assertStringContainsString('Código do dia', $botao->text());
        self::assertSame('', $botao->filter('b[data-wa-cod-dia]')->text(), 'o código vem pelo JS, nunca no HTML');
        self::assertStringContainsString('Muda às 00:00', (string) $botao->attr('data-tip'));
        self::assertCount(1, $tela->filter('.waChat > .waChatH > .waChatBtn + button.waB2[data-painel-nomear] + button.waIc[data-wa-seg-abrir] > i.bi-shield-check'));
        self::assertCount(1, $tela->filter('.wa-tela > [data-wa-seg][hidden]'), 'o modal começa fechado');
        self::assertCount(1, $tela->filter('[data-wa-seg-resultado] .wa-seg-acoes-res > button.waB1[data-wa-seg-enviar][disabled] + button.waB2[data-wa-seg-copiar]'));
        self::assertCount(1, $tela->filter('.wa-seg-rodape > button.waB2[data-wa-seg-aviso][disabled] + .wa-seg-espaco'));
        self::assertSame('/whatsapp/central/conversas/__ID__/seguranca', $tela->filter('[data-whatsapp-central]')->attr('data-url-seguranca'));
        $hoje = static::getContainer()->get(CodigoDoDia::class)->deHoje($this->escritorio);
        self::assertStringNotContainsString($hoje, (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('F64: o balão do cliente traz o resultado do código que ele escreveu; sem código, nada')]
    public function testSeloNoBalao(): void
    {
        $this->entrar($this->usuario());
        $hoje = static::getContainer()->get(CodigoDoDia::class)->deHoje($this->escritorio);
        $comCodigo = $this->conversa('5561955551111', 'Maria Souza', 'Me passaram o código ' . $hoje);
        $semCodigo = $this->conversa('5561955552222', 'José Lima', 'O valor de 500 reais está certo?');

        $com = $this->json('GET', '/whatsapp/central/conversas/' . $comCodigo->getId());
        $sem = $this->json('GET', '/whatsapp/central/conversas/' . $semCodigo->getId());

        self::assertSame('confere', $com['mensagens'][0]['codigo']);
        self::assertNull($sem['mensagens'][0]['codigo']);
    }

    #[TestDox('"Enviar aviso ao cliente": o aviso com o escritório e o número conectado, marcado como de segurança e na trilha')]
    public function testEnviarAviso(): void
    {
        $this->entrar($this->usuario());
        $conversa = $this->conversa('5561955553333', 'Ana Prado');

        $resposta = $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/seguranca', ['_token' => $this->token(), 'tipo' => 'aviso']);

        self::assertResponseIsSuccessful();
        self::assertSame('saida', $resposta['mensagem']['direcao']);
        $nome = (string) $this->em->find(Tenant::class, $this->escritorio->getId())?->getName();
        self::assertStringStartsWith('Aviso de segurança do escritório ' . $nome . '. Este é o nosso único canal de WhatsApp: +55 61 3000-0000.', $resposta['mensagem']['texto']);
        self::assertSame(['de_seguranca' => true, 'dados' => ['mensagem_id' => $resposta['mensagem']['id'], 'seguranca' => 'aviso']], $this->gravado($resposta['mensagem']['id'], $conversa));
    }

    #[TestDox('"Enviar nesta conversa": o texto pronto do resultado da conferência, o mesmo que o modal mostra')]
    public function testEnviarOrientacao(): void
    {
        $this->entrar($this->usuario());
        $conversa = $this->conversa('5561955554444', 'Rita Alves');

        $resposta = $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/seguranca', ['_token' => $this->token(), 'tipo' => 'orientacao', 'resultado' => 'nao_confere']);

        self::assertResponseIsSuccessful();
        $esperado = static::getContainer()->get(TranslatorInterface::class)->trans('whatsapp.codigo_do_dia.resultado.nao_confere.texto_pronto');
        self::assertSame($esperado, $resposta['mensagem']['texto']);
        self::assertSame(['de_seguranca' => true, 'dados' => ['mensagem_id' => $resposta['mensagem']['id'], 'seguranca' => 'orientacao']], $this->gravado($resposta['mensagem']['id'], $conversa));
    }

    #[TestDox('Entradas ruins: tipo ou resultado desconhecido e fora da janela dão 422; token errado, 403; nada é gravado')]
    public function testEntradasRuins(): void
    {
        $this->entrar($this->usuario());
        $conversa = $this->conversa('5561955555555', 'Paulo Reis');
        $antiga = $this->conversa('5561955556666', 'Lúcia Antiga', 'Oi', '-2 days');
        $url = '/whatsapp/central/conversas/' . $conversa->getId() . '/seguranca';
        $token = $this->token();

        foreach ([['tipo' => 'outro'], ['tipo' => 'orientacao', 'resultado' => 'qualquer'], ['tipo' => 'orientacao'], ['tipo' => ['aviso']]] as $corpo) {
            $recusa = $this->json('POST', $url, ['_token' => $token] + $corpo);
            self::assertResponseStatusCodeSame(422);
            self::assertFalse($recusa['ok']);
        }
        $this->json('POST', '/whatsapp/central/conversas/' . $antiga->getId() . '/seguranca', ['_token' => $token, 'tipo' => 'aviso']);
        self::assertResponseStatusCodeSame(422);
        $this->json('POST', $url, ['_token' => 'errado', 'tipo' => 'aviso']);
        self::assertResponseStatusCodeSame(403);

        $saidas = static::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM whatsapp_mensagem WHERE tenant_id = ? AND direcao = 'saida'", [$this->escritorio->getId()]);
        self::assertSame(0, (int) $saidas);
    }

    #[TestDox('Travas herdadas da resposta: conversa de outro escritório ou de outro responsável dá 404 ao colaborador, e nada sai')]
    public function testTravasDaResposta(): void
    {
        $dono = $this->usuario();
        $colaborador = $this->usuario(primario: false);
        $deOutro = $this->conversa('5561955557777', 'Clara Dias');
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_conversa SET responsavel_id = ? WHERE id = ?', [$dono->getId(), $deOutro->getId()]);
        $meu = $this->escritorio;
        [$this->escritorio] = $this->escritorioConectado('PN-COD-OUTRO-' . uniqid(), 'WABA-COD-OUTRO-' . uniqid());
        $deOutroEscritorio = $this->conversa('5561955558888', 'Bruno Costa');
        $this->escritorio = $this->em->getReference(Tenant::class, $meu->getId());
        $this->entrar($colaborador);
        $token = $this->token();

        foreach ([$deOutro, $deOutroEscritorio] as $conversa) {
            $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/seguranca', ['_token' => $token, 'tipo' => 'aviso']);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM whatsapp_mensagem WHERE direcao = 'saida' AND conversa_id IN (?, ?)", [$deOutro->getId(), $deOutroEscritorio->getId()]));
    }

    #[TestDox('Limite de respostas: acima dele, 429 também nos envios de segurança')]
    public function testLimite(): void
    {
        static::getContainer()->set('limiter.whatsapp_responder', new RateLimiterFactoryEspiao(aceita: false));
        $this->entrar($this->usuario());
        $conversa = $this->conversa('5561955559999', 'Telma Rios');

        $recusa = $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/seguranca', ['_token' => $this->token(), 'tipo' => 'aviso']);

        self::assertResponseStatusCodeSame(429);
        self::assertFalse($recusa['ok']);
    }

    /** @return array{de_seguranca: bool, dados: mixed} */
    private function gravado(int $mensagemId, ConversaDoWhatsapp $conversa): array
    {
        $conexao = static::getContainer()->get(Connection::class);
        $dados = $conexao->fetchOne("SELECT dados FROM whatsapp_trilha WHERE conversa_ref = ? AND acao = 'mensagem_respondida'", [$conversa->getId()]);

        return [
            'de_seguranca' => (bool) $conexao->fetchOne('SELECT de_seguranca FROM whatsapp_mensagem WHERE id = ?', [$mensagemId]),
            'dados' => json_decode((string) $dados, true),
        ];
    }

    private function conversa(string $telefone, string $nome, string $texto = 'Bom dia', string $quando = '-1 minute'): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable($quando);
        $contato = new ContatoDoWhatsapp($this->escritorio, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp($nome, null, null);
        $conversa = new ConversaDoWhatsapp($this->escritorio, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->escritorio, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, $texto);
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, $texto, $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        $this->em->flush();

        return $conversa;
    }

    /** Uma pessoa do escritório com o módulo do WhatsApp: o primário (perfil do sistema) ou um colaborador. */
    private function usuario(bool $primario = true): User
    {
        $this->escritorio = $this->em->getReference(Tenant::class, $this->escritorio->getId());
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }

    private function token(): string
    {
        $tela = $this->client->request('GET', '/whatsapp');

        return (string) $tela->filter('[data-whatsapp-central]')->attr('data-csrf');
    }

    /**
     * @param array<string, mixed>|null $corpo
     *
     * @return array<string, mixed>
     */
    private function json(string $metodo, string $url, ?array $corpo = null): array
    {
        $this->client->request($metodo, $url, [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], null === $corpo ? null : json_encode($corpo, \JSON_THROW_ON_ERROR));
        $resposta = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($resposta) ? $resposta : [];
    }
}
