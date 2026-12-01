<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Functional;

use App\Controller\TenantController;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\JustificativaPonto;
use App\Ponto\Entity\LancamentoHorasPagas;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Abas de ponto da edição do colaborador pelo desenho 20 (pedido M8.2, etapa 2; spec
 * docs/specs/editar-colaborador-desenho-20.md): Jornada, Home Office, Batidas, Justificativas e Horas pagas com os
 * componentes do desenho (.colab-card, .sc, .st2, .sw, .dias, .g2, .tb, .vz, .rod), arranjo por filho direto, os textos
 * do desenho e o que saiu da tela antiga (painéis, botões e caixas do Bootstrap). Só a pele: os ganchos do JS (ids,
 * valores dos dias, rotas) continuam os de antes, e as regras de ponto têm os testes delas.
 */
#[CoversClass(TenantController::class)]
final class EditarColaboradorPontoTelaTest extends JusPrimeWebTestCase
{
    /** O que saiu das abas de ponto: o painel, os botões, as caixas e os avisos do Bootstrap. */
    private const ANTIGOS = '.bjp-painel, .bjp-btn, .bjp-ico, .bjp-etiqueta, .form-switch, .form-check, .form-control, .form-select, .alert, .spinner-border, .accordion, table.table, .badge';

    private KernelBrowser $client;
    private Tenant $tenant;
    private User $admin;
    private User $pessoa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();

        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório Ponto Edição ' . uniqid());
        $this->em()->persist($this->tenant);
        $this->em()->flush();

        $this->admin = $this->criarPessoa('Admin Ponto Edição', ['ROLE_SUPER_ADMIN']);
        $this->em()->persist(new UserTenant($this->admin, $this->tenant));

        $this->pessoa = $this->criarPessoa('Camila Tavares Costa');
        $vinculo = new UserTenant($this->pessoa, $this->tenant);
        $vinculo->setCodigoFuncionario('0007');
        $this->em()->persist($vinculo);
        $this->em()->flush();

        $this->logarComTenant($this->client, $this->admin, $this->tenant);
    }

    #[TestDox('Jornada: chave .sw do ponto, jornada do escritório em .info, formulário em .g2, DIAS E HORÁRIOS, total e rodapé')]
    public function testAbaJornada(): void
    {
        $tela = $this->abrir();
        $sc = $tela->filter('#editUserTabsContent > #tab-escala > section.colab-card > .sc');
        self::assertCount(1, $sc);

        $chave = $sc->filter('.sc > label.sw:first-child');
        self::assertCount(1, $chave->filter('label.sw > input.sw-caixa#registraPontoChave[type="checkbox"][role="switch"][data-url] + span.t > i'));
        self::assertSame('Registra ponto eletrônico', trim($chave->filter('label.sw > span > b')->text()));
        self::assertSame(
            'Desligada, a pessoa não bate ponto neste escritório, mesmo com a permissão do módulo de ponto.',
            trim($chave->filter('label.sw > span > .sw-dica')->text()),
        );
        self::assertCount(1, $sc->filter('.sc > label.sw + #registraPontoErro.pt-erro.d-none'));

        $resumo = $sc->filter('.sc > #escalaResumoTenant.info.d-none');
        self::assertCount(1, $resumo->filter('.info > i.bi-building:first-child + .pt-info-texto > b > #escalaResumoCargaTenant'));
        self::assertSame('A jornada abaixo vale só para esta pessoa.', trim($resumo->filter('.pt-info-texto > span:last-child')->text()));

        $form = $sc->filter('.sc > #escalaFormContainer.pt-form.d-none');
        self::assertCount(1, $form);
        self::assertSame(
            ['Vale a partir de', 'Carga horária semanal'],
            $form->filter('#escalaFormContainer > .g2 > label.f')->each(static fn (Crawler $l): string => trim((string) $l->getNode(0)?->firstChild?->textContent)),
        );
        self::assertCount(1, $form->filter('#escalaFormContainer > .g2 > label.f > input.in#escalaValeAPartirDe[type="date"] + small'));
        self::assertCount(1, $form->filter('#escalaFormContainer > .g2 > label.f > input.in#escalaCargaSemanal + small'));
        self::assertCount(1, $form->filter('#escalaFormContainer > label.sw > input.sw-caixa#escalaAlertaHabilitado'));
        self::assertSame(
            ['Nova versão da jornada', 'DIAS E HORÁRIOS'],
            $form->filter('#escalaFormContainer > .pt-cabeca > .st2')->each(static fn (Crawler $c): string => trim($c->text())),
        );
        self::assertCount(1, $form->filter('#escalaFormContainer > .pt-cabeca > button.b.pq#btnAdicionarBlocoEscala > i.bi-plus-lg'));
        self::assertCount(1, $form->filter('#escalaFormContainer > .pt-cabeca + #escalaBlocos.pt-blocos + .info.pt-info-cinza > i.bi-calculator'));
        self::assertCount(1, $form->filter('.pt-info-cinza > .pt-info-texto > b#escalaTotalAcumulado + b#escalaTotalMeta'));
        self::assertStringStartsWith('Total da jornada informada:', trim($form->filter('.pt-info-cinza > .pt-info-texto')->text()));
        self::assertSame(
            ['PERÍODO', 'CARGA SEMANAL', 'BLOCOS', ''],
            $form->filter('#escalaFormContainer > #escalaHistorico > table.tb > thead > tr > th')->each(static fn (Crawler $t): string => trim($t->text())),
        );
        self::assertCount(1, $form->filter('#escalaHistorico > table.tb > tbody#escalaHistoricoLinhas'));

        // Os dias de cada bloco são os botões .dias do desenho, com o mesmo valor das caixas de antes (1 = segunda).
        $html = (string) $this->client->getResponse()->getContent();
        foreach ([1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'] as $valor => $dia) {
            self::assertStringContainsString(sprintf('<button type="button" class="dia-check-escala" value="%d" aria-pressed="false">%s</button>', $valor, $dia), $html);
        }
        self::assertStringNotContainsString('form-check-input dia-check-escala', $html, 'as caixas de marcar dos dias saíram');

        $rodape = $tela->filter('#tab-escala > section.colab-card > .rod');
        self::assertSame(
            ['Limpar jornada personalizada', 'Voltar', 'Salvar'],
            $rodape->filter('.rod > .b')->each(static fn (Crawler $b): string => trim($b->text())),
        );
        self::assertCount(1, $rodape->filter('.rod > button.b.pg.d-none#btnLimparEscala:first-child + span.rod-vao + a.b + button.b.p#btnSalvarEscala[disabled]:last-child > i.bi-check-lg'));
        self::assertSame('/tenant/' . $this->tenant->getId() . '/users', $rodape->filter('.rod > a.b')->attr('href'));

        self::assertCount(0, $tela->filter('#tab-escala section.colab-card')->filter(self::ANTIGOS), 'componentes do desenho, nada do Bootstrap');
    }

    #[TestDox('Home Office: chave .sw, DIAS LIBERADOS com os dias .dias, vigência em .g2, datas avulsas e rodapé')]
    public function testAbaHomeOffice(): void
    {
        $tela = $this->abrir();
        $sc = $tela->filter('#editUserTabsContent > #tab-home-office > section.colab-card > .sc');

        $chave = $sc->filter('.sc > label.sw:first-child');
        self::assertCount(1, $chave->filter('label.sw > input.sw-caixa#hoAtivo[type="checkbox"][role="switch"][checked] + span.t > i'));
        self::assertSame('Home office habilitado', trim($chave->filter('label.sw > span > b')->text()));
        self::assertSame(
            'Nos dias liberados, o ponto é registrado sem exigência de localização. As batidas remotas ficam sinalizadas no espelho de ponto.',
            trim($chave->filter('label.sw > span > .sw-dica')->text()),
        );

        $form = $sc->filter('.sc > #hoForm.pt-form.d-none');
        self::assertSame('DIAS LIBERADOS', trim($form->filter('#hoForm > .st2:first-child')->text()));
        $dias = $form->filter('#hoForm > .st2 + .dias#hoDias[role="group"] > button.dia-check-ho[type="button"][aria-pressed="false"]');
        self::assertSame(['1', '2', '3', '4', '5', '6', '7'], $dias->each(static fn (Crawler $b): string => (string) $b->attr('value')));
        self::assertSame(['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'], $dias->each(static fn (Crawler $b): string => trim($b->text())));
        self::assertSame(
            ['Vigência: início (opcional)', 'Vigência: fim (opcional)'],
            $form->filter('#hoForm > .g2 > label.f')->each(static fn (Crawler $l): string => trim((string) $l->getNode(0)?->firstChild?->textContent)),
        );
        self::assertCount(1, $form->filter('#hoForm > .g2 > label.f > input.in#hoVigInicio[type="date"]'));
        self::assertStringStartsWith('Sem datas, vale por tempo indeterminado.', trim($form->filter('#hoForm > .g2 > label.f > input.in#hoVigFim + small')->text()));
        self::assertCount(1, $form->filter('#hoForm > .pt-linha > label.f > input.in#hoDataAvulsa[type="date"]'));
        self::assertCount(1, $form->filter('#hoForm > .pt-linha > label.f + button.b#hoAddData > i.bi-plus-lg'));
        self::assertCount(1, $form->filter('#hoForm > .pt-linha + #hoDatasLista.pt-chips'));

        $rodape = $tela->filter('#tab-home-office > section.colab-card > .rod');
        self::assertSame(
            ['Remover configuração', 'Voltar', 'Salvar'],
            $rodape->filter('.rod > .b')->each(static fn (Crawler $b): string => trim($b->text())),
        );
        self::assertCount(1, $rodape->filter('.rod > button.b.pg#hoBtnLimpar:first-child + span.rod-vao + a.b + button.b.p#hoBtnSalvar:last-child > i.bi-check-lg'));

        self::assertCount(0, $tela->filter('#tab-home-office section.colab-card')->filter(self::ANTIGOS), 'componentes do desenho, nada do Bootstrap');
    }

    #[TestDox('Batidas: a folha real no .sc, com o título BATIDAS DE PONTO · MM/AAAA, rodapé Voltar e sem o "Abrir no Ponto Eletrônico"')]
    public function testAbaBatidas(): void
    {
        $tela = $this->abrir();
        $sc = $tela->filter('#editUserTabsContent > #tab-ponto > section.colab-card > .sc');
        self::assertCount(1, $sc);
        self::assertCount(1, $sc->filter('.sc > .st2:first-child'));
        self::assertCount(1, $sc->filter('.sc > section.pe-folha[data-screen-label="Folha de Ponto"]'));

        // O título da seção segue a competência que a folha mostra.
        $tituloDaFolha = trim($sc->filter('section.pe-folha > div.pe-folha-barra > span.pe-folha-titulo')->text());
        $esperado = preg_match('#- (\d{2}/\d{4})$#', $tituloDaFolha, $mes) === 1 ? 'BATIDAS DE PONTO · ' . $mes[1] : 'BATIDAS DE PONTO';
        self::assertSame($esperado, trim($sc->filter('.sc > .st2')->text()));

        $rodape = $tela->filter('#tab-ponto > section.colab-card > .rod');
        self::assertSame(['Voltar'], $rodape->filter('.rod > .b')->each(static fn (Crawler $b): string => trim($b->text())));
        self::assertCount(1, $rodape->filter('.rod > span.rod-vao:first-child + a.b:last-child > i.bi-arrow-left'));
        self::assertStringNotContainsString('Abrir no Ponto Eletrônico', $tela->filter('#tab-ponto')->text(), 'nenhuma rota abre a folha desta pessoa no Ponto Eletrônico');
    }

    #[TestDox('Justificativas: cabeçalho com Justificar falta e o vazio do desenho; com lote, tabela .tb e a análise do sistema embaixo')]
    public function testAbaJustificativas(): void
    {
        $sc = $this->abrir()->filter('#editUserTabsContent > #tab-justificativas > section.colab-card > .sc');
        self::assertSame('JUSTIFICATIVAS DE FALTA', trim($sc->filter('.sc > .pt-cabeca > .st2')->text()));
        $botao = $sc->filter('.sc > .pt-cabeca > .st2 + button.b.pq[data-bs-target="#modalAdminNovaJustificativa"]');
        self::assertSame('Justificar falta', trim($botao->text()));
        self::assertCount(1, $botao->filter('i.bi-plus-circle'));
        self::assertSame('Nenhuma justificativa registrada para esta pessoa.', trim($sc->filter('.sc > .pt-cabeca + .vz')->text()));
        self::assertCount(1, $sc->filter('.sc > .vz > i.bi-calendar-x'));

        $dia = new \DateTimeImmutable('-10 days');
        $pendente = $this->justificativa($dia, 'pendente', 'lote-tela');
        $this->justificativa($dia->modify('+1 day'), 'pendente', 'lote-tela');
        $this->justificativa($dia->modify('+2 days'), 'abonado', 'lote-outro');

        $tela = $this->abrir();
        $sc = $tela->filter('#editUserTabsContent > #tab-justificativas > section.colab-card > .sc');
        self::assertCount(0, $sc->filter('.sc > .vz'));
        $tabela = $sc->filter('.sc > table.tb.pt-just');
        self::assertSame(['DATA', 'MOTIVO', 'SITUAÇÃO'], $tabela->filter('table > thead > tr > th')->each(static fn (Crawler $t): string => trim($t->text())));
        self::assertCount(2, $tabela->filter('table > tbody'), 'um tbody por lote');

        $lote = $tabela->filter('table > tbody#batch-lote_lote-tela');
        $linha = $lote->filter('tbody > tr:first-child');
        // As datas do lote saem na ordem da lista de justificativas (a mesma de antes do desenho).
        $datas = $linha->filter('td:first-child > span.pt-datas > b')->each(static fn (Crawler $b): string => trim($b->text()));
        $esperadas = [$dia->format('d/m/Y'), $dia->modify('+1 day')->format('d/m/Y')];
        sort($datas);
        sort($esperadas);
        self::assertSame($esperadas, $datas);
        self::assertSame((string) $pendente->getLabelTipo(), trim($linha->filter('td:nth-child(2)')->text()));
        self::assertCount(1, $linha->filter('td:nth-child(3) > span.et.pt-et-pend > i.bi-hourglass-split'));

        $detalhe = $lote->filter('tbody > tr.pt-just-det > td[colspan="3"] > details.pt-det[open]');
        self::assertCount(1, $detalhe, 'o lote com dia pendente nasce aberto, como o acordeão de antes');
        self::assertSame('Atestado e análise', trim($detalhe->filter('details > summary')->text()));
        $corpo = $detalhe->filter('details > .pt-det-corpo');
        self::assertCount(1, $corpo->filter('.pt-det-corpo > form[action$="/aprovar-todos"] > button.b.pq.vd > i.bi-check-all'));
        self::assertCount(2, $corpo->filter('.pt-det-corpo > .pt-dia > .pt-acoes > form[action$="/aprovar"] > input.in.pt-in-pq[name="observacaoAnalise"] + button.b.pq.vd'));
        self::assertCount(2, $corpo->filter('.pt-det-corpo > .pt-dia > .pt-acoes > form[action$="/rejeitar"] > input.in.pt-in-pq[name="observacaoAnalise"][required] + button.b.pq.pg'));

        $outro = $tabela->filter('table > tbody#batch-lote_lote-outro');
        self::assertCount(1, $outro->filter('tr:first-child > td:nth-child(3) > span.et.pt-et-ok > i.bi-check-circle'));
        self::assertCount(1, $outro->filter('tr.pt-just-det details.pt-det:not([open])'), 'o lote já analisado nasce fechado');
        self::assertCount(1, $outro->filter('.pt-dia > .pt-acoes > form[action$="/reverter"] > button.b.pq > i.bi-arrow-counterclockwise'));

        $rodape = $tela->filter('#tab-justificativas > section.colab-card > .rod');
        self::assertSame(['Voltar'], $rodape->filter('.rod > .b')->each(static fn (Crawler $b): string => trim($b->text())));
        self::assertCount(0, $tela->filter('#tab-justificativas section.colab-card')->filter(self::ANTIGOS), 'componentes do desenho, nada do Bootstrap');
        self::assertCount(1, $tela->filter('#tab-justificativas > #modalAdminNovaJustificativa.modal'), 'a janela de lançar continua a de antes nesta etapa');
    }

    #[TestDox('Horas pagas: cabeçalho com Lançar horas pagas, vazio e nota do desenho; com lançamento, tabela .tb com editar e excluir')]
    public function testAbaHorasPagas(): void
    {
        $sc = $this->abrir()->filter('#editUserTabsContent > #tab-horas-pagas > section.colab-card > .sc');
        self::assertSame('HORAS PAGAS', trim($sc->filter('.sc > .pt-cabeca > .st2')->text()));
        $botao = $sc->filter('.sc > .pt-cabeca > .st2 + button.b.pq.vd[data-bs-target="#modalLancarHorasPagas"]');
        self::assertSame('Lançar horas pagas', trim($botao->text()));
        self::assertCount(1, $botao->filter('i.bi-plus-circle'));
        self::assertSame('Nenhum lançamento de horas pagas para esta pessoa.', trim($sc->filter('.sc > .pt-cabeca + .vz')->text()));
        self::assertSame('Horas pagas saem do banco de horas e ficam registradas na folha de ponto.', trim($sc->filter('.sc > .vz + .nota:last-child')->text()));

        $lancamento = new LancamentoHorasPagas();
        $lancamento->setTenant($this->tenant);
        $lancamento->setUser($this->pessoa);
        $lancamento->setAno(2026);
        $lancamento->setMes(10);
        $lancamento->setMinutos(-630);
        $lancamento->setMotivo('Desconto combinado');
        $lancamento->setCriadoPor($this->admin);
        $lancamento->setCriadoEm(new \DateTimeImmutable());
        $this->em()->persist($lancamento);
        $this->em()->flush();

        $tela = $this->abrir();
        $sc = $tela->filter('#editUserTabsContent > #tab-horas-pagas > section.colab-card > .sc');
        self::assertCount(0, $sc->filter('.sc > .vz'));
        self::assertSame(
            ['COMPETÊNCIA', 'HORAS', 'OBSERVAÇÃO', 'LANÇADO POR', 'QUANDO', ''],
            $sc->filter('.sc > table.tb > thead > tr > th')->each(static fn (Crawler $t): string => trim($t->text())),
        );
        $linha = $sc->filter('.sc > table.tb > tbody > tr');
        self::assertCount(1, $linha);
        self::assertSame('10/2026', trim($linha->filter('td:first-child > b')->text()));
        self::assertSame('-10h30m', trim($linha->filter('td.pt-valor > span.pt-neg')->text()));
        self::assertSame('Desconto combinado', trim($linha->filter('td.pt-motivo')->text()));
        self::assertSame('Admin Ponto Edição', trim($linha->filter('td:nth-child(4)')->text()));
        self::assertCount(1, $linha->filter(sprintf('td.tb-acao > button.b.pq[data-bs-target="#modalEditarHorasPagas%d"] > i.bi-pencil', $lancamento->getId())));
        self::assertCount(1, $linha->filter('td.tb-acao > form[action$="/excluir"] > button.b.pq.pg[type="submit"] > i.bi-trash3'));
        self::assertCount(1, $sc->filter('.sc > table.tb + .nota:last-child'));

        $rodape = $tela->filter('#tab-horas-pagas > section.colab-card > .rod');
        self::assertSame(['Voltar'], $rodape->filter('.rod > .b')->each(static fn (Crawler $b): string => trim($b->text())));
        self::assertCount(0, $tela->filter('#tab-horas-pagas section.colab-card')->filter(self::ANTIGOS), 'componentes do desenho, nada do Bootstrap');
    }

    private function abrir(): Crawler
    {
        $tela = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $this->pessoa->getId() . '/edit-role');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function justificativa(\DateTimeImmutable $dia, string $status, string $lote): JustificativaPonto
    {
        $j = new JustificativaPonto();
        $j->setUser($this->pessoa);
        $j->setTenant($this->tenant);
        $j->setData(new \DateTime($dia->format('Y-m-d')));
        $j->setStatus($status);
        $j->setTipo('atestado_medico');
        $j->setBatchId($lote);
        $this->em()->persist($j);
        $this->em()->flush();

        return $j;
    }

    /** @param list<string> $papeis */
    private function criarPessoa(string $nome, array $papeis = ['ROLE_USER']): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail('ponto_edicao_' . uniqid() . '@test.com');
        $user->setFullName($nome);
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
