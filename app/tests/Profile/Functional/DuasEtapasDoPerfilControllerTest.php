<?php

declare(strict_types=1);

namespace App\Tests\Profile\Functional;

use App\Auth\DoisFatores\TrilhaDosDoisFatores;
use App\Auth\UseCase\ConfirmarAtivacaoDoisFatoresUseCase;
use App\Auth\UseCase\DesativarDoisFatoresUseCase;
use App\Auth\UseCase\GerarCodigosDeRecuperacaoUseCase;
use App\Auth\UseCase\IniciarAtivacaoDoisFatoresUseCase;
use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Profile\Controller\DuasEtapasDoPerfilController;
use App\Tests\Auth\Cenario\ContaComDuasEtapas;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * As rotas JSON da verificação em duas etapas nas Configurações (spec duas-etapas, "Rotas" e "Sessões ao ativar ou
 * desativar"): ativar em dois passos, desativar e gerar códigos com o código atual, o corte das outras sessões e do
 * "Manter conectado", e nada do segredo na auditoria.
 */
#[CoversClass(DuasEtapasDoPerfilController::class)]
#[CoversClass(IniciarAtivacaoDoisFatoresUseCase::class)]
#[CoversClass(ConfirmarAtivacaoDoisFatoresUseCase::class)]
#[CoversClass(DesativarDoisFatoresUseCase::class)]
#[CoversClass(GerarCodigosDeRecuperacaoUseCase::class)]
final class DuasEtapasDoPerfilControllerTest extends JusPrimeWebTestCase
{
    use ContaComDuasEtapas;

    private const ROTA = '/perfil/seguranca/duas-etapas';

    #[TestDox('Ativar: o passo 1 devolve chave, endereço e nome da conta; o código certo liga e devolve 8 códigos')]
    public function testAtivarEmDoisPassos(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);

        $inicio = $this->postar($client, '/ativacao');
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $inicio['chave']);
        self::assertSame('BlueJus: ' . $user->getEmail(), $inicio['nomeDaConta']);
        self::assertStringStartsWith('otpauth://totp/BlueJus:', $inicio['endereco']);
        self::assertFalse($this->recarregar($user)->temDoisFatores(), 'o passo 1 ainda não liga');

        $this->segredo = $inicio['chave'];
        $this->postar($client, '/ativacao/confirmar', ['codigo' => $this->codigoErrado()]);
        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->recarregar($user)->temDoisFatores());

        $fim = $this->postar($client, '/ativacao/confirmar', ['codigo' => $this->codigo(0, $inicio['chave'])]);
        self::assertResponseIsSuccessful();
        self::assertCount(8, $fim['codigosDeRecuperacao']);
        self::assertTrue($this->recarregar($user)->temDoisFatores());
        self::assertEmailCount(1);
        self::assertEmailSubjectContains(self::getMailerMessage(), 'Aviso de segurança do BlueJus');
        self::assertStringContainsString('foi ativada', (string) self::getMailerMessage()?->getHtmlBody());
    }

    #[TestDox('Ativar apaga as séries de "Manter conectado" e corta as outras sessões; esta continua')]
    public function testAtivarApagaSeriesEMantemEstaSessao(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client, manter: true);
        self::assertSame(1, $this->series($user));

        $chave = $this->postar($client, '/ativacao')['chave'];
        $this->postar($client, '/ativacao/confirmar', ['codigo' => $this->codigo(0, $chave)]);

        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->series($user));
        self::assertNotNull($this->recarregar($user)->getSessoesEncerradasEm(), 'as outras sessões caem no corte');
        self::assertTrue($this->logado($client), 'quem ativou segue conectado');
    }

    #[TestDox('Ativar de novo com a verificação ligada é recusado (409)')]
    public function testAtivarComVerificacaoLigada(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->ligarDuasEtapas($this->recarregar($user));

        $recusa = $this->postar($client, '/ativacao');

        self::assertResponseStatusCodeSame(409);
        self::assertTrue($recusa['estado']['ativa'], 'a tela atrasada se corrige com o estado de agora');
        self::assertSame(8, $recusa['estado']['restantes']);
        self::assertSame($this->recarregar($user)->getDoisFatoresAtivadoEm()?->format(\DATE_ATOM), $recusa['estado']['ativadaEm']);
    }

    #[TestDox('Desativar o que outra aba já desativou: 409 com o estado desligado')]
    public function testDesativarSemVerificacao(): void
    {
        $client = $this->cliente();
        $this->entrarSemVerificacao($client);

        $recusa = $this->postar($client, '/desativar', ['codigo' => '123456']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(['ativa' => false, 'ativadaEm' => null, 'restantes' => 0, 'forma' => 'aplicativo'], $recusa['estado']);
    }

    #[TestDox('Campo de recuperação enviado vazio: a recusa fala do código de recuperação')]
    public function testRecuperacaoVazia(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->ligarDuasEtapas($this->recarregar($user));

        self::assertSame('Código de recuperação não confere ou já foi usado.', $this->postar($client, '/desativar', ['recuperacao' => ''])['erro']);
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('Desativar exige o código atual: errado não muda nada; certo desliga, apaga as séries e avisa')]
    public function testDesativarExigeOCodigo(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client, manter: true);
        $this->ligarDuasEtapas($this->recarregar($user));

        $this->postar($client, '/desativar', ['codigo' => $this->codigoErrado()]);
        self::assertResponseStatusCodeSame(422);
        self::assertTrue($this->recarregar($user)->temDoisFatores());
        self::assertSame(1, $this->series($user), 'código errado não apaga as séries');

        $this->postar($client, '/desativar', ['codigo' => $this->codigo()]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->recarregar($user)->temDoisFatores());
        self::assertSame(0, $this->series($user));
        self::assertEmailCount(1);
        self::assertTrue($this->logado($client));
    }

    #[TestDox('Gerar códigos exige o código atual; os novos substituem os antigos')]
    public function testGerarCodigosExigeOCodigo(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->ligarDuasEtapas($this->recarregar($user));
        $antigos = $this->recuperacao;

        $this->postar($client, '/codigos', ['codigo' => $this->codigoErrado()]);
        self::assertResponseStatusCodeSame(422);

        $novos = $this->postar($client, '/codigos', ['codigo' => $this->codigo()])['codigosDeRecuperacao'];
        self::assertResponseIsSuccessful();
        self::assertCount(8, $novos);
        self::assertSame([], array_intersect($antigos, $novos));
        self::assertSame(8, $this->recarregar($user)->quantosCodigosDeRecuperacao());
        self::assertEmailCount(1);
    }

    #[TestDox('Quem está sem o celular desativa e gera códigos com um de recuperação; o já usado não vale')]
    public function testCodigoDeRecuperacaoConfirmaAMudanca(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->ligarDuasEtapas($this->recarregar($user));
        $antigo = $this->recuperacao[0];

        $novos = $this->postar($client, '/codigos', ['recuperacao' => strtolower($antigo)])['codigosDeRecuperacao'];
        self::assertResponseIsSuccessful();
        self::assertCount(8, $novos);

        $recusa = $this->postar($client, '/desativar', ['recuperacao' => $antigo]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Código de recuperação não confere ou já foi usado.', $recusa['erro']);
        self::assertTrue($this->recarregar($user)->temDoisFatores());
        self::assertSame(8, $this->recarregar($user)->quantosCodigosDeRecuperacao());

        $this->postar($client, '/desativar', ['recuperacao' => $novos[0]]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->recarregar($user)->temDoisFatores());
        $linha = $this->em()->getRepository(AuditLog::class)->findOneBy(['action' => TrilhaDosDoisFatores::DESATIVOU, 'actorUserId' => $user->getId()]);
        self::assertSame('recuperacao', $linha?->getChanges()['codigo'] ?? null, 'a trilha diz como a pessoa confirmou');
    }

    #[TestDox('Sem o token CSRF do cabeçalho, nada acontece (403)')]
    public function testSemToken(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);

        $client->request('POST', self::ROTA . '/ativacao', [], [], ['HTTP_X_CSRF_TOKEN' => 'falso', 'CONTENT_TYPE' => 'application/json'], '{}');

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->recarregar($user)->getDoisFatoresSegredo());
    }

    #[TestDox('A auditoria registra ativou e gerou códigos, nunca o segredo, o passo ou os resumos')]
    public function testNadaDoSegredoNaAuditoria(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $chave = $this->postar($client, '/ativacao')['chave'];
        $this->postar($client, '/ativacao/confirmar', ['codigo' => $this->codigo(0, $chave)]);
        $this->segredo = $chave;
        $this->postar($client, '/codigos', ['codigo' => $this->codigo(1)]);
        self::assertResponseIsSuccessful();

        $linhas = static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT action, changes FROM audit_log WHERE entity_class = ? AND entity_id = ?',
            [User::class, (string) $user->getId()],
        );
        $acoes = array_column($linhas, 'action');
        self::assertContains('df_ativou', $acoes);
        self::assertContains('df_codigos', $acoes);
        $tudo = json_encode($linhas, \JSON_THROW_ON_ERROR);
        $guardado = $this->recarregar($user);
        foreach (['doisFatoresSegredo', 'doisFatoresUltimoPasso', 'codigosDeRecuperacao', $chave, (string) $guardado->getDoisFatoresSegredo()] as $proibido) {
            self::assertStringNotContainsString($proibido, $tudo);
        }
    }

    private function entrarSemVerificacao(KernelBrowser $client, bool $manter = false): User
    {
        $user = $this->conta(false);
        $this->entrarComSenha($client, $user, $manter);
        self::assertSame('/login/entrando', $this->destino($client));
        $this->marcarTermosAceitos($client);

        return $user;
    }

    /**
     * @param array<string, string> $corpo
     *
     * @return array<string, mixed>
     */
    private function postar(KernelBrowser $client, string $caminho, array $corpo = []): array
    {
        $client->request('POST', self::ROTA . $caminho, [], [], [
            'HTTP_X_CSRF_TOKEN' => $this->token($client, 'ajax'),
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode($corpo));
        $dados = json_decode((string) $client->getResponse()->getContent(), true);

        return \is_array($dados) ? $dados : [];
    }

    private function recarregar(User $user): User
    {
        $this->em()->clear();
        $recarregado = $this->em()->find(User::class, $user->getId());
        \assert($recarregado instanceof User);

        return $recarregado;
    }
}
