<?php

declare(strict_types=1);

namespace App\Backup\Coletor;

use App\Backup\Service\ValoresDoBackup;
use App\Backup\Service\ZipDoBackup;
use App\Entity\Auth\User;
use App\Entity\Permission\AccessRequest;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Service\AcessoAPasta;
use App\Pasta\Service\EscopoDePastas;
use App\Service\PermissionChecker;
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
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\ModeloDeAlerta;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * WhatsApp no backup (spec whatsapp-api-oficial-1812, PR 4.1): `dados/whatsapp.json` e
 * `whatsapp/<contato> (<id>)/mensagens.json` com os anexos em `anexos/`.
 *
 * Só roda para quem tem o módulo `whatsapp`. Entra o que a pessoa vê (§10 B4):
 * - Primário do escritório ({@see PrimarioDoWhatsapp}): todas as conversas e todos os contatos, mais a conexão, a
 *   configuração, os modelos de mensagem e os envios em massa (abas que só o primário abre). Hoje o backup só é
 *   pedido pelo dono, que é primário. O modelo entra porque o texto dele é escrito pelo escritório no BlueJus (B8): se
 *   o número ou a conta na Meta mudar, a sincronização não o traz de volta.
 * - Os demais (para o dia em que o backup abrir a outros): as conversas sem responsável, as dele e as ligadas a pastas
 *   que ele pode ver (fora da lixeira, fora das ocultas e dentro do escopo, como o {@see ColetorDePastas}); só os
 *   contatos dessas conversas, sem o cliente ligado (o {@see ColetorDeClientes} confere cliente a cliente).
 *
 * Mensagem apagada não leva texto, contato, localização nem anexo; anexo apagado não leva o arquivo nem o nome.
 *
 * Nunca entram o token, a chave da cifra nem os ids da Meta. Do modelo também não entram os componentes como a Meta
 * os devolve (podem trazer endereço temporário de mídia da Meta): o corpo e os exemplos bastam para recriá-lo. Ficam fora a trilha (auditoria do escritório, como o
 * audit_log, que o backup nunca leva) e os avisos recebidos (só ids técnicos). Toda tabela `whatsapp_*` precisa estar
 * em {@see self::TABELAS_NO_BACKUP} ou em {@see self::TABELAS_FORA_DO_BACKUP}: o teste de arquitetura confere.
 *
 * Roda no worker, sem sessão: o escritório vai por id em toda consulta e nada lê `TenantContext` ou `Security`.
 */
#[AsTaggedItem(priority: 1)]
final class ColetorDoWhatsapp implements ColetorDoBackup
{
    use PercorreEmPaginasTrait;

    public const MODULO = 'whatsapp';

    public const CONVERSAS_POR_PAGINA = 100;

    public const MENSAGENS_POR_PAGINA = 200;

    /** As tabelas do WhatsApp que o backup leva. */
    public const TABELAS_NO_BACKUP = [
        'whatsapp_conexao',
        'whatsapp_configuracao',
        'whatsapp_contato',
        'whatsapp_consentimento',
        'whatsapp_conversa',
        'whatsapp_atendimento',
        'whatsapp_mensagem',
        'whatsapp_anexo',
        // PR 2.3: as respostas rápidas vão com a configuração (só para o primário); as etiquetas, pelo nome, em cada conversa.
        'whatsapp_resposta_rapida',
        'whatsapp_etiqueta',
        'whatsapp_conversa_etiqueta',
        'whatsapp_modelo',
        'whatsapp_modelo_de_alerta',
        'whatsapp_campanha',
    ];

    /** As tabelas do WhatsApp que o backup não leva, com o motivo. */
    public const TABELAS_FORA_DO_BACKUP = [
        'whatsapp_trilha' => 'trilha de auditoria do escritório: o backup não leva registro de auditoria (spec backup-e-exportacao-de-dados, §2)',
        'whatsapp_campanha_destino' => 'a fila de cada envio em massa, contato a contato: as mensagens que saíram já vão em cada conversa, e a campanha leva quantos ficaram em cada situação',
        'whatsapp_evento_recebido' => 'só os ids dos avisos da Meta, para não gravar duas vezes; apagados depois de 30 dias',
        'whatsapp_registro_exportado' => 'registro de quem exportou o quê (código, impressões e o PDF), que serve à validação pública e à auditoria; o conteúdo dele são as conversas, que o backup já leva',
        'whatsapp_link_de_download' => 'links do pacote com prazo de 7 dias e só a impressão do token: vencidos ou inúteis fora do sistema',
    ];

    public function __construct(
        private readonly PermissionChecker $permissoes,
        private readonly PrimarioDoWhatsapp $primarios,
        private readonly AcessoAPasta $acesso,
        private readonly EscopoDePastas $escopo,
        private readonly EntityManagerInterface $em,
        private readonly int $conversasPorPagina = self::CONVERSAS_POR_PAGINA,
        private readonly int $mensagensPorPagina = self::MENSAGENS_POR_PAGINA,
    ) {
    }

    public function coletar(User $usuario, Tenant $tenant, ZipDoBackup $zip): void
    {
        if (!$this->permissoes->canAccessModule($usuario, $tenant, self::MODULO)) {
            return;
        }

        $tenantId = (int) $tenant->getId();
        $primario = $this->primarios->ehPrimario($usuario, $tenant);
        $filtro = $primario ? null : $this->filtroDoColaborador($usuario, $tenant);

        $dados = [];
        if ($primario) {
            $dados['conexao'] = $this->conexao($tenantId);
            $dados['configuracao'] = $this->configuracao($tenantId);
            $dados['respostas_rapidas'] = $this->respostasRapidas($tenantId);
            $dados['modelos'] = $this->modelos($tenantId);
            $dados['modelos_de_alerta'] = $this->modelosDeAlerta($tenantId);
            $dados['campanhas'] = $this->campanhas($tenantId);
        }
        // Lidas antes das páginas: cada página solta o EntityManager.
        $conversas = $this->conversas($tenantId, $filtro, $zip);
        $contatoIds = $primario ? null : array_values(array_unique(array_column($conversas, 'contato_id')));
        $dados['contatos'] = $this->contatos($tenantId, $contatoIds, $primario, $zip);
        $dados['conversas'] = $conversas;
        if ([] === $dados['contatos'] && null === ($dados['conexao'] ?? null) && [] === ($dados['modelos'] ?? [])) {
            return;
        }

        $zip->adicionarJson($zip->diretorioDeDados() . '/whatsapp.json', $dados);
        $raiz = null;
        foreach ($conversas as $conversa) {
            $raiz ??= $zip->reservarDiretorio('', 'whatsapp');
            $dir = $zip->reservarDiretorio($raiz, $conversa['contato'] . ' (' . $conversa['id'] . ')');
            $zip->adicionarJson($dir . '/mensagens.json', $this->mensagens($tenantId, $conversa['id'], $dir, $zip));
        }
    }

    /**
     * Quem não é primário: conversas sem responsável, as dele e as das pastas que ele vê.
     *
     * @return array{usuario: int, pastas: list<int>}
     */
    private function filtroDoColaborador(User $usuario, Tenant $tenant): array
    {
        /** @var list<int> $ligadas */
        $ligadas = array_map('intval', $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(c.pasta)')->from(ConversaDoWhatsapp::class, 'c')
            ->join(Pasta::class, 'p', 'WITH', 'p = c.pasta')
            ->andWhere('IDENTITY(c.tenant) = :tenant')->andWhere('p.tenant = :tenant')->andWhere('p.excluidaEm IS NULL')
            ->setParameter('tenant', $tenant->getId())
            ->getQuery()->getSingleColumnResult());
        $ocultas = $this->acesso->idsDasPastasOcultas($usuario, $tenant);
        $escopo = $this->escopo->idsNoEscopo($usuario, $tenant);
        $pastas = [];
        foreach ($ligadas as $pastaId) {
            if (\in_array($pastaId, $ocultas, true) || (null !== $escopo && !\in_array($pastaId, $escopo, true))) {
                continue;
            }
            if ($this->permissoes->canAccessResource($usuario, $tenant, AccessRequest::RESOURCE_PASTA, $pastaId, AccessRequest::ACTION_VIEW)) {
                $pastas[] = $pastaId;
            }
        }

        return ['usuario' => (int) $usuario->getId(), 'pastas' => $pastas];
    }

    /** @return array<string, mixed>|null sem token, sem chave e sem os ids da Meta */
    private function conexao(int $tenantId): ?array
    {
        $c = $this->em->createQueryBuilder()
            ->select('c')->from(ConexaoWhatsapp::class, 'c')
            ->andWhere('IDENTITY(c.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->getQuery()->getOneOrNullResult();
        if (!$c instanceof ConexaoWhatsapp) {
            return null;
        }

        return [
            'numero' => $c->getNumeroE164(),
            'nome_exibido' => $c->getNomeExibido(),
            'situacao' => $c->getSituacao()->value,
            'qualidade' => $c->getQualidade(),
            'limite_de_destinatarios' => ConexaoWhatsapp::LIMITE_SEM_TETO === $c->getLimiteDeDestinatarios() ? 'sem teto' : $c->getLimiteDeDestinatarios(),
            'conta_verificada' => $c->isContaVerificada(),
            'conectada_em' => ValoresDoBackup::data($c->getConectadaEm()),
            'conectada_por' => $c->getConectadaPor()?->getFullName(),
            'desconectada_em' => ValoresDoBackup::data($c->getDesconectadaEm()),
        ];
    }

    /** @return array<string, mixed>|null */
    private function configuracao(int $tenantId): ?array
    {
        $c = $this->em->createQueryBuilder()
            ->select('c')->from(ConfiguracaoDoWhatsapp::class, 'c')
            ->andWhere('IDENTITY(c.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->getQuery()->getOneOrNullResult();
        if (!$c instanceof ConfiguracaoDoWhatsapp) {
            return null;
        }

        return [
            'dias' => $c->getDias()->value,
            'hora_inicio' => $c->getHoraInicio()->format('H:i'),
            'hora_fim' => $c->getHoraFim()->format('H:i'),
            'fuso' => $c->getFuso(),
            'boas_vindas_ligada' => $c->isBoasVindasLigada(),
            'boas_vindas' => $c->getBoasVindasTexto(),
            'ausencia_ligada' => $c->isAusenciaLigada(),
            'ausencia' => $c->getAusenciaTexto(),
        ];
    }

    /** @return list<array<string, mixed>> os modelos de mensagem, sem o id da Meta e sem os componentes da Meta */
    private function modelos(int $tenantId): array
    {
        /** @var list<ModeloDoWhatsapp> $modelos */
        $modelos = $this->em->createQueryBuilder()
            ->select('m')->from(ModeloDoWhatsapp::class, 'm')
            ->andWhere('IDENTITY(m.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->orderBy('m.nome')->addOrderBy('m.idioma')->addOrderBy('m.id')
            ->getQuery()->getResult();

        return array_map(static fn (ModeloDoWhatsapp $m): array => [
            'nome' => $m->getNome(),
            'idioma' => $m->getIdioma(),
            'categoria' => $m->getCategoria()->value,
            'situacao' => $m->getSituacao()->value,
            'qualidade' => $m->getQualidade(),
            'corpo' => $m->getCorpo(),
            'exemplos' => $m->getExemplos(),
            'motivo_da_rejeicao' => $m->getMotivoDaRejeicao(),
            'criado_por' => $m->getCriadoPor()?->getFullName(),
            'criado_em' => ValoresDoBackup::data($m->getCriadoEm()),
            'atualizado_em' => ValoresDoBackup::data($m->getAtualizadoEm()),
        ], $modelos);
    }

    /**
     * Os textos de alerta do escritório (PR 5.2), como o primário os escreveu. A ligação com o modelo da Meta fica fora:
     * é id técnico, e o modelo aprovado se recria pelo corpo.
     *
     * @return list<array<string, mixed>>
     */
    private function modelosDeAlerta(int $tenantId): array
    {
        /** @var list<ModeloDeAlerta> $alertas */
        $alertas = $this->em->createQueryBuilder()
            ->select('a')->from(ModeloDeAlerta::class, 'a')
            ->andWhere('IDENTITY(a.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->orderBy('a.nome')->addOrderBy('a.id')
            ->getQuery()->getResult();

        return array_map(static fn (ModeloDeAlerta $a): array => [
            'nome' => $a->getNome(),
            'texto' => $a->getTexto(),
            'criado_por' => $a->getCriadoPor()?->getFullName(),
            'criado_em' => ValoresDoBackup::data($a->getCriadoEm()),
        ], $alertas);
    }

    /**
     * Os envios em massa (aba Envios, só o primário), com quantos contatos ficaram em cada situação; a fila contato a
     * contato fica fora (as mensagens que saíram vão em cada conversa).
     *
     * @return list<array<string, mixed>>
     */
    private function campanhas(int $tenantId): array
    {
        /** @var list<CampanhaDoWhatsapp> $campanhas */
        $campanhas = $this->em->createQueryBuilder()
            ->select('c')->from(CampanhaDoWhatsapp::class, 'c')
            ->andWhere('IDENTITY(c.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->orderBy('c.id')->getQuery()->getResult();
        if ([] === $campanhas) {
            return [];
        }

        $contagem = $this->contagemDosDestinos($campanhas);

        return array_map(static fn (CampanhaDoWhatsapp $c): array => [
            'tipo' => $c->getTipo()->value,
            'modelo' => null === $c->getModelo() ? null : $c->getModelo()->getNome() . ' (' . $c->getModelo()->getIdioma() . ')',
            'variaveis' => $c->getVariaveis(),
            'publico' => $c->getPublico(),
            'situacao' => $c->getSituacao()->value,
            'total' => $c->getTotal(),
            'contatos_por_situacao' => $contagem[(int) $c->getId()] ?? [],
            'agendada_para' => ValoresDoBackup::data($c->getAgendadaPara()),
            'criada_por' => $c->getCriadaPor()?->getFullName(),
            'criada_em' => ValoresDoBackup::data($c->getCriadaEm()),
            'iniciada_em' => ValoresDoBackup::data($c->getIniciadaEm()),
            'concluida_em' => ValoresDoBackup::data($c->getConcluidaEm()),
        ], $campanhas);
    }

    /**
     * Quantos contatos de cada campanha estão em cada situação da fila.
     *
     * @param list<CampanhaDoWhatsapp> $campanhas
     *
     * @return array<int, array<string, int>> por id da campanha
     */
    private function contagemDosDestinos(array $campanhas): array
    {
        /** @var list<array{campanha: int|string, situacao: mixed, n: int|string}> $linhas */
        $linhas = $this->em->createQueryBuilder()
            ->select('IDENTITY(d.campanha) AS campanha', 'd.situacao AS situacao', 'COUNT(d.id) AS n')
            ->from(DestinoDaCampanha::class, 'd')
            ->andWhere('d.campanha IN (:campanhas)')->setParameter('campanhas', $campanhas)
            ->groupBy('d.campanha', 'd.situacao')
            ->getQuery()->getArrayResult();
        $contagem = [];
        foreach ($linhas as $linha) {
            $situacao = $linha['situacao'] instanceof \BackedEnum ? (string) $linha['situacao']->value : (string) $linha['situacao'];
            $contagem[(int) $linha['campanha']][$situacao] = (int) $linha['n'];
        }
        foreach ($contagem as &$porSituacao) {
            ksort($porSituacao);
        }
        unset($porSituacao);

        return $contagem;
    }

    /**
     * As respostas rápidas do escritório (PR 2.3), que só o primário edita: atalho, título e texto.
     *
     * @return list<array<string, string|null>>
     */
    private function respostasRapidas(int $tenantId): array
    {
        /** @var list<RespostaRapidaDoWhatsapp> $respostas */
        $respostas = $this->em->createQueryBuilder()
            ->select('r')->from(RespostaRapidaDoWhatsapp::class, 'r')
            ->andWhere('IDENTITY(r.tenant) = :tenant')->setParameter('tenant', $tenantId)
            ->orderBy('r.atalho')->getQuery()->getResult();

        return array_map(static fn (RespostaRapidaDoWhatsapp $r): array => [
            'atalho' => $r->getAtalho(),
            'titulo' => $r->getTitulo(),
            'texto' => $r->getTexto(),
            'atualizada_em' => ValoresDoBackup::data($r->getAtualizadaEm()),
        ], $respostas);
    }

    /**
     * @param array{usuario: int, pastas: list<int>}|null $filtro nulo = todas (primário)
     *
     * @return list<array{id: int, contato_id: int, contato: string}&array<string, mixed>>
     */
    private function conversas(int $tenantId, ?array $filtro, ZipDoBackup $zip): array
    {
        $ajuste = static function (QueryBuilder $qb) use ($filtro): void {
            $qb->addSelect('ct')->join('e.contato', 'ct');
            if (null === $filtro) {
                return;
            }
            $regra = $qb->expr()->orX('e.responsavel IS NULL', 'IDENTITY(e.responsavel) = :eu');
            $qb->setParameter('eu', $filtro['usuario']);
            if ([] !== $filtro['pastas']) {
                $regra->add('IDENTITY(e.pasta) IN (:pastas)');
                $qb->setParameter('pastas', $filtro['pastas']);
            }
            $qb->andWhere($regra);
        };

        $linhas = [];
        foreach ($this->paginas(ConversaDoWhatsapp::class, $tenantId, $this->conversasPorPagina, $ajuste) as $pagina) {
            foreach ($pagina as $c) {
                \assert($c instanceof ConversaDoWhatsapp);
                $linhas[] = [
                    'id' => (int) $c->getId(),
                    'contato_id' => (int) $c->getContato()->getId(),
                    'contato' => self::nomeDoContato($c->getContato()),
                    'situacao' => $c->getSituacao()->value,
                    'arquivada' => $c->isArquivada(),
                    'pasta' => $this->pastaVisivel($c, $filtro) ? $c->getPasta()?->getNup() : null,
                    'responsavel' => $c->getResponsavel()?->getFullName(),
                    'etiquetas' => array_map(static fn (EtiquetaDoWhatsapp $e): string => $e->getNome(), $c->getEtiquetas()),
                    'ultima_mensagem_em' => ValoresDoBackup::data($c->getUltimaMensagemEm()),
                    'atendimentos' => $this->atendimentos($tenantId, $c),
                ];
                $zip->contar('Conversas do WhatsApp');
            }
        }

        return $linhas;
    }

    /**
     * O NUP da pasta só sai se a pessoa vê a pasta: a conversa sem responsável pode estar ligada a uma pasta oculta.
     *
     * @param array{usuario: int, pastas: list<int>}|null $filtro
     */
    private function pastaVisivel(ConversaDoWhatsapp $conversa, ?array $filtro): bool
    {
        $pasta = $conversa->getPasta();

        if (null === $pasta || null !== $pasta->getExcluidaEm()) {
            return false;
        }

        return null === $filtro || \in_array((int) $pasta->getId(), $filtro['pastas'], true);
    }

    /** Contato só com o id do WhatsApp (sem telefone nem nome) não vira pasta "+": fica "Contato <id>". */
    private static function nomeDoContato(ContatoDoWhatsapp $contato): string
    {
        $nome = trim($contato->getNomeParaMostrar());

        return '' === trim($nome, '+ ') ? 'Contato ' . $contato->getId() : $nome;
    }

    /** @return list<array<string, mixed>> */
    private function atendimentos(int $tenantId, ConversaDoWhatsapp $conversa): array
    {
        /** @var list<AtendimentoDoWhatsapp> $atendimentos */
        $atendimentos = $this->em->createQueryBuilder()
            ->select('a')->from(AtendimentoDoWhatsapp::class, 'a')
            ->andWhere('IDENTITY(a.tenant) = :tenant')->andWhere('a.conversa = :conversa')
            ->setParameter('tenant', $tenantId)->setParameter('conversa', $conversa)
            ->orderBy('a.id')->getQuery()->getResult();

        return array_map(static fn (AtendimentoDoWhatsapp $a): array => [
            'protocolo' => $a->getProtocolo(),
            'aberto_em' => ValoresDoBackup::data($a->getAbertoEm()),
            'assumido_em' => ValoresDoBackup::data($a->getAssumidoEm()),
            'primeira_resposta_em' => ValoresDoBackup::data($a->getPrimeiraRespostaEm()),
            'finalizado_em' => ValoresDoBackup::data($a->getFinalizadoEm()),
            'responsavel' => $a->getResponsavel()?->getFullName(),
            'finalizado_por' => $a->getFinalizadoPor()?->getFullName(),
        ], $atendimentos);
    }

    /**
     * @param list<int>|null $ids nulo = todos os contatos do escritório (primário)
     *
     * @return list<array<string, mixed>>
     */
    private function contatos(int $tenantId, ?array $ids, bool $primario, ZipDoBackup $zip): array
    {
        if ([] === $ids) {
            return [];
        }
        $ajuste = null === $ids ? null : static fn (QueryBuilder $qb) => $qb->andWhere('e.id IN (:ids)')->setParameter('ids', $ids);

        $linhas = [];
        foreach ($this->paginas(ContatoDoWhatsapp::class, $tenantId, $this->conversasPorPagina, $ajuste) as $pagina) {
            $consentimentos = $this->consentimentos($tenantId, $pagina);
            foreach ($pagina as $c) {
                \assert($c instanceof ContatoDoWhatsapp);
                $linhas[] = [
                    'id' => (int) $c->getId(),
                    'nome' => $c->getNome(),
                    'nome_no_whatsapp' => $c->getNomeNoWhatsapp(),
                    'telefone' => $c->getTelefoneE164(),
                    'cliente' => $primario ? $c->getCliente()?->getNomeExibicao() : null,
                    'observacoes' => $c->getObservacoes(),
                    'consentimento' => $c->getConsentimento()->value,
                    'bloqueado_em' => ValoresDoBackup::data($c->getBloqueadoEm()),
                    'criado_em' => ValoresDoBackup::data($c->getCriadoEm()),
                    'registros_de_consentimento' => $consentimentos[(int) $c->getId()] ?? [],
                ];
                $zip->contar('Contatos do WhatsApp');
            }
        }

        return $linhas;
    }

    /**
     * @param list<object> $contatos
     *
     * @return array<int, list<array<string, mixed>>> por id do contato
     */
    private function consentimentos(int $tenantId, array $contatos): array
    {
        /** @var list<ConsentimentoDoWhatsapp> $registros */
        $registros = $this->em->createQueryBuilder()
            ->select('r')->from(ConsentimentoDoWhatsapp::class, 'r')
            ->andWhere('IDENTITY(r.tenant) = :tenant')->andWhere('r.contato IN (:contatos)')
            ->setParameter('tenant', $tenantId)->setParameter('contatos', $contatos)
            ->orderBy('r.id')->getQuery()->getResult();

        $por = [];
        foreach ($registros as $r) {
            $por[(int) $r->getContato()->getId()][] = [
                'tipo' => $r->getTipo()->value,
                'origem' => $r->getOrigem()->value,
                'registrado_em' => ValoresDoBackup::data($r->getRegistradoEm()),
                'registrado_por' => $r->getRegistradoPor()?->getFullName(),
                'declaracao' => $r->getTextoDaDeclaracao(),
            ];
        }

        return $por;
    }

    /** @return list<array<string, mixed>> as mensagens da conversa, com os anexos guardados em `anexos/` */
    private function mensagens(int $tenantId, int $conversaId, string $dir, ZipDoBackup $zip): array
    {
        $ajuste = static fn (QueryBuilder $qb) => $qb->andWhere('IDENTITY(e.conversa) = :conversa')->setParameter('conversa', $conversaId);
        $dirAnexos = null;
        $linhas = [];
        foreach ($this->paginas(MensagemDoWhatsapp::class, $tenantId, $this->mensagensPorPagina, $ajuste) as $pagina) {
            $anexosPor = $this->anexos($tenantId, $pagina);
            foreach ($pagina as $m) {
                \assert($m instanceof MensagemDoWhatsapp);
                $apagada = null !== $m->getApagadaEm();
                $anexos = [];
                foreach ($apagada ? [] : $anexosPor[(int) $m->getId()] ?? [] as $a) {
                    $dirAnexos ??= $zip->reservarDiretorio($dir, 'anexos');
                    $anexos[] = $this->anexo($a, $dirAnexos, $zip);
                }
                $linhas[] = [
                    'id' => (int) $m->getId(),
                    'momento' => ValoresDoBackup::data($m->getMomento()),
                    'direcao' => $m->getDirecao()->value,
                    'tipo' => $m->getTipo()->value,
                    'texto' => $apagada ? null : $m->getTexto(),
                    'autor' => $m->getAutor()?->getFullName(),
                    'situacao' => $m->getSituacao()?->value,
                    'erro' => $m->getErroTexto(),
                    'responde_a' => $m->getRespondeA()?->getId(),
                    'encaminhada_de' => $m->getEncaminhadaDe()?->getId(),
                    'contato_compartilhado' => $apagada ? null : $m->getContatoCompartilhado(),
                    'localizacao' => $apagada ? null : $m->getLocalizacao(),
                    'importante' => $m->isImportante(),
                    'apagada_em' => ValoresDoBackup::data($m->getApagadaEm()),
                    'anexos' => $anexos,
                ];
                $zip->contar('Mensagens do WhatsApp');
            }
        }

        return $linhas;
    }

    /**
     * @param list<object> $mensagens
     *
     * @return array<int, list<AnexoDoWhatsapp>> por id da mensagem
     */
    private function anexos(int $tenantId, array $mensagens): array
    {
        /** @var list<AnexoDoWhatsapp> $anexos */
        $anexos = $this->em->createQueryBuilder()
            ->select('a')->from(AnexoDoWhatsapp::class, 'a')
            ->andWhere('IDENTITY(a.tenant) = :tenant')->andWhere('a.mensagem IN (:mensagens)')
            ->setParameter('tenant', $tenantId)->setParameter('mensagens', $mensagens)
            ->orderBy('a.id')->getQuery()->getResult();

        $por = [];
        foreach ($anexos as $a) {
            $por[(int) $a->getMensagem()->getId()][] = $a;
        }

        return $por;
    }

    /** @return array<string, mixed> o anexo na lista da mensagem; o arquivo só entra se está guardado */
    private function anexo(AnexoDoWhatsapp $a, string $dir, ZipDoBackup $zip): array
    {
        if (SituacaoDoAnexo::Apagado === $a->getSituacao() || null !== $a->getApagadoEm()) {
            return ['nome' => null, 'tipo' => $a->getMime(), 'situacao' => SituacaoDoAnexo::Apagado->value, 'arquivo' => null];
        }
        $nome = $a->getNomeOriginal() ?? ('anexo ' . $a->getId() . self::extensao($a->getChave()));
        $arquivo = null;
        if (SituacaoDoAnexo::Disponivel === $a->getSituacao() && null !== $a->getChave()) {
            $arquivo = $zip->adicionarArquivo($dir, $nome, ChavesDeWhatsapp::anexo($a), $a->getTamanhoBytes());
            $zip->contar('Anexos do WhatsApp');
        }

        return ['nome' => $nome, 'tipo' => $a->getMime(), 'situacao' => $a->getSituacao()->value, 'arquivo' => $arquivo];
    }

    private static function extensao(?string $chave): string
    {
        $extensao = null === $chave ? '' : pathinfo($chave, \PATHINFO_EXTENSION);

        return '' === $extensao ? '' : '.' . $extensao;
    }
}
