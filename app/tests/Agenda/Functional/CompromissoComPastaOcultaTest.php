<?php

declare(strict_types=1);

namespace App\Tests\Agenda\Functional;

use App\Agenda\Controller\CompromissoController;
use App\Agenda\Entity\Evento;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\NivelDeAcesso;
use App\Pasta\Entity\Pasta;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Compromisso e pasta com cadeado: quem não vê a pasta não a liga a um compromisso pelo número (a resposta é a mesma de
 * número que não existe) e não vê o número dela no compromisso de colega. Quem vê a pasta segue igual.
 */
#[CoversClass(CompromissoController::class)]
#[Group('agenda')]
final class CompromissoComPastaOcultaTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const PERMISSOES = ['modules.agenda.view', 'modules.pastas.view', 'resources.pasta.view'];

    private User $primario;
    private User $ana;
    private Tenant $tenant;
    private Pasta $oculta;
    private Pasta $aberta;

    private function cenario(): void
    {
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->ana = $this->criarColaborador($this->tenant, 'Ana Agenda', self::PERMISSOES);
        $this->oculta = $this->criarPasta($this->tenant, 'CLIENTE RESERVADO');
        $this->aberta = $this->criarPasta($this->tenant, 'CLIENTE ABERTO');
        $this->trancar($this->oculta, $this->primario, []);
        $this->trancar($this->aberta, $this->primario, [[$this->ana, NivelDeAcesso::Visualizar]]);
    }

    /** @param array<string, mixed> $sobre @return array<string, mixed> */
    private function postar(string $url, array $sobre): array
    {
        $corpo = $sobre + [
            'titulo' => 'Reunião', 'tipo' => 'meus', 'data' => '2030-03-10', 'diaInteiro' => false, 'inicio' => '14:00', 'fim' => '15:00',
            'visibilidade' => 'equipe', 'pasta' => '', 'lembreteMinutos' => 15, 'observacao' => '',
        ];
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'], (string) json_encode($corpo));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function totalDeEventos(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM evento WHERE tenant_id = ?', [$this->tenant->getId()]);
    }

    #[Test]
    public function pastaOcultaNaoRecebeOVinculoEResponde422ComoNumeroInexistente(): void
    {
        $this->cenario();
        $this->entrar($this->ana, $this->tenant);

        $resposta = $this->postar('/agenda/compromissos/novo', ['pasta' => $this->oculta->getNup()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Pasta ' . $this->oculta->getNup() . ' não encontrada neste escritório.', $resposta['erro']);
        self::assertSame(0, $this->totalDeEventos());
    }

    #[Test]
    public function pastaQueAPessoaVeContinuaSendoLigada(): void
    {
        $this->cenario();
        $this->entrar($this->ana, $this->tenant);

        $resposta = $this->postar('/agenda/compromissos/novo', ['pasta' => $this->aberta->getNup()]);

        self::assertResponseIsSuccessful();
        $evento = $this->em()->find(Evento::class, $resposta['id']);
        self::assertSame($this->aberta->getId(), $evento->getPasta()?->getId());
    }

    #[Test]
    public function primarioLigaOCompromissoAPastaOculta(): void
    {
        $this->cenario();
        $this->entrar($this->primario, $this->tenant);

        $this->postar('/agenda/compromissos/novo', ['pasta' => $this->oculta->getNup()]);

        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function compromissoDeColegaComPastaOcultaMostraSemONumeroDaPasta(): void
    {
        $this->cenario();
        $this->entrar($this->primario, $this->tenant);
        $this->postar('/agenda/compromissos/novo', ['pasta' => $this->oculta->getNup(), 'titulo' => 'Do primário oculto']);
        $this->postar('/agenda/compromissos/novo', ['pasta' => $this->aberta->getNup(), 'titulo' => 'Do primário aberto']);

        $this->entrar($this->ana, $this->tenant);
        $this->client->request('GET', '/agenda/compromissos?de=2030-03-01&ate=2030-03-31');
        $itens = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['itens'], null, 'titulo');

        self::assertArrayHasKey('Do primário oculto', $itens, 'o compromisso continua aparecendo');
        self::assertNull($itens['Do primário oculto']['pastaNup']);
        self::assertNull($itens['Do primário oculto']['pastaId']);
        self::assertSame($this->aberta->getNup(), $itens['Do primário aberto']['pastaNup']);
    }

    #[Test]
    public function primarioVeONumeroDaPastaNoCompromisso(): void
    {
        $this->cenario();
        $this->entrar($this->primario, $this->tenant);
        $this->postar('/agenda/compromissos/novo', ['pasta' => $this->oculta->getNup(), 'titulo' => 'Do primário oculto']);

        $this->client->request('GET', '/agenda/compromissos?de=2030-03-01&ate=2030-03-31');
        $itens = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['itens'], null, 'titulo');

        self::assertSame($this->oculta->getNup(), $itens['Do primário oculto']['pastaNup']);
    }

    #[Test]
    public function quemCriouOCompromissoCancelaMesmoSoVendoAPasta(): void
    {
        $this->cenario();
        $pasta = $this->criarPasta($this->tenant, 'CLIENTE SO PARA VER');
        $leitora = $this->criarColaborador($this->tenant, 'Lia Leitora', self::PERMISSOES);
        $this->entrar($leitora, $this->tenant);
        $id = $this->postar('/agenda/compromissos/novo', ['pasta' => $pasta->getNup()])['id'];

        $this->client->request('POST', "/agenda/{$id}/cancelar", ['_token' => 'TOKEN_cancelar' . $id]);

        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame(Evento::STATUS_CANCELADO, $this->em()->find(Evento::class, $id)->getStatus());
    }

    #[Test]
    public function quemCriouOCompromissoMantemOuDesligaAPastaQueFicouOculta(): void
    {
        $this->cenario();
        $pasta = $this->criarPasta($this->tenant, 'CLIENTE DEPOIS RESERVADO');
        $this->entrar($this->ana, $this->tenant);
        $id = $this->postar('/agenda/compromissos/novo', ['pasta' => $pasta->getNup()])['id'];
        $this->trancar($this->em()->find(Pasta::class, $pasta->getId()), $this->em()->find(User::class, $this->primario->getId()), []);

        $this->postar('/agenda/compromissos/' . $id . '/salvar', ['pasta' => $pasta->getNup(), 'titulo' => 'Reunião nova']);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame($pasta->getId(), $this->em()->find(Evento::class, $id)->getPasta()?->getId());

        $this->postar('/agenda/compromissos/' . $id . '/salvar', ['pasta' => '']);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertNull($this->em()->find(Evento::class, $id)->getPasta());
    }
}
