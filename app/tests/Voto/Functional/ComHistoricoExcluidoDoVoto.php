<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\ParticipacaoNaPautaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Entity\OcorrenciaDaUnidade;
use App\Voto\Entity\OcorrenciaDaVotacao;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Entity\VotoNominal;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\OrigemDaOcorrencia;
use App\Voto\Enum\SigiloDoVoto;
use App\Voto\UseCase\ExcluirHistoricoDaAssembleiaUseCase;

/**
 * Apoio dos testes do Excluir histórico (spec voto-excluir-historico-0912): a assembleia encerrada com o dado que a
 * exclusão apaga (unidades com dado pessoal, participação, ocorrências da unidade e da votação; à parte, voto nominal e
 * mensagens do Canal com a mesa) e a exclusão pelo próprio UseCase. Quem usa declara `$em`.
 */
trait ComHistoricoExcluidoDoVoto
{
    /** Dado pessoal das unidades criadas, para varrer a trilha. */
    private const DADOS_PESSOAIS = ['Bloco Azul 1207', 'Ana Apta Silva', 'ana.apta.1207@example.invalid', '52998224725', '61988887777', 'Torre Sul 0304', 'Beto Inapto Souza'];

    /** Publicada, uma pauta encerrada com um voto (a unidade apta) e as duas ocorrências. */
    private function encerradaComHistorico(Tenant $tenant, string $titulo, ?CenarioDaAssembleia $cenario = null): Assembleia
    {
        $a = AssembleiaFactory::new(['tenant' => $tenant, 'titulo' => $titulo] + (null === $cenario ? [] : ['cenario' => $cenario]))->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'titulo' => 'Contas de ' . $titulo])->comOpcoesPadrao()->encerrada()->create()->_real();
        $ana = UnidadeDaAssembleiaFactory::createOne([
            'assembleia' => $a, 'identificacao' => 'Bloco Azul 1207', 'responsavel' => 'Ana Apta Silva',
            'email' => 'ana.apta.1207@example.invalid', 'cpf' => '52998224725', 'telefone' => '61988887777',
        ])->_real();
        $beto = UnidadeDaAssembleiaFactory::new(['assembleia' => $a, 'identificacao' => 'Torre Sul 0304', 'responsavel' => 'Beto Inapto Souza'])->inapta()->create()->_real();
        ParticipacaoNaPautaFactory::createOne(['unidade' => $ana, 'pauta' => $pauta, 'registradaEm' => new \DateTimeImmutable('-40 minutes')]);
        $this->em->persist(new OcorrenciaDaUnidade($a, $beto, 'Inadimplente', OrigemDaOcorrencia::Manual, 'Mesa', true));
        $this->em->persist(new OcorrenciaDaVotacao($a, $ana, $pauta, 'Não abriu a cédula', 'Ana Apta Silva', 'Bloco Azul 1207'));
        $this->em->flush();
        $this->em->refresh($a);

        return $a;
    }

    /**
     * Acrescenta à assembleia de {@see encerradaComHistorico()} uma pauta de voto aberto encerrada, com a participação e o
     * voto nominal da unidade apta, e duas mensagens do Canal com a mesa: a do morador (pela unidade) e a da equipe (pela
     * conta, sem unidade). Tudo isso a exclusão também apaga.
     */
    private function comVotoNominalEMensagens(Assembleia $a, User $daEquipe): void
    {
        $aberta = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'titulo' => 'Síndico de ' . $a->getTitulo(), 'sigilo' => SigiloDoVoto::Aberto])
            ->comOpcoesPadrao()->encerrada()->create()->_real();
        $ana = $a->getUnidades()->filter(static fn (UnidadeDaAssembleia $u): bool => 'Bloco Azul 1207' === $u->getIdentificacao())->first();
        self::assertInstanceOf(UnidadeDaAssembleia::class, $ana);
        $registradaEm = new \DateTimeImmutable('-30 minutes');
        ParticipacaoNaPautaFactory::createOne(['unidade' => $ana, 'pauta' => $aberta, 'registradaEm' => $registradaEm]);
        $this->em->persist(new VotoNominal($ana, $aberta, $aberta->getOpcoesDeVoto()[0], null, $ana->pesoDoVoto(), $registradaEm));
        $this->em->persist(new MensagemDaMesa($a, $aberta, $ana, null, 'Ana Apta Silva', 'Bloco Azul 1207', 'Posso mudar o voto?', new \DateTimeImmutable('-20 minutes')));
        $this->em->persist(new MensagemDaMesa($a, $aberta, null, $daEquipe, 'Comissão', null, 'A urna fecha às 20h.', new \DateTimeImmutable('-10 minutes')));
        $this->em->flush();
        $this->em->refresh($a);
    }

    private function excluirPeloUseCase(Assembleia $a, User $ator): void
    {
        static::getContainer()->get(ExcluirHistoricoDaAssembleiaUseCase::class)
            ->executar($a->getTenant(), $ator, (int) $a->getId(), 'Comissão do Teste', 'EXCLUIR');
    }

    /** @return array<string, int> as linhas de cada tabela da assembleia (as filhas e a própria) */
    private function contagens(int $assembleiaId): array
    {
        $banco = $this->em->getConnection();
        $porPauta = 'IN (SELECT id FROM voto.assembleia_pauta WHERE assembleia_id = ?)';
        $contar = static fn (string $sql): int => (int) $banco->fetchOne($sql, [$assembleiaId]);

        return [
            'assembleia' => $contar('SELECT COUNT(*) FROM voto.assembleia WHERE id = ?'),
            'pautas' => $contar('SELECT COUNT(*) FROM voto.assembleia_pauta WHERE assembleia_id = ?'),
            'opcoes' => $contar('SELECT COUNT(*) FROM voto.assembleia_opcao WHERE pauta_id ' . $porPauta),
            'participacoes' => $contar('SELECT COUNT(*) FROM voto.assembleia_participacao WHERE pauta_id ' . $porPauta),
            'votos_nominais' => $contar('SELECT COUNT(*) FROM voto.assembleia_voto_nominal WHERE pauta_id ' . $porPauta),
            'unidades' => $contar('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = ?'),
            'ocorrencias_da_unidade' => $contar('SELECT COUNT(*) FROM voto.ocorrencia_da_unidade WHERE assembleia_id = ?'),
            'ocorrencias_da_votacao' => $contar('SELECT COUNT(*) FROM voto.ocorrencia_da_votacao WHERE assembleia_id = ?'),
            'mensagens_da_mesa' => $contar('SELECT COUNT(*) FROM voto.mensagem_da_mesa WHERE assembleia_id = ?'),
        ];
    }

    /** @return array<string, mixed> o `changes` da trilha voto_exclh da assembleia ([] sem trilha) */
    private function trilhaDaExclusao(int $assembleiaId): array
    {
        $changes = $this->em->getConnection()->fetchOne(
            "SELECT changes FROM audit_log WHERE action = 'voto_exclh' AND entity_class = ? AND entity_id = ?",
            [Assembleia::class, (string) $assembleiaId],
        );

        return false === $changes ? [] : json_decode((string) $changes, true, 32, \JSON_THROW_ON_ERROR);
    }

    private function primeiraPauta(Assembleia $a): PautaDaAssembleia
    {
        $pauta = $a->getPautas()->first();
        self::assertInstanceOf(PautaDaAssembleia::class, $pauta);

        return $pauta;
    }
}
