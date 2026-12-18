<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Entity\Auth\User;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Confere um código contra o usuário, pela forma da conta: o do aplicativo (TOTP, com anti-reuso) ou o enviado por
 * e-mail ({@see CodigoPorEmail}, vale uma vez); ou um de recuperação (vale uma vez), que serve às duas formas. Conta no
 * aplicativo nunca aceita código de e-mail, e o contrário também não.
 * Os casos de uso chamam com a linha do usuário travada (lock pessimista), então dois pedidos com o mesmo código não
 * passam os dois, e a contagem do limitador também fica em fila por usuário.
 *
 * Limitador `dois_fatores_por_usuario` (5 em 15 min, de qualquer sessão): sem ele, quem tem a senha testaria os seis
 * dígitos à vontade. Só o código recusado gasta tentativa; o certo não conta e não zera a contagem (senão quem tem a
 * senha ganharia tentativas novas a cada entrada da dona da conta).
 */
final class ConferenciaDoCodigo
{
    public function __construct(
        private readonly Totp $totp,
        private readonly SegredoDoUsuario $segredo,
        private readonly CodigosDeRecuperacao $codigos,
        private readonly CodigoPorEmail $codigoPorEmail,
        private readonly ClockInterface $relogio,
        #[Autowire(service: 'limiter.dois_fatores_por_usuario')]
        private readonly RateLimiterFactoryInterface $limites,
    ) {
    }

    /**
     * O que a janela mandou: de recuperação quando esse campo veio preenchido, ou quando só ele veio (vazio, para a
     * recusa falar do campo certo). O formulário sem JavaScript manda os dois campos, e aí vazio não escolhe nada.
     *
     * @return array{string, bool} o código e se é de recuperação
     */
    public static function escolher(?string $codigo, ?string $recuperacao): array
    {
        $porRecuperacao = '' !== trim((string) $recuperacao) || (null !== $recuperacao && null === $codigo);

        return [(string) ($porRecuperacao ? $recuperacao : $codigo), $porRecuperacao];
    }

    /** @throws TentativasDemais */
    public function exigirTentativaLivre(User $usuario): void
    {
        // Só olha (consumo zero): a tentativa é gasta quando o código é recusado.
        $situacao = $this->limites->create(self::chave($usuario))->consume(0);
        if (0 < $situacao->getRemainingTokens()) {
            return;
        }

        throw $this->tentativasDemais($situacao->getRetryAfter());
    }

    /**
     * O código da forma da conta ou um de recuperação, como a janela do código deixa escolher (entrada e
     * Configurações). `$finalidade` diz qual código por e-mail vale: o da entrada ou o da confirmação nas
     * Configurações; não pesa na forma aplicativo.
     *
     * @throws TentativasDemais quando o erro gastou a última
     */
    public function conferir(User $usuario, string $codigo, bool $porRecuperacao, string $finalidade = CodigoPorEmail::CONFIRMACAO): bool
    {
        if ($porRecuperacao) {
            return $this->conferirDeRecuperacao($usuario, $codigo);
        }

        return FormaDaSegundaEtapa::Email === $usuario->getFormaDaSegundaEtapa()
            ? $this->conferirDoEmail($usuario, $codigo, $finalidade)
            : $this->conferirDoAplicativo($usuario, $codigo);
    }

    /**
     * O código que prova, na ativação pela forma e-mail, que a pessoa recebe o e-mail da conta. O errado gasta
     * tentativa do mesmo limitador: seis dígitos não ficam livres para tentar.
     *
     * @throws TentativasDemais quando o erro gastou a última
     */
    public function conferirAtivacaoPorEmail(User $usuario, string $codigo): bool
    {
        return $this->conferirDoEmail($usuario, $codigo, CodigoPorEmail::ATIVACAO);
    }

    /**
     * O código enviado por e-mail nesta sessão (para esta finalidade). Recusado: gasta uma tentativa, como o do
     * aplicativo.
     *
     * @throws TentativasDemais quando o erro gastou a última
     */
    private function conferirDoEmail(User $usuario, string $codigo, string $finalidade): bool
    {
        if ($this->codigoPorEmail->conferir($usuario, $codigo, $finalidade)) {
            return true;
        }
        $this->gastarTentativa($usuario);

        return false;
    }

    /**
     * Certo: guarda o passo usado e devolve true. Recusado: gasta uma tentativa.
     *
     * @throws TentativasDemais quando o erro gastou a última
     */
    private function conferirDoAplicativo(User $usuario, string $codigo): bool
    {
        $passo = $this->totp->conferir($this->segredo->decifrar($usuario), $codigo, $usuario->getDoisFatoresUltimoPasso());
        if (null === $passo) {
            $this->gastarTentativa($usuario);

            return false;
        }
        $usuario->registrarPassoUsado($passo);

        return true;
    }

    /**
     * Certo: tira o código da lista e devolve true. Recusado (errado ou já usado): gasta uma tentativa.
     *
     * @throws TentativasDemais quando o erro gastou a última
     */
    private function conferirDeRecuperacao(User $usuario, string $codigo): bool
    {
        $resumo = $this->codigos->resumoDe($usuario, $codigo);
        if (null !== $resumo && $usuario->usarCodigoDeRecuperacao($resumo)) {
            return true;
        }
        $this->gastarTentativa($usuario);

        return false;
    }

    /** O erro que gasta a última tentativa já trava: o quinto código errado encerra a pendência da entrada. */
    private function gastarTentativa(User $usuario): void
    {
        $situacao = $this->limites->create(self::chave($usuario))->consume();
        if (0 < $situacao->getRemainingTokens() && $situacao->isAccepted()) {
            return;
        }

        throw $this->tentativasDemais($situacao->getRetryAfter());
    }

    private function tentativasDemais(\DateTimeImmutable $liberaEm): TentativasDemais
    {
        $segundos = $liberaEm->getTimestamp() - $this->relogio->now()->getTimestamp();

        return new TentativasDemais(max(1, (int) ceil($segundos / 60)));
    }

    private static function chave(User $usuario): string
    {
        return 'usuario:' . $usuario->getId();
    }
}
