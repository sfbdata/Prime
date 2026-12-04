<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Entity\Auth\User;

/**
 * Envio do link (fluxo antigo) e do código (desenho 10) de redefinição de senha.
 *
 * Existe como interface porque o UseCase que a usa decide, sozinho, se envia ou não —
 * e essa decisão é o que sustenta a resposta neutra (RN02). O teste precisa observar
 * essa decisão sem SMTP no caminho.
 */
interface RedefinicaoSenhaMailerInterface
{
    /**
     * @param string $token token EM CLARO, que vai na URL do e-mail (o banco guarda só o hash)
     *
     * @throws \RuntimeException se o transporte falhar
     */
    public function enviarLink(User $user, string $token): void;

    /**
     * Envia o código de 6 números da senha por código (desenho 10).
     *
     * @param string $codigo código EM CLARO (o banco guarda só o HMAC dele)
     *
     * @throws \RuntimeException se o transporte falhar
     */
    public function enviarCodigo(User $user, string $codigo): void;

    /**
     * Avisa a dona da conta que o código da senha errou tantas vezes que a recuperação ficou fechada por um dia
     * (teto da conta, auditoria 3.14). Sai uma vez por teto atingido.
     *
     * @throws \RuntimeException se o transporte falhar
     */
    public function avisarTetoDeTentativas(User $user): void;

    /**
     * Avisa a dona da conta que outra pessoa trocou a senha dela pela ficha do colaborador. A senha não vai no texto.
     *
     * @throws \RuntimeException se o transporte falhar
     */
    public function avisarSenhaAlterada(User $user, string $escritorio): void;
}
