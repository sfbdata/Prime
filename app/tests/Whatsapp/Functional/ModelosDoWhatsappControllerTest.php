<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Service\RegraDosMasters;
use App\Shared\Telefone\TelefoneE164;
use App\Tenant\Enum\SituacaoNaEquipe;
use App\Tests\Auth\Doubles\RateLimiterFactoryEspiao;
use App\Tests\Factory\Pasta\PastaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\ModelosDoWhatsappController;
use App\Whatsapp\DTO\ModeloSaida;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Meta\ModeloNaMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * As rotas dos modelos de mensagem do WhatsApp (PR 2.5b): listar (colaborador só vê os aprovados), sincronizar, criar,
 * editar e excluir (só o primário) e enviar um modelo numa conversa (B4 pela visibilidade). Meta falsa; as travas da
 * central valem aqui (chave do Master, liberação, módulo, B5) e o CSRF `whatsapp_central` vai no corpo JSON.
 */
#[CoversClass(ModelosDoWhatsappController::class)]
#[CoversClass(ModeloSaida::class)]
final class ModelosDoWhatsappControllerTest extends JusPrimeWebTestCase
{
    use MontagemFuncionalDoWhatsapp;

    private const CORPO = 'Olá, {{1}}. Sua audiência é dia {{2}}.';
    private const TOKEN = 'TOKEN_whatsapp_central';

    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->montar();
        $this->tenant = $this->escritorio();
        $this->conexaoConectada($this->tenant);
    }

    #[TestDox('Primário lista todos os modelos com os rótulos em português, a cor do selo e o motivo da rejeição')]
    public function testPrimarioListaTodos(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $aprovado = $this->modelo('aprovado_a', SituacaoDoModelo::Aprovado);
        $this->modelo('pendente_a', SituacaoDoModelo::Pendente);
        $rejeitado = $this->modelo('rejeitado_a', SituacaoDoModelo::Rejeitado, motivo: 'INVALID_FORMAT');
        $this->modelo('com_botao', SituacaoDoModelo::Aprovado, componentes: [['type' => 'BODY', 'text' => self::CORPO], ['type' => 'BUTTONS', 'buttons' => []]]);

        $resposta = $this->chamar('GET', '/whatsapp/modelos');

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['podeGerenciar']);
        self::assertCount(4, $resposta['modelos']);
        $porNome = array_column($resposta['modelos'], null, 'nome');
        self::assertSame([
            'id' => $aprovado->getId(),
            'nome' => 'aprovado_a',
            'categoria' => 'UTILITY',
            'categoriaRotulo' => 'Utilidade',
            'idioma' => 'pt_BR',
            'idiomaRotulo' => 'Português (Brasil)',
            'texto' => self::CORPO,
            'quantidadeDeVariaveis' => 2,
            'exemplos' => ['Maria', '15/01'],
            'situacao' => 'APPROVED',
            'situacaoRotulo' => 'Aprovado',
            'situacaoTag' => 'verde',
            'motivoDaRejeicao' => null,
            'editavel' => true,
            'podeEditar' => true,
            'podeSerEnviado' => true,
        ], $porNome['aprovado_a']);
        self::assertSame(['Em análise', 'amarelo', false, false], [$porNome['pendente_a']['situacaoRotulo'], $porNome['pendente_a']['situacaoTag'], $porNome['pendente_a']['podeEditar'], $porNome['pendente_a']['podeSerEnviado']]);
        self::assertSame(['Rejeitado', 'vermelho', 'INVALID_FORMAT', true], [$porNome['rejeitado_a']['situacaoRotulo'], $porNome['rejeitado_a']['situacaoTag'], $porNome['rejeitado_a']['motivoDaRejeicao'], $porNome['rejeitado_a']['podeEditar']]);
        self::assertSame([true, false, false], [$rejeitado->getId() === $porNome['rejeitado_a']['id'], $porNome['com_botao']['editavel'], $porNome['com_botao']['podeEditar']]);
    }

    #[TestDox('Colaborador vê só os aprovados, sem gestão')]
    public function testColaboradorVeSoAprovados(): void
    {
        $this->entrarComoColaborador($this->tenant);
        $this->modelo('aprovado_a', SituacaoDoModelo::Aprovado);
        $this->modelo('pendente_a', SituacaoDoModelo::Pendente);
        $this->modelo('rejeitado_a', SituacaoDoModelo::Rejeitado);

        $resposta = $this->chamar('GET', '/whatsapp/modelos');

        self::assertResponseIsSuccessful();
        self::assertFalse($resposta['podeGerenciar']);
        self::assertSame(['aprovado_a'], array_column($resposta['modelos'], 'nome'));
    }

    #[TestDox('Só aparecem os modelos do escritório: o de outro escritório não vaza na lista')]
    public function testListaNaoVazaEntreEscritorios(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $this->modelo('meu', SituacaoDoModelo::Aprovado);
        $outro = $this->escritorio();
        $this->em->persist(ModeloDoWhatsapp::daMeta($outro, '9001', 'do_outro', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, 'Oi', [], new \DateTimeImmutable()));
        $this->em->flush();

        self::assertSame(['meu'], array_column($this->chamar('GET', '/whatsapp/modelos')['modelos'], 'nome'));
    }

    #[TestDox('Primário sincroniza: a lista da Meta entra, os exemplos do BODY são aproveitados e a resposta é a lista nova')]
    public function testSincronizar(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $this->meta->modelosNaMeta = [new ModeloNaMeta('8001', 'vindo_da_meta', 'pt_BR', 'MARKETING', 'APPROVED', null, self::CORPO, [['type' => 'BODY', 'text' => self::CORPO, 'example' => ['body_text' => [['Ana', '20/02']]]]], null)];

        $resposta = $this->chamar('POST', '/whatsapp/modelos/sincronizar', []);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['podeGerenciar']);
        self::assertSame(['vindo_da_meta'], array_column($resposta['modelos'], 'nome'));
        self::assertSame(['Ana', '20/02'], $resposta['modelos'][0]['exemplos']);
        self::assertSame('Marketing', $resposta['modelos'][0]['categoriaRotulo']);
    }

    #[TestDox('Criar: 201 com o modelo em análise; a Meta recebeu o texto e os exemplos')]
    public function testCriar(): void
    {
        $this->entrarComoPrimario($this->tenant);

        $resposta = $this->chamar('POST', '/whatsapp/modelos', ['nome' => 'aviso_audiencia', 'categoria' => 'UTILITY', 'idioma' => 'pt_BR', 'texto' => self::CORPO, 'exemplos' => ['Maria', '15/01']]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['aviso_audiencia', 'PENDING', 'Em análise', ['Maria', '15/01']], [$resposta['nome'], $resposta['situacao'], $resposta['situacaoRotulo'], $resposta['exemplos']]);
        self::assertCount(1, $this->meta->modelosCriados);
        self::assertSame(self::CORPO, $this->meta->modelosCriados[0]->corpo);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function pedidosDeCriacaoRecusados(): iterable
    {
        $base = ['nome' => 'aviso_audiencia', 'categoria' => 'UTILITY', 'idioma' => 'pt_BR', 'texto' => self::CORPO, 'exemplos' => ['Maria', '15/01']];
        yield 'autenticação' => [[...$base, 'categoria' => 'AUTHENTICATION'], 'Escolha a categoria'];
        yield 'categoria inventada' => [[...$base, 'categoria' => 'X'], 'Escolha a categoria'];
        yield 'nome com maiúscula' => [[...$base, 'nome' => 'Aviso'], 'letras minúsculas'];
        yield 'variável sem exemplo' => [[...$base, 'exemplos' => ['Maria']], 'Dê um exemplo para cada variável'];
        yield 'exemplos que não são lista' => [[...$base, 'exemplos' => 'Maria'], 'Dê um exemplo para cada variável'];
    }

    /** @param array<string, mixed> $pedido */
    #[DataProvider('pedidosDeCriacaoRecusados')]
    #[TestDox('Criar recusado ($_dataName): 422 com o texto e nada vai à Meta')]
    public function testCriarRecusado(array $pedido, string $texto): void
    {
        $this->entrarComoPrimario($this->tenant);

        $resposta = $this->chamar('POST', '/whatsapp/modelos', $pedido);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($texto, $resposta['erro']);
        self::assertSame([], $this->meta->modelosCriados);
    }

    #[TestDox('Editar: nome e idioma não mudam, o modelo volta para análise; o rejeitado pode ser reenviado')]
    public function testEditar(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Rejeitado, motivo: 'INVALID_FORMAT');

        $resposta = $this->chamar('POST', '/whatsapp/modelos/' . $modelo->getId() . '/editar', ['nome' => 'outro', 'idioma' => 'en_US', 'categoria' => 'MARKETING', 'texto' => 'Novo {{1}} texto.', 'exemplos' => ['Ana']]);

        self::assertResponseIsSuccessful();
        self::assertSame(['aviso', 'pt_BR', 'MARKETING', 'PENDING', null], [$resposta['nome'], $resposta['idioma'], $resposta['categoria'], $resposta['situacao'], $resposta['motivoDaRejeicao']]);
        self::assertSame('aviso', $this->meta->modelosEditados[0]['pedido']->nome);
    }

    #[TestDox('Editar modelo com cabeçalho ou botões: 422 com a explicação e a Meta não é chamada')]
    public function testEditarModeloComBotao(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('com_botao', SituacaoDoModelo::Aprovado, componentes: [['type' => 'BODY', 'text' => self::CORPO], ['type' => 'BUTTONS', 'buttons' => []]]);

        $resposta = $this->chamar('POST', '/whatsapp/modelos/' . $modelo->getId() . '/editar', ['categoria' => 'UTILITY', 'texto' => self::CORPO, 'exemplos' => ['a', 'b']]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('só o WhatsApp Manager edita', $resposta['erro']);
        self::assertSame([], $this->meta->modelosEditados);
    }

    #[TestDox('Excluir: 204, sai do BlueJus e da Meta')]
    public function testExcluir(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $id = $modelo->getId();

        $this->chamar('POST', '/whatsapp/modelos/' . $id . '/excluir', []);

        self::assertResponseStatusCodeSame(204);
        self::assertCount(1, $this->meta->modelosExcluidos);
        $this->em->clear();
        self::assertNull($this->em->find(ModeloDoWhatsapp::class, $id));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function rotasDeGestao(): iterable
    {
        $corpo = ['categoria' => 'UTILITY', 'texto' => 'Oi', 'exemplos' => []];
        yield 'sincronizar' => ['POST', '/whatsapp/modelos/sincronizar', []];
        yield 'criar' => ['POST', '/whatsapp/modelos', [...$corpo, 'nome' => 'novo', 'idioma' => 'pt_BR']];
        yield 'editar' => ['POST', '/whatsapp/modelos/__ID__/editar', $corpo];
        yield 'excluir' => ['POST', '/whatsapp/modelos/__ID__/excluir', []];
    }

    /** @param array<string, mixed> $corpo */
    #[DataProvider('rotasDeGestao')]
    #[TestDox('Colaborador: 403 na gestão ($_dataName), com texto, e nada vai à Meta nem muda no banco')]
    public function testColaboradorNaoGerencia(string $metodo, string $url, array $corpo): void
    {
        $this->entrarComoColaborador($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);

        $resposta = $this->chamar($metodo, str_replace('__ID__', (string) $modelo->getId(), $url), $corpo);

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('Só o usuário primário', $resposta['erro']);
        self::assertSame([], $this->meta->chamadas);
        $this->em->clear();
        self::assertNotNull($this->em->find(ModeloDoWhatsapp::class, $modelo->getId()));
    }

    #[DataProvider('rotasDeGestao')]
    #[TestDox('CSRF errado: 403 em $_dataName, nada acontece')]
    public function testCsrfErrado(string $metodo, string $url, array $corpo): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);

        $this->chamar($metodo, str_replace('__ID__', (string) $modelo->getId(), $url), $corpo, 'errado');

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('CSRF errado também no envio de modelo')]
    public function testCsrfErradoNoEnvio(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110001');

        $this->chamar('POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => ['a', 'b']], 'errado');

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->meta->modelosEnviados);
    }

    #[TestDox('B5: o Master que não é membro do escritório recebe 403 nas seis rotas; o Master membro usa')]
    public function testMasterSemVinculoRecebe403(): void
    {
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110001');
        $this->entrarComoMasterMembro();
        $this->chamar('GET', '/whatsapp/modelos');
        self::assertResponseIsSuccessful();

        $this->entrarComoMasterDeFora();
        $rotas = [
            ['GET', '/whatsapp/modelos', []],
            ['POST', '/whatsapp/modelos/sincronizar', []],
            ['POST', '/whatsapp/modelos', ['nome' => 'novo', 'categoria' => 'UTILITY', 'idioma' => 'pt_BR', 'texto' => 'Oi']],
            ['POST', '/whatsapp/modelos/' . $modelo->getId() . '/editar', ['categoria' => 'UTILITY', 'texto' => 'Oi']],
            ['POST', '/whatsapp/modelos/' . $modelo->getId() . '/excluir', []],
            ['POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => ['a', 'b']]],
        ];
        foreach ($rotas as [$metodo, $url, $corpo]) {
            $this->chamar($metodo, $url, $corpo);
            self::assertResponseStatusCodeSame(403, $metodo . ' ' . $url);
        }
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Chave do Master desligada: 503 na listagem; escritório sem liberação: 403 mesmo para o primário')]
    public function testChaveDesligadaESemLiberacao(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $this->chaveDoMaster(false);
        $this->chamar('GET', '/whatsapp/modelos');
        self::assertResponseStatusCodeSame(503);

        $this->chaveDoMaster(true);
        $semLiberacao = $this->escritorio(liberado: false);
        $this->entrarComoPrimario($semLiberacao);
        $this->chamar('GET', '/whatsapp/modelos');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Outro escritório: editar e excluir o modelo alheio dão 404 e não chegam à Meta; o modelo continua lá')]
    public function testModeloDeOutroEscritorio(): void
    {
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $outro = $this->escritorio();
        $this->conexaoConectada($outro, '1002', '2003');
        $this->entrarComoPrimario($outro);

        $this->chamar('POST', '/whatsapp/modelos/' . $modelo->getId() . '/editar', ['categoria' => 'UTILITY', 'texto' => 'Oi', 'exemplos' => []]);
        self::assertResponseStatusCodeSame(404);
        $this->chamar('POST', '/whatsapp/modelos/' . $modelo->getId() . '/excluir', []);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->meta->modelosEditados);
        self::assertSame([], $this->meta->modelosExcluidos);
        // SQL direto: o filtro de escritório esconderia o modelo alheio de qualquer consulta do ORM.
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM whatsapp_modelo WHERE id = ?', [$modelo->getId()]));
    }

    #[TestDox('Enviar modelo: 200 com a mensagem no formato da central, a Meta recebe o nome e os valores na ordem')]
    public function testEnviarModelo(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110001', antiga: true);

        $resposta = $this->chamar('POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => ['Maria', '15/01']]);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['ok']);
        self::assertSame(['saida', 'modelo', 'Olá, Maria. Sua audiência é dia 15/01.'], [$resposta['mensagem']['direcao'], $resposta['mensagem']['tipo'], $resposta['mensagem']['texto']]);
        self::assertSame('enviada', $resposta['mensagem']['situacao']);
        self::assertSame('aviso', $this->meta->modelosEnviados[0]['nome']);
        self::assertSame(['Maria', '15/01'], $this->meta->modelosEnviados[0]['valores']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function variaveisErradas(): iterable
    {
        yield 'faltando' => [['Maria']];
        yield 'vazia' => [['Maria', '  ']];
        yield 'longa demais' => [['Maria', str_repeat('x', 1025)]];
        yield 'não é lista' => ['Maria'];
        yield 'item que não é texto' => [['Maria', 5]];
    }

    #[DataProvider('variaveisErradas')]
    #[TestDox('Variáveis erradas ($_dataName): 422 com o texto e nada vai à Meta')]
    public function testVariaveisErradas(mixed $variaveis): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110001', antiga: true);

        $resposta = $this->chamar('POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => $variaveis]);

        self::assertResponseStatusCodeSame(422);
        self::assertMatchesRegularExpression('/Preencha cada campo|1 a 1024 caracteres/', $resposta['erro']);
        self::assertSame([], $this->meta->modelosEnviados);
    }

    #[TestDox('Modelo não aprovado: 422 pela guarda de envio; modelo de outro escritório ou inexistente: 404')]
    public function testModeloNaoAprovadoEDeOutroEscritorio(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $pendente = $this->modelo('pendente', SituacaoDoModelo::Pendente);
        $conversa = $this->conversa('5561911110001', antiga: true);
        $outro = $this->escritorio();
        $doOutro = ModeloDoWhatsapp::daMeta($outro, '9001', 'do_outro', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, 'Oi', [], new \DateTimeImmutable());
        $this->em->persist($doOutro);
        $this->em->flush();
        $url = '/whatsapp/conversas/' . $conversa->getId() . '/modelo';

        $resposta = $this->chamar('POST', $url, ['modeloId' => $pendente->getId(), 'variaveis' => ['a', 'b']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('não está aprovado', $resposta['erro']);
        $this->chamar('POST', $url, ['modeloId' => $doOutro->getId(), 'variaveis' => []]);
        self::assertResponseStatusCodeSame(404);
        $this->chamar('POST', $url, ['modeloId' => 999999999, 'variaveis' => []]);
        self::assertResponseStatusCodeSame(404);
        $this->chamar('POST', $url, ['variaveis' => []]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->meta->modelosEnviados);
    }

    #[TestDox('B4: conversa que o colaborador não vê (de outra pessoa, sem pasta) e conversa de outro escritório dão 404; nada é enviado')]
    public function testConversaInvisivelOuDeOutroEscritorio(): void
    {
        $colaborador = $this->entrarComoColaborador($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $dono = $this->colaboradorSemLogin($this->tenant);
        $doOutroResponsavel = $this->conversa('5561911110002', antiga: true);
        $doOutroResponsavel->assumirSeLivre($dono, new \DateTimeImmutable());
        $minha = $this->conversa('5561911110003', antiga: true);
        $minha->assumirSeLivre($colaborador, new \DateTimeImmutable());
        $this->em->flush();
        $corpo = ['modeloId' => $modelo->getId(), 'variaveis' => ['a', 'b']];

        $this->chamar('POST', '/whatsapp/conversas/' . $doOutroResponsavel->getId() . '/modelo', $corpo);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->meta->modelosEnviados);

        $this->chamar('POST', '/whatsapp/conversas/' . $minha->getId() . '/modelo', $corpo);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->meta->modelosEnviados);

        $outro = $this->escritorio();
        $this->conexaoConectada($outro, '1002', '2003');
        $this->entrarComoPrimario($outro);
        $this->chamar('POST', '/whatsapp/conversas/' . $minha->getId() . '/modelo', $corpo);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $this->meta->modelosEnviados, 'nada novo saiu');
    }

    #[TestDox('Contato bloqueado: 422 com a frase do bloqueio e nada é enviado')]
    public function testContatoBloqueado(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110001', antiga: true);
        $conversa->getContato()->bloquear(null, new \DateTimeImmutable());
        $this->em->flush();

        $resposta = $this->chamar('POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => ['a', 'b']]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Contato bloqueado', $resposta['erro']);
        self::assertSame([], $this->meta->modelosEnviados);
    }

    #[TestDox('Limite da gestão: a chave é o escritório; acima do limite, 429 com o texto e a Meta não é chamada')]
    public function testLimiteDaGestao(): void
    {
        $espiao = new RateLimiterFactoryEspiao(aceita: true);
        static::getContainer()->set('limiter.whatsapp_modelos', $espiao);
        $this->entrarComoPrimario($this->tenant);

        $this->chamar('POST', '/whatsapp/modelos/sincronizar', []);

        self::assertResponseIsSuccessful();
        self::assertSame([(string) $this->tenant->getId()], $espiao->chavesConsumidas);
    }

    #[TestDox('Limite da gestão: acima do limite, sincronizar, criar, editar e excluir dão 429 e nada vai à Meta')]
    public function testLimiteDaGestaoRecusa(): void
    {
        static::getContainer()->set('limiter.whatsapp_modelos', new RateLimiterFactoryEspiao(aceita: false));
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $pedidos = [
            ['/whatsapp/modelos/sincronizar', []],
            ['/whatsapp/modelos', ['nome' => 'novo_modelo', 'idioma' => 'pt_BR', 'categoria' => 'UTILITY', 'texto' => 'Oi', 'exemplos' => []]],
            ['/whatsapp/modelos/' . $modelo->getId() . '/editar', ['categoria' => 'UTILITY', 'texto' => 'Oi de novo', 'exemplos' => []]],
            ['/whatsapp/modelos/' . $modelo->getId() . '/excluir', []],
        ];

        foreach ($pedidos as [$url, $corpo]) {
            $resposta = $this->chamar('POST', $url, $corpo);
            self::assertResponseStatusCodeSame(429, $url);
            self::assertSame('Muitas alterações seguidas nos modelos. Aguarde um instante e tente de novo.', $resposta['erro'] ?? null, $url);
        }
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Limite da gestão: o colaborador recebe 403 antes e não gasta o limite do escritório')]
    public function testColaboradorNaoGastaOLimite(): void
    {
        $espiao = new RateLimiterFactoryEspiao(aceita: true);
        static::getContainer()->set('limiter.whatsapp_modelos', $espiao);
        $this->entrarComoColaborador($this->tenant);

        $this->chamar('POST', '/whatsapp/modelos/sincronizar', []);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $espiao->chavesConsumidas);
    }

    #[TestDox('Limite de envios: a chave é a pessoa e a conversa')]
    public function testLimiteDeEnvios(): void
    {
        $espiao = new RateLimiterFactoryEspiao(aceita: true);
        static::getContainer()->set('limiter.whatsapp_responder', $espiao);
        $eu = $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110001', antiga: true);

        $this->chamar('POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => ['a', 'b']]);
        self::assertResponseIsSuccessful();
        self::assertSame([$eu->getId() . '-' . $conversa->getId()], $espiao->chavesConsumidas);

    }

    #[TestDox('Limite de envios: acima do limite, 429 com o texto e nada vai à Meta')]
    public function testLimiteDeEnviosRecusa(): void
    {
        static::getContainer()->set('limiter.whatsapp_responder', new RateLimiterFactoryEspiao(aceita: false));
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110001', antiga: true);

        $resposta = $this->chamar('POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => ['a', 'b']]);

        self::assertResponseStatusCodeSame(429);
        self::assertNotSame('', (string) ($resposta['erro'] ?? ''));
        self::assertSame([], $this->meta->modelosEnviados);
    }

    #[TestDox('B4: o colaborador que vê pela pasta a conversa de outro responsável recebe 403 e nada é enviado')]
    public function testColaboradorQueVePelaPastaNaoEnviaModelo(): void
    {
        $dono = $this->colaboradorSemLogin($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110004', antiga: true);
        $conversa->assumirSeLivre($dono, new \DateTimeImmutable());
        $this->em->flush();
        $pasta = PastaFactory::createOne(['tenant' => $this->tenant])->_real();
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_conversa SET pasta_id = ? WHERE id = ?', [$pasta->getId(), $conversa->getId()]);
        $this->em->refresh($conversa);
        $colaborador = $this->entrarComoColaborador($this->tenant);
        $this->concederPermissoes($colaborador, ['modules.pastas.view', 'resources.pasta.view']);

        $resposta = $this->chamar('POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => ['a', 'b']]);

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString((string) $dono->getFullName(), (string) $resposta['erro']);
        self::assertSame([], $this->meta->modelosEnviados);
    }

    #[TestDox('WhatsApp desconectado no envio: 409 com o texto e nada vai à Meta')]
    public function testEnvioComWhatsappDesconectado(): void
    {
        $this->entrarComoPrimario($this->tenant);
        $modelo = $this->modelo('aviso', SituacaoDoModelo::Aprovado);
        $conversa = $this->conversa('5561911110005', antiga: true);
        $conexao = $this->conexaoDo($this->tenant);
        self::assertNotNull($conexao);
        $this->em->remove($conexao);
        $this->em->flush();

        $resposta = $this->chamar('POST', '/whatsapp/conversas/' . $conversa->getId() . '/modelo', ['modeloId' => $modelo->getId(), 'variaveis' => ['a', 'b']]);

        self::assertResponseStatusCodeSame(409);
        self::assertNotSame('', (string) ($resposta['erro'] ?? ''));
        self::assertSame([], $this->meta->modelosEnviados);
    }

    // ---- apoio

    /** @param list<string> $codigos */
    private function concederPermissoes(User $usuario, array $codigos): void
    {
        $vinculo = $this->em->getRepository(UserTenant::class)->findOneBy(['user' => $usuario, 'tenant' => $this->tenant]);
        $papel = $vinculo?->getTenantRole();
        self::assertNotNull($papel);
        foreach ($codigos as $codigo) {
            $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => $codigo])
                ?? (new Permission())->setCode($codigo)->setDescription($codigo)->setGroup(explode('.', $codigo)[0]);
            $this->em->persist($permissao);
            $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
            $this->em->persist($concessao);
            $papel->getTenantRolePermissions()->add($concessao);
        }
        $this->em->flush();
    }

    /**
     * @param array<string, mixed>|null $corpo
     *
     * @return array<string, mixed>
     */
    private function chamar(string $metodo, string $url, ?array $corpo = null, string $token = self::TOKEN): array
    {
        $this->client->request($metodo, $url, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: 'GET' === $metodo ? null : (string) json_encode(['_token' => $token, ...($corpo ?? [])]));
        $conteudo = (string) $this->client->getResponse()->getContent();

        return '' === $conteudo ? [] : (array) json_decode($conteudo, true);
    }

    /**
     * @param list<array<string, mixed>>|null $componentes
     */
    private function modelo(string $nome, SituacaoDoModelo $situacao, ?string $motivo = null, ?array $componentes = null): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($this->tenant, (string) random_int(10000, 99999999), $nome, 'pt_BR', CategoriaDoModelo::Utilidade, $situacao, self::CORPO, $componentes ?? [['type' => 'BODY', 'text' => self::CORPO, 'example' => ['body_text' => [['Maria', '15/01']]]]], new \DateTimeImmutable());
        $modelo->sincronizar(CategoriaDoModelo::Utilidade, $situacao, null, self::CORPO, $modelo->getComponentes(), $motivo, new \DateTimeImmutable());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private function conversa(string $telefone, bool $antiga = false): ConversaDoWhatsapp
    {
        // Dentro da janela de 24 horas o modelo também vale; `antiga` põe a conversa fora dela, o caso do desenho.
        $momento = new \DateTimeImmutable($antiga ? '-2 days' : '-1 minute');
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp('Cliente ' . $telefone, null, null);
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->tenant, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, 'Bom dia', $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        $this->em->flush();

        return $conversa;
    }

    private function colaboradorSemLogin(Tenant $tenant): User
    {
        $papel = (new TenantRole())->setTenant($tenant)->setName('Perfil ' . uniqid())->setIsSystem(false);
        $this->em->persist($papel);
        $user = $this->usuario(['ROLE_USER']);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function entrarComoMasterMembro(): void
    {
        $papel = (new TenantRole())->setTenant($this->tenant)->setName('Administrador do Escritório')->setIsSystem(true);
        $this->em->persist($papel);
        $user = $this->usuario(['ROLE_USER', RegraDosMasters::PAPEL_MASTER]);
        $this->em->persist((new UserTenant($user, $this->tenant))->setTenantRole($papel));
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $this->tenant);
    }

    /** O vínculo suspenso é o caminho real até a rota sem ser membro: a barreira do escritório o deixa passar e a B5 recusa. */
    private function entrarComoMasterDeFora(): void
    {
        $papel = (new TenantRole())->setTenant($this->tenant)->setName('Perfil ' . uniqid())->setIsSystem(false);
        $this->em->persist($papel);
        $user = $this->usuario(['ROLE_USER', RegraDosMasters::PAPEL_MASTER]);
        $vinculo = (new UserTenant($user, $this->tenant))->setTenantRole($papel);
        $this->em->persist($vinculo);
        $vinculo->alterarSituacao(SituacaoNaEquipe::Suspenso);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $this->tenant);
    }
}
