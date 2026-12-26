<?php

declare(strict_types=1);

namespace App\Sync\Service;

use App\Sync\Exception\TokenDoDriveRecusadoException;

interface GoogleDriveClientInterface
{
    /** Cria uma pasta filha de $parentId no Shared Drive. Retorna o ID da pasta criada. */
    public function criarPasta(string $nome, string $parentId): string;

    /**
     * Lista as subpastas imediatas de $parentId.
     * @return list<array{id: string, nome: string}>
     */
    public function listarSubpastas(string $parentId): array;

    /**
     * Lista os arquivos (não-pastas) diretos de $folderId.
     * @return list<array{id: string, nome: string, tamanho: int, mimeType: string}>
     */
    public function listarArquivos(string $folderId): array;

    /** Envia um arquivo local para $folderId. Retorna o ID do arquivo criado. */
    public function enviarArquivo(string $folderId, string $nome, string $caminhoLocal, string $mimeType): string;

    /**
     * Baixa o arquivo $fileId para $destinoLocal. Só retorna quando o Drive entregou o conteúdo (resposta
     * final 200). Em qualquer outro caso lança {@see \App\Sync\Exception\TokenDoDriveRecusadoException}
     * (o Google não deu access token utilizável; nenhuma chamada saiu) ou
     * {@see \App\Sync\Exception\DownloadDoDriveFalhouException} (qualquer outra falha: resposta que não é
     * 200, transferência, renovação no caminho, erro da biblioteca do Google) — e $destinoLocal não fica
     * com conteúdo. O chamador nunca persiste nada de um download que lançou (DT-8).
     */
    public function baixarArquivo(string $fileId, string $destinoLocal): void;

    /**
     * Converte um arquivo nativo do Google (Docs, Planilhas, Apresentações) para $mimeTypeDestino e grava em
     * $destinoLocal (`files.export`). Mesmo contrato de falha do {@see baixarArquivo()}.
     */
    public function exportarArquivo(string $fileId, string $mimeTypeDestino, string $destinoLocal): void;

    /**
     * Nome, tipo, tamanho e pastas-mãe de um item (pasta ou arquivo). Null quando o item não existe, está na
     * lixeira ou a conta do escritório não o enxerga.
     *
     * @return array{id: string, nome: string, mimeType: string, tamanho: int, pais: list<string>}|null
     */
    public function metadados(string $id): ?array;

    /**
     * Renomeia a pasta $folderId no Drive (spec fase2 §12.5/D12.4 — requisito R3).
     *
     * O sistema é a fonte: quando o número/cliente/ação da pasta muda aqui, o Drive tem de
     * acompanhar. Até 2026-08 isto não existia — renomear no sistema NÃO mexia no Drive, e a
     * divergência só era REPORTADA pelo reconciliador, nunca corrigida.
     *
     * Chamar apenas quando o nome realmente mudou: renomear é WRITE e pesa mais na cota da
     * API do que uma leitura. Varrer as 1070 pastas renomeando todas de hora em hora seria
     * desperdício e risco de rate limit (D12.3).
     */
    public function renomearPasta(string $folderId, string $novoNome): void;

    /**
     * A recusa do token que esta instância já viu (o Google não renovou a credencial), ou null. Os laços do
     * reconciliador contam a falha de cada item e seguem; é por aqui que a rodada sabe que o escritório precisa
     * reconectar o Drive.
     */
    public function tokenRecusado(): ?TokenDoDriveRecusadoException;
}
