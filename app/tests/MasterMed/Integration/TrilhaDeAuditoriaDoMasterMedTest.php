<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\MasterMed\DTO\Painel\LinhaDeAuditoriaDoPainel;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedFatoRecebido;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\AcaoDeExportacao;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\ResultadoDoFato;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Repository\AuditoriaDasExportacoesDoMedRepository;
use App\MasterMed\Service\MontadorDaTrilhaDeAuditoria;
use App\MasterMed\UseCase\MontarPainelDoMasterMedUseCase;
use App\Entity\Auth\User;
use App\Tests\Factory\Auth\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * P7a do Master Med: a trilha da aba "Segurança e auditoria", montada só do que o BlueJus guarda (ordens, conferências
 * de CRM, contas criadas e mensagens recusadas do Med). Banco real, DAMA; lida pelo caso de uso do painel.
 */
#[CoversClass(MontadorDaTrilhaDeAuditoria::class)]
#[CoversClass(MontarPainelDoMasterMedUseCase::class)]
final class TrilhaDeAuditoriaDoMasterMedTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;
    private MontarPainelDoMasterMedUseCase $useCase;
    private \DateTimeImmutable $agora;
    private int $proximoId = 900;
    private int $proximaOrdem = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->useCase = self::getContainer()->get(MontarPainelDoMasterMedUseCase::class);
        $this->agora = new \DateTimeImmutable('2026-12-15 10:00:00');
    }

    private function conta(string $nome = 'Dra. Ana Lima', SituacaoDaConta $situacao = SituacaoDaConta::Ativa, string $criadaEm = '2026-11-01'): MedConta
    {
        $id = ++$this->proximoId;
        $conta = MedConta::doRetrato(new RetratoDaConta(
            $id,
            $nome,
            'Cardiologia',
            'Brasília',
            'DF',
            ModalidadeDoAtendimento::AsDuas,
            SituacaoDaAgenda::Aberta,
            'conta' . $id . '.bluejus.com.br',
            SituacaoDoSite::ForaDoAr,
            [],
            $situacao,
            100,
            new \DateTimeImmutable($criadaEm),
            null,
        ), $this->agora, $this->agora);
        $this->em->persist($conta);

        return $conta;
    }

    private function ordem(string $tipo, ?MedConta $conta, string $pedidaEm, string $expiraEm, EstadoDaOrdem $estado = EstadoDaOrdem::Pendente, ?string $respondidaEm = null, ?string $motivo = null, string $quem = 'Ana Master'): MedOrdem
    {
        $ordem = new MedOrdem(
            sprintf('00000000-0000-4000-8000-%012d', ++$this->proximaOrdem),
            $tipo,
            $quem,
            new \DateTimeImmutable($pedidaEm),
            new \DateTimeImmutable($expiraEm),
            $conta,
            estado: $estado,
            respondidaEm: $respondidaEm === null ? null : new \DateTimeImmutable($respondidaEm),
            motivoDaRecusa: $motivo,
            resultadoVia: $respondidaEm === null ? null : ViaDoResultado::Resposta,
        );
        $this->em->persist($ordem);

        return $ordem;
    }

    private function fato(?MedConta $conta, string $recebidoEm, ResultadoDoFato $resultado = ResultadoDoFato::Recusado, string $motivo = 'assinatura_invalida'): void
    {
        $this->em->persist(new MedFatoRecebido(
            sprintf('11111111-1111-4111-8111-%012d', ++$this->proximaOrdem),
            'chave-1',
            'conta.atualizada',
            new \DateTimeImmutable($recebidoEm),
            $resultado,
            str_repeat('a', 64),
            motivo: $motivo,
            conta: $conta,
        ));
    }

    /** @return list<LinhaDeAuditoriaDoPainel> */
    private function trilha(): array
    {
        $this->em->flush();
        $this->em->clear();

        return $this->useCase->executar($this->agora)->auditoria;
    }

    /** @param list<LinhaDeAuditoriaDoPainel> $linhas @return list<string> */
    private static function acoes(array $linhas): array
    {
        return array_map(static fn (LinhaDeAuditoriaDoPainel $l): string => $l->acao, $linhas);
    }

    #[TestDox('sem nada guardado, a trilha é vazia')]
    public function testVazia(): void
    {
        self::assertSame([], $this->trilha());
    }

    #[TestDox('suspensão confirmada: o pedido (responsável do Master) e a resposta (Med BlueJus), da mais nova para a mais velha')]
    public function testSuspensaoConfirmada(): void
    {
        $this->ordem('conta.suspender', $this->conta('Dra. Ana Lima'), '2026-12-10 09:00:00', '2026-12-11 09:00:00', EstadoDaOrdem::Confirmada, '2026-12-10 09:05:00');
        $linhas = $this->trilha();

        $suspensao = array_values(array_filter($linhas, static fn (LinhaDeAuditoriaDoPainel $l): bool => $l->conta === 'Dra. Ana Lima' && $l->acao !== 'Conta criada'));
        self::assertSame(['Suspensão confirmada pelo Med', 'Suspensão pedida'], self::acoes($suspensao));
        self::assertSame(['Med BlueJus', 'Ana Master'], array_map(static fn (LinhaDeAuditoriaDoPainel $l): string => $l->responsavel, $suspensao));
        self::assertSame('2026-12-10 09:05', $suspensao[0]->quando->format('Y-m-d H:i'));
        self::assertFalse($suspensao[0]->somenteData);
    }

    #[TestDox('reativação e exclusão têm texto próprio; recusada traz o motivo traduzido e nunca o código')]
    public function testReativacaoExclusaoERecusa(): void
    {
        $conta = $this->conta('Dr. Caio');
        $this->ordem('conta.reativar', $conta, '2026-12-01 09:00:00', '2026-12-02 09:00:00');
        $this->ordem('conta.excluir', $conta, '2026-12-05 09:00:00', '2026-12-06 09:00:00', EstadoDaOrdem::Recusada, '2026-12-05 09:01:00', 'em_quarentena');
        $this->ordem('conta.suspender', $conta, '2026-12-07 09:00:00', '2026-12-08 09:00:00', EstadoDaOrdem::Recusada, '2026-12-07 09:01:00', 'codigo_que_nao_existe');
        $linhas = array_values(array_filter($this->trilha(), static fn (LinhaDeAuditoriaDoPainel $l): bool => $l->acao !== 'Conta criada'));

        self::assertContains('Reativação pedida', self::acoes($linhas));
        self::assertContains('Exclusão pedida', self::acoes($linhas));
        $recusadas = array_values(array_filter($linhas, static fn (LinhaDeAuditoriaDoPainel $l): bool => str_contains($l->acao, 'recusada')));
        self::assertSame(['Suspensão recusada pelo Med', 'Exclusão recusada pelo Med'], self::acoes($recusadas));
        self::assertSame(['motivo não informado pelo Med', 'conta em quarentena'], array_map(static fn (LinhaDeAuditoriaDoPainel $l): ?string => $l->detalhe, $recusadas));
        foreach ($linhas as $linha) {
            self::assertStringNotContainsString('em_quarentena', $linha->busca);
            self::assertStringNotContainsString('codigo_que_nao_existe', $linha->busca);
        }
    }

    #[TestDox('ordem expirada ou aberta com o prazo vencido vira "sem resposta" no instante do prazo; aberta no prazo só tem o pedido')]
    public function testSemResposta(): void
    {
        $conta = $this->conta('Dra. Bia');
        $this->ordem('conta.suspender', $conta, '2026-12-01 09:00:00', '2026-12-02 09:00:00', EstadoDaOrdem::Expirada);
        $this->ordem('conta.reativar', $conta, '2026-12-03 09:00:00', '2026-12-04 09:00:00', EstadoDaOrdem::Entregue);
        $this->ordem('conta.excluir', $conta, '2026-12-15 08:00:00', '2026-12-16 08:00:00', EstadoDaOrdem::Pendente);
        $linhas = array_values(array_filter($this->trilha(), static fn (LinhaDeAuditoriaDoPainel $l): bool => $l->acao !== 'Conta criada'));

        self::assertSame(
            ['Exclusão pedida', 'Reativação sem resposta do Med', 'Reativação pedida', 'Suspensão sem resposta do Med', 'Suspensão pedida'],
            self::acoes($linhas),
        );
        self::assertSame('Sistema', $linhas[1]->responsavel);
        self::assertSame('2026-12-04 09:00', $linhas[1]->quando->format('Y-m-d H:i'));
    }

    #[TestDox('outro tipo de ordem vira "Pedido enviado ao Med", nunca o código; sem conta: "Todas as contas" (aviso, patrocínio) ou "conta não identificada"; o aviso tem texto próprio')]
    public function testOutrosTiposESemConta(): void
    {
        $this->ordem('aviso.publicar', null, '2026-12-01 09:00:00', '2027-01-01 09:00:00', EstadoDaOrdem::Confirmada, '2026-12-01 09:01:00');
        $this->ordem('patrocinio.criar', null, '2026-12-03 09:00:00', '2027-01-01 09:00:00');
        $this->ordem('conta.suspender', null, '2026-12-05 09:00:00', '2027-01-01 09:00:00');
        $this->ordem('limite.mudar', $this->conta('Dra. Eva'), '2026-12-07 09:00:00', '2027-01-01 09:00:00');
        $linhas = array_values(array_filter($this->trilha(), static fn (LinhaDeAuditoriaDoPainel $l): bool => $l->acao !== 'Conta criada'));

        self::assertSame(
            [
                ['Pedido enviado ao Med', 'Dra. Eva'],
                ['Suspensão pedida', 'conta não identificada'],
                ['Pedido enviado ao Med', 'Todas as contas'],
                ['Aviso publicado, confirmado pelo Med', 'Todas as contas'],
                ['Aviso criado', 'Todas as contas'],
            ],
            array_map(static fn (LinhaDeAuditoriaDoPainel $l): array => [$l->acao, $l->conta], $linhas),
        );
        foreach ($linhas as $linha) {
            foreach (['aviso.', 'patrocinio.', 'limite.', 'conta.'] as $codigo) {
                self::assertStringNotContainsString($codigo, $linha->busca);
            }
        }
    }

    #[TestDox('conferência de CRM: uma linha por ato (conta, instante e quem), com os CRMs; outro instante, outra linha')]
    public function testConferencias(): void
    {
        $conta = $this->conta('Dr. Davi');
        $quem = UserFactory::createOne(['fullName' => 'Dra. Master Teste'])->_real();
        $primeiro = new \DateTimeImmutable('2026-12-02 11:00:00');
        $segundo = new \DateTimeImmutable('2026-12-09 15:30:00');
        $a = new MedInscricao($conta, 'DF', '1234', TipoDaInscricao::Principal, $this->agora, $this->agora, $this->agora, conferidaEm: $primeiro, conferidaPor: $quem);
        $b = new MedInscricao($conta, 'SP', '77', TipoDaInscricao::Secundaria, $this->agora, $this->agora, $this->agora, conferidaEm: $primeiro, conferidaPor: $quem);
        $c = new MedInscricao($conta, 'GO', '5', TipoDaInscricao::Secundaria, $this->agora, $this->agora, $this->agora, conferidaEm: $segundo, conferidaPor: $quem);
        $semConferencia = new MedInscricao($conta, 'MG', '9', TipoDaInscricao::Secundaria, $this->agora, $this->agora, $this->agora);
        foreach ([$a, $b, $c, $semConferencia] as $i) {
            $this->em->persist($i);
        }
        $linhas = array_values(array_filter($this->trilha(), static fn (LinhaDeAuditoriaDoPainel $l): bool => $l->acao === 'CRM conferido'));

        self::assertCount(2, $linhas);
        self::assertSame('CRM/GO 5', $linhas[0]->detalhe);
        self::assertSame('CRM/DF 1234 · CRM/SP 77', $linhas[1]->detalhe);
        self::assertSame('Dra. Master Teste', $linhas[1]->responsavel);
        self::assertSame('Dr. Davi', $linhas[1]->conta);
        self::assertStringNotContainsString('@', $linhas[1]->busca);
    }

    #[TestDox('exportações do painel (P10): "Dados da conta exportados", "Lista de contas exportada" e "Relatório de contas gerado", com autor, conta e quantidade; fora da janela e de outro tipo não entram')]
    public function testExportacoes(): void
    {
        $ana = $this->conta('Dra. Ana Lima');
        $eliminada = $this->conta('Dr. Eliminado', SituacaoDaConta::Eliminada);
        $marina = UserFactory::createOne(['fullName' => 'Marina Master'])->_real();
        $this->em->flush();
        $registro = self::getContainer()->get(AuditoriaDasExportacoesDoMedRepository::class);
        $registro->registrar(AcaoDeExportacao::Conta, $marina, new \DateTimeImmutable('2026-12-10 09:00:00'), idDaConta: (int) $ana->getId());
        $registro->registrar(AcaoDeExportacao::Conta, $marina, new \DateTimeImmutable('2026-12-09 09:00:00'), idDaConta: (int) $eliminada->getId());
        $registro->registrar(AcaoDeExportacao::Lista, $marina, new \DateTimeImmutable('2026-12-11 09:00:00'), linhas: 3);
        $registro->registrar(AcaoDeExportacao::Relatorio, new User(), new \DateTimeImmutable('2026-12-12 09:00:00'), linhas: 1);
        $registro->registrar(AcaoDeExportacao::Lista, $marina, new \DateTimeImmutable('2025-01-01 09:00:00'), linhas: 9);
        $exportacoes = array_values(array_filter($this->trilha(), static fn (LinhaDeAuditoriaDoPainel $l): bool => \in_array($l->acao, ['Dados da conta exportados', 'Lista de contas exportada', 'Relatório de contas gerado'], true)));

        self::assertSame(['Relatório de contas gerado', 'Lista de contas exportada', 'Dados da conta exportados', 'Dados da conta exportados'], self::acoes($exportacoes));
        self::assertSame(['Usuário não identificado', 'Marina Master', 'Marina Master', 'Marina Master'], array_map(static fn (LinhaDeAuditoriaDoPainel $l): string => $l->responsavel, $exportacoes));
        self::assertSame(['Todas as contas', 'Todas as contas', 'Dra. Ana Lima', 'Dr. Eliminado'], array_map(static fn (LinhaDeAuditoriaDoPainel $l): string => $l->conta, $exportacoes));
        self::assertSame(['1 conta(s)', '3 conta(s)', 'Portabilidade pedida pelo titular', 'Portabilidade pedida pelo titular'], array_map(static fn (LinhaDeAuditoriaDoPainel $l): ?string => $l->detalhe, $exportacoes));
        self::assertTrue($exportacoes[0]->quando > $exportacoes[1]->quando);
        self::assertFalse($exportacoes[0]->somenteData);
        self::assertStringNotContainsString('@', implode(' ', array_map(static fn (LinhaDeAuditoriaDoPainel $l): string => $l->busca, $exportacoes)));
    }

    #[TestDox('conta criada: só a data, responsável Sistema; entram também as contas que não estão mais vivas, com o nome do espelho')]
    public function testContaCriada(): void
    {
        $this->conta('Dra. Viva', SituacaoDaConta::Ativa, '2026-11-20');
        $this->conta('Dr. Eliminado', SituacaoDaConta::Eliminada, '2026-10-01');
        $linhas = $this->trilha();

        self::assertCount(2, $linhas);
        self::assertSame(['Conta criada', 'Conta criada'], self::acoes($linhas));
        self::assertSame(['Dra. Viva', 'Dr. Eliminado'], array_map(static fn (LinhaDeAuditoriaDoPainel $l): string => $l->conta, $linhas));
        self::assertTrue($linhas[0]->somenteData);
        self::assertSame('2026-11-20', $linhas[0]->quando->format('Y-m-d'));
        self::assertSame('Sistema', $linhas[0]->responsavel);
        self::assertNull($linhas[0]->detalhe);
    }

    #[TestDox('mensagem do Med recusada: texto genérico, sem o código do motivo; a aceita não entra; sem conta: "conta não identificada"')]
    public function testMensagemRecusada(): void
    {
        $this->fato(null, '2026-12-10 10:00:00');
        $this->fato(null, '2026-12-11 10:00:00', ResultadoDoFato::Aceito);
        $linhas = $this->trilha();

        self::assertCount(1, $linhas);
        self::assertSame('Mensagem do Med recusada', $linhas[0]->acao);
        self::assertSame('Sistema', $linhas[0]->responsavel);
        self::assertSame('conta não identificada', $linhas[0]->conta);
        self::assertSame('O BlueJus não aceitou uma mensagem enviada pelo Med.', $linhas[0]->detalhe);
        self::assertStringNotContainsString('assinatura_invalida', $linhas[0]->busca);
    }

    #[TestDox('janela de 12 meses: o que é mais velho fica fora; a trilha vem da mais nova para a mais velha')]
    public function testJanelaEOrdem(): void
    {
        $conta = $this->conta('Dra. Gil', SituacaoDaConta::Ativa, '2026-11-01');
        $this->conta('Dr. Antigo', SituacaoDaConta::Ativa, '2025-11-01');
        $this->ordem('conta.suspender', $conta, '2025-12-14 09:00:00', '2025-12-15 09:00:00', EstadoDaOrdem::Expirada);
        $this->ordem('conta.suspender', $conta, '2025-12-16 09:00:00', '2025-12-17 09:00:00', EstadoDaOrdem::Confirmada, '2025-12-16 09:01:00');
        $this->fato(null, '2025-11-30 10:00:00');
        $linhas = $this->trilha();

        self::assertNotContains('Dr. Antigo', array_map(static fn (LinhaDeAuditoriaDoPainel $l): string => $l->conta, $linhas));
        self::assertSame(['Conta criada', 'Suspensão confirmada pelo Med', 'Suspensão pedida'], self::acoes($linhas), 'a ordem de 14/12/2025 e a mensagem de 30/11/2025 estão fora dos 12 meses');
        $quandos = array_map(static fn (LinhaDeAuditoriaDoPainel $l): string => $l->quando->format('c'), $linhas);
        $ordenados = $quandos;
        rsort($ordenados);
        self::assertSame($ordenados, $quandos);
    }

    #[TestDox('teto: as mensagens recusadas entram no máximo 200 e não escondem as ações do Master')]
    public function testTetoDasMensagensRecusadas(): void
    {
        $conta = $this->conta('Dra. Hana', SituacaoDaConta::Ativa, '2026-01-01');
        $this->ordem('conta.suspender', $conta, '2026-06-01 09:00:00', '2026-06-02 09:00:00', EstadoDaOrdem::Confirmada, '2026-06-01 09:01:00');
        for ($i = 0; $i < 230; ++$i) {
            $this->fato(null, '2026-12-14 10:00:00');
        }
        $linhas = $this->trilha();
        $acoes = self::acoes($linhas);

        self::assertCount(200, array_filter($acoes, static fn (string $a): bool => $a === 'Mensagem do Med recusada'));
        self::assertContains('Suspensão pedida', $acoes);
        self::assertContains('Suspensão confirmada pelo Med', $acoes);
    }

    #[TestDox('teto: no máximo 1000 linhas, as mais novas')]
    public function testTetoDeMilLinhas(): void
    {
        for ($i = 0; $i < 1005; ++$i) {
            $this->conta('Conta ' . $i, SituacaoDaConta::Ativa, '2026-10-01');
        }
        $maisNova = $this->conta('Conta nova', SituacaoDaConta::Ativa, '2026-12-14');
        $linhas = $this->trilha();

        self::assertCount(MontadorDaTrilhaDeAuditoria::TETO_DE_LINHAS, $linhas);
        self::assertSame('Conta nova', $linhas[0]->conta);
        self::assertNotNull($maisNova);
    }
}
