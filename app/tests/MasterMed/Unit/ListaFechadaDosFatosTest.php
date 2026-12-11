<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Exception\FatoRecusado;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\ListaFechadaDosFatos;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A lista fechada dos `dados` da API 1 (spec master-med 8): um fato válido de cada tipo passa; chave a mais (proibida
 * ou desconhecida), chave a menos e valor fora da regra recusam a mensagem inteira, com o código e o nome do campo.
 */
#[CoversClass(ListaFechadaDosFatos::class)]
#[CoversClass(InstanteDoMed::class)]
#[CoversClass(FatoRecusado::class)]
final class ListaFechadaDosFatosTest extends TestCase
{
    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function validosDeCadaTipo(): array
    {
        $conta = [
            'id' => 12, 'nomeDoMedico' => 'Dra. Ana', 'especialidade' => 'Cardiologia', 'cidade' => null, 'uf' => 'AL',
            'modalidade' => 'as_duas', 'agenda' => null, 'enderecoDoSite' => 'ana.bluejus.com.br', 'situacaoDoSite' => 'retido',
            'motivosDoSite' => ['falta_crm', 'foto_pendente'], 'situacaoDaConta' => 'em_teste', 'questionario' => 100,
            'criadaEm' => '2026-12-01', 'ultimoAcesso' => null,
        ];
        $usuario = ['id' => 34, 'conta' => 12, 'nome' => 'Ana Exemplo', 'papel' => 'secretaria', 'situacao' => 'ativo'];
        $chamado = [
            'id' => 1, 'conta' => 12, 'tipo' => 'ajuste_personalizado', 'assunto' => 'Trocar a cor', 'abertoEm' => '2026-12-08T10:00:00Z',
            'situacao' => 'orcamento_enviado', 'minutos' => 90, 'valorDaHoraCentavos' => 15000, 'aprovadoEm' => null,
        ];
        $artigo = [
            'id' => 5, 'conta' => 12, 'titulo' => 'Pressão alta', 'autor' => 'Dra. Ana', 'data' => '2026-12-08',
            'resultadoDaConferencia' => 'aprovado', 'motivo' => null, 'situacao' => 'publicado',
        ];
        $consumo = [
            'conta' => 12, 'mes' => '2026-11', 'atendimentos' => 0, 'documentos' => 3, 'armazenamentoUsadoBytes' => 5_000_000_000,
            'armazenamentoLimiteBytes' => null, 'usuarios' => 2, 'limiteDeUsuarios' => null,
        ];

        return [
            'conta.criada' => ['conta.criada', $conta],
            'conta.atualizada' => ['conta.atualizada', $conta],
            'usuario.criado' => ['usuario.criado', $usuario],
            'usuario.atualizado' => ['usuario.atualizado', $usuario],
            'usuario.removido' => ['usuario.removido', ['situacao' => 'removido'] + $usuario],
            'ordem.confirmada' => ['ordem.confirmada', ['ordem' => '0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c', 'tipo' => 'conta.suspender', 'conta' => 12, 'motivo' => null]],
            'ordem.recusada' => ['ordem.recusada', ['ordem' => '0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c', 'tipo' => 'site.liberar', 'conta' => null, 'motivo' => 'crm_pendente']],
            'chamado.aberto' => ['chamado.aberto', $chamado],
            'chamado.atualizado' => ['chamado.atualizado', $chamado],
            'orcamento.respondido' => ['orcamento.respondido', ['chamado' => 1, 'aceito' => false, 'respondidoEm' => '2026-12-08T10:00:00Z']],
            'artigo.enviado' => ['artigo.enviado', $artigo],
            'artigo.atualizado' => ['artigo.atualizado', $artigo],
            'indicacao.criada' => ['indicacao.criada', ['id' => 3, 'conta' => 12, 'nomeDoIndicado' => 'Dr. Beto', 'data' => '2026-12-08', 'situacao' => 'convite_enviado']],
            'indicacao.atualizada' => ['indicacao.atualizada', ['id' => 3, 'conta' => 12, 'nomeDoIndicado' => 'Dr. Beto', 'data' => '2026-12-08', 'situacao' => 'conta_criada']],
            'consumo.do_mes' => ['consumo.do_mes', $consumo],
            'site.visitas_do_dia' => ['site.visitas_do_dia', ['conta' => 12, 'dia' => '2026-12-08', 'origem' => 'google', 'visitas' => 40, 'contatos' => 0]],
        ];
    }

    /** @param array<string, mixed> $dados */
    #[DataProvider('validosDeCadaTipo')]
    #[TestDox('um fato válido de $tipo passa inteiro')]
    public function testValidoPassa(string $tipo, array $dados): void
    {
        $lista = new ListaFechadaDosFatos();

        self::assertTrue($lista->conhece($tipo));
        self::assertSame($dados, $lista->validar($tipo, self::objeto($dados)));
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}> */
    public static function recusas(): array
    {
        $usuario = self::validosDeCadaTipo()['usuario.criado'][1];
        $conta = self::validosDeCadaTipo()['conta.criada'][1];
        $consumo = self::validosDeCadaTipo()['consumo.do_mes'][1];
        $semNome = $usuario;
        unset($semNome['nome']);

        return [
            'chave proibida a mais' => ['usuario.criado', $usuario + ['cpf' => '12345678909'], 'campo_proibido', 'cpf'],
            'proibida com acento, maiúscula e _' => ['usuario.criado', $usuario + ['Data_De_Nascimento' => '1990-01-01'], 'campo_proibido', 'Data_De_Nascimento'],
            'proibida com acento' => ['usuario.criado', $usuario + ['endereço' => 'Rua'], 'campo_proibido', 'endereço'],
            'e-mail do usuário é proibido' => ['usuario.criado', $usuario + ['email' => 'a@b.c'], 'campo_proibido', 'email'],
            'chave desconhecida' => ['usuario.criado', $usuario + ['apelido' => 'Aninha'], 'campo_desconhecido', 'apelido'],
            'chave faltando' => ['usuario.criado', $semNome, 'campo_ausente', 'nome'],
            'opção errada' => ['usuario.criado', ['papel' => 'medico'] + $usuario, 'valor_invalido', 'papel'],
            'null onde não pode' => ['usuario.criado', ['nome' => null] + $usuario, 'valor_invalido', 'nome'],
            'inteiro como texto' => ['usuario.criado', ['id' => '34'] + $usuario, 'valor_invalido', 'id'],
            'inteiro como decimal' => ['usuario.criado', ['id' => 34.0] + $usuario, 'valor_invalido', 'id'],
            'verdadeiro no lugar de inteiro' => ['usuario.criado', ['id' => true] + $usuario, 'valor_invalido', 'id'],
            'id zero' => ['usuario.criado', ['id' => 0] + $usuario, 'valor_invalido', 'id'],
            'objeto aninhado' => ['usuario.criado', ['nome' => (object) ['primeiro' => 'Ana']] + $usuario, 'valor_invalido', 'nome'],
            'texto acima do tamanho' => ['usuario.criado', ['nome' => str_repeat('á', 161)] + $usuario, 'valor_invalido', 'nome'],
            'texto vazio onde exige 1' => ['usuario.criado', ['nome' => ''] + $usuario, 'valor_invalido', 'nome'],
            'caractere de controle' => ['usuario.criado', ['nome' => "Ana\nExemplo"] + $usuario, 'valor_invalido', 'nome'],
            'questionário acima de 100' => ['conta.criada', ['questionario' => 101] + $conta, 'valor_invalido', 'questionario'],
            'UF minúscula' => ['conta.criada', ['uf' => 'al'] + $conta, 'valor_invalido', 'uf'],
            'data que não existe' => ['conta.criada', ['criadaEm' => '2026-02-30'] + $conta, 'valor_invalido', 'criadaEm'],
            'motivos como objeto' => ['conta.criada', ['motivosDoSite' => (object) ['a' => 'b']] + $conta, 'valor_invalido', 'motivosDoSite'],
            'motivo com maiúscula' => ['conta.criada', ['motivosDoSite' => ['Falta']] + $conta, 'valor_invalido', 'motivosDoSite'],
            'mais de 20 motivos' => ['conta.criada', ['motivosDoSite' => array_fill(0, 21, 'x')] + $conta, 'valor_invalido', 'motivosDoSite'],
            'mês 13' => ['consumo.do_mes', ['mes' => '2026-13'] + $consumo, 'valor_invalido', 'mes'],
            'contagem negativa' => ['consumo.do_mes', ['atendimentos' => -1] + $consumo, 'valor_invalido', 'atendimentos'],
            'usuários acima da coluna' => ['consumo.do_mes', ['usuarios' => 40000] + $consumo, 'valor_invalido', 'usuarios'],
        ];
    }

    /** @param array<string, mixed> $dados */
    #[DataProvider('recusas')]
    #[TestDox('$_dataName: recusa com $codigo:$campo')]
    public function testRecusa(string $tipo, array $dados, string $codigo, string $campo): void
    {
        try {
            (new ListaFechadaDosFatos())->validar($tipo, self::objeto($dados));
            self::fail('Devia recusar.');
        } catch (FatoRecusado $recusa) {
            self::assertSame($codigo, $recusa->codigo);
            self::assertSame($campo, $recusa->campo);
            self::assertStringNotContainsString('12345678909', $recusa->getMessage());
        }
    }

    #[TestDox('inscricao.atualizada ainda não tem chaves fechadas: tipo desconhecido')]
    public function testInscricaoAindaDesconhecida(): void
    {
        $lista = new ListaFechadaDosFatos();

        self::assertFalse($lista->conhece('inscricao.atualizada'));
        $this->expectExceptionObject(new FatoRecusado(FatoRecusado::TIPO_DESCONHECIDO, 'tipo'));
        $lista->validar('inscricao.atualizada', new \stdClass());
    }

    #[TestDox('o detector de proibidos ignora acento, maiúscula e _, mas não confunde nome aceito')]
    public function testDetectorDeProibidos(): void
    {
        self::assertTrue(ListaFechadaDosFatos::ehProibido('Prontuário'));
        self::assertTrue(ListaFechadaDosFatos::ehProibido('exame_fisico'));
        self::assertTrue(ListaFechadaDosFatos::ehProibido('USER_AGENT'));
        self::assertFalse(ListaFechadaDosFatos::ehProibido('enderecoDoSite'));
        self::assertFalse(ListaFechadaDosFatos::ehProibido('nomeDoMedico'));
    }

    /** @param array<string, mixed> $dados */
    private static function objeto(array $dados): \stdClass
    {
        $objeto = new \stdClass();
        foreach ($dados as $chave => $valor) {
            $objeto->{$chave} = $valor;
        }

        return $objeto;
    }
}
