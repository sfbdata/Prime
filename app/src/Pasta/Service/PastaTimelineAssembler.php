<?php

declare(strict_types=1);

namespace App\Pasta\Service;

use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaMensagem;
use App\Pasta\Entity\CarteiraDaPasta;
use App\Pasta\Entity\PrioridadePasta;
use App\Entity\Auth\User;
use App\Entity\Tarefa\Tarefa;
use App\Entity\Tenant\Tenant;
use App\Expediente\Repository\MarcadorRepository;
use App\Pasta\DTO\TimelineItemDTO;
use App\Pasta\DTO\TimelineItemType;
use App\Repository\AuditLogRepository;
use App\Pasta\Repository\PastaDocumentoRepository;
use App\Pasta\Repository\PastaMensagemRepository;
use App\Pasta\UseCase\MontarZipDeDocumentosUseCase;
use App\Repository\UserRepository;
use App\Tarefa\Repository\TarefaRepository;

class PastaTimelineAssembler
{
    private const FIELD_LABELS = [
        'nup'          => 'NUP',
        'status'       => 'Status',
        'nomeCliente'  => 'Nome do cliente',
        'nomeAcao'     => 'Nome da ação',
        'responsavel'  => 'Responsável',
        'dataAbertura' => 'Data de abertura',
        'descricao'    => 'Descrição',
        'titulo'       => 'Título',
        'categoria'    => 'Categoria',
        'numero'       => 'Número',
        'nome'         => 'Nome',
        'processo'     => 'Processo',
    ];

    /** @var array<int, string|null> */
    private array $nomeCache = [];

    /** @var array<int, string|null> */
    private array $marcadorCache = [];

    /** @var array<int, string|null> */
    private array $tituloMetaCache = [];

    public function __construct(
        private readonly PastaMensagemRepository $mensagemRepository,
        private readonly AuditLogRepository $auditLogRepository,
        private readonly UserRepository $userRepository,
        private readonly MarcadorRepository $marcadorRepository,
        private readonly TarefaRepository $tarefaRepository,
        // Opcional para os testes de unidade que não olham contrato; no container é sempre injetado.
        private readonly ?PastaDocumentoRepository $documentoRepository = null,
    ) {}

    /** @var array<string, true> ids (texto, como no audit_log) dos contratos de honorários da pasta */
    private array $idsDeContrato = [];

    /**
     * `$abasOcultas`: as abas ocultas para quem vai ler (spec pasta-ocultar-aba §5). O que vem delas
     * não entra, pela regra única `VisibilidadeDasAbasDaPasta::eventoVisivel`.
     *
     * @param list<string> $abasOcultas
     *
     * @return TimelineItemDTO[]
     */
    public function montar(
        Pasta $pasta,
        ?Tenant $tenant,
        int $tenantId,
        ?int $processoId,
        int $limit = 150,
        array $abasOcultas = [],
    ): array {
        $items = [];
        $this->idsDeContrato = $this->idsDeContrato($pasta, $abasOcultas);

        if ($tenant !== null) {
            foreach ($this->agruparRespostas($this->mensagemRepository->findByPasta($pasta, $tenant, $limit)) as $item) {
                $items[] = $item;
            }
        }

        $rows = $this->auditLogRepository->findForPastaTimeline(
            (int) $pasta->getId(),
            $tenantId,
            $processoId,
            $limit
        );

        $this->preCarregar($rows);

        foreach ($rows as $row) {
            $dto = $this->buildFromAuditRow($row);
            if ($dto !== null) {
                $items[] = $dto;
            }
        }

        usort($items, static fn(TimelineItemDTO $a, TimelineItemDTO $b) => $b->dataHora <=> $a->dataHora);

        return array_slice($this->semAbasOcultas($items, $abasOcultas), 0, $limit);
    }

    /**
     * Os contratos de honorários da pasta, só quando o Financeiro está oculto para quem lê: a edição de
     * um contrato não traz a categoria no diff, então o id decide (ocultar aba, revisão de permissão).
     *
     * @param list<string> $abasOcultas
     *
     * @return array<string, true>
     */
    private function idsDeContrato(Pasta $pasta, array $abasOcultas): array
    {
        if ($this->documentoRepository === null || !\in_array('financeiro', $abasOcultas, true)) {
            return [];
        }

        $ids = [];
        foreach ($this->documentoRepository->findByPastaECategoria($pasta, PastaDocumento::CATEGORIA_CONTRATO) as $doc) {
            $ids[(string) $doc->getId()] = true;
        }

        return $ids;
    }

    /**
     * @param TimelineItemDTO[] $items
     * @param list<string>      $abasOcultas
     *
     * @return TimelineItemDTO[]
     */
    private function semAbasOcultas(array $items, array $abasOcultas): array
    {
        if ($abasOcultas === []) {
            return $items;
        }

        return array_values(array_filter($items, static fn (TimelineItemDTO $i): bool => VisibilidadeDasAbasDaPasta::eventoVisivel(
            $i->tipo === TimelineItemType::MENSAGEM
                ? (\in_array($i->sistema, RegistroDoSistemaNaPasta::DO_FINANCEIRO, true) ? 'registro_financeiro' : 'registro')
                : $i->origem,
            $abasOcultas,
        )));
    }

    /**
     * "Responder" (desenho 1.2.3): a resposta não entra na linha do tempo por conta própria —
     * ela vai para debaixo da raiz, em ordem de criação, e não reordena, não conta nem data a
     * raiz. A ordem das raízes é a que o repositório entregou.
     *
     * Vira item de primeiro nível a resposta que não tem a raiz à mão: a órfã (original
     * excluída) e a que responde a uma raiz que ficou fora do limite da consulta.
     *
     * @param PastaMensagem[] $mensagens
     * @return TimelineItemDTO[]
     */
    private function agruparRespostas(array $mensagens): array
    {
        $carregadas = [];
        foreach ($mensagens as $msg) {
            if ($msg->getId() !== null) {
                $carregadas[$msg->getId()] = true;
            }
        }

        $raizes           = [];
        $respostasPorRaiz = [];
        foreach ($mensagens as $msg) {
            $raizId = $msg->getRespostaA()?->getId();
            if ($raizId !== null && isset($carregadas[$raizId])) {
                $respostasPorRaiz[$raizId][] = $msg;
                continue;
            }
            $raizes[] = $msg;
        }

        $itens = [];
        foreach ($raizes as $msg) {
            $respostas = $msg->getId() !== null ? ($respostasPorRaiz[$msg->getId()] ?? []) : [];
            usort(
                $respostas,
                static fn (PastaMensagem $a, PastaMensagem $b) => [$a->getCriadaEm(), $a->getId()] <=> [$b->getCriadaEm(), $b->getId()],
            );

            $itens[] = $this->mensagemParaItem(
                $msg,
                array_map(fn (PastaMensagem $r) => $this->mensagemParaItem($r), $respostas),
            );
        }

        return $itens;
    }

    /**
     * @param TimelineItemDTO[] $respostas
     */
    private function mensagemParaItem(PastaMensagem $msg, array $respostas = []): TimelineItemDTO
    {
        $raiz = $msg->getRespostaA();

        return new TimelineItemDTO(
            tipo:          TimelineItemType::MENSAGEM,
            dataHora:      $msg->getCriadaEm(),
            titulo:        'Mensagem',
            detalhe:       $msg->getConteudo(),
            autorNome:     $msg->getAutor()?->getFullName(),
            autorEmail:    $msg->getAutor()?->getEmail(),
            icone:         'bi-chat-left-text',
            badgeCss:      'text-bg-info',
            mensagemId:    $msg->getId(),
            editadoEm:     $msg->getEditadaEm(),
            usuarioId:     $msg->getAutor()?->getId(),
            respostas:     $respostas,
            ehResposta:    $msg->isResposta(),
            respostaAId:   $raiz?->getId(),
            respostaANome: $raiz !== null ? ($raiz->getAutor()?->getFullName() ?? $raiz->getAutor()?->getEmail()) : null,
            conteudoAnterior: $msg->getConteudoAnterior(),
            sistema:       $msg->getSistema(),
        );
    }

    private function buildFromAuditRow(array $row): ?TimelineItemDTO
    {
        $entityClass = (string) ($row['entity_class'] ?? '');
        $action      = (string) ($row['action'] ?? '');
        $entityId    = isset($row['entity_id']) && $row['entity_id'] !== '' && $row['entity_id'] !== null
            ? (string) $row['entity_id']
            : null;
        $changes     = isset($row['changes']) && is_string($row['changes'])
            ? json_decode($row['changes'], true)
            : null;

        [$titulo, $icone, $badgeCss, $detalhe] = $this->resolveEventoVisual($entityClass, $action, $changes);

        // Título vazio é o sentinela de evento descartável (ex.: edição de observação de meta)
        if ($titulo === '') {
            return null;
        }

        // Descartar se update de Pasta sem informação útil (apenas checklist ou título genérico)
        if ($detalhe === null && $action === 'update' && str_ends_with($entityClass, '\Pasta') && $titulo === 'Pasta atualizada') {
            return null;
        }

        $createdAt = new \DateTimeImmutable((string) ($row['created_at'] ?? 'now'));

        $actorUserId = isset($row['actor_user_id']) && $row['actor_user_id'] !== '' && $row['actor_user_id'] !== null
            ? (int) $row['actor_user_id']
            : null;

        [$metaId, $metaTitulo] = $this->resolverReferenciaMeta($entityClass, $action, $entityId, $changes);

        return new TimelineItemDTO(
            tipo:       TimelineItemType::EVENTO,
            dataHora:   $createdAt,
            titulo:     $titulo,
            detalhe:    $detalhe,
            autorNome:  $this->resolverNomeAtor($actorUserId),
            autorEmail: isset($row['actor_email']) && $row['actor_email'] !== '' ? (string) $row['actor_email'] : null,
            icone:      $icone,
            badgeCss:   $badgeCss,
            metaId:     $metaId,
            metaTitulo: $metaTitulo,
            origem:     $this->ehContrato($entityClass, $entityId, $changes) ? 'contrato' : $this->origemDaClasse($entityClass),
        );
    }

    /**
     * Documento de honorários (`CATEGORIA_CONTRATO`): pela categoria gravada no diff (criação e
     * exclusão trazem o estado inteiro) ou pelo id, quando o Financeiro está oculto para quem lê.
     *
     * @param array<string, mixed>|null $changes
     */
    private function ehContrato(string $entityClass, ?string $entityId, ?array $changes): bool
    {
        if (!str_ends_with($entityClass, 'PastaDocumento')) {
            return false;
        }
        $categoria = $changes['diff']['after']['categoria'] ?? $changes['diff']['before']['categoria'] ?? null;

        return $categoria === PastaDocumento::CATEGORIA_CONTRATO || ($entityId !== null && isset($this->idsDeContrato[$entityId]));
    }

    /**
     * A família do evento, pela classe auditada — não pelo título, que é texto de tela e muda.
     * O que não é documento, meta nem processo é alteração da própria pasta.
     */
    private function origemDaClasse(string $entityClass): string
    {
        return match (true) {
            str_ends_with($entityClass, 'PastaDocumento'), str_ends_with($entityClass, 'PastaSecao') => 'documento',
            str_ends_with($entityClass, '\Tarefa'), str_ends_with($entityClass, 'TarefaMensagem')   => 'meta',
            str_ends_with($entityClass, '\Processo')                                                => 'processo',
            default                                                                                 => 'pasta',
        };
    }

    /**
     * Carrega de uma vez os autores e as metas citados nas linhas do audit_log, em vez de um
     * `find()` por id dentro do laço (N+1 numa pasta com centenas de eventos). Só entra no cache
     * o que foi ACHADO: o id que não voltou (usuário/meta apagados, ou repositório dublê) segue
     * pelo caminho de sempre, `find()` sob demanda, e o resultado é o mesmo de antes.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function preCarregar(array $rows): void
    {
        $usuarios = [];
        $tarefas  = [];
        foreach ($rows as $row) {
            $ator = $row['actor_user_id'] ?? null;
            if (is_numeric($ator) && !array_key_exists((int) $ator, $this->nomeCache)) {
                $usuarios[(int) $ator] = true;
            }

            $classe   = (string) ($row['entity_class'] ?? '');
            $entityId = $row['entity_id'] ?? null;
            if (str_ends_with($classe, '\Tarefa') && is_string($entityId) && ctype_digit($entityId)
                && !array_key_exists((int) $entityId, $this->tituloMetaCache)) {
                $tarefas[(int) $entityId] = true;
            }
        }

        if ($usuarios !== []) {
            foreach ($this->userRepository->findBy(['id' => array_keys($usuarios)]) as $usuario) {
                if ($usuario instanceof User && $usuario->getId() !== null) {
                    $this->nomeCache[(int) $usuario->getId()] = $usuario->getFullName();
                }
            }
        }

        if ($tarefas !== []) {
            foreach ($this->tarefaRepository->findBy(['id' => array_keys($tarefas)]) as $tarefa) {
                if ($tarefa instanceof Tarefa && $tarefa->getId() !== null) {
                    $this->tituloMetaCache[(int) $tarefa->getId()] = $tarefa->getTitulo();
                }
            }
        }
    }

    /**
     * @return array{string, string, string, string|null}
     */
    private function resolveEventoVisual(string $entityClass, string $action, ?array $changes): array
    {
        return match (true) {
            str_ends_with($entityClass, 'PastaDocumento') && $action === 'create' => [
                'Documento enviado',
                'bi-file-earmark-plus',
                'text-bg-primary',
                $this->extractDocumentoNome($changes),
            ],
            str_ends_with($entityClass, 'PastaDocumento') && $action === 'delete' => [
                'Documento removido',
                'bi-file-earmark-x',
                'text-bg-danger',
                $this->extractDocumentoNome($changes),
            ],
            // Lixeira (D7): a ida e a volta são `update` de excluidoEm — ANTES do braço genérico,
            // senão o histórico anunciaria "Documento atualizado" para a exclusão.
            str_ends_with($entityClass, 'PastaDocumento') && $action === 'update' && $this->mexeuNaLixeira($changes) => $this->resolverLixeira(
                $changes,
                'Documento movido para a lixeira',
                'Documento restaurado',
            ),
            str_ends_with($entityClass, 'PastaSecao') && $action === 'update' && $this->mexeuNaLixeira($changes) => $this->resolverLixeira(
                $changes,
                'Pasta movida para a lixeira',
                'Pasta restaurada',
            ),
            str_ends_with($entityClass, 'PastaDocumento') && $action === 'update' => [
                'Documento atualizado',
                'bi-file-earmark-check',
                'text-bg-secondary',
                $this->extractChangeSummary($changes),
            ],
            str_ends_with($entityClass, '\Pasta') && $action === 'create' => [
                'Pasta criada',
                'bi-folder-plus',
                'text-bg-success',
                null,
            ],
            str_ends_with($entityClass, '\Pasta') && $action === 'update' => [
                ...($this->resolverAtualizacaoPasta($changes)),
            ],
            // Exclusão que APAGOU a linha (pasta que era a última da sequência). Só chega a ser
            // renderizado quando o id volta a existir — hoje, numa recuperação manual de pasta
            // apagada antes da exclusão-lápide. Sem este braço a linha cairia no `default` e o
            // histórico anunciaria "Evento registrado" para o evento mais grave da pasta.
            str_ends_with($entityClass, '\Pasta') && $action === 'delete' => [
                'Pasta excluída',
                'bi-trash3',
                'text-bg-danger',
                'A pasta foi apagada nesta data; o registro atual é uma recuperação.',
            ],
            // Download em .zip (D5): registro MANUAL do `MontarZipDeDocumentosUseCase` (nenhuma
            // entidade muda, então o subscriber não o veria), com o resumo em `changes` plano —
            // sem este braço cairia no `default` como "Evento registrado".
            str_ends_with($entityClass, '\Pasta') && $action === MontarZipDeDocumentosUseCase::ACAO_AUDITORIA => [
                'Documentos baixados em .zip',
                'bi-file-earmark-zip',
                'text-bg-secondary',
                $this->extractResumoDoZip($changes),
            ],
            str_ends_with($entityClass, 'Processo') && $action === 'create' => [
                'Processo vinculado',
                'bi-briefcase',
                'text-bg-info',
                null,
            ],
            str_ends_with($entityClass, 'Processo') && $action === 'update' => [
                'Processo atualizado',
                'bi-briefcase-fill',
                'text-bg-secondary',
                $this->extractChangeSummary($changes),
            ],

            // ── Metas (Tarefa vinculada à pasta) ─────────────────────────
            str_ends_with($entityClass, 'TarefaMensagem') && $action === 'create'
                => $this->resolverObservacaoMeta(),
            // Edição/remoção de observação de meta não entra na timeline da pasta
            str_ends_with($entityClass, 'TarefaMensagem') => ['', 'bi-chat', 'text-bg-light', null],

            str_ends_with($entityClass, '\Tarefa') && $action === 'create' => [
                'Meta criada',
                'bi-list-task',
                'text-bg-success',
                null,
            ],
            str_ends_with($entityClass, '\Tarefa') && $action === 'update'
                => $this->resolverAtualizacaoMeta($changes),
            str_ends_with($entityClass, '\Tarefa') && $action === 'delete' => [
                'Meta removida',
                'bi-trash',
                'text-bg-danger',
                null,
            ],

            default => [
                'Evento registrado',
                'bi-clock-history',
                'text-bg-light',
                null,
            ],
        };
    }

    /**
     * O resumo do .zip (D5): `changes` plano, gravado à mão pelo UseCase — `arquivos` incluídos e
     * `nao_encontrados`. Sem os campos (linha de outra origem), nada é inventado.
     */
    private function extractResumoDoZip(?array $changes): ?string
    {
        $arquivos = $changes['arquivos'] ?? null;
        if (!is_int($arquivos)) {
            return null;
        }

        $detalhe        = sprintf('%d arquivo(s)', $arquivos);
        $naoEncontrados = $changes['nao_encontrados'] ?? 0;
        if (is_int($naoEncontrados) && $naoEncontrados > 0) {
            $detalhe .= sprintf(' (%d não encontrado(s) no armazenamento)', $naoEncontrados);
        }

        return $detalhe;
    }

    private function extractDocumentoNome(?array $changes): ?string
    {
        return $changes['diff']['after']['nomeOriginal']
            ?? $changes['diff']['before']['nomeOriginal']
            ?? null;
    }

    /** O diff do `update` tocou em `excluidoEm` — ida para a lixeira ou volta dela (D7). */
    private function mexeuNaLixeira(?array $changes): bool
    {
        $diff = $changes['diff']['changes'] ?? null;

        return is_array($diff) && array_key_exists('excluidoEm', $diff);
    }

    /**
     * Ida (`excluidoEm` passou a ter valor) ou volta (voltou a NULL). O ator vem da linha do
     * audit_log, como em todo evento. O nome do item NÃO está na linha (o `update` guarda só o
     * changeset, sem o estado), então o detalhe é fixo, como na lápide da Pasta — nada inventado.
     *
     * @return array{string, string, string, string|null}
     */
    private function resolverLixeira(?array $changes, string $tituloIda, string $tituloVolta): array
    {
        $foiParaALixeira = ($changes['diff']['changes']['excluidoEm']['to'] ?? null) !== null;

        return $foiParaALixeira
            ? [$tituloIda, 'bi-trash3', 'text-bg-danger', 'O item fica na lixeira da pasta até ser restaurado ou purgado.']
            : [$tituloVolta, 'bi-arrow-counterclockwise', 'text-bg-success', null];
    }

    private function resolverNomeMarcador(mixed $entry): ?string
    {
        $label = is_array($entry) ? ($entry['label'] ?? null) : null;
        if (is_string($label) && $label !== '') {
            return $label;
        }

        $id = is_array($entry) ? ($entry['id'] ?? null) : null;
        if ($id === null) {
            return null;
        }

        $id = (int) $id;
        if (!array_key_exists($id, $this->marcadorCache)) {
            $marcador = $this->marcadorRepository->find($id);
            $this->marcadorCache[$id] = $marcador?->getNome();
        }

        return $this->marcadorCache[$id];
    }

    private function resolverNomeAtor(?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        if (!array_key_exists($userId, $this->nomeCache)) {
            $user = $this->userRepository->find($userId);
            $this->nomeCache[$userId] = $user?->getFullName();
        }

        return $this->nomeCache[$userId];
    }

    /**
     * @return array{string, string, string, string|null} [titulo, icone, badgeCss, detalhe]
     */
    private function resolverAtualizacaoPasta(?array $changes): array
    {
        $diff = $changes['diff']['changes'] ?? [];

        // ANTES do laço de propósito: `marcarExcluida()` mexe em excluidaEm, excluidaPor E
        // situacao no mesmo flush. Deixado para o laço abaixo, o campo `situacao` casaria
        // primeiro e o histórico anunciaria "Status da pasta alterado" numa exclusão — o evento
        // mais importante da pasta apareceria com o nome do menos importante.
        if (is_array($diff) && array_key_exists('excluidaEm', $diff)) {
            $virouLapide = ($diff['excluidaEm']['to'] ?? null) !== null;

            return $virouLapide
                ? [
                    'Pasta excluída',
                    'bi-trash3',
                    'text-bg-danger',
                    'A pasta foi para a lixeira e pode ser restaurada.',
                ]
                : [
                    'Pasta restaurada',
                    'bi-arrow-counterclockwise',
                    'text-bg-success',
                    $this->detalheDaRestauracao($diff),
                ];
        }

        if (is_array($diff)) {
            foreach (array_keys($diff) as $field) {
                if (preg_match('/^clientes\[/', (string) $field)) {
                    return ['Cliente da pasta alterado', 'bi-pencil-square', 'text-bg-secondary', $this->extractChangeSummary($changes)];
                }
                if (preg_match('/^marcadores\[/', (string) $field)) {
                    [$titulo, $detalhe] = $this->resolverTituloMudancaMarcadores($diff);
                    return [$titulo, 'bi-tag', 'text-bg-warning', $detalhe];
                }
                if ((string) $field === 'responsavel') {
                    return ['Responsável alterado', 'bi-person-check', 'text-bg-secondary', $this->extractResponsavelTransicao($changes)];
                }
                if ((string) $field === 'status') {
                    return ['Status da pasta alterado', 'bi-pencil-square', 'text-bg-secondary', $this->extractChangeSummary($changes)];
                }
                if ((string) $field === 'prioridade') {
                    return ['Prioridade alterada', 'bi-flag-fill', 'text-bg-secondary', $this->descreverTransicaoPrioridade($diff['prioridade'] ?? null)];
                }
                if ((string) $field === 'carteira') {
                    return ['Carteira alterada', 'bi-folder-symlink', 'text-bg-secondary', $this->descreverTransicaoCarteira($diff['carteira'] ?? null)];
                }
                if ((string) $field === 'processo') {
                    return ['Processo vinculado atualizado', 'bi-pencil-square', 'text-bg-secondary', $this->extractChangeSummary($changes)];
                }
            }
        }

        return ['Pasta atualizada', 'bi-pencil-square', 'text-bg-secondary', $this->extractChangeSummary($changes)];
    }

    /**
     * @param array<string, mixed>|null $change
     */
    private function descreverTransicaoPrioridade(?array $change): ?string
    {
        if (!is_array($change)) {
            return null;
        }

        $para = isset($change['to']) && is_string($change['to']) && $change['to'] !== '' ? $this->labelPrioridade($change['to']) : null;
        $de   = isset($change['from']) && is_string($change['from']) && $change['from'] !== '' ? $this->labelPrioridade($change['from']) : null;

        if ($para === null) {
            return null;
        }

        return $de !== null ? sprintf('de %s para %s', $de, $para) : sprintf('definida para %s', $para);
    }

    /**
     * "de Sem carteira para Trabalhista": o mesmo texto do cartão do Registro (`MoverPastaDeCarteiraUseCase`).
     *
     * @param array<string, mixed>|null $change
     */
    private function descreverTransicaoCarteira(?array $change): ?string
    {
        $para = is_array($change) && is_string($change['to'] ?? null) ? CarteiraDaPasta::tryFrom($change['to']) : null;
        if ($para === null) {
            return null;
        }
        $de = is_string($change['from'] ?? null) ? CarteiraDaPasta::tryFrom($change['from']) : null;

        return sprintf('de %s para %s', CarteiraDaPasta::rotuloDe($de), $para->rotulo());
    }

    private function labelPrioridade(string $valor): string
    {
        return PrioridadePasta::tryFrom($valor)?->label() ?? $valor;
    }

    private function extractResponsavelTransicao(?array $changes): ?string
    {
        $diff = $changes['diff']['changes']['responsavel'] ?? null;
        if (!is_array($diff)) {
            return null;
        }

        $para = $this->resolverNomeEntrada($diff['to'] ?? null);
        $de   = $this->resolverNomeEntrada($diff['from'] ?? null);

        if ($para === null && $de === null) {
            return null;
        }

        if ($para !== null && $de !== null) {
            return sprintf("Responsável atualizado para %s\nAntes: %s", $para, $de);
        }

        if ($para !== null) {
            return sprintf('Responsável atualizado para %s', $para);
        }

        return sprintf('Responsável removido (era %s)', $de);
    }

    private function resolverNomeEntrada(mixed $entry): ?string
    {
        if (!is_array($entry)) {
            return null;
        }

        $label = isset($entry['label']) && is_string($entry['label']) && $entry['label'] !== ''
            ? $entry['label']
            : null;

        if ($label !== null) {
            return $label;
        }

        $id = isset($entry['id']) ? (int) $entry['id'] : null;
        if ($id === null || $id === 0) {
            return null;
        }

        return $this->resolverNomeAtor($id);
    }

    /**
     * @return array{string, string|null} [titulo, detalhe]
     */
    private function resolverTituloMudancaMarcadores(array $diff): array
    {
        $removidos   = [];
        $adicionados = [];

        foreach ($diff as $field => $change) {
            if (!preg_match('/^marcadores\[([+\-]):/', (string) $field, $m)) {
                continue;
            }

            $entry = $m[1] === '+' ? ($change['to'] ?? null) : ($change['from'] ?? null);
            $nome  = $this->resolverNomeMarcador($entry);

            if ($nome === null) {
                continue;
            }

            if ($m[1] === '+') {
                $adicionados[] = $nome;
            } else {
                $removidos[] = $nome;
            }
        }

        $temRemovidos   = $removidos !== [];
        $temAdicionados = $adicionados !== [];

        if ($temRemovidos && $temAdicionados) {
            $titulo  = 'Marcadores alterados';
            $detalhe = sprintf(
                "Removido de: %s\nAdicionado em: %s",
                implode(', ', $removidos),
                implode(', ', $adicionados)
            );
            return [$titulo, $detalhe];
        }

        if ($temAdicionados) {
            return ['Marcador adicionado', implode(', ', $adicionados)];
        }

        if ($temRemovidos) {
            return ['Marcador removido', implode(', ', $removidos)];
        }

        return ['Marcadores da pasta alterados', null];
    }

    /**
     * Resolve a atualização de uma Meta (Tarefa) num evento visual da timeline da pasta.
     * O `detalhe` carrega apenas o sufixo (a transição) — o nome da meta é exibido
     * separadamente como link pelo template (campos metaId/metaTitulo do DTO).
     *
     * @return array{string, string, string, string|null}
     */
    private function resolverAtualizacaoMeta(?array $changes): array
    {
        $diff = $changes['diff']['changes'] ?? [];

        if (is_array($diff)) {
            foreach (array_keys($diff) as $field) {
                if (preg_match('/^responsaveis\[/', (string) $field)) {
                    return ['Responsável da meta alterado', 'bi-person-check', 'text-bg-secondary', $this->resolverMudancaResponsaveis($diff)];
                }
            }

            if (isset($diff['status']) && is_array($diff['status'])) {
                [$titulo, $icone, $badge] = $this->resolverTransicaoStatusMeta(
                    (string) ($diff['status']['to'] ?? ''),
                );

                return [$titulo, $icone, $badge, null];
            }

            if (isset($diff['prazo']) && is_array($diff['prazo'])) {
                return ['Prazo da meta alterado', 'bi-calendar-event', 'text-bg-warning', $this->descreverTransicaoPrazo($diff['prazo'])];
            }
        }

        $resumo = $this->extractChangeSummary($changes);
        if ($resumo === null) {
            return ['', 'bi-pencil-square', 'text-bg-secondary', null];
        }

        return ['Meta atualizada', 'bi-pencil-square', 'text-bg-secondary', $resumo];
    }

    /**
     * @return array{string, string, string}
     */
    private function resolverTransicaoStatusMeta(string $para): array
    {
        return match (true) {
            $para === Tarefa::STATUS_CONCLUIDA  => ['Meta concluída', 'bi-check-circle', 'text-bg-success'],
            $para === Tarefa::STATUS_EM_REVISAO => ['Meta enviada para revisão', 'bi-send', 'text-bg-warning'],
            $para === Tarefa::STATUS_PENDENTE   => ['Meta devolvida como pendência', 'bi-arrow-return-left', 'text-bg-secondary'],
            default                             => ['Status da meta alterado', 'bi-pencil-square', 'text-bg-secondary'],
        };
    }

    /**
     * Observação de meta entra na timeline da pasta como evento curto. O nome da
     * meta (link) vem dos campos metaId/metaTitulo; o texto completo da observação
     * permanece visível apenas no chat da própria meta.
     */
    private function resolverObservacaoMeta(): array
    {
        return ['Observação na meta', 'bi-chat-left-text', 'text-bg-info', null];
    }

    /**
     * @param array<string, mixed> $diff
     */
    private function resolverMudancaResponsaveis(array $diff): ?string
    {
        $adicionados = [];
        $removidos   = [];

        foreach ($diff as $field => $change) {
            if (!preg_match('/^responsaveis\[([+\-]):/', (string) $field, $m)) {
                continue;
            }

            $entry = $m[1] === '+' ? ($change['to'] ?? null) : ($change['from'] ?? null);
            $nome  = is_array($entry) ? ($entry['label'] ?? null) : null;

            if (!is_string($nome) || $nome === '') {
                continue;
            }

            if ($m[1] === '+') {
                $adicionados[] = $nome;
            } else {
                $removidos[] = $nome;
            }
        }

        $partes = [];
        if ($adicionados !== []) {
            $partes[] = 'incluído ' . implode(', ', $adicionados);
        }
        if ($removidos !== []) {
            $partes[] = 'removido ' . implode(', ', $removidos);
        }

        return $partes === [] ? null : implode(' · ', $partes);
    }

    /**
     * @param array<string, mixed> $change
     */
    private function descreverTransicaoPrazo(array $change): ?string
    {
        $de   = is_string($change['from'] ?? null) && $change['from'] !== '' ? $this->formatarData($change['from']) : null;
        $para = is_string($change['to'] ?? null) && $change['to'] !== '' ? $this->formatarData($change['to']) : null;

        if ($de !== null && $para !== null) {
            return sprintf('de %s para %s', $de, $para);
        }

        if ($para !== null) {
            return sprintf('definido para %s', $para);
        }

        if ($de !== null) {
            return sprintf('removido (era %s)', $de);
        }

        return null;
    }

    /**
     * Resolve o alvo do link e o nome da meta para eventos de Meta.
     * metaId nulo ⇒ sem link (ex.: meta excluída), mas o nome ainda é exibido.
     *
     * @return array{int|null, string|null} [metaId, metaTitulo]
     */
    private function resolverReferenciaMeta(string $entityClass, string $action, ?string $entityId, ?array $changes): array
    {
        if (str_ends_with($entityClass, 'TarefaMensagem')) {
            if ($action !== 'create') {
                return [null, null];
            }

            $tarefa     = $changes['diff']['after']['tarefa'] ?? null;
            $tarefaId   = is_array($tarefa) && isset($tarefa['id']) ? (int) $tarefa['id'] : null;
            $tituloMeta = is_array($tarefa) && isset($tarefa['label']) && is_string($tarefa['label']) && $tarefa['label'] !== ''
                ? $tarefa['label']
                : null;

            return [$tarefaId > 0 ? $tarefaId : null, $tituloMeta];
        }

        if (!str_ends_with($entityClass, '\Tarefa')) {
            return [null, null];
        }

        $tarefaId   = $entityId !== null && ctype_digit($entityId) ? (int) $entityId : null;
        $tituloMeta = $this->resolverTituloMeta($tarefaId, $changes);

        // Meta excluída não recebe link (a tela da meta não existe mais).
        $metaId = $action === 'delete' ? null : $tarefaId;

        return [$metaId, $tituloMeta];
    }

    private function resolverTituloMeta(?int $tarefaId, ?array $changes): ?string
    {
        if ($tarefaId !== null) {
            if (!array_key_exists($tarefaId, $this->tituloMetaCache)) {
                $tarefa = $this->tarefaRepository->find($tarefaId);
                $this->tituloMetaCache[$tarefaId] = $tarefa?->getTitulo();
            }

            if ($this->tituloMetaCache[$tarefaId] !== null) {
                return $this->tituloMetaCache[$tarefaId];
            }
        }

        $titulo = $changes['diff']['after']['titulo'] ?? $changes['diff']['before']['titulo'] ?? null;

        return is_string($titulo) && $titulo !== '' ? $titulo : null;
    }

    private const DATE_FIELDS = ['dataAbertura', 'dataEncerramento', 'createdAt', 'updatedAt'];

    private function extractChangeSummary(?array $changes): ?string
    {
        $diff = $changes['diff']['changes'] ?? [];
        if (!is_array($diff) || $diff === []) {
            return null;
        }

        $parts = [];
        foreach ($diff as $field => $change) {
            $frase = $this->descreverMudanca($field, $change);
            if ($frase !== null) {
                $parts[] = $frase;
            }
        }

        if ($parts === []) {
            return null;
        }

        return implode(' · ', array_slice($parts, 0, 3));
    }

    private function descreverMudanca(string $field, mixed $change): ?string
    {
        // Mudanças em coleções ManyToMany: clientes[+:1], clientes[-:2]
        if (preg_match('/^(\w+)\[([+\-]):/', $field, $m)) {
            $colecao = $m[1];
            $operacao = $m[2];

            // Marcador: nome já vai no título, detalhe desnecessário
            if ($colecao === 'marcadores') {
                return null;
            }

            $label = self::FIELD_LABELS[$colecao] ?? $colecao;
            $nome = null;

            if (is_array($change['to'] ?? null)) {
                $nome = $change['to']['label'] ?? null;
            } elseif (is_array($change['from'] ?? null)) {
                $nome = $change['from']['label'] ?? null;
            }

            if ($operacao === '+') {
                return $nome ? sprintf('%s adicionado: %s', $label, $nome) : sprintf('%s adicionado', $label);
            }
            return $nome ? sprintf('%s removido: %s', $label, $nome) : sprintf('%s removido', $label);
        }

        $to   = $change['to'] ?? null;
        $from = $change['from'] ?? null;

        if ($field === 'enviarAoFinblue' || $field === 'respondidoAoFinbluePor') {
            return $field === 'enviarAoFinblue' ? self::respostaAoFinblue($to) : null;
        }

        // Associação com label (responsavel, processo, etc.)
        if (is_array($to) && isset($to['label'])) {
            $label = self::FIELD_LABELS[$field] ?? $field;
            return $to['label']
                ? sprintf('%s alterado para "%s"', $label, $to['label'])
                : sprintf('%s removido', $label);
        }

        // Campo de data
        if (in_array($field, self::DATE_FIELDS, true) && is_string($to) && $to !== '') {
            $label = self::FIELD_LABELS[$field] ?? $field;
            return sprintf('%s alterada para %s', $label, $this->formatarData($to));
        }

        // Status
        if ($field === 'status' && is_string($to)) {
            $mapa = [
                'ativo'       => 'ativa',
                'arquivado'   => 'arquivada',
                'arquivada'   => 'arquivada',
            ];
            return 'Pasta ' . ($mapa[$to] ?? $to);
        }

        // Campo de texto simples
        $label = self::FIELD_LABELS[$field] ?? null;
        if ($label === null) {
            return null;
        }

        if (is_string($to) && $to !== '') {
            return sprintf('%s alterado para "%s"', $label, $to);
        }

        if ($to === null && $from !== null) {
            return sprintf('%s removido', $label);
        }

        return sprintf('%s atualizado', $label);
    }

    /** "Enviar ao FinBlue?" na aba Documentos; quem respondeu já aparece como autor do evento. */
    private static function respostaAoFinblue(mixed $resposta): string
    {
        return match ($resposta) {
            true => 'Envio ao FinBlue confirmado',
            false => 'Marcado para não enviar ao FinBlue',
            default => 'Resposta sobre o envio ao FinBlue desfeita',
        };
    }

    private function formatarData(string $valor): string
    {
        try {
            $dt = new \DateTimeImmutable($valor);
            return $dt->format('d/m/Y');
        } catch (\Throwable) {
            return $valor;
        }
    }

    /**
     * Restaurar com o número já reusado grava `nup` junto com a limpeza da lápide: o detalhe diz o
     * número novo e o antigo. Sem troca de número, não há detalhe.
     *
     * @param array<string, mixed> $diff
     */
    private function detalheDaRestauracao(array $diff): ?string
    {
        $de = $diff['nup']['from'] ?? null;
        $para = $diff['nup']['to'] ?? null;
        if (!is_string($de) || !is_string($para) || $de === '' || $para === '' || $de === $para) {
            return null;
        }

        return sprintf('Restaurada com o número %s; antes era %s.', $para, $de);
    }
}
