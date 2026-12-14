<?php

declare(strict_types=1);

namespace App\Shared\DepositoDeBackup;

use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;

/**
 * O depósito remoto dos ZIPs de "Backup e Exportação de Dados" (spec `backup-e-exportacao-de-dados.md`, seção 9).
 *
 * Não é o espelho: aqui o objeto remoto é a ÚNICA cópia, não passa pela outbox e é apagado na hora. Por isso a
 * categoria `BACKUP_ZIP` continua em `PoliticaDeEspelhamento::NUNCA_ESPELHADAS`.
 *
 * Todo método recusa, sem chamar a rede, chave que não seja de {@see ChaveNoDeposito}.
 */
interface DepositoDeBackup
{
    /** Há endereço e credencial? Sem eles o ZIP fica no disco. Não revela valor nenhum. */
    public function estaConfigurado(): bool;

    /**
     * Envia o ZIP e só volta depois de o depósito confirmar o objeto com o tamanho esperado. Não apaga nem fecha a
     * origem: quem chama só descarta o arquivo local depois de este método voltar sem exceção.
     *
     * A chave é sempre nova ({@see ChaveNoDeposito::novoNome()}): um envio que falha apaga o que houver nela.
     *
     * @param resource $zip    stream legível e rebobinável
     * @param string   $sha256 hex de 64 caracteres do ZIP, medido por quem chama
     *
     * @throws ChaveDeArquivoInvalida
     * @throws FalhaNoDeposito
     */
    public function enviar(string $chave, mixed $zip, int $tamanhoBytes, string $sha256): void;

    /**
     * O tamanho do objeto, ou null quando ele não existe.
     *
     * @throws ChaveDeArquivoInvalida
     * @throws FalhaNoDeposito quando não foi possível perguntar
     */
    public function tamanhoDe(string $chave): ?int;

    /**
     * Os bytes de `$inicio` a `$fim` (os dois incluídos), em blocos, sem carregar o objeto inteiro em memória.
     *
     * A rede só é chamada quando se percorre o resultado. Quem responde a um download pergunta {@see tamanhoDe()} antes
     * de mandar os cabeçalhos e não pede além do último byte: intervalo maior que o objeto é falha.
     *
     * @return iterable<string>
     *
     * @throws ChaveDeArquivoInvalida
     * @throws FalhaNoDeposito
     */
    public function ler(string $chave, int $inicio, int $fim): iterable;

    /**
     * Apaga o objeto e confere que ele saiu. Objeto que já não existe conta como apagado.
     *
     * @throws ChaveDeArquivoInvalida
     * @throws FalhaNoDeposito quando o depósito recusa, não responde, ou o objeto continua lá
     */
    public function excluir(string $chave): void;
}
