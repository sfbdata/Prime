<?php

declare(strict_types=1);

namespace App\Tests\Backup\Functional;

use App\Backup\Coletor\ColetorDoBackup;
use App\Backup\Coletor\ColetorDoWhatsapp;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Service\AcessoAPasta;
use App\Pasta\Service\EscopoDePastas;
use App\Service\PermissionChecker;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ConsentimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\DestinoDaCampanha;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\ModeloDeAlerta;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\MotivoForaDoEnvio;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\OrigemDoConsentimento;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * WhatsApp no backup (spec whatsapp-api-oficial-1812, PR 4.1 e §10 B4). Escritório 1: A (primário), C (colaborador com
 * o módulo e a pasta P1), S (sem o módulo). Escritório 2: B. Conversas do escritório 1:
 * - Maria: sem responsável, ligada à pasta P2 (oculta pelo cadeado) → C vê a conversa, mas não o NUP de P2;
 * - João: responsável C → C vê;
 * - Pedro: responsável A, pasta P1 → C vê; tem uma mensagem apagada, com anexo;
 * - Ana: responsável A, pasta P2 oculta → só A;
 * - Zé: responsável A, sem pasta → só A.
 * O contato Solto não tem conversa: só o primário leva. Os modelos de mensagem (um escrito no BlueJus, um vindo da Meta)
 * também só o primário leva, sem o id da Meta e sem os componentes da Meta, e o envio em massa (só com a contagem da fila).
 */
#[CoversClass(ColetorDoWhatsapp::class)]
final class ColetorDoWhatsappTest extends KernelTestCase
{
    use MontaBackupDeTesteTrait;

    private Tenant $t1;
    private Tenant $t2;
    private User $a;
    private User $b;
    private User $c;
    private User $s;
    private Pasta $p1;
    private Pasta $p2;

    protected function setUp(): void
    {
        $this->iniciarBackupDeTeste();
        [$this->a, $this->t1] = $this->criarEscritorio();
        [$this->b, $this->t2] = $this->criarEscritorio();
        $this->c = $this->criarColaborador($this->t1, 'Carlos', ['modules.whatsapp.view', 'modules.pastas.view', 'resources.pasta.view']);
        $this->s = $this->criarColaborador($this->t1, 'Sem Modulo', ['resources.pasta.view']);
        $this->em()->flush();
        $this->p1 = $this->criarPasta($this->t1, 'CLIENTE VISIVEL');
        $this->p2 = $this->criarPasta($this->t1, 'CLIENTE OCULTO');
        $this->trancar($this->p2, $this->a);

        $this->conectar($this->t1);
        $this->em()->persist(new ConfiguracaoDoWhatsapp($this->t1));

        $this->conversa($this->t1, 'Maria', '5561999990001', 'TEXTO DA MARIA', null, $this->p2, 'foto.jpg', 'BYTES DO ANEXO DA MARIA');
        $this->conversa($this->t1, 'Joao', '5561999990002', 'TEXTO DO JOAO', $this->c, null);
        $pedro = $this->conversa($this->t1, 'Pedro', '5561999990003', 'TEXTO DO PEDRO', $this->a, $this->p1);
        $this->apagada($pedro, 'TEXTO APAGADO DO PEDRO');
        $etiqueta = new EtiquetaDoWhatsapp($this->t1, 'ETIQUETA DO PEDRO', $this->a, new \DateTimeImmutable('2026-12-01 10:00'));
        $this->em()->persist($etiqueta);
        $pedro->aplicarEtiqueta($etiqueta);
        $this->em()->persist(new RespostaRapidaDoWhatsapp($this->t1, '/prazo', 'Prazo', 'RESPOSTA RAPIDA DO T1', $this->a, new \DateTimeImmutable('2026-12-01 10:00')));
        $this->em()->persist(new RespostaRapidaDoWhatsapp($this->t2, '/outro', 'Outro', 'RESPOSTA RAPIDA DO T2', $this->b, new \DateTimeImmutable('2026-12-01 10:00')));
        $this->conversa($this->t1, 'Ana', '5561999990004', 'TEXTO DA ANA', $this->a, $this->p2);
        $this->conversa($this->t1, 'Ze', '5561999990005', 'TEXTO DO ZE', $this->a, null);
        $solto = $this->contato($this->t1, 'Contato Solto', '5561999990006');
        $this->em()->persist(new ConsentimentoDoWhatsapp($this->t1, $solto, TipoDeConsentimento::Concedido, OrigemDoConsentimento::Declaracao, new \DateTimeImmutable('2026-12-01 10:00'), 'DECLARACAO DO SOLTO'));

        $this->em()->persist(ModeloDoWhatsapp::criadoNoBluejus($this->t1, 'lembrete_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, 'CORPO DO LEMBRETE {{1}}', ['EXEMPLO DO LEMBRETE'], $this->a, new \DateTimeImmutable('2026-12-10 10:00')));
        $this->em()->persist($boasVindas = ModeloDoWhatsapp::daMeta($this->t1, 'META-ID-DO-MODELO', 'boas_vindas', 'pt_BR', CategoriaDoModelo::Marketing, SituacaoDoModelo::Aprovado, 'CORPO DA META', [['type' => 'HEADER', 'example' => ['header_handle' => ['https://midia.da.meta/temporaria']]]], new \DateTimeImmutable('2026-12-10 10:00')));
        $this->em()->persist(new ModeloDeAlerta($this->t1, 'Prazo vencendo', 'TEXTO DO ALERTA DE PRAZO', $this->a, new \DateTimeImmutable('2026-12-10 10:00')));
        $this->em()->persist(new ModeloDeAlerta($this->t2, 'Alerta do Beto', 'ALERTA DO BETO', $this->b, new \DateTimeImmutable('2026-12-10 10:00')));
        $campanha = CampanhaDoWhatsapp::nova($this->t1, $boasVindas, ['VALOR DA CAMPANHA'], ['tipo' => 'todos'], $this->a, new \DateTimeImmutable('2026-12-11 10:00'));
        $campanha->definirTotal(1);
        $this->em()->persist($campanha);
        $this->em()->persist(DestinoDaCampanha::naFila($campanha, $solto, 1, new \DateTimeImmutable('2026-12-11 10:00')));
        $this->em()->persist(DestinoDaCampanha::fora($campanha, $pedro->getContato(), MotivoForaDoEnvio::Bloqueado, new \DateTimeImmutable('2026-12-11 10:00')));
        $this->em()->persist(ModeloDoWhatsapp::criadoNoBluejus($this->t2, 'modelo_do_beto', 'pt_BR', CategoriaDoModelo::Utilidade, 'CORPO DO BETO', [], $this->b, new \DateTimeImmutable('2026-12-10 10:00')));

        $this->conversa($this->t2, 'Beto', '5561999990007', 'TEXTO DO BETO', null, null);
        $this->em()->flush();
    }

    /** @return list<ColetorDoBackup> */
    private function coletores(int $lote): array
    {
        $c = static::getContainer();

        return [new ColetorDoWhatsapp(
            $c->get(PermissionChecker::class),
            $c->get(PrimarioDoWhatsapp::class),
            $c->get(AcessoAPasta::class),
            $c->get(EscopoDePastas::class),
            $this->em(),
            $lote,
            $lote,
        )];
    }

    #[TestDox('O primário leva todas as conversas, os contatos, a conexão, a configuração e os anexos; nada do outro escritório')]
    public function testPrimario(): void
    {
        $zip = $this->backupDe($this->a, $this->t1);
        $tudo = self::tudo($zip);

        foreach (['TEXTO DA MARIA', 'TEXTO DO JOAO', 'TEXTO DO PEDRO', 'TEXTO DA ANA', 'TEXTO DO ZE', 'Contato Solto', 'DECLARACAO DO SOLTO', 'BYTES DO ANEXO DA MARIA', (string) $this->p2->getNup()] as $esperado) {
            self::assertStringContainsString($esperado, $tudo, $esperado);
        }
        $dados = self::json($zip, 'dados/whatsapp.json');
        self::assertSame('+556130000000', $dados['conexao']['numero']);
        self::assertSame('09:00', $dados['configuracao']['hora_inicio']);
        self::assertCount(5, $dados['conversas']);
        self::assertSame([['atalho' => '/prazo', 'titulo' => 'Prazo', 'texto' => 'RESPOSTA RAPIDA DO T1', 'atualizada_em' => (new \DateTimeImmutable('2026-12-01 10:00'))->format(\DATE_ATOM)]], $dados['respostas_rapidas']);
        self::assertSame(['ETIQUETA DO PEDRO'], array_column($dados['conversas'], 'etiquetas', 'contato')['Pedro']);
        self::assertSame(['boas_vindas', 'lembrete_audiencia'], array_column($dados['modelos'], 'nome'));
        self::assertSame('CORPO DO LEMBRETE {{1}}', $dados['modelos'][1]['corpo']);
        self::assertSame(['EXEMPLO DO LEMBRETE'], $dados['modelos'][1]['exemplos']);
        self::assertSame('PENDING', $dados['modelos'][1]['situacao']);
        self::assertSame('APPROVED', $dados['modelos'][0]['situacao']);
        self::assertSame([['nome' => 'Prazo vencendo', 'texto' => 'TEXTO DO ALERTA DE PRAZO']], array_map(static fn (array $a): array => ['nome' => $a['nome'], 'texto' => $a['texto']], $dados['modelos_de_alerta']));
        self::assertCount(1, $dados['campanhas']);
        self::assertSame('boas_vindas (pt_BR)', $dados['campanhas'][0]['modelo']);
        self::assertSame(['VALOR DA CAMPANHA'], $dados['campanhas'][0]['variaveis']);
        self::assertSame(['fora' => 1, 'na_fila' => 1], $dados['campanhas'][0]['contatos_por_situacao']);
        self::assertSame('BYTES DO ANEXO DA MARIA', self::entradaCom($zip, 'anexos/foto'));
        foreach (['TEXTO DO BETO', 'RESPOSTA RAPIDA DO T2', 'TEXTO APAGADO DO PEDRO', 'BYTES APAGADOS DO PEDRO', 'recibo-apagado.pdf', 'token-de-teste', 'PN-T1', 'WABA-T1', 'META-ID-DO-MODELO', 'midia.da.meta', 'CORPO DO BETO', 'ALERTA DO BETO'] as $fora) {
            self::assertStringNotContainsString($fora, $tudo, $fora);
        }
    }

    #[TestDox('O colaborador leva só as conversas sem responsável, as dele e as das pastas que vê (B4), sem conexão nem NUP oculto')]
    public function testColaborador(): void
    {
        $zip = $this->backupDe($this->c, $this->t1);
        $tudo = self::tudo($zip);

        foreach (['TEXTO DA MARIA', 'TEXTO DO JOAO', 'TEXTO DO PEDRO', 'BYTES DO ANEXO DA MARIA', (string) $this->p1->getNup()] as $esperado) {
            self::assertStringContainsString($esperado, $tudo, $esperado);
        }
        foreach (['TEXTO DA ANA', 'TEXTO DO ZE', 'Contato Solto', 'DECLARACAO DO SOLTO', 'TEXTO DO BETO', (string) $this->p2->getNup(), '5561999990004'] as $fora) {
            self::assertStringNotContainsString($fora, $tudo, $fora);
        }
        $dados = self::json($zip, 'dados/whatsapp.json');
        self::assertArrayNotHasKey('conexao', $dados);
        self::assertArrayNotHasKey('configuracao', $dados);
        self::assertArrayNotHasKey('respostas_rapidas', $dados);
        self::assertSame(['ETIQUETA DO PEDRO'], array_column($dados['conversas'], 'etiquetas', 'contato')['Pedro']);
        self::assertArrayNotHasKey('modelos', $dados);
        self::assertArrayNotHasKey('modelos_de_alerta', $dados);
        self::assertArrayNotHasKey('campanhas', $dados);
        self::assertSame(['Maria', 'Joao', 'Pedro'], array_column($dados['conversas'], 'contato'));
    }

    #[TestDox('B (escritório 2) leva só a conversa dele')]
    public function testOutroEscritorio(): void
    {
        $tudo = self::tudo($this->backupDe($this->b, $this->t2));

        self::assertStringContainsString('TEXTO DO BETO', $tudo);
        self::assertStringNotContainsString('TEXTO DA MARIA', $tudo);
        self::assertStringNotContainsString('Contato Solto', $tudo);
    }

    #[TestDox('Sem o módulo não leva nada')]
    public function testSemModulo(): void
    {
        self::assertArrayNotHasKey('dados/whatsapp.json', $this->backupDe($this->s, $this->t1));
    }

    #[TestDox('Lote de 1 gera o mesmo conteúdo')]
    public function testLoteDeUm(): void
    {
        $this->assertLoteDeUmIgual($this->a, $this->t1);
    }

    private function conectar(Tenant $tenant): void
    {
        $conexao = new ConexaoWhatsapp($tenant, OrigemDaConexao::Manual, null, $this->a);
        $cofre = new CofreDoWhatsapp(str_repeat('ab', 32));
        $this->em()->persist($conexao);
        $this->em()->flush();
        $conexao->concluir('+556130000000', 'PN-T1', 'WABA-T1', $cofre->cifrar('token-de-teste', (int) $tenant->getId(), 'PN-T1'), CofreDoWhatsapp::VERSAO, 'Escritório Um');
    }

    private function contato(Tenant $tenant, string $nome, string $telefone): ContatoDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($tenant, TelefoneE164::deDigitos($telefone), null, new \DateTimeImmutable('2026-12-01 09:00'));
        $contato->atualizarDoWhatsapp($nome, TelefoneE164::deDigitos($telefone), null);
        $this->em()->persist($contato);

        return $contato;
    }

    private function conversa(Tenant $tenant, string $nome, string $telefone, string $texto, ?User $responsavel, ?Pasta $pasta, ?string $anexo = null, ?string $bytes = null): ConversaDoWhatsapp
    {
        $conversa = new ConversaDoWhatsapp($tenant, $this->contato($tenant, $nome, $telefone));
        $this->em()->persist($conversa);
        $atendimento = new AtendimentoDoWhatsapp($tenant, $conversa, 2026, random_int(1, 999999), new \DateTimeImmutable('2026-12-01 10:00'));
        $this->em()->persist($atendimento);
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), null === $anexo ? TipoDeMensagem::Texto : TipoDeMensagem::Imagem, $texto, new \DateTimeImmutable('2026-12-01 10:00'), new \DateTimeImmutable('2026-12-01 10:00'));
        $this->em()->persist($mensagem);
        if (null !== $anexo && null !== $bytes) {
            $arquivo = new AnexoDoWhatsapp($tenant, $mensagem, 'media-' . uniqid(), 'image/jpeg', $anexo);
            $arquivo->disponibilizar('wa-' . uniqid() . '.jpg', \strlen($bytes), 'image/jpeg', hash('sha256', $bytes));
            $this->em()->persist($arquivo);
            $this->em()->flush();
            $this->duble->memoria->semear(ChavesDeWhatsapp::anexo($arquivo), $bytes);
        }
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement(
            'UPDATE whatsapp_conversa SET responsavel_id = ?, pasta_id = ? WHERE id = ?',
            [$responsavel?->getId(), $pasta?->getId(), $conversa->getId()],
        );
        $this->em()->refresh($conversa);

        return $conversa;
    }

    private function apagada(ConversaDoWhatsapp $conversa, string $texto): void
    {
        $mensagem = MensagemDoWhatsapp::recebida($conversa, null, 'wamid.' . uniqid(), TipoDeMensagem::Documento, $texto, new \DateTimeImmutable('2026-12-01 11:00'), new \DateTimeImmutable('2026-12-01 11:00'));
        $this->em()->persist($mensagem);
        $bytes = 'BYTES APAGADOS DO PEDRO';
        $arquivo = new AnexoDoWhatsapp($conversa->getTenant() ?? $this->t1, $mensagem, 'media-' . uniqid(), 'application/pdf', 'recibo-apagado.pdf');
        $arquivo->disponibilizar('wa-' . uniqid() . '.pdf', \strlen($bytes), 'application/pdf', hash('sha256', $bytes));
        $this->em()->persist($arquivo);
        $this->em()->flush();
        $this->duble->memoria->semear(ChavesDeWhatsapp::anexo($arquivo), $bytes);
        $this->em()->getConnection()->executeStatement('UPDATE whatsapp_mensagem SET apagada_em = NOW() WHERE id = ?', [$mensagem->getId()]);
        $this->em()->refresh($mensagem);
    }
}
