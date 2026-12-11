<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Entity\Auth\User;
use App\Sync\Service\CifradorDeSegredo;

/**
 * Cifra e decifra o segredo TOTP preso ao usuário, com o {@see CifradorDeSegredo} (sodium, chave `SYNC_CRYPTO_KEY`,
 * fora do banco). Sem a chave o cifrador lança: nada ativa (falha fechada).
 *
 * O cifrador não tem dado associado; o contexto (`usuario:<id>:2fa`) vai dentro do texto cifrado e é conferido ao
 * abrir. Assim o segredo copiado para a linha de outro usuário não abre lá.
 */
final class SegredoDoUsuario
{
    private const SEPARADOR = "\n";

    public function __construct(
        private readonly CifradorDeSegredo $cifrador,
    ) {
    }

    public function cifrar(User $usuario, #[\SensitiveParameter] string $segredo): string
    {
        return $this->cifrador->cifrar(self::contexto($usuario) . self::SEPARADOR . $segredo);
    }

    public function decifrar(User $usuario): string
    {
        $guardado = $usuario->getDoisFatoresSegredo();
        if (null === $guardado) {
            throw new \LogicException('Usuário sem segredo de verificação.');
        }

        $aberto = $this->cifrador->decifrar($guardado);
        $prefixo = self::contexto($usuario) . self::SEPARADOR;
        if (!hash_equals($prefixo, substr($aberto, 0, \strlen($prefixo)))) {
            throw new \RuntimeException('O segredo da verificação não pertence a este usuário.');
        }

        return substr($aberto, \strlen($prefixo));
    }

    private static function contexto(User $usuario): string
    {
        $id = $usuario->getId();
        if (null === $id) {
            throw new \LogicException('Usuário sem id não guarda segredo de verificação.');
        }

        return 'usuario:' . $id . ':2fa';
    }
}
