<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\MotivoDaFalhaDoEnvio;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks as Historico;
use App\Voto\Service\SituacaoDoEnvioPorUnidade;
use App\Voto\UseCase\EnfileirarEnvioDosLinksUseCase;
use App\Voto\UseCase\ObterAndamentoDoEnvioDeLinksUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * A situação do e-mail de cada unidade (pedido do dono em 16/12): lida do histórico, mostrada na lista com o motivo da
 * falha, com o filtro "ainda não recebeu o acesso" e o "Reenviar só as falhas". Nunca "entregue" nem "aberto".
 */
#[CoversClass(SituacaoDoEnvioPorUnidade::class)]
#[CoversClass(Historico::class)]
#[CoversClass(EnfileirarEnvioDosLinksUseCase::class)]
#[Group('voto')]
final class SituacaoDoEnvioPorUnidadeTest extends JusPrimeWebTestCase
{
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private KernelBrowser $client;
    private Historico $historico;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->prepararEscritorioDoVoto();
        $this->historico = static::getContainer()->get(Historico::class);
    }

    #[TestDox('Na fila, tentando de novo, falhou, enviado e reenviado saem do histórico; endereço inválido e desistência levam o motivo')]
    public function testSituacoes(): void
    {
        $a = $this->assembleia();
        $u = [];
        foreach (['fila', 'tentando', 'desistiu', 'recusado', 'enviado', 'reenviado', 'reenvio_falhou', 'fora'] as $nome) {
            $u[$nome] = $this->unidade($a, $nome);
        }
        $ids = array_map(static fn (UnidadeDaAssembleia $x): int => (int) $x->getId(), $u);
        $this->historico->solicitou((int) $a->getTenant()->getId(), $a, null, array_values(array_diff_key($ids, ['fora' => 1])));
        $this->em->flush();
        $this->linha($u['tentando'], Historico::FALHOU, motivo: MotivoDaFalhaDoEnvio::Ocupado);
        $this->linha($u['desistiu'], Historico::FALHOU, motivo: MotivoDaFalhaDoEnvio::Recusada);
        $this->linha($u['desistiu'], Historico::DESISTIU);
        $this->linha($u['recusado'], Historico::RECUSADO);
        foreach (['enviado', 'reenviado', 'reenvio_falhou'] as $nome) {
            $this->linha($u[$nome], Historico::ENVIADO);
            $u[$nome]->registrarEnvioDoLink();
        }
        $this->linha($u['reenviado'], Historico::ENVIADO, Historico::MODO_REENVIO);
        $this->linha($u['reenvio_falhou'], Historico::FALHOU, Historico::MODO_REENVIO, MotivoDaFalhaDoEnvio::SemConexao);

        self::assertSame([
            'fila' => ['na_fila', null],
            'tentando' => ['tentando', 'ocupado'],
            'desistiu' => ['falhou', 'recusada'],
            'recusado' => ['falhou', 'endereco_invalido'],
            'enviado' => ['enviado', null],
            'reenviado' => ['reenviado', null],
            'reenvio_falhou' => ['enviado', 'sem_conexao'],
            'fora' => ['nao_enviado', null],
        ], $this->situacoes($a, $u));
    }

    #[TestDox('Sem resultado há 10 minutos: quem está na fila aparece "sem andamento"; inapta não tem situação; sem e-mail é dito')]
    public function testParadaInaptaESemEmail(): void
    {
        $a = $this->assembleia();
        $fila = $this->unidade($a, 'fila');
        $sem = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'identificacao' => 'sem', 'email' => null])->_real();
        $inapta = UnidadeDaAssembleiaFactory::new()->inapta()->create(['assembleia' => $a, 'identificacao' => 'inapta', 'email' => 'i@exemplo.com'])->_real();
        $this->historico->solicitou((int) $a->getTenant()->getId(), $a, null, [(int) $fila->getId()]);
        $this->em->flush();
        $this->em->getConnection()->executeStatement("UPDATE audit_log SET created_at = created_at - interval '11 minutes' WHERE action = ?", [Historico::ACAO]);

        self::assertSame(['fila' => ['fila_parada', null], 'sem' => ['sem_email', null], 'inapta' => null], $this->situacoes($a, ['fila' => $fila, 'sem' => $sem, 'inapta' => $inapta]));
    }

    #[TestDox('E-mail trocado ou link novo recomeça a conta: a falha e o envio de antes não valem para o endereço novo')]
    public function testRecomeca(): void
    {
        $a = $this->assembleia();
        $falhou = $this->unidade($a, 'falhou');
        $enviado = $this->unidade($a, 'enviado');
        $this->linha($falhou, Historico::RECUSADO, motivo: MotivoDaFalhaDoEnvio::EnderecoInvalido);
        $this->linha($falhou, Historico::EMAIL_TROCADO, Historico::MODO_EMAIL_TROCADO);
        $this->linha($enviado, Historico::ENVIADO);
        $this->linha($enviado, Historico::NOVO_LINK, Historico::MODO_NOVO_LINK);
        self::assertSame(['falhou' => ['nao_enviado', null], 'enviado' => ['nao_enviado', null]], $this->situacoes($a, ['falhou' => $falhou, 'enviado' => $enviado]));

        $this->linha($enviado, Historico::ENVIADO, Historico::MODO_REENVIO);
        $enviado->registrarEnvioDoLink();
        self::assertSame(['enviado', null], $this->situacoes($a, ['enviado' => $enviado])['enviado'], 'primeira vez do link novo, não é reenvio');
    }

    #[TestDox('Rodada antiga, sem a lista de unidades: ninguém é dado como "na fila"')]
    public function testRodadaAntiga(): void
    {
        $a = $this->assembleia();
        $u = $this->unidade($a, 'u');
        $this->historico->solicitou((int) $a->getTenant()->getId(), $a, null, [(int) $u->getId()]);
        $this->em->flush();
        $this->em->getConnection()->executeStatement("UPDATE audit_log SET changes = (changes::jsonb - 'unidades')::json WHERE action = ?", [Historico::ACAO]);

        self::assertSame(['nao_enviado', null], $this->situacoes($a, ['u' => $u])['u']);
        $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/unidades/andamento-do-envio');
        self::assertResponseStatusCodeSame(302, 'sem login');
        $this->logarComTenant($this->client, $this->colega(), $this->escritorio);
        $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/unidades/andamento-do-envio');
        self::assertSame(1, json_decode((string) $this->client->getResponse()->getContent(), true)['restantes']);
    }

    #[TestDox('Tela: selo, motivo e filtro; "Reenviar só as falhas" enfileira só quem falhou e tem conserto; nunca "entregue" nem "aberto"')]
    public function testTelaEReenvioDasFalhas(): void
    {
        $a = $this->assembleia();
        $falhou = $this->unidade($a, 'FALHOU');
        $recusado = $this->unidade($a, 'RECUSADO');
        $pendente = $this->unidade($a, 'PENDENTE');
        $enviado = $this->unidade($a, 'ENVIADO');
        $enviado->registrarEnvioDoLink();
        $this->linha($enviado, Historico::ENVIADO);
        $this->linha($falhou, Historico::FALHOU, Historico::MODO_REENVIO, MotivoDaFalhaDoEnvio::Recusada);
        $this->linha($recusado, Historico::RECUSADO, motivo: MotivoDaFalhaDoEnvio::EnderecoInvalido);
        $this->logarComTenant($this->client, $this->colega(), $this->escritorio);

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/unidades');
        $selo = static fn (UnidadeDaAssembleia $u): string => trim($tela->filter('#unidade-' . $u->getId() . ' .voto-unidade-dados > [data-voto-envio-situacao]')->text());
        self::assertSame(['Falhou', 'Falhou', 'Ainda não enviado', 'Enviado ao servidor de e-mail'], array_map($selo, [$falhou, $recusado, $pendente, $enviado]));
        self::assertStringContainsString('o servidor de e-mail recusou a mensagem', $tela->filter('#unidade-' . $falhou->getId() . ' [data-voto-envio-motivo]')->text());
        self::assertStringContainsString('Corrija o e-mail', $tela->filter('#unidade-' . $recusado->getId() . ' [data-voto-envio-motivo]')->text());
        self::assertCount(3, $tela->filter('.voto-unidade[data-voto-sem-acesso]'));
        self::assertCount(0, $tela->filter('#unidade-' . $enviado->getId() . '[data-voto-sem-acesso]'));
        self::assertStringContainsString('ainda não recebeu o acesso (3)', $tela->filter('.voto-filtro-acesso')->text());
        self::assertCount(1, $tela->filter('[data-voto-envio-limite]'));
        self::assertDoesNotMatchRegularExpression('/\b(entregue|aberto)\b/iu', $tela->filter('.voto-links')->text());

        $janela = $tela->filter('#janela-reenviar-falhas');
        self::assertSame('Reenviar para 1 pessoa?', trim($janela->filter('.vModCorpo > b')->text()));
        $this->client->submit($janela->filter('button[type=submit]')->form());

        self::assertResponseRedirects('/voto/assembleias/' . $a->getId() . '/unidades?acompanhar=1');
        self::assertEmailCount(0);
        self::assertSame([(int) $falhou->getId()], $this->naFila());
        $tela = $this->client->followRedirect();
        self::assertSame('na_fila', $tela->filter('#unidade-' . $falhou->getId() . ' [data-voto-envio-situacao]')->attr('data-voto-envio-situacao'));
        self::assertCount(0, $tela->filter('#janela-reenviar-falhas'), 'sem falha para repetir, o botão some');
    }

    #[TestDox('Rodadas sobrepostas: vale a mais nova de cada unidade; "só as falhas" não tira da fila quem ainda espera a rodada anterior')]
    public function testRodadasSobrepostas(): void
    {
        $a = $this->assembleia();
        $u = ['falhou' => $this->unidade($a, 'falhou'), 'espera' => $this->unidade($a, 'espera')];
        $enfileirar = static::getContainer()->get(EnfileirarEnvioDosLinksUseCase::class);
        $enfileirar->executar($this->escritorio, (int) $a->getId());
        $this->linha($u['falhou'], Historico::FALHOU, motivo: MotivoDaFalhaDoEnvio::Ocupado);
        $this->linha($u['falhou'], Historico::DESISTIU);
        self::assertSame(['falhou' => ['falhou', 'ocupado'], 'espera' => ['na_fila', null]], $this->situacoes($a, $u));

        self::assertSame(1, $enfileirar->executar($this->escritorio, (int) $a->getId(), null, soFalhas: true));
        self::assertSame(['falhou' => ['na_fila', null], 'espera' => ['na_fila', null]], $this->situacoes($a, $u));

        // O que sai da rodada anterior não conta no andamento desta.
        $this->linha($u['espera'], Historico::ENVIADO);
        $u['espera']->registrarEnvioDoLink();
        $this->em->flush();
        $andamento = static::getContainer()->get(ObterAndamentoDoEnvioDeLinksUseCase::class)->executar($this->escritorio, (int) $a->getId());
        self::assertSame([1, 0, false, 1], [$andamento->total, $andamento->enviados, $andamento->concluido, $andamento->restantes]);

        $this->linha($u['falhou'], Historico::EMAIL_TROCADO, Historico::MODO_EMAIL_TROCADO);
        self::assertSame(['na_fila', null], $this->situacoes($a, $u)['falhou'], 'a mensagem na fila ainda vai sair, para o endereço novo');
    }

    #[TestDox('"Reenviar só as falhas" com falha de verdade: CSRF errado, auditoria (só visualiza) e outro escritório não enfileiram nada')]
    public function testReenvioSemPermissao(): void
    {
        $a = $this->assembleia();
        $this->linha($this->unidade($a, 'U'), Historico::DESISTIU);
        $url = '/voto/assembleias/' . $a->getId() . '/unidades/reenviar-falhas';
        $colega = $this->colega();
        $this->logarComTenant($this->client, $colega, $this->escritorio);
        $tela = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/unidades');
        $token = (string) $tela->filter('#janela-reenviar-falhas input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, ['_token' => 'errado']);
        self::assertSame([], $this->naFila(), 'CSRF errado');

        $outro = AssembleiaFactory::new()->publicada()->create()->_real();
        $sessao = $this->client->getSession();
        $sessao->set('_csrf/voto_assembleia_' . $outro->getId(), 'token-da-outra');
        $sessao->save();
        $this->client->request('POST', '/voto/assembleias/' . $outro->getId() . '/unidades/reenviar-falhas', ['_token' => 'token-da-outra']);
        self::assertResponseStatusCodeSame(404);

        $auditor = $this->colega();
        $this->membro($this->em->getReference(Assembleia::class, $a->getId()), PapelNaEquipe::Auditoria, $auditor);
        $this->logarComTenant($this->client, $auditor, $this->escritorio);
        $tela = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/unidades');
        self::assertCount(0, $tela->filter('#janela-reenviar-falhas'));
        $this->client->request('POST', $url, ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->naFila());
    }

    #[TestDox('"Reenviar só as falhas" sem falha nenhuma: avisa e não enfileira nada')]
    public function testReenvioSemFalhas(): void
    {
        $a = $this->assembleia();
        $this->unidade($a, 'U');
        $this->logarComTenant($this->client, $this->colega(), $this->escritorio);
        $url = '/voto/assembleias/' . $a->getId() . '/unidades';
        $tela = $this->client->request('GET', $url);
        self::assertCount(0, $tela->filter('[data-voto-janela="#janela-reenviar-falhas"]'));
        $token = (string) $tela->filter('#janela-enviar-links input[name="_token"]')->attr('value');

        $this->client->request('POST', $url . '/reenviar-falhas', ['_token' => $token]);
        self::assertStringContainsString('Nenhum envio com falha para repetir.', $this->client->followRedirect()->filter('.voto-toast-erro')->text());
        self::assertSame([], $this->naFila());
    }

    private function assembleia(): Assembleia
    {
        $a = $this->assembleiaComUnidades('aberta');
        // As unidades do cenário padrão saem: cada teste conta só as suas.
        $this->em->getConnection()->executeStatement('DELETE FROM voto.assembleia_unidade WHERE assembleia_id = ?', [$a->getId()]);
        $id = (int) $a->getId();
        $this->em->clear();

        return static::getContainer()->get(AssembleiaRepository::class)->find($id);
    }

    private function unidade(Assembleia $a, string $nome): UnidadeDaAssembleia
    {
        return UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'identificacao' => $nome, 'email' => strtolower($nome) . '.voto@exemplo.com'])->_real();
    }

    private function linha(UnidadeDaAssembleia $u, string $resultado, string $modo = Historico::MODO_TODOS, ?MotivoDaFalhaDoEnvio $motivo = null): void
    {
        $this->historico->registrar($u, $modo, $resultado, null, $motivo);
        $this->em->flush();
    }

    /**
     * @param array<string, UnidadeDaAssembleia> $unidades
     *
     * @return array<string, array{string, string|null}|null>
     */
    private function situacoes(Assembleia $a, array $unidades): array
    {
        $this->em->flush();
        $lidas = static::getContainer()->get(SituacaoDoEnvioPorUnidade::class)->daAssembleia($a, static::getContainer()->get(UnidadeDaAssembleiaRepository::class)->listarDaAssembleia($a));

        return array_map(static function (UnidadeDaAssembleia $u) use ($lidas): ?array {
            $s = $lidas[(int) $u->getId()] ?? null;

            return null === $s ? null : [$s->estado->value, $s->motivo?->value];
        }, $unidades);
    }

    /** @return list<int> */
    private function naFila(): array
    {
        $ids = [];
        foreach (static::getContainer()->get('messenger.transport.comercial')->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof EnviarLinkDaUnidade) {
                $ids[] = $envelope->getMessage()->unidadeId;
            }
        }

        return $ids;
    }
}
