<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\ConexaoDoWhatsappController;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\UseCase\ConcluirCadastroNaMetaUseCase;
use App\Whatsapp\UseCase\DesconectarWhatsappUseCase;
use App\Whatsapp\UseCase\EnviarFotoDoPerfilUseCase;
use App\Whatsapp\UseCase\LerPerfilDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Aba Conexão do WhatsApp (docs/specs/whatsapp-api-oficial-1812.md, PR 1.2): o cadastro na Meta (B1) com o cliente
 * falso, a desconexão, o horário, as mensagens automáticas, o nome e a foto do perfil (só na Meta, A20). Só o primário
 * (B3); as três travas (chave do Master, liberação, módulo) fecham antes. O token concedido pela Meta só existe cifrado
 * no banco.
 */
#[CoversClass(ConexaoDoWhatsappController::class)]
#[CoversClass(ConcluirCadastroNaMetaUseCase::class)]
#[CoversClass(DesconectarWhatsappUseCase::class)]
#[CoversClass(EnviarFotoDoPerfilUseCase::class)]
#[CoversClass(LerPerfilDoWhatsappUseCase::class)]
final class ConexaoDoWhatsappControllerTest extends JusPrimeWebTestCase
{
    use MontagemFuncionalDoWhatsapp;

    private const CONCLUIR = ['code' => 'codigo-de-uso-unico', 'waba_id' => '2002', 'phone_number_id' => '1001', 'pin' => '123456'];

    protected function setUp(): void
    {
        $this->montar();
    }

    #[TestDox('cadastro: devolve o App ID, o ID da configuração e a versão, nada além')]
    public function testCadastro(): void
    {
        $this->entrarComoPrimario($this->escritorio());

        $this->client->request('GET', '/whatsapp/conexao/cadastro', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertSame(['appId', 'configId', 'versao'], array_keys($this->json()));
    }

    #[TestDox('concluir: troca o código, confere o número, assina, registra com o PIN e guarda o token só cifrado')]
    public function testConcluir(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectando($tenant, $this->entrarComoPrimario($tenant));

        $this->postar('/whatsapp/conexao/concluir', self::CONCLUIR);

        self::assertResponseIsSuccessful();
        $d = $this->json();
        self::assertSame('conectada', $d['conexao']['situacao']);
        self::assertSame('+5561900000000', $d['conexao']['numero']);
        self::assertSame(['trocarCodigoPorToken', 'lerNumero', 'assinarWebhooks', 'registrarNumero'], array_column($this->meta->chamadas, 0));
        $conexao = $this->conexaoDo($tenant);
        self::assertNotNull($conexao);
        self::assertSame(SituacaoDaConexao::Conectada, $conexao->getSituacao());
        self::assertStringNotContainsString(self::TOKEN_DA_META, (string) $conexao->getTokenCifrado());
        self::assertSame(self::TOKEN_DA_META, $this->cofre->acessoDe($conexao)->token, 'o cofre abre o que guardou');
        $this->trilhaSemToken();
    }

    /** @return iterable<string, array{string}> */
    public static function passos(): iterable
    {
        yield 'troca do código' => ['trocarCodigoPorToken'];
        yield 'leitura do número' => ['lerNumero'];
        yield 'assinatura dos webhooks' => ['assinarWebhooks'];
        yield 'registro com o PIN' => ['registrarNumero'];
    }

    #[DataProvider('passos')]
    #[TestDox('a Meta falha na $_dataName: 502, nada é gravado e a conexão continua "conectando"')]
    public function testFalhaDaMeta(string $passo): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectando($tenant, $this->entrarComoPrimario($tenant));
        $this->meta->falhaEm[$passo] = new FalhaNaMeta(100, 'recusado pela Meta', 400);

        $this->postar('/whatsapp/conexao/concluir', self::CONCLUIR);

        self::assertResponseStatusCodeSame(502);
        self::assertArrayHasKey('erro', $this->json());
        $conexao = $this->conexaoDo($tenant);
        self::assertSame(SituacaoDaConexao::Conectando, $conexao?->getSituacao());
        self::assertNull($conexao->getTokenCifrado());
        self::assertNull($conexao->getPhoneNumberId());
    }

    #[TestDox('PIN que não tem 6 dígitos: 422 sem chamar a Meta')]
    public function testPinInvalido(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectando($tenant, $this->entrarComoPrimario($tenant));

        $this->postar('/whatsapp/conexao/concluir', ['pin' => '12345a'] + self::CONCLUIR);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('phone_number_id que já é de outro escritório: 409, sem chamar a Meta e sem tocar a conexão do outro')]
    public function testNumeroDeOutroEscritorio(): void
    {
        $outro = $this->escritorio();
        $this->conexaoConectada($outro, '1001');
        $tenant = $this->escritorio();
        $this->conexaoConectando($tenant, $this->entrarComoPrimario($tenant));

        $this->postar('/whatsapp/conexao/concluir', self::CONCLUIR);

        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->meta->chamadas);
        self::assertSame(SituacaoDaConexao::Conectada, $this->conexaoDo($outro)?->getSituacao());
        self::assertNull($this->conexaoDo($tenant)?->getTokenCifrado());
    }

    #[TestDox('conta (WABA) que já é de outro escritório: 409 com a mensagem da conta, sem chamar a Meta')]
    public function testContaDeOutroEscritorio(): void
    {
        $outro = $this->escritorio();
        $this->conexaoConectada($outro, '3003');
        $tenant = $this->escritorio();
        $this->conexaoConectando($tenant, $this->entrarComoPrimario($tenant));

        $this->postar('/whatsapp/conexao/concluir', self::CONCLUIR);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('Esta conta do WhatsApp Business já está conectada a outro escritório. Use a conta do seu escritório.', $this->json()['erro'] ?? null);
        self::assertSame([], $this->meta->chamadas);
        self::assertNull($this->conexaoDo($tenant)?->getTokenCifrado());
    }

    #[TestDox('número e conta de um escritório que já desconectou ficam livres: o outro escritório conecta com o falso da Meta')]
    public function testNumeroDeEscritorioDesconectadoFicaLivre(): void
    {
        // O índice único do número só deixa de valer para as desconectadas quando a M1 do 1.1 ganhar a condição
        // (pedido do Coordenador, 18/12). Este pulo SAI antes de o PR deixar o rascunho, depois do merge do master.
        $definicao = (string) $this->em->getConnection()->fetchOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'uq_whatsapp_conexao_phone_number_id'");
        if (!str_contains(strtolower($definicao), ' where ')) {
            self::markTestSkipped('O índice único do número ainda vale para as conexões desconectadas (M1 do 1.1).');
        }
        $outro = $this->escritorio();
        $antiga = $this->conexaoConectada($outro);
        $antiga->desconectar(null);
        $this->em->flush();
        $tenant = $this->escritorio();
        $this->conexaoConectando($tenant, $this->entrarComoPrimario($tenant));

        $this->postar('/whatsapp/conexao/concluir', self::CONCLUIR);

        self::assertResponseIsSuccessful();
        self::assertTrue((bool) $this->conexaoDo($tenant)?->estaConectada());
    }

    #[TestDox('sem o aceite do termo (nenhuma conexão "conectando"): 409')]
    public function testSemAceite(): void
    {
        $this->entrarComoPrimario($this->escritorio());

        $this->postar('/whatsapp/conexao/concluir', self::CONCLUIR);

        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->meta->chamadas);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rotas(): iterable
    {
        yield 'cadastro' => ['GET', '/whatsapp/conexao/cadastro'];
        yield 'concluir' => ['POST', '/whatsapp/conexao/concluir'];
        yield 'desconectar' => ['POST', '/whatsapp/conexao/desconectar'];
        yield 'horário' => ['POST', '/whatsapp/conexao/horario'];
        yield 'automáticas' => ['POST', '/whatsapp/conexao/automaticas'];
        yield 'nome' => ['POST', '/whatsapp/conexao/nome'];
        yield 'foto' => ['POST', '/whatsapp/conexao/foto'];
        yield 'perfil' => ['GET', '/whatsapp/conexao/perfil'];
    }

    #[DataProvider('rotas')]
    #[TestDox('colaborador com o módulo: 403 em $_dataName, nada muda e a Meta não é chamada')]
    public function testColaborador(string $metodo, string $url): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoColaborador($tenant);

        $this->requisitar($metodo, $url);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->meta->chamadas);
        self::assertSame(SituacaoDaConexao::Conectada, $this->conexaoDo($tenant)?->getSituacao());
    }

    #[DataProvider('rotas')]
    #[TestDox('chave do WhatsApp desligada pelo Master: 503 em $_dataName, mesmo para o primário')]
    public function testChaveDoMasterDesligada(string $metodo, string $url): void
    {
        $this->entrarComoPrimario($this->escritorio());
        $this->chaveDoMaster(false);

        $this->requisitar($metodo, $url);

        self::assertResponseStatusCodeSame(503);
    }

    #[DataProvider('rotas')]
    #[TestDox('escritório sem a liberação do Master: 403 em $_dataName, mesmo para o primário')]
    public function testSemLiberacao(string $metodo, string $url): void
    {
        $this->entrarComoPrimario($this->escritorio(liberado: false));

        $this->requisitar($metodo, $url);

        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('POST sem o token CSRF certo: 403, nada muda')]
    public function testCsrf(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);

        $this->postar('/whatsapp/conexao/desconectar', [], 'TOKEN_errado');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(SituacaoDaConexao::Conectada, $this->conexaoDo($tenant)?->getSituacao());
    }

    #[TestDox('desconectar: apaga o token, guarda o número e tira a assinatura na Meta')]
    public function testDesconectar(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);

        $this->postar('/whatsapp/conexao/desconectar');

        self::assertResponseIsSuccessful();
        self::assertSame('desconectada', $this->json()['conexao']['situacao']);
        self::assertSame(['removerAssinatura'], array_column($this->meta->chamadas, 0));
        $conexao = $this->conexaoDo($tenant);
        self::assertNull($conexao?->getTokenCifrado());
        self::assertSame('+5561900000000', $conexao->getNumeroE164());
    }

    #[TestDox('desconectar com a Meta fora do ar: desconecta assim mesmo')]
    public function testDesconectarComAMetaFalhando(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);
        $this->meta->falhaEm['removerAssinatura'] = new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'sem resposta', 0);

        $this->postar('/whatsapp/conexao/desconectar');

        self::assertResponseIsSuccessful();
        self::assertSame(SituacaoDaConexao::Desconectada, $this->conexaoDo($tenant)?->getSituacao());
        self::assertNull($this->conexaoDo($tenant)?->getTokenCifrado());
    }

    #[TestDox('horário: grava; fim igual ou antes do início é 422 e não muda o que estava')]
    public function testHorario(): void
    {
        $tenant = $this->escritorio();
        $this->entrarComoPrimario($tenant);

        $this->postar('/whatsapp/conexao/horario', ['dias' => 'seg_sab', 'inicio' => '08:00', 'fim' => '17:30']);
        self::assertResponseIsSuccessful();
        $configuracao = $this->json()['configuracao'];
        self::assertSame(['seg_sab', '08:00', '17:30'], [$configuracao['dias'], $configuracao['inicio'], $configuracao['fim']]);

        $this->postar('/whatsapp/conexao/horario', ['dias' => 'seg_sex', 'inicio' => '18:00', 'fim' => '18:00']);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('erro', $this->json());
        $this->em->clear();
        $gravada = $this->em->getRepository(ConfiguracaoDoWhatsapp::class)->doEscritorioParaOMaster($tenant);
        self::assertSame('17:30', $gravada?->getHoraFim()->format('H:i'));
    }

    #[TestDox('mensagens automáticas: grava as duas; texto com mais de 1000 caracteres é 422')]
    public function testAutomaticas(): void
    {
        $this->entrarComoPrimario($this->escritorio());
        $corpo = ['boasVindasLigada' => true, 'boasVindasTexto' => 'Olá!', 'ausenciaLigada' => false, 'ausenciaTexto' => ''];

        $this->postar('/whatsapp/conexao/automaticas', $corpo);
        self::assertResponseIsSuccessful();
        self::assertSame('Olá!', $this->json()['configuracao']['boasVindasTexto']);

        $this->postar('/whatsapp/conexao/automaticas', ['boasVindasTexto' => str_repeat('a', 1001)] + $corpo);
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('nome: vira pedido à Meta e fica "em análise"; curto demais é 422')]
    public function testNome(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);

        $this->postar('/whatsapp/conexao/nome', ['nome' => 'Advocacia Silva']);
        self::assertResponseIsSuccessful();
        self::assertSame('Advocacia Silva', $this->json()['conexao']['nomeEmAnalise']);
        self::assertSame(['Advocacia Silva'], $this->meta->nomesPedidos);

        $this->postar('/whatsapp/conexao/nome', ['nome' => 'ab']);
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('foto: sobe à Meta e responde {ok}; nada é gravado na conexão')]
    public function testFoto(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);
        $antes = $this->conexaoDo($tenant)?->getAtualizadaEm();

        $this->enviarFoto($this->imagem('png'));
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['ok']);
        $this->enviarFoto($this->imagem('jpeg'));
        self::assertResponseIsSuccessful();

        self::assertSame(['image/png', 'image/jpeg'], array_column($this->meta->fotosEnviadas, 'mime'));
        self::assertEquals($antes, $this->conexaoDo($tenant)?->getAtualizadaEm());
    }

    #[TestDox('foto que não é imagem (mesmo com nome e tipo de PNG): 422 sem chamar a Meta')]
    public function testFotoQueNaoEImagem(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);
        $caminho = sys_get_temp_dir() . '/whatsapp-foto-' . bin2hex(random_bytes(6)) . '.png';
        file_put_contents($caminho, 'isto não é uma imagem');

        $this->enviarFoto($caminho);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->meta->fotosEnviadas);
    }

    #[TestDox('foto acima de 5 MB: 422 sem chamar a Meta')]
    public function testFotoGrandeDemais(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);
        $caminho = $this->imagem('png');
        file_put_contents($caminho, str_repeat("\0", 5 * 1024 * 1024 + 1), \FILE_APPEND);

        $this->enviarFoto($caminho);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->meta->fotosEnviadas);
    }

    #[TestDox('foto a Meta recusa: 502')]
    public function testFotoRecusadaPelaMeta(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);
        $this->meta->falhaEm['trocarFotoDoPerfil'] = new FalhaNaMeta(100, 'imagem recusada', 400);

        $this->enviarFoto($this->imagem('png'));

        self::assertResponseStatusCodeSame(502);
    }

    #[TestDox('perfil: a URL da foto lida na Meta agora, sem cache; com a Meta fora do ar, fotoUrl nula')]
    public function testPerfil(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoPrimario($tenant);

        $this->client->request('GET', '/whatsapp/conexao/perfil', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(['fotoUrl' => $this->meta->fotoUrl], $this->json());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->meta->falhaEm['lerPerfil'] = new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'sem resposta', 0);
        $this->client->request('GET', '/whatsapp/conexao/perfil', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(['fotoUrl' => null], $this->json());
    }

    private function imagem(string $formato): string
    {
        $imagem = imagecreatetruecolor(8, 8);
        $caminho = sys_get_temp_dir() . '/whatsapp-foto-' . bin2hex(random_bytes(6)) . '.' . $formato;
        'png' === $formato ? imagepng($imagem, $caminho) : imagejpeg($imagem, $caminho);

        return $caminho;
    }

    private function enviarFoto(string $caminho): void
    {
        $arquivo = new UploadedFile($caminho, basename($caminho), null, null, true);
        $this->client->request('POST', '/whatsapp/conexao/foto', files: ['arquivo' => $arquivo], server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => 'TOKEN_' . ConexaoDoWhatsappController::TOKEN,
        ]);
    }

    private function requisitar(string $metodo, string $url): void
    {
        if ('GET' === $metodo) {
            $this->client->request('GET', $url, server: ['HTTP_ACCEPT' => 'application/json']);

            return;
        }
        $this->postar($url, self::CONCLUIR);
    }
}
