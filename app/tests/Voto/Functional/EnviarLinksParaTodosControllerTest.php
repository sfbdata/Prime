<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Entity\RecursoEstado;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\UnidadesDaAssembleiaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\UseCase\EnfileirarEnvioDosLinksUseCase;
use App\Voto\UseCase\ObterAndamentoDoEnvioDeLinksUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Enviar links por e-mail" para todas as unidades de uma vez, pela tela (spec voto-enviar-todos, 16/12): o clique só
 * enfileira (uma mensagem por unidade pendente), a rota de andamento é só leitura e sem dado pessoal, e as travas de
 * sempre (liberação, CSRF, escritório) continuam.
 */
#[CoversClass(UnidadesDaAssembleiaController::class)]
#[CoversClass(EnfileirarEnvioDosLinksUseCase::class)]
#[CoversClass(ObterAndamentoDoEnvioDeLinksUseCase::class)]
#[Group('voto')]
final class EnviarLinksParaTodosControllerTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = TenantFactory::createOne(['name' => 'Condomínio do Envio ' . uniqid()])->_real();
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto']);
        if (null !== $estado) {
            $estado->reativar(null, new \DateTimeImmutable());
        }
        $liberacao = new LiberacaoDoVoto($this->escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();
        $this->logarComTenant($this->client, $this->usuario(), $this->escritorio);
    }

    #[TestDox('Um clique enfileira TODAS as unidades pendentes (107), uma mensagem por unidade, sem mandar e-mail na requisição')]
    public function testEnfileiraTodas(): void
    {
        $assembleia = $this->assembleiaComUnidades(107);
        $a = (int) $assembleia->getId();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => 'SEM', 'email' => null]);
        UnidadeDaAssembleiaFactory::new()->inapta()->create(['assembleia' => $assembleia, 'identificacao' => 'INA', 'email' => 'inapta.voto@exemplo.com']);
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => 'JA', 'email' => 'ja.voto@exemplo.com', 'linkEnviadoEm' => new \DateTimeImmutable('-1 hour')]);

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        self::assertSame('Enviar para 107 pessoas?', trim($tela->filter('#janela-enviar-links .vModCorpo > b')->text()));
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());

        self::assertResponseRedirects('/voto/assembleias/' . $a . '/unidades?acompanhar=1');
        self::assertEmailCount(0);
        $mensagens = $this->mensagensNaFila();
        self::assertCount(107, $mensagens);
        $ids = array_map(static fn (EnviarLinkDaUnidade $m): int => $m->unidadeId, $mensagens);
        self::assertCount(107, array_unique($ids), 'uma por unidade');
        foreach ($mensagens as $m) {
            self::assertSame((int) $this->escritorio->getId(), $m->tenantId);
            self::assertSame($a, $m->assembleiaId);
            self::assertNotNull($m->solicitanteId);
        }
        $pendentes = array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM voto.assembleia_unidade WHERE assembleia_id = ? AND link_enviado_em IS NULL AND apta AND COALESCE(email, \'\') <> \'\'',
            [$a],
        ));
        self::assertEqualsCanonicalizing($pendentes, $ids);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = ? AND link_enviado_em IS NOT NULL AND identificacao <> \'JA\'', [$a]), 'pendente continua pendente enquanto o worker não rodar');
    }

    #[TestDox('Andamento: com o worker parado diz 0 de N e não terminou; a rota é só números e a tela mostra a faixa de andamento')]
    public function testAndamentoSemWorker(): void
    {
        $assembleia = $this->assembleiaComUnidades(5);
        $a = (int) $assembleia->getId();
        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());

        $tela = $this->client->followRedirect();
        $faixa = $tela->filter('.voto-links > .voto-acoes + .voto-envio-andamento[data-voto-envio]');
        self::assertCount(1, $faixa);
        self::assertSame('1', $faixa->attr('data-acompanhar'));
        self::assertSame('Enviando: {enviados} de {total}', $faixa->attr('data-t-enviando'));
        self::assertSame('/voto/assembleias/' . $a . '/unidades/andamento-do-envio', $faixa->attr('data-url'));

        $this->client->request('GET', $faixa->attr('data-url'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(['existe' => true, 'total' => 5, 'enviados' => 0, 'falhas' => 0, 'concluido' => false, 'faltam' => 5, 'parado' => false, 'restantes' => 5], $this->json());
        self::assertSame(5, $this->contarPendentes($a), 'nenhuma unidade foi marcada como enviada');
    }

    #[TestDox('Andamento: conta "Enviando: 2 de 3", termina quando todas têm resultado e a falha aparece; não vaza dado pessoal')]
    public function testAndamentoConta(): void
    {
        $assembleia = $this->assembleiaComUnidades(3);
        $a = (int) $assembleia->getId();
        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/andamento-do-envio');
        self::assertSame(['existe' => false, 'total' => 0, 'enviados' => 0, 'falhas' => 0, 'concluido' => true, 'faltam' => 3, 'parado' => false, 'restantes' => 0], $this->json(), 'sem pedido antes');

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        $mensagens = $this->mensagensNaFila();
        $barramento = static::getContainer()->get('messenger.default_bus');
        $barramento->dispatch(new \Symfony\Component\Messenger\Envelope($mensagens[0], [new ReceivedStamp('comercial')]));
        $barramento->dispatch(new \Symfony\Component\Messenger\Envelope($mensagens[1], [new ReceivedStamp('comercial')]));

        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/andamento-do-envio');
        self::assertSame(['existe' => true, 'total' => 3, 'enviados' => 2, 'falhas' => 0, 'concluido' => false, 'faltam' => 1, 'parado' => false, 'restantes' => 1], $this->json());

        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_unidade SET email = ? WHERE id = ?', ['quebrado@@exemplo.com', $mensagens[2]->unidadeId]);
        $this->em->clear();
        $barramento->dispatch(new \Symfony\Component\Messenger\Envelope($mensagens[2], [new ReceivedStamp('comercial')]));

        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/andamento-do-envio');
        self::assertSame(['existe' => true, 'total' => 3, 'enviados' => 2, 'falhas' => 1, 'concluido' => true, 'faltam' => 1, 'parado' => false, 'restantes' => 0], $this->json());
        $bruto = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('@', $bruto);
        self::assertStringNotContainsString('votar', $bruto);
    }

    #[TestDox('Sem liberação do Voto ou com outro escritório: enviar e andamento dão 403 e 404, e nada entra na fila')]
    public function testPermissaoEOutroEscritorio(): void
    {
        $alheia = AssembleiaFactory::new()->publicada()->create()->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $alheia, 'email' => 'alheia.voto@exemplo.com']);
        $a = (int) $alheia->getId();
        $token = $this->tokenValido('voto_assembleia_' . $a);

        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/andamento-do-envio');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/voto/assembleias/' . $a . '/unidades/enviar-links', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->mensagensNaFila());

        $this->em->getConnection()->executeStatement('UPDATE voto.liberacao SET liberado = false WHERE tenant_id = ?', [$this->escritorio->getId()]);
        $propria = $this->assembleiaComUnidades(1);
        $p = (int) $propria->getId();
        $this->client->request('GET', '/voto/assembleias/' . $p . '/unidades/andamento-do-envio');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/voto/assembleias/' . $p . '/unidades/enviar-links', ['_token' => $this->tokenValido('voto_assembleia_' . $p)]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->mensagensNaFila());
    }

    #[TestDox('CSRF inválido: não enfileira nada e avisa que a sessão expirou')]
    public function testCsrfInvalido(): void
    {
        $assembleia = $this->assembleiaComUnidades(2);
        $a = (int) $assembleia->getId();

        $this->client->request('POST', '/voto/assembleias/' . $a . '/unidades/enviar-links', ['_token' => 'errado']);

        self::assertResponseRedirects();
        self::assertSame([], $this->mensagensNaFila());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ?', [HistoricoDoEnvioDeLinks::ACAO]));
    }

    #[TestDox('Sem ninguém pendente: avisa na tela e não enfileira; assembleia em rascunho também não')]
    public function testNinguemOuRascunho(): void
    {
        $assembleia = $this->assembleiaComUnidades(1);
        $a = (int) $assembleia->getId();
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_unidade SET link_enviado_em = now() WHERE assembleia_id = ?', [$a]);
        $this->client->request('POST', '/voto/assembleias/' . $a . '/unidades/enviar-links', ['_token' => $this->tokenValido('voto_assembleia_' . $a)]);
        $tela = $this->client->followRedirect();
        self::assertStringContainsString('Não há ninguém para enviar', $tela->filter('.voto-toast.voto-toast-erro')->text());
        self::assertSame([], $this->mensagensNaFila());

        $rascunho = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $rascunho, 'email' => 'rascunho.voto@exemplo.com']);
        $r = (int) $rascunho->getId();
        $this->client->request('POST', '/voto/assembleias/' . $r . '/unidades/enviar-links', ['_token' => $this->tokenValido('voto_assembleia_' . $r)]);
        $tela = $this->client->followRedirect();
        self::assertSame('Publique a assembleia antes de enviar os links.', trim($tela->filter('.voto-toast.voto-toast-erro')->text()));
        self::assertSame([], $this->mensagensNaFila());
    }

    #[TestDox('Reenviar continua na hora, com resposta na tela, e "Gerar novo link" também: os dois entram no histórico com quem pediu')]
    public function testReenviarENovoLinkNoHistorico(): void
    {
        $assembleia = $this->assembleiaComUnidades(1);
        $a = (int) $assembleia->getId();
        $unidade = $this->em->getConnection()->fetchOne('SELECT id FROM voto.assembleia_unidade WHERE assembleia_id = ?', [$a]);
        $token = $this->tokenValido('voto_assembleia_' . $a);

        $this->client->request('POST', '/voto/assembleias/' . $a . '/unidades/' . $unidade . '/reenviar', ['_token' => $token]);
        self::assertEmailCount(1);
        $tela = $this->client->followRedirect();
        self::assertSame('1 enviados. Falhas: 0. Faltam 0.', trim($tela->filter('.voto-toast')->text()));
        $this->client->request('POST', '/voto/assembleias/' . $a . '/unidades/' . $unidade . '/novo-link', ['_token' => $token]);
        self::assertResponseRedirects();

        $linhas = $this->em->getConnection()->fetchAllAssociative('SELECT changes, actor_user_id FROM audit_log WHERE action = ? AND entity_id = ? ORDER BY id', [HistoricoDoEnvioDeLinks::ACAO, (string) $unidade]);
        self::assertCount(2, $linhas);
        $primeira = json_decode((string) $linhas[0]['changes'], true);
        $segunda = json_decode((string) $linhas[1]['changes'], true);
        self::assertSame(['reenvio', 'enviado'], [$primeira['modo'], $primeira['resultado']]);
        self::assertSame(['novo_link', 'novo_link'], [$segunda['modo'], $segunda['resultado']]);
        self::assertNotNull($linhas[0]['actor_user_id']);
        self::assertNotNull($linhas[1]['actor_user_id']);
        self::assertSame(1, $this->contarPendentes($a), 'o link novo volta a pendente');
    }

    #[TestDox('Duas rodadas seguidas: a segunda vale só pelo que faltava, e a mensagem repetida da primeira não duplica nem prende o andamento')]
    public function testDuasRodadasSeguidas(): void
    {
        $assembleia = $this->assembleiaComUnidades(3);
        $a = (int) $assembleia->getId();
        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        $primeira = $this->mensagensNaFila();
        $this->entregar($primeira[0]);
        $this->entregar($primeira[1]);

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        $segunda = $this->mensagensNaFila();
        self::assertCount(1, $segunda, 'a segunda rodada enfileira só a unidade que faltava');
        $todas = [...$primeira, ...$segunda];
        $this->entregar($todas[2]);
        $this->entregar($todas[3]);

        self::assertSame(3, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = ? AND link_enviado_em IS NOT NULL', [$a]));
        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/andamento-do-envio');
        self::assertSame(['existe' => true, 'total' => 1, 'enviados' => 1, 'falhas' => 0, 'concluido' => true, 'faltam' => 0, 'parado' => false, 'restantes' => 0], $this->json());
    }

    #[TestDox('Rodada parada: 10 minutos sem resultado novo e ainda faltando unidade, o andamento diz "parado" com quantas restam')]
    public function testRodadaParada(): void
    {
        $assembleia = $this->assembleiaComUnidades(4);
        $a = (int) $assembleia->getId();
        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        $this->entregar($this->mensagensNaFila()[0]);

        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/andamento-do-envio');
        self::assertFalse($this->json()['parado'], 'recém começou');

        $this->em->getConnection()->executeStatement("UPDATE audit_log SET created_at = created_at - interval '11 minutes' WHERE action = ?", [HistoricoDoEnvioDeLinks::ACAO]);
        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/andamento-do-envio');
        $andamento = $this->json();
        self::assertTrue($andamento['parado']);
        self::assertFalse($andamento['concluido']);
        self::assertSame(3, $andamento['restantes']);
        self::assertSame(1, $andamento['enviados']);
    }

    private function entregar(EnviarLinkDaUnidade $mensagem): void
    {
        static::getContainer()->get('messenger.default_bus')->dispatch(new \Symfony\Component\Messenger\Envelope($mensagem, [new ReceivedStamp('comercial')]));
    }

    private function assembleiaComUnidades(int $quantas): Assembleia
    {
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();
        for ($i = 1; $i <= $quantas; ++$i) {
            UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => 'U' . $i, 'email' => 'u' . $i . '.voto@exemplo.com']);
        }

        return $assembleia;
    }

    /** @return list<EnviarLinkDaUnidade> */
    private function mensagensNaFila(): array
    {
        $fila = static::getContainer()->get('messenger.transport.comercial');
        $mensagens = [];
        foreach ($fila->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof EnviarLinkDaUnidade) {
                $mensagens[] = $envelope->getMessage();
            }
        }

        return $mensagens;
    }

    private function contarPendentes(int $assembleiaId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = ? AND link_enviado_em IS NULL', [$assembleiaId]);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function tokenValido(string $id): string
    {
        $sessao = $this->client->getSession();
        $sessao->set('_csrf/' . $id, 'token-de-teste-' . $id);
        $sessao->save();

        return 'token-de-teste-' . $id;
    }

    private function usuario(): User
    {
        $user = UserFactory::createOne(['fullName' => 'Síndica Teste', 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil do Voto ' . uniqid())->setIsSystem(true);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }
}
