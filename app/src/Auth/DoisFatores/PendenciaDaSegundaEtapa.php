<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Security\GoogleAuthenticator;
use App\Security\UserAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * A entrada que espera o código (spec duas-etapas, "Entrada"): quem é, desde quando, se marcou "Manter conectado", por
 * qual autenticador veio e, na entrada pelo Google, a identidade a ligar na conclusão. Mora na sessão, nunca vem do
 * navegador, e vale 10 minutos: vencida, a senha é pedida de novo.
 */
final class PendenciaDaSegundaEtapa
{
    public const SESSAO = '_bj_segunda_etapa';
    public const VALIDADE_EM_SEGUNDOS = 600;

    /** @param array{sub: string, email: string, nome: string, dominio: string}|null $identidadeDoGoogle */
    public function __construct(
        public readonly int $usuarioId,
        public readonly int $desde,
        public readonly bool $manterConectado,
        public readonly string $autenticador,
        public readonly ?array $identidadeDoGoogle = null,
    ) {
    }

    public function guardar(SessionInterface $sessao): void
    {
        $sessao->set(self::SESSAO, [
            'usuario' => $this->usuarioId,
            'desde' => $this->desde,
            'manter' => $this->manterConectado,
            'autenticador' => $this->autenticador,
            'google' => $this->identidadeDoGoogle,
        ]);
    }

    /** A pendência guardada, vencida ou não; null se não há nenhuma (ou se o que está lá não tem o formato). */
    public static function daSessao(SessionInterface $sessao): ?self
    {
        $dados = $sessao->get(self::SESSAO);
        if (!\is_array($dados) || !\is_int($dados['usuario'] ?? null) || !\is_int($dados['desde'] ?? null)) {
            return null;
        }
        $google = $dados['google'] ?? null;

        return new self(
            $dados['usuario'],
            $dados['desde'],
            true === ($dados['manter'] ?? false),
            \is_string($dados['autenticador'] ?? null) ? $dados['autenticador'] : '',
            \is_array($google) ? self::identidade($google) : null,
        );
    }

    /**
     * O que a tela de login precisa para abrir a janela do código: null sem pendência válida. A vencida
     * sai da sessão aqui, e a tela volta a pedir a senha.
     *
     * @return array{expiraEm: int, provedor: string}|null `expiraEm` em segundos Unix; `provedor` (senha, google ou
     *                                                     outro) escolhe o subtítulo, sem levar e-mail nem identificador
     */
    public static function paraATela(Request $request, int $agora): ?array
    {
        if (!$request->hasSession()) {
            return null;
        }
        $pendencia = self::daSessao($request->getSession());
        if (null === $pendencia) {
            return null;
        }
        if ($pendencia->vencida($agora)) {
            self::esquecer($request->getSession());

            return null;
        }

        return [
            'expiraEm' => $pendencia->desde + self::VALIDADE_EM_SEGUNDOS,
            'provedor' => match ($pendencia->autenticador) {
                UserAuthenticator::class => 'senha',
                GoogleAuthenticator::class => 'google',
                default => 'outro',
            },
        ];
    }

    public static function esquecer(SessionInterface $sessao): void
    {
        $sessao->remove(self::SESSAO);
    }

    public function vencida(int $agora): bool
    {
        return $agora - $this->desde > self::VALIDADE_EM_SEGUNDOS;
    }

    /**
     * @param array<mixed> $google
     *
     * @return array{sub: string, email: string, nome: string, dominio: string}
     */
    private static function identidade(array $google): array
    {
        return [
            'sub' => \is_string($google['sub'] ?? null) ? $google['sub'] : '',
            'email' => \is_string($google['email'] ?? null) ? $google['email'] : '',
            'nome' => \is_string($google['nome'] ?? null) ? $google['nome'] : '',
            'dominio' => \is_string($google['dominio'] ?? null) ? $google['dominio'] : '',
        ];
    }
}
