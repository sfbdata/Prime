<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Ponto\Controller\CadastroFacialDoPontoController;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Service\FuncoesDoPonto;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * As rotas do cadastro facial da própria pessoa (M19.1): `POST /ponto/facial/{autorizar,recusar,excluir}`. A pessoa e
 * o escritório são os da sessão: nenhuma rota mexe no cadastro de outra pessoa nem de outro escritório, mesmo com ids
 * no corpo. A trilha do Ponto ganha cada decisão, sem dado biométrico, IP ou navegador.
 */
#[CoversClass(CadastroFacialDoPontoController::class)]
#[Group('ponto')]
final class CadastroFacialDoPontoControllerTest extends JusPrimeWebTestCase
{
    use CenarioDeJustificativaTrait;

    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $ana;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfPrevisivel();
        $this->escritorio = $this->escritorio('Escritório Facial');
        $this->ana = $this->pessoa('ana');
        $this->vincularColaborador($this->ana, $this->escritorio);
        $this->facialNoMaster(true);
    }

    #[TestDox('Sem o módulo do ponto: autorizar e recusar dão 403 antes do CSRF (token errado), e nada grava')]
    public function testSemModuloAntesDoCsrf(): void
    {
        $sem = $this->pessoa('sem_modulo');
        $this->vincular($sem, $this->escritorio, [], false);
        $this->logarComTenant($this->client, $sem, $this->escritorio);

        foreach (['autorizar', 'recusar'] as $acao) {
            $this->client->request('POST', '/ponto/facial/' . $acao, server: $this->ajax('errado'));
            self::assertResponseStatusCodeSame(403, $acao);
            self::assertSame(['erro' => CadastroFacialRecusadoException::RECUSA_SEM_MODULO], $this->json());
        }
        self::assertSame(0, $this->linhas());
    }

    #[TestDox('CSRF inválido com o módulo: 403 e nada grava')]
    public function testCsrfInvalido(): void
    {
        $this->entrar($this->ana);

        $this->client->request('POST', '/ponto/facial/autorizar', server: $this->ajax('errado'));

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->linhas());
    }

    #[TestDox('Facial desligada pelo Master ou pelo escritório: 422 com a mensagem, e nada grava')]
    public function testFacialDesligada(): void
    {
        $this->entrar($this->ana);
        $this->facialNoMaster(false);

        $this->client->request('POST', '/ponto/facial/autorizar', server: $this->ajax());
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['erro' => CadastroFacialRecusadoException::RECUSA_DESLIGADA], $this->json());

        $this->facialNoMaster(true);
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definir(FuncoesDoPonto::FACIAL, false, $this->ana, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();

        $this->client->request('POST', '/ponto/facial/autorizar', server: $this->ajax());
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->linhas());
        self::assertSame([], $this->trilha());
    }

    #[TestDox('LGPD: "Excluir meu cadastro" funciona com a facial desligada no Master, desligada no escritório e sem o módulo do ponto')]
    public function testExcluirSemprePossivel(): void
    {
        $this->semear($this->ana, $this->escritorio);
        $this->facialNoMaster(false);
        $this->entrar($this->ana);
        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertSame(['situacao' => 'sem_cadastro', 'desde' => null], $this->json());
        self::assertNull($this->linhaDe($this->ana, $this->escritorio), 'Master desligado: excluiu');

        // O pedido limpou o EntityManager: o escritório e a Ana voltam do banco antes de gravar de novo.
        $escritorio = $this->em()->find(Tenant::class, $this->escritorio->getId()) ?? self::fail('escritório sumiu');
        $ana = $this->em()->find(User::class, $this->ana->getId()) ?? self::fail('Ana sumiu');
        $this->facialNoMaster(true);
        $configuracao = new ConfiguracaoDoPonto($escritorio);
        $configuracao->definir(FuncoesDoPonto::FACIAL, false, $ana, new \DateTimeImmutable());
        $this->em()->persist($configuracao);
        $this->em()->flush();
        $this->semear($ana, $escritorio);
        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertNull($this->linhaDe($ana, $escritorio), 'escritório desligado: excluiu');

        $escritorio = $this->em()->find(Tenant::class, $this->escritorio->getId()) ?? self::fail('escritório sumiu');
        $sem = $this->pessoa('sem_modulo');
        $this->vincular($sem, $escritorio, [], false);
        $this->semear($sem, $escritorio);
        $this->logarComTenant($this->client, $sem, $escritorio);
        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax('errado'));
        self::assertResponseStatusCodeSame(403, 'sem o módulo, o CSRF continua valendo');
        self::assertNotNull($this->linhaDe($sem, $this->escritorio));
        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertNull($this->linhaDe($sem, $this->escritorio), 'sem o módulo do ponto: excluiu');

        self::assertSame(['cadastro_facial_excluido', 'cadastro_facial_excluido', 'cadastro_facial_excluido'], array_column($this->trilha(), 'acao'));
    }

    #[TestDox('Autorizar, recusar e excluir: a resposta {situacao, desde}, a linha no banco e a trilha com só o nome')]
    public function testAutorizarRecusarExcluir(): void
    {
        $this->entrar($this->ana);
        $hoje = (new \DateTimeImmutable())->format('d/m/Y');

        $this->client->request('POST', '/ponto/facial/autorizar', server: $this->ajax() + ['HTTP_USER_AGENT' => 'Navegador de teste']);
        self::assertResponseIsSuccessful();
        self::assertSame(['situacao' => 'autorizado', 'desde' => $hoje], $this->json());
        $linha = $this->linhaDe($this->ana, $this->escritorio);
        self::assertNotNull($linha);
        self::assertSame(['autorizado', 1, 'Navegador de teste', null], [$linha['situacao'], $linha['versao_texto_aceite'], $linha['navegador'], $linha['template_cifrado']]);

        $this->client->request('POST', '/ponto/facial/recusar', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertSame(['situacao' => 'recusado', 'desde' => $hoje], $this->json());
        self::assertSame('recusado', $this->linhaDe($this->ana, $this->escritorio)['situacao'] ?? null);

        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertSame(['situacao' => 'sem_cadastro', 'desde' => null], $this->json());
        self::assertNull($this->linhaDe($this->ana, $this->escritorio));

        $trilha = $this->trilha();
        self::assertSame(['facial_autorizada', 'facial_nao_autorizada', 'cadastro_facial_excluido'], array_column($trilha, 'acao'));
        foreach ($trilha as $evento) {
            self::assertSame($this->ana->getId(), $evento['autor_id']);
            self::assertSame(['colaborador_id' => $this->ana->getId(), 'colaborador' => 'Pessoa ana'], json_decode((string) $evento['detalhe'], true), 'sem template, IP nem navegador');
        }

        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax());
        self::assertResponseIsSuccessful();
        self::assertCount(3, $this->trilha(), 'excluir sem cadastro não grava evento');
    }

    #[TestDox('Isolamento: a Ana só mexe no próprio cadastro do escritório da sessão; o dela em outro escritório e o do Bruno ficam, mesmo com ids no corpo')]
    public function testIsolamentoEntrePessoasEEscritorios(): void
    {
        $outro = $this->escritorio('Outro Escritório');
        $this->vincularColaborador($this->ana, $outro);
        $bruno = $this->pessoa('bruno');
        $this->vincularColaborador($bruno, $this->escritorio);
        $this->semear($this->ana, $outro);
        $this->semear($bruno, $this->escritorio);
        $this->entrar($this->ana);
        $corpo = json_encode(['tenant' => $outro->getId(), 'user' => $bruno->getId(), 'pessoa' => $bruno->getId()], \JSON_THROW_ON_ERROR);

        $this->client->request('POST', '/ponto/facial/recusar', server: $this->ajax(), content: $corpo);
        self::assertResponseIsSuccessful();
        self::assertSame('recusado', $this->linhaDe($this->ana, $this->escritorio)['situacao'] ?? null);
        self::assertSame('autorizado', $this->linhaDe($this->ana, $outro)['situacao'] ?? null, 'o cadastro da Ana no outro escritório não muda');
        self::assertSame('autorizado', $this->linhaDe($bruno, $this->escritorio)['situacao'] ?? null, 'o do Bruno não muda');

        $this->client->request('POST', '/ponto/facial/excluir', server: $this->ajax(), content: $corpo);
        self::assertResponseIsSuccessful();
        self::assertNull($this->linhaDe($this->ana, $this->escritorio));
        self::assertNotNull($this->linhaDe($this->ana, $outro)['template_cifrado'] ?? null, 'o template do outro escritório fica');
        self::assertNotNull($this->linhaDe($bruno, $this->escritorio));
        self::assertSame([], $this->trilha($outro), 'a trilha do outro escritório não ganha evento');
    }

    private function semear(User $pessoa, Tenant $escritorio): void
    {
        $cadastro = CadastroFacialDoPonto::autorizado($escritorio, $pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $cadastro->gravarTemplate('template-de-teste', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->em()->persist($cadastro);
        $this->em()->flush();
    }

    private function facialNoMaster(bool $ligada): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => FuncoesDoPonto::FACIAL]) ?? new RecursoEstado(FuncoesDoPonto::FACIAL);
        $ligada ? $estado->reativar(null, new \DateTimeImmutable()) : $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
    }

    private function entrar(User $quem): void
    {
        $this->logarComTenant($this->client, $quem, $this->escritorio);
    }

    /** @return array<string, string> */
    private function ajax(string $token = 'TOKEN_ajax'): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token];
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function linhas(): int
    {
        return (int) $this->emSemFiltro()->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_cadastro_facial');
    }

    /** @return array<string, mixed>|null */
    private function linhaDe(User $pessoa, Tenant $escritorio): ?array
    {
        $linha = $this->emSemFiltro()->getConnection()->fetchAssociative('SELECT * FROM ponto_cadastro_facial WHERE tenant_id = ? AND user_id = ?', [$escritorio->getId(), $pessoa->getId()]);

        return $linha === false ? null : $linha;
    }

    /** @return list<array<string, mixed>> */
    private function trilha(?Tenant $escritorio = null): array
    {
        return $this->emSemFiltro()->getConnection()->fetchAllAssociative('SELECT acao, autor_id, detalhe FROM ponto_auditoria WHERE tenant_id = ? ORDER BY sequencia', [($escritorio ?? $this->escritorio)->getId()]);
    }
}
