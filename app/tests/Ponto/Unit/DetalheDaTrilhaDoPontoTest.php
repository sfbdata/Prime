<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Ponto\Entity\JustificativaPonto;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Enum\AcaoDaTrilhaDoPonto;
use App\Ponto\Service\CercaDoPonto;
use App\Ponto\Service\DetalheDaTrilhaDoPonto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O texto da coluna "Detalhe" da aba Auditoria no formato do desenho 16 (dc L544, L601, L768): partes separadas por
 * " · ", a batida com os segundos e a marca " · sem internet", a justificativa como "dd/mm/aaaa · Tipo · subtítulo".
 *
 * O "Abono em lote" tem dois detalhes (spec ponto-desenho-0811, E5 e E9): o do "Abonar selecionadas" da aba Equipe
 * (`daEquipe`, várias pessoas, desenho L818 "N justificativa(s) da equipe") e o do "aprovar todos" da ficha (`doLote`,
 * uma pessoa, com o texto dele). A chave `da_equipe` separa os dois.
 */
#[CoversClass(DetalheDaTrilhaDoPonto::class)]
#[Group('ponto')]
final class DetalheDaTrilhaDoPontoTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function textos(): iterable
    {
        $batida = ['colaborador' => 'Ana', 'tipo' => 'entrada', 'data_hora' => '2026-03-10 08:01:12', 'home_office' => false, 'sede' => 'Centro'];

        yield 'batida com segundos, sem a sede' => ['batida_registrada', $batida, 'Ana: Entrada às 08:01:12 de 10/03/2026'];
        yield 'batida da fila sem internet' => ['batida_registrada', ['sem_internet' => true] + $batida, 'Ana: Entrada às 08:01:12 de 10/03/2026 · sem internet'];
        yield 'batida em home office e sem internet' => ['batida_registrada', ['home_office' => true, 'sem_internet' => true] + $batida, 'Ana: Entrada às 08:01:12 de 10/03/2026 · home office · sem internet'];
        yield 'batida de trabalho externo (E12) da fila sem internet' => ['batida_registrada', ['trabalho_externo' => true, 'sem_internet' => true, 'sede' => null] + $batida, 'Ana: Entrada às 08:01:12 de 10/03/2026 · trabalho externo · sem internet'];
        yield 'evento antigo, sem a chave trabalho_externo' => ['batida_registrada', ['sem_internet' => false] + $batida, 'Ana: Entrada às 08:01:12 de 10/03/2026'];
        yield 'evento antigo, sem a chave sem_internet' => ['batida_registrada', ['tipo' => 'saida', 'data_hora' => '2026-03-10 18:00:00'] + $batida, 'Ana: Saída às 18:00:00 de 10/03/2026'];
        yield 'batida com o rosto conferido (M19.1)' => ['batida_registrada', ['metodo' => 'facial'] + $batida, 'Ana: Entrada às 08:01:12 de 10/03/2026 · facial'];
        yield 'batida aceita pela rede do escritório (spec ponto-sem-gps-rede-do-escritorio E3)' => ['batida_registrada', ['pela_rede' => true] + $batida, 'Ana: Entrada às 08:01:12 de 10/03/2026 · rede do escritório'];
        yield 'batida pelo sistema com o método gravado' => ['batida_registrada', ['metodo' => 'sistema'] + $batida, 'Ana: Entrada às 08:01:12 de 10/03/2026'];
        yield 'batida do esquecimento' => ['batida_do_esquecimento', ['tipo' => 'saida', 'data_hora' => '2026-03-09 18:00:00', 'justificativa_id' => 4] + $batida, 'Ana: Saída às 18:00:00 de 09/03/2026 · pedida no esquecimento'];

        $esquecimento = ['colaborador' => 'Ana', 'justificativa_id' => 7, 'tipo' => 'esquecimento_registro', 'data' => '2026-11-07', 'batida_esquecida' => 'saida', 'hora_esquecida' => '18:00'];
        $atestado     = ['colaborador' => 'Ana', 'justificativa_id' => 8, 'tipo' => 'atestado_medico', 'data' => '2026-11-07'];

        yield 'justificativa abonada com subtítulo' => ['justificativa_abonada', $esquecimento, 'Ana: 07/11/2026 · Esquecimento de Registro · Saída às 18:00'];
        yield 'justificativa recusada sem subtítulo' => ['justificativa_recusada', $atestado, 'Ana: 07/11/2026 · Atestado Médico'];
        yield 'justificativa que voltou para análise' => ['justificativa_reaberta', ['situacao_anterior' => 'abonado'] + $atestado, 'Ana: 07/11/2026 · Atestado Médico · estava abonada'];

        $lote = ['colaborador' => 'Ana', 'justificativa_ids' => [1], 'tipo' => 'atestado_medico', 'de' => '2026-11-07', 'ate' => '2026-11-07', 'quantidade' => 1];

        yield 'envio de um dia' => ['justificativa_enviada', $lote, 'Ana: 07/11/2026 · Atestado Médico'];
        yield 'envio de vários dias' => ['justificativa_enviada', ['de' => '2026-11-03', 'quantidade' => 5, 'justificativa_ids' => [1, 2, 3, 4, 5]] + $lote, 'Ana: 03/11/2026 a 07/11/2026 (5 dias) · Atestado Médico'];
        yield 'envio do esquecimento com subtítulo' => ['justificativa_enviada', ['tipo' => 'esquecimento_registro', 'batida_esquecida' => 'saida', 'hora_esquecida' => '18:00'] + $lote, 'Ana: 07/11/2026 · Esquecimento de Registro · Saída às 18:00'];
        yield 'chave do escritório desligada, sem nome na frente' => ['configuracao_do_escritorio', ['chave' => 'ponto-geo', 'titulo' => 'Geolocalização', 'ligada' => false], 'Geolocalização desativado'];
        yield 'chave do escritório ligada' => ['configuracao_do_escritorio', ['chave' => 'ponto-geo', 'titulo' => 'Geolocalização', 'ligada' => true], 'Geolocalização ativado'];
        yield 'envio de um dia com duas justificativas' => ['justificativa_enviada', ['quantidade' => 2, 'justificativa_ids' => [1, 2]] + $lote, 'Ana: 07/11/2026 (2 justificativas) · Atestado Médico'];
        yield 'abono parcial com horário' => ['justificativa_abonada', ['parcial' => true, 'parcial_de' => '14:00', 'parcial_ate' => '16:00'] + $atestado, 'Ana: 07/11/2026 · Atestado Médico · Parcial: 14:00 às 16:00'];
        yield 'abono parcial sem horário' => ['justificativa_enviada', ['parcial' => true] + $lote, 'Ana: 07/11/2026 · Atestado Médico · Parcial'];
        yield 'detalhe sem data' => ['justificativa_excluida', ['colaborador' => 'Ana', 'tipo' => 'atestado_medico'], 'Ana: Atestado Médico'];

        $escala = ['colaborador' => 'Ana', 'operacao' => 'versao_salva', 'vale_a_partir_de' => '2026-11-10'];

        yield 'escala trocada na aba Equipe (desenho L778)' => ['escala_alterada', ['escala' => '44h · seg a sáb (7h20)'] + $escala, 'Ana · 44h · seg a sáb (7h20)'];
        yield 'versão salva na ficha, sem o rótulo' => ['escala_alterada', $escala, 'Ana: versão da jornada a partir de 10/11/2026 salva'];
        yield 'escala pessoal limpa' => ['escala_alterada', ['operacao' => 'escala_limpa', 'vale_a_partir_de' => null] + $escala, 'Ana: jornada personalizada limpa (volta a do escritório)'];

        $facial = ['colaborador_id' => 7, 'colaborador' => 'Ana'];

        yield 'facial autorizada (M19.1, desenho L812): só o nome' => ['facial_autorizada', $facial, 'Ana'];
        yield 'facial não autorizada: só o nome' => ['facial_nao_autorizada', $facial, 'Ana'];
        yield 'cadastro facial excluído: só o nome' => ['cadastro_facial_excluido', $facial, 'Ana'];

        $margem = ['colaborador_id' => 7, 'colaborador' => 'Ana', 'registro_id' => 31, 'sede' => 'Sede Paulista', 'distancia' => 133, 'raio' => 100, 'precisao' => 97];

        yield 'batida aceita pela margem do GPS (spec ponto-cerca-gps-incerto)' => ['batida_aceita_pela_margem', $margem, 'Ana: Sede Paulista a 133 m, raio de 100 m, precisão do GPS de 97 m'];

        $rede = ['colaborador_id' => 7, 'colaborador' => 'Ana', 'registro_id' => 31, 'sede_id' => 4, 'sede' => 'Sede Paulista'];

        yield 'batida aceita pela rede do escritório (spec ponto-sem-gps-rede-do-escritorio R8)' => ['batida_aceita_pela_rede', $rede, 'Ana: Sede Paulista, sem leitura de GPS'];

        $local = ['colaborador_id' => 7, 'colaborador' => 'Ana', 'registro_id' => 31, 'sede_id' => 4, 'sede' => 'Sede Paulista'];

        yield 'local da batida conferido (spec ponto-sem-gps-rede-do-escritorio V8)' => ['local_da_batida_conferido', ['resultado' => 'conferido', 'distancia' => 12] + $local, 'Ana: Sede Paulista a 12 m'];
        yield 'local da batida divergente (V8)' => ['local_da_batida_divergente', ['resultado' => 'divergente', 'distancia' => 1250] + $local, 'Ana: Sede Paulista a 1250 m'];
        yield 'local da batida divergente sem sede válida (V8)' => ['local_da_batida_divergente', ['resultado' => 'divergente', 'distancia' => null, 'sede_id' => null, 'sede' => null] + $local, 'Ana: nenhuma sede com localização'];
    }

    /** @param array<string, mixed> $detalhe */
    #[DataProvider('textos')]
    #[TestDox('Texto no formato do desenho: $_dataName')]
    public function testTexto(string $acao, array $detalhe, string $esperado): void
    {
        self::assertSame($esperado, DetalheDaTrilhaDoPonto::texto($acao, $detalhe));
    }

    #[TestDox('O detalhe gravado do cadastro facial (M19.1) é só quem é a pessoa: nada do template, do IP nem do navegador')]
    public function testDoCadastroFacialSoAPessoa(): void
    {
        self::assertSame(['colaborador_id' => 7, 'colaborador' => 'Ana Lima'], DetalheDaTrilhaDoPonto::doCadastroFacial(self::pessoa(7, 'Ana Lima')));
    }

    #[TestDox('O detalhe gravado da justificativa leva o abono parcial com o horário; a do dia inteiro, não')]
    public function testDaJustificativaGravaOParcial(): void
    {
        $justificativa = (new JustificativaPonto())
            ->setUser((new User())->setEmail('ana@teste.com')->setFullName('Ana'))
            ->setTipo('atestado_medico')
            ->setData(new \DateTimeImmutable('2026-11-07'))
            ->setAbonoParcial(true)
            ->setHoraInicioAbono(new \DateTimeImmutable('14:00'))
            ->setHoraFimAbono(new \DateTimeImmutable('16:00'));

        self::assertSame(['parcial' => true, 'parcial_de' => '14:00', 'parcial_ate' => '16:00'], array_intersect_key(DetalheDaTrilhaDoPonto::daJustificativa($justificativa), array_flip(['parcial', 'parcial_de', 'parcial_ate'])));
        self::assertSame('Ana: 07/11/2026 · Atestado Médico · Parcial: 14:00 às 16:00', DetalheDaTrilhaDoPonto::texto('justificativa_enviada', DetalheDaTrilhaDoPonto::doLote([$justificativa])));
        self::assertArrayNotHasKey('parcial', DetalheDaTrilhaDoPonto::daJustificativa($justificativa->setAbonoParcial(false)));
    }

    #[TestDox('O detalhe gravado da batida leva a marca da fila sem internet (o texto da trilha lê dela)')]
    public function testDaBatidaGravaSemInternet(): void
    {
        $batida = (new RegistroPonto())
            ->setUser((new User())->setEmail('ana@teste.com')->setFullName('Ana'))
            ->setTipo('entrada')
            ->setDataHora(new \DateTimeImmutable('2026-03-10 08:01:12'))
            ->setHomeOffice(false)
            ->setEnviadaSemInternet(true);

        $detalhe = DetalheDaTrilhaDoPonto::daBatida($batida);

        self::assertTrue($detalhe['sem_internet']);
        self::assertSame('2026-03-10 08:01:12', $detalhe['data_hora']);
        self::assertFalse(DetalheDaTrilhaDoPonto::daBatida($batida->setEnviadaSemInternet(false))['sem_internet']);
    }

    #[TestDox('A batida facial grava `metodo: facial`; a pelo sistema fica com o detalhe de sempre, sem a chave')]
    public function testDaBatidaGravaOMetodoFacial(): void
    {
        $batida = (new RegistroPonto())
            ->setUser((new User())->setEmail('ana@teste.com')->setFullName('Ana'))
            ->setTipo('entrada')
            ->setDataHora(new \DateTimeImmutable('2026-03-10 08:01:12'))
            ->setHomeOffice(false);

        self::assertSame('facial', DetalheDaTrilhaDoPonto::daBatida($batida, 'facial')['metodo']);
        self::assertArrayNotHasKey('metodo', DetalheDaTrilhaDoPonto::daBatida($batida));
        self::assertArrayNotHasKey('metodo', DetalheDaTrilhaDoPonto::daBatida($batida, 'sistema'));
    }

    #[TestDox('O detalhe gravado da batida aceita pela margem: a pessoa, o id da batida, a sede, a distância, o raio e a precisão (metros arredondados)')]
    public function testDaMargem(): void
    {
        $sede = new Sede();
        $sede->setNome('Sede Paulista');
        $batida = (new RegistroPonto())->setUser(self::pessoa(7, 'Ana Lima'))->setTipo('entrada');
        (new \ReflectionProperty(RegistroPonto::class, 'id'))->setValue($batida, 31);
        $posicao = (new CercaDoPonto())->classificar([['sede' => $sede, 'distancia' => 133.4, 'raio' => 100]], 96.6);

        self::assertSame(
            ['colaborador_id' => 7, 'colaborador' => 'Ana Lima', 'registro_id' => 31, 'sede' => 'Sede Paulista', 'distancia' => 133, 'raio' => 100, 'precisao' => 97],
            DetalheDaTrilhaDoPonto::daMargem($batida, $posicao),
        );
    }

    #[TestDox('A batida aceita pela rede grava `pela_rede: true`; as outras ficam com o detalhe de sempre, sem a chave')]
    public function testDaBatidaGravaAMarcaDaRede(): void
    {
        $batida = (new RegistroPonto())->setUser(self::pessoa(7, 'Ana Lima'))->setTipo('entrada');

        self::assertArrayNotHasKey('pela_rede', DetalheDaTrilhaDoPonto::daBatida($batida));
        self::assertTrue(DetalheDaTrilhaDoPonto::daBatida($batida->setValidadaPelaRede(true))['pela_rede']);
    }

    #[TestDox('R8: o detalhe gravado da batida aceita pela rede é a pessoa, o id da batida e o id e o nome da sede, sem rede nem IP')]
    public function testDaRede(): void
    {
        $sede = new Sede();
        $sede->setNome('Sede Paulista');
        (new \ReflectionProperty(Sede::class, 'id'))->setValue($sede, 4);
        $batida = (new RegistroPonto())->setUser(self::pessoa(7, 'Ana Lima'))->setTipo('entrada');
        (new \ReflectionProperty(RegistroPonto::class, 'id'))->setValue($batida, 31);

        self::assertSame(
            ['colaborador_id' => 7, 'colaborador' => 'Ana Lima', 'registro_id' => 31, 'sede_id' => 4, 'sede' => 'Sede Paulista'],
            DetalheDaTrilhaDoPonto::daRede($batida, $sede),
        );
    }

    #[TestDox('daEquipe guarda de cada abonada o id, a pessoa e o dia, e a quantidade')]
    public function testDetalheDaEquipe(): void
    {
        $ana = self::pessoa(7, 'Ana Lima');
        $bruno = self::pessoa(8, 'Bruno Reis');

        $detalhe = DetalheDaTrilhaDoPonto::daEquipe([self::justificativa(10, $ana, '2026-11-03'), self::justificativa(11, $bruno, '2026-11-04')]);

        self::assertSame([
            'da_equipe' => [
                ['justificativa_id' => 10, 'colaborador_id' => 7, 'colaborador' => 'Ana Lima', 'data' => '2026-11-03'],
                ['justificativa_id' => 11, 'colaborador_id' => 8, 'colaborador' => 'Bruno Reis', 'data' => '2026-11-04'],
            ],
            'quantidade' => 2,
        ], $detalhe);
    }

    #[TestDox('O texto da equipe é o do desenho, no plural certo e sem o nome na frente')]
    public function testTextoDaEquipe(): void
    {
        $ana = self::pessoa(7, 'Ana Lima');
        $uma = DetalheDaTrilhaDoPonto::daEquipe([self::justificativa(10, $ana, '2026-11-03')]);
        $tres = DetalheDaTrilhaDoPonto::daEquipe([
            self::justificativa(10, $ana, '2026-11-03'),
            self::justificativa(11, $ana, '2026-11-04'),
            self::justificativa(12, self::pessoa(8, 'Bruno Reis'), '2026-11-04'),
        ]);

        self::assertSame('1 justificativa da equipe', DetalheDaTrilhaDoPonto::texto(AcaoDaTrilhaDoPonto::AbonoEmLote->value, $uma));
        self::assertSame('3 justificativas da equipe', DetalheDaTrilhaDoPonto::texto(AcaoDaTrilhaDoPonto::AbonoEmLote->value, $tres));
    }

    #[TestDox('O "aprovar todos" da ficha continua com o texto dele: a pessoa, o tipo, o período e os dias')]
    public function testTextoDoAprovarTodosNaoMuda(): void
    {
        $ana = self::pessoa(7, 'Ana Lima');
        $lote = DetalheDaTrilhaDoPonto::doLote([self::justificativa(10, $ana, '2026-11-03'), self::justificativa(11, $ana, '2026-11-04')]);

        self::assertArrayNotHasKey('da_equipe', $lote);
        self::assertSame('Ana Lima: 03/11/2026 a 04/11/2026 (2 dias) · Atestado Médico', DetalheDaTrilhaDoPonto::texto(AcaoDaTrilhaDoPonto::AbonoEmLote->value, $lote));
    }

    #[TestDox('Lote da equipe sem nenhuma abonada não vira evento')]
    public function testEquipeVazia(): void
    {
        $this->expectException(\LogicException::class);

        DetalheDaTrilhaDoPonto::daEquipe([]);
    }

    private static function pessoa(int $id, string $nome): User
    {
        $pessoa = (new User())->setEmail(strtolower(str_replace(' ', '.', $nome)) . '@test.com')->setFullName($nome);
        (new \ReflectionProperty(User::class, 'id'))->setValue($pessoa, $id);

        return $pessoa;
    }

    private static function justificativa(int $id, User $dono, string $dia): JustificativaPonto
    {
        $justificativa = new JustificativaPonto();
        $justificativa->setUser($dono);
        $justificativa->setData(new \DateTime($dia));
        $justificativa->setStatus('pendente');
        $justificativa->setTipo('atestado_medico');
        (new \ReflectionProperty(JustificativaPonto::class, 'id'))->setValue($justificativa, $id);

        return $justificativa;
    }
}
