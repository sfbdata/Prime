<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Entity\DivulgacaoNaSeccional;
use App\Master\Entity\NotaDaSeccional;
use App\Master\Entity\RecursoEstado;
use App\Master\Entity\SeccionalOab;
use App\Master\Entity\SubsecaoOab;
use App\Master\Service\RotuloDeAuditoria;
use App\MasterMed\Entity\MedConta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(RotuloDeAuditoria::class)]
final class RotuloDeAuditoriaTest extends TestCase
{
    #[TestDox('Alteração de senha mostra só o nome do campo, nunca o valor')]
    public function testNaoExpoeValor(): void
    {
        $r = RotuloDeAuditoria::traduzir('update', User::class, '{"diff":{"changes":{"password":{"from":"$2y$antigo","to":"$2y$novo"},"updatedAt":{"from":1,"to":2}}}}');

        self::assertSame('Usuário alterado', $r['acao']);
        self::assertSame('Campos alterados: senha', $r['detalhe']);
        self::assertStringNotContainsString('$2y$', $r['acao'] . $r['detalhe']);
    }

    #[TestDox('As três exportações do painel do Master Med têm rótulo legível e só a quantidade, nunca o código cru')]
    public function testExportacoesDoMasterMed(): void
    {
        $conta = RotuloDeAuditoria::traduzir('med_export', MedConta::class, null);
        $lista = RotuloDeAuditoria::traduzir('med_lista', MedConta::class, '{"linhas":7}');
        $relatorio = RotuloDeAuditoria::traduzir('med_relat', MedConta::class, '{"linhas":2}');

        self::assertSame(['acao' => 'Dados da conta exportados', 'detalhe' => 'Portabilidade pedida pelo titular'], $conta);
        self::assertSame(['acao' => 'Lista de contas exportada', 'detalhe' => '7 conta(s)'], $lista);
        self::assertSame(['acao' => 'Relatório de contas gerado', 'detalhe' => '2 conta(s)'], $relatorio);
        self::assertSame('0 conta(s)', RotuloDeAuditoria::traduzir('med_lista', MedConta::class, null)['detalhe']);
        foreach ([$conta, $lista, $relatorio] as $rotulo) {
            self::assertStringNotContainsString('med_', $rotulo['acao'] . $rotulo['detalhe']);
        }
    }

    #[TestDox('Situação da conta vira "Conta suspensa" / "Conta reativada"')]
    public function testSuspensao(): void
    {
        self::assertSame('Conta suspensa', RotuloDeAuditoria::traduzir('update', Tenant::class, '{"diff":{"changes":{"isActive":{"from":true,"to":false}}}}')['acao']);
        self::assertSame('Conta reativada', RotuloDeAuditoria::traduzir('update', Tenant::class, '{"diff":{"changes":{"isActive":{"from":false,"to":true}}}}')['acao']);
    }

    #[TestDox('Exclusão (excluidoEm + isActive=false) vira "Conta excluída", não "Conta suspensa" (C6)')]
    public function testExclusaoAntesDaSuspensao(): void
    {
        $exclusao = '{"diff":{"changes":{"isActive":{"from":true,"to":false},"excluidoEm":{"from":null,"to":"2026-10-19T10:00:00+00:00"}}}}';
        self::assertSame('Conta excluída', RotuloDeAuditoria::traduzir('update', Tenant::class, $exclusao)['acao']);
        $cancelada = '{"diff":{"changes":{"isActive":{"from":false,"to":true},"excluidoEm":{"from":"2026-10-19T10:00:00+00:00","to":null}}}}';
        self::assertSame('Exclusão de conta cancelada', RotuloDeAuditoria::traduzir('update', Tenant::class, $cancelada)['acao']);
    }

    #[TestDox('Suspender e reativar pelo menu do Master: detalhe "Ação confirmada pelo Master" (C6); por outra rota, os campos')]
    public function testDetalheDoMaster(): void
    {
        $peloMaster = RotuloDeAuditoria::traduzir('update', Tenant::class, '{"diff":{"changes":{"isActive":{"from":true,"to":false}}},"context":{"route":"master_conta_suspender"}}');
        self::assertSame(['acao' => 'Conta suspensa', 'detalhe' => 'Ação confirmada pelo Master'], $peloMaster);
        $reativada = RotuloDeAuditoria::traduzir('update', Tenant::class, '{"diff":{"changes":{"isActive":{"from":false,"to":true}}},"context":{"route":"master_conta_reativar"}}');
        self::assertSame(['acao' => 'Conta reativada', 'detalhe' => 'Ação confirmada pelo Master'], $reativada);

        $porOutraRota = RotuloDeAuditoria::traduzir('update', Tenant::class, '{"diff":{"changes":{"isActive":{"from":true,"to":false}}},"context":{"route":"escritorio_excluir"}}');
        self::assertSame('Campos alterados: situação', $porOutraRota['detalhe']);
        $nomePeloMaster = RotuloDeAuditoria::traduzir('update', Tenant::class, '{"diff":{"changes":{"name":{"from":"A","to":"B"}}},"context":{"route":"master_conta_suspender"}}');
        self::assertSame('Campos alterados: nome', $nomePeloMaster['detalhe'], 'só a troca de situação leva o detalhe do Master');
    }

    #[TestDox('Troca de papel vira "Promovido a Master" / "Removido de Master" (spec perfis-1.2-masters M7)')]
    public function testPromocaoERemocaoDeMaster(): void
    {
        self::assertSame('Promovido a Master', RotuloDeAuditoria::traduzir('update', User::class, '{"diff":{"changes":{"roles":{"from":[],"to":["ROLE_SUPER_ADMIN"]}}}}')['acao']);
        self::assertSame('Removido de Master', RotuloDeAuditoria::traduzir('update', User::class, '{"diff":{"changes":{"roles":{"from":["ROLE_SUPER_ADMIN"],"to":[]}}}}')['acao']);
        self::assertSame('Papel no sistema alterado', RotuloDeAuditoria::traduzir('update', User::class, '{"diff":{"changes":{"roles":{"from":["ROLE_SUPER_ADMIN"],"to":["ROLE_SUPER_ADMIN","ROLE_MASTER_PRIMARIO"]}}}}')['acao']);
    }

    #[TestDox('Rótulos de criação, exclusão, troca de perfil e purga')]
    public function testRotulos(): void
    {
        self::assertSame('Permissão concedida ao perfil', RotuloDeAuditoria::traduzir('create', TenantRolePermission::class, null)['acao']);
        self::assertSame('Usuário removido do escritório', RotuloDeAuditoria::traduzir('delete', UserTenant::class, null)['acao']);
        self::assertSame('Perfil do usuário alterado', RotuloDeAuditoria::traduzir('update', UserTenant::class, '{"diff":{"changes":{"tenantRole":{"from":null,"to":{"id":"3"}}}}}')['acao']);
        self::assertSame('Conta excluída definitivamente', RotuloDeAuditoria::traduzir('purge', Tenant::class, '{"nome":"X","motivo":"quarentena_expirada"}')['acao']);
        self::assertSame('Alteração sem detalhe registrado', RotuloDeAuditoria::traduzir('update', User::class, 'json inválido')['detalhe']);
    }

    #[TestDox('Tela ou função ligada/desligada pelo Master vira "Desativou X" / "Reativou X" (spec perfis-1.2-telas-e-recursos R7)')]
    public function testRecursoDoSistema(): void
    {
        $criado = RotuloDeAuditoria::traduzir('create', RecursoEstado::class, '{"diff":{"after":{"chave":"dashboard","ativo":false,"motivo":"Revisão ética","ate":"2026-10-25T00:00:00+00:00"}}}', recurso: 'dashboard');
        self::assertSame(['acao' => 'Desativou Dashboard', 'detalhe' => 'Motivo: Revisão ética · volta em 25/10/2026'], $criado);

        $semMotivo = RotuloDeAuditoria::traduzir('create', RecursoEstado::class, '{"diff":{"after":{"chave":"metas","ativo":false,"motivo":null,"ate":null}}}');
        self::assertSame(['acao' => 'Desativou Minhas Metas', 'detalhe' => 'Sem motivo informado'], $semMotivo, 'sem a chave da tabela, usa a do registro de criação');

        $reativou = RotuloDeAuditoria::traduzir('update', RecursoEstado::class, '{"diff":{"changes":{"ativo":{"from":false,"to":true},"motivo":{"from":"x","to":null}}}}', recurso: 'contribua');
        self::assertSame(['acao' => 'Reativou Contribua', 'detalhe' => 'Liberado para todos os usuários'], $reativou);

        $desativou = RotuloDeAuditoria::traduzir('update', RecursoEstado::class, '{"diff":{"changes":{"ativo":{"from":true,"to":false},"motivo":{"from":null,"to":"Correção de falha"}}}}', recurso: 'peticionar');
        self::assertSame(['acao' => 'Desativou Peticionar', 'detalhe' => 'Motivo: Correção de falha'], $desativou);

        $semMotivoComHistorico = RotuloDeAuditoria::traduzir('update', RecursoEstado::class, '{"diff":{"changes":{"ativo":{"from":true,"to":false},"alteradoEm":{"from":"a","to":"b"}}}}', recurso: 'peticionar');
        self::assertSame('Sem motivo informado', $semMotivoComHistorico['detalhe'], 'saindo de ativo, motivo fora do diff continuou nulo');
    }

    #[TestDox('Seccionais da OAB (F8): a sede editada e a divulgação registrada têm rótulo próprio na trilha')]
    public function testSeccionais(): void
    {
        self::assertSame('Sede da seccional alterada', RotuloDeAuditoria::traduzir('update', SeccionalOab::class, null)['acao']);
        self::assertSame('Divulgação registrada na seccional', RotuloDeAuditoria::traduzir('create', DivulgacaoNaSeccional::class, null)['acao']);
    }

    #[TestDox('Sede da seccional: o detalhe nomeia endereço, telefone e site, sem o carimbo de quem e quando')]
    public function testDetalheDaSede(): void
    {
        $r = RotuloDeAuditoria::traduzir('update', SeccionalOab::class, '{"diff":{"changes":{"endereco":{"from":null,"to":"Rua"},"telefone":{"from":null,"to":"1"},"site":{"from":null,"to":"https://x.test"},"atualizadoEm":{"from":null,"to":"2026-10-21"},"atualizadoPor":{"from":null,"to":1}}}}');

        self::assertSame('Sede da seccional alterada', $r['acao']);
        self::assertSame('Campos alterados: endereço, telefone, site', $r['detalhe']);
    }

    #[TestDox('Janela da OAB: nota reescrita mostra só "texto" (sem os carimbos atualizadaEm e atualizadaPor); subseção e nota têm rótulo próprio')]
    public function testNotaESubsecao(): void
    {
        $r = RotuloDeAuditoria::traduzir('update', NotaDaSeccional::class, '{"diff":{"changes":{"texto":{"from":"a","to":"b"},"atualizadaEm":{"from":"2026-10-20","to":"2026-10-21"},"atualizadaPor":{"from":1,"to":2}}}}');

        self::assertSame('Nota da seccional alterada', $r['acao']);
        self::assertSame('Campos alterados: texto', $r['detalhe']);
        self::assertSame('Nota da seccional gravada', RotuloDeAuditoria::traduzir('create', NotaDaSeccional::class, null)['acao']);
        self::assertSame('Nota da seccional apagada', RotuloDeAuditoria::traduzir('delete', NotaDaSeccional::class, null)['acao']);
        self::assertSame('Subseção da OAB adicionada', RotuloDeAuditoria::traduzir('create', SubsecaoOab::class, null)['acao']);
        self::assertSame('Subseção da OAB removida', RotuloDeAuditoria::traduzir('delete', SubsecaoOab::class, null)['acao']);
        self::assertSame('Campos alterados: nome', RotuloDeAuditoria::traduzir('update', SubsecaoOab::class, '{"diff":{"changes":{"nome":{"from":"a","to":"b"}}}}')['detalhe'], 'o campo sem tradução sai com o próprio nome');
    }
}
