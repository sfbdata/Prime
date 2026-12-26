<?php

declare(strict_types=1);

namespace App\Tests\Conector\Support;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\ContextoDoConector;
use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\Entity\ClienteDoConector;
use App\Conector\Entity\ConsentimentoDoConector;
use App\Conector\Entity\EscritorioDoConector;
use App\Conector\Enum\TipoDeClienteDoConector;
use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Ferramenta\FerramentaDoConector;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Master\Service\RegraDosMasters;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaProcesso;
use App\Processo\Entity\Processo;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;

/**
 * Cenário das ferramentas do WhatsApp no conector (PR 2.8): o escritório com o conector ligado, a chave `whatsapp` do
 * Master ligada (ela nasce desligada, Version20261218110000) e o escritório liberado pelo Master; uma pessoa com o módulo
 * `whatsapp` e a conversa com a Maria (recebida, enviada, nota interna, imagem com anexo e uma apagada).
 *
 * A cada chamada o reset dos serviços limpa o EntityManager: o cenário guarda ids e relê do banco.
 */
trait CenarioDoWhatsappNoConectorTrait
{
    use CenarioDoConectorTrait;

    private const PERMISSOES_DO_WHATSAPP = ['modules.whatsapp.view', 'modules.pastas.view', 'resources.pasta.view'];

    private int $escritorioId;
    private int $pessoaId;
    private int $conversaId;
    private int $appId;

    private function montarCenario(): void
    {
        $escritorio = $this->escritorio();
        $pessoa = $this->pessoa();
        $this->vinculo($pessoa, $escritorio, permissoes: self::PERMISSOES_DO_WHATSAPP);
        $doConector = new EscritorioDoConector($escritorio);
        $doConector->ligar($pessoa, new \DateTimeImmutable());
        $this->em()->persist($doConector);
        $app = new ClienteDoConector('https://claude.ai/oauth/' . uniqid() . '/client.json', TipoDeClienteDoConector::Cimd, 'Claude', ['https://claude.ai/api/mcp/auth_callback'], new \DateTimeImmutable());
        $this->em()->persist($app);
        $this->em()->flush();
        [$this->escritorioId, $this->pessoaId, $this->appId] = [(int) $escritorio->getId(), (int) $pessoa->getId(), (int) $app->getId()];
        $this->liberarOWhatsapp($escritorio);
        $this->conversaId = (int) $this->conversaComMaria($escritorio, $pessoa)->getId();
    }

    private function escritorioDoCenario(): Tenant
    {
        return $this->em()->getReference(Tenant::class, $this->escritorioId);
    }

    private function pessoaDoCenario(): User
    {
        return $this->em()->getReference(User::class, $this->pessoaId);
    }

    /** A chave `whatsapp` nasce desligada: o Master a liga e libera o escritório. */
    private function liberarOWhatsapp(Tenant $escritorio): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $configuracao = new ConfiguracaoDoWhatsapp($escritorio);
        $configuracao->liberarPeloMaster();
        $this->em()->persist($configuracao);
        $this->em()->flush();
    }

    private function desligarAChave(): void
    {
        $estado = $this->em()->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']) ?? new RecursoEstado('whatsapp');
        $estado->desativar('teste', null, null, new \DateTimeImmutable());
        $this->em()->persist($estado);
        $this->em()->flush();
    }

    private function bloquearOEscritorio(): void
    {
        $this->em()->getRepository(ConfiguracaoDoWhatsapp::class)->findOneBy(['tenant' => $this->escritorioId])?->bloquearPeloMaster();
        $this->em()->flush();
    }

    private function conversaComMaria(Tenant $escritorio, User $autor): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-1 hour');
        $contato = new ContatoDoWhatsapp($escritorio, TelefoneE164::deDigitos('5561999998888'), null, $momento);
        $contato->atualizarDoWhatsapp('Maria Silva', null, null);
        $conversa = new ConversaDoWhatsapp($escritorio, $contato);
        $atendimento = new AtendimentoDoWhatsapp($escritorio, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Preciso da segunda via');
        foreach ([$contato, $conversa, $atendimento] as $entidade) {
            $this->em()->persist($entidade);
        }
        $this->em()->flush();

        $this->gravar(MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, 'Preciso da segunda via do boleto', $momento, $momento));
        $this->gravar(MensagemDoWhatsapp::enviada($conversa, $atendimento, 'Claro, envio até amanhã', $autor, $momento->modify('+1 minute')));
        $this->gravar(MensagemDoWhatsapp::nota($conversa, $atendimento, 'nota da equipe: cliente devedora', $autor, $momento->modify('+2 minutes')));
        $imagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Documento, 'segue o boleto', $momento->modify('+3 minutes'), $momento);
        $this->gravar($imagem);
        $anexo = new AnexoDoWhatsapp($escritorio, $imagem, 'media-1', 'application/pdf', 'boleto-maria.pdf');
        $anexo->disponibilizar('whatsapp/' . $escritorio->getId() . '/chave-secreta.pdf', 1234, 'application/pdf', str_repeat('a', 64));
        $this->gravar($anexo);
        $apagada = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, 'mensagem apagada', $momento->modify('+4 minutes'), $momento);
        (new \ReflectionProperty(MensagemDoWhatsapp::class, 'apagadaEm'))->setValue($apagada, new \DateTimeImmutable());
        $this->gravar($apagada);

        return $conversa;
    }

    /** Uma conversa sem mensagens, de outro contato do escritório dado. */
    private function outraConversa(Tenant $escritorio, string $nome, string $telefone): ConversaDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($escritorio, TelefoneE164::deDigitos($telefone), null, new \DateTimeImmutable());
        $contato->atualizarDoWhatsapp($nome, null, null);
        $conversa = new ConversaDoWhatsapp($escritorio, $contato);
        $conversa->receberDoCliente(new \DateTimeImmutable('-10 minutes'), 'Olá');
        $this->gravar($contato);
        $this->gravar($conversa);

        return $conversa;
    }

    private function gravar(object $entidade): void
    {
        $this->em()->persist($entidade);
        $this->em()->flush();
    }

    /** Muda a conversa direto no banco (o EntityManager é limpo a cada chamada). */
    private function mudarConversa(int $conversaId, string $coluna, mixed $valor): void
    {
        $valor = $valor instanceof \DateTimeImmutable ? $valor->format('Y-m-d H:i:s') : $valor;
        $this->em()->getConnection()->executeStatement(sprintf('UPDATE whatsapp_conversa SET %s = ? WHERE id = ?', $coluna), [$valor, $conversaId]);
        $this->em()->clear();
    }

    /** A pasta do escritório do cenário, com um processo (em segredo de justiça se pedido). */
    private function pastaDoCenario(int $nivelSigilo = 0): Pasta
    {
        $escritorio = $this->escritorioDoCenario();
        $pasta = (new Pasta())->setNup('WPP-' . uniqid());
        $pasta->setTenant($escritorio);
        $processo = new Processo();
        $processo->setNumeroProcesso('07011345720258070001' . uniqid());
        $processo->setSiglaTribunal('TJDFT');
        $processo->setClasseProcessual('Procedimento Comum');
        $processo->setAssuntoProcessual('Assunto');
        $processo->setTenant($escritorio);
        $processo->setNivelSigilo($nivelSigilo);
        $vinculo = new PastaProcesso($pasta, $processo);
        $pasta->getPastaProcessos()->add($vinculo);
        foreach ([$pasta, $processo, $vinculo] as $entidade) {
            $this->em()->persist($entidade);
        }
        $this->em()->flush();

        return $pasta;
    }

    /** Uma colega do escritório, com o perfil dado. */
    private function colegaDoCenario(array $permissoes = self::PERMISSOES_DO_WHATSAPP): User
    {
        $colega = $this->pessoa();
        $colega->setFullName('Colega Conduzindo');
        $this->vinculo($colega, $this->escritorioDoCenario(), permissoes: $permissoes);

        return $colega;
    }

    /**
     * Um primário do escritório (perfil de sistema). Fora do conector ele vê todas as conversas; pelo conector, sem o
     * passe (spec mcp-remoto-oauth 6.3, item 2, e 6.10, regra 2), vê e escreve como colaborador.
     */
    private function primarioDoCenario(): User
    {
        $primario = $this->pessoa();
        $primario->setFullName('Primário do Escritório');
        $this->vinculo($primario, $this->escritorioDoCenario(), sistema: true);

        return $primario;
    }

    /** Bloqueia o contato da conversa direto no banco. */
    private function bloquearOContato(int $conversaId): void
    {
        $this->em()->getConnection()->executeStatement(
            'UPDATE whatsapp_contato SET bloqueado_em = NOW() WHERE id = (SELECT contato_id FROM whatsapp_conversa WHERE id = ?)',
            [$conversaId],
        );
        $this->em()->clear();
    }

    /**
     * Mais conversas no escritório do cenário, sem responsável e mais antigas que a da Maria, gravadas direto no banco
     * (cópia da conversa do cenário, cada uma com um contato próprio).
     */
    private function maisConversas(int $quantas): void
    {
        $conexao = $this->em()->getConnection();
        $conexao->executeStatement(
            "INSERT INTO whatsapp_contato (telefone_e164, nome, consentimento, criado_em, tenant_id)
             SELECT '55619' || LPAD(g::text, 8, '0'), 'Cliente ' || g, k.consentimento, k.criado_em, k.tenant_id
             FROM whatsapp_contato k JOIN whatsapp_conversa v ON v.contato_id = k.id, generate_series(1, ?) g
             WHERE v.id = ?",
            [$quantas, $this->conversaId],
        );
        $conexao->executeStatement(
            "INSERT INTO whatsapp_conversa (situacao, arquivada, fixada, lida, ultima_mensagem_em, ultima_do_cliente_em, nao_respondida, tenant_id, contato_id)
             SELECT v.situacao, FALSE, FALSE, TRUE, v.ultima_mensagem_em - INTERVAL '1 day', v.ultima_do_cliente_em - INTERVAL '1 day', FALSE, v.tenant_id, k.id
             FROM whatsapp_conversa v JOIN whatsapp_contato k ON k.tenant_id = v.tenant_id AND k.id <> v.contato_id
             WHERE v.id = ?",
            [$this->conversaId],
        );
        $this->em()->clear();
    }

    /**
     * Etiquetas na conversa do cenário, gravadas direto no banco: a consulta da central junta as etiquetas, e cada uma
     * vira uma linha a mais da mesma conversa.
     */
    private function etiquetarAConversa(int $quantas): void
    {
        $conexao = $this->em()->getConnection();
        for ($i = 1; $i <= $quantas; ++$i) {
            $conexao->executeStatement(
                "INSERT INTO whatsapp_etiqueta (nome, criada_em, tenant_id) SELECT ?, NOW(), tenant_id FROM whatsapp_conversa WHERE id = ?",
                ['Etiqueta ' . $i, $this->conversaId],
            );
            $conexao->executeStatement(
                'INSERT INTO whatsapp_conversa_etiqueta (conversa_id, etiqueta_id) VALUES (?, ?)',
                [$this->conversaId, (int) $conexao->lastInsertId()],
            );
        }
        $this->em()->clear();
    }

    /**
     * B5: a chamada do Master sem vínculo de membro no escritório do cenário (o portão do conector já exige vínculo
     * ativo; a chamada é montada à mão para provar a segunda trava, a da ferramenta).
     *
     * @param list<string> $escopos
     */
    private function chamadaDoMasterDeFora(array $escopos): ChamadaDoConector
    {
        $master = $this->pessoa([RegraDosMasters::PAPEL_MASTER]);
        static::getContainer()->get('services_resetter')->reset();
        $escritorio = $this->escritorioDoCenario();
        $master = $this->em()->find(User::class, $master->getId());
        \assert($master instanceof User);

        return new ChamadaDoConector(new ContextoDoConector($master, $escritorio, new UserTenant($master, $escritorio)), 41, 1, 'claude.ai', $escopos, new \DateTimeImmutable('+7 days'));
    }

    /**
     * A chamada como o `/mcp` a monta: o portão aberto para a pessoa no escritório do cenário.
     *
     * @param list<string> $escopos
     */
    private function chamadaDe(int $pessoaId, array $escopos = ['mcp:leitura', 'mcp:escrita']): ChamadaDoConector
    {
        static::getContainer()->get('services_resetter')->reset();
        $contexto = $this->portao()->abrir($pessoaId, $this->escritorioId);

        return new ChamadaDoConector($contexto, 41, $this->consentimentoDe($pessoaId), 'claude.ai', $escopos, new \DateTimeImmutable('+7 days'));
    }

    private function consentimentoDe(int $pessoaId): int
    {
        $existente = $this->em()->getRepository(ConsentimentoDoConector::class)->findOneBy(['user' => $pessoaId, 'tenant' => $this->escritorioId]);
        if ($existente instanceof ConsentimentoDoConector) {
            return (int) $existente->getId();
        }
        $consentimento = new ConsentimentoDoConector(
            $this->em()->getReference(User::class, $pessoaId),
            $this->escritorioDoCenario(),
            $this->em()->getReference(ClienteDoConector::class, $this->appId),
            ['mcp:leitura', 'mcp:escrita'],
            new \DateTimeImmutable(),
        );
        $this->gravar($consentimento);

        return (int) $consentimento->getId();
    }

    /**
     * @param class-string<FerramentaDoConector> $ferramenta
     * @param array<string, mixed>               $argumentos
     */
    private function executar(string $ferramenta, array $argumentos, ?int $pessoaId = null): RespostaDaFerramenta
    {
        $chamada = $this->chamadaDe($pessoaId ?? $this->pessoaId);

        return static::getContainer()->get($ferramenta)->executar($argumentos, $chamada);
    }

    /**
     * @param class-string<FerramentaDoConector> $ferramenta
     * @param array<string, mixed>               $argumentos
     */
    private function assertRecusa(string $ferramenta, array $argumentos, string $motivo, ?string $mensagem = null, ?int $pessoaId = null): void
    {
        try {
            $this->executar($ferramenta, $argumentos, $pessoaId);
        } catch (ErroDaFerramenta $e) {
            self::assertSame($motivo, $e->motivo, $e->getMessage());
            if ($mensagem !== null) {
                self::assertSame($mensagem, $e->getMessage());
            }

            return;
        }
        self::fail('deveria recusar com ' . $motivo);
    }

    /** Quantas mensagens da direção dada a conversa tem no banco. */
    private function mensagensNoBanco(int $conversaId, string $direcao): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM whatsapp_mensagem WHERE conversa_id = ? AND direcao = ?', [$conversaId, $direcao]);
    }
}
