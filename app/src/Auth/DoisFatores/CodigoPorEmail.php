<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Entity\Auth\User;
use App\Shared\Email\IdentidadeDeEmail;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * O código de seis dígitos da segunda etapa pela forma e-mail (spec entrada-google-apple-codigo-por-email, "Regras do
 * código"). Gerado com `random_int`, enviado ao e-mail da conta e guardado na sessão só como resumo HMAC-SHA256 (id do
 * usuário, finalidade e código), com chave derivada por HKDF da `SYNC_CRYPTO_KEY` e rótulo próprio.
 *
 * Finalidades: `entrada` (a janela do login, vale até o fim da pendência, até 3 envios por pendência), `ativacao`
 * (prova de que a pessoa recebe o e-mail antes de ligar) e `confirmacao` (desativar ou gerar códigos novos). Um código
 * por sessão: o envio seguinte anula o anterior; acertar o tira da sessão.
 *
 * Reenvio só depois de 60 segundos. Limitadores por usuário, de qualquer sessão: `dois_fatores_envio_por_hora` (5) e
 * `dois_fatores_envio_por_dia` (10); abrir outra entrada não os zera. O envio é síncrono: a falha vira
 * {@see EnvioDoCodigoRecusado} e a janela oferece reenviar ou o código de recuperação.
 */
final class CodigoPorEmail
{
    public const ENTRADA = 'entrada';
    public const ATIVACAO = 'ativacao';
    public const CONFIRMACAO = 'confirmacao';

    public const SESSAO = '_bj_codigo_email';
    public const VALIDADE_EM_SEGUNDOS = 600;
    public const ESPERA_PARA_REENVIAR = 60;
    public const ENVIOS_POR_ENTRADA = 3;

    private const ROTULO_DA_CHAVE = 'bluejus:duas-etapas:codigo-por-email';
    private const DIGITOS = 6;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly MailerInterface $mailer,
        private readonly Environment $twig,
        private readonly TranslatorInterface $tradutor,
        private readonly IdentidadeDeEmail $identidadeDeEmail,
        private readonly ClockInterface $relogio,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'limiter.dois_fatores_envio_por_hora')]
        private readonly RateLimiterFactoryInterface $enviosPorHora,
        #[Autowire(service: 'limiter.dois_fatores_envio_por_dia')]
        private readonly RateLimiterFactoryInterface $enviosPorDia,
        #[\SensitiveParameter] private readonly string $syncCryptoKey,
    ) {
    }

    /**
     * Envia um código novo, que anula o anterior. `$validoAte` (segundos Unix) é o fim da pendência na entrada: o
     * reenvio não renova o prazo. Nas Configurações o código vale 10 minutos a partir do envio.
     *
     * @return int quando o reenvio fica livre (segundos Unix)
     *
     * @throws EnvioDoCodigoRecusado cedo demais, limite alcançado ou falha do e-mail
     * @throws \RuntimeException     a chave do servidor faltou
     */
    public function enviar(User $usuario, string $finalidade, ?int $validoAte = null): int
    {
        self::exigirFinalidade($finalidade);
        $sessao = $this->requestStack->getSession();
        $agora = $this->relogio->now()->getTimestamp();
        $validoAte ??= $agora + self::VALIDADE_EM_SEGUNDOS;

        $anterior = self::guardado($sessao, $usuario, $finalidade);
        $mesmaEntrada = null !== $anterior && (self::ENTRADA !== $finalidade || $anterior['validoAte'] === $validoAte);
        if ($mesmaEntrada && $agora < $anterior['enviadoEm'] + self::ESPERA_PARA_REENVIAR) {
            throw EnvioDoCodigoRecusado::espere($anterior['enviadoEm'] + self::ESPERA_PARA_REENVIAR - $agora);
        }
        $envios = $mesmaEntrada ? $anterior['envios'] : 0;
        if (self::ENTRADA === $finalidade && $envios >= self::ENVIOS_POR_ENTRADA) {
            throw EnvioDoCodigoRecusado::limite($validoAte - $agora);
        }
        $this->gastarEnvio($usuario, $agora);

        $codigo = str_pad((string) random_int(0, 999999), self::DIGITOS, '0', \STR_PAD_LEFT);
        $resumo = $this->resumo($usuario, $finalidade, $codigo);
        $this->mandar($usuario, $codigo, $finalidade);

        $sessao->set(self::SESSAO, [
            'usuario' => (int) $usuario->getId(),
            'finalidade' => $finalidade,
            'resumo' => $resumo,
            'enviadoEm' => $agora,
            'validoAte' => $validoAte,
            'envios' => $envios + 1,
        ]);

        return $agora + self::ESPERA_PARA_REENVIAR;
    }

    /** Certo, dentro do prazo e da finalidade: sai da sessão (vale uma vez) e devolve true. */
    public function conferir(User $usuario, #[\SensitiveParameter] string $digitado, string $finalidade): bool
    {
        $sessao = $this->requestStack->getSession();
        $guardado = self::guardado($sessao, $usuario, $finalidade);
        $codigo = preg_replace('/\D/', '', $digitado) ?? '';
        if (null === $guardado || self::DIGITOS !== \strlen($codigo) || $this->relogio->now()->getTimestamp() > $guardado['validoAte']) {
            return false;
        }
        if (!hash_equals($guardado['resumo'], $this->resumo($usuario, $finalidade, $codigo))) {
            return false;
        }
        self::esquecer($sessao);

        return true;
    }

    /**
     * O que a janela precisa: quando o reenvio fica livre (0 sem código enviado) e se ainda pode reenviar.
     *
     * @return array{reenvioEm: int, podeReenviar: bool}
     */
    public static function situacao(SessionInterface $sessao, int $usuarioId, string $finalidade): array
    {
        $dados = $sessao->get(self::SESSAO);
        if (!\is_array($dados) || $usuarioId !== ($dados['usuario'] ?? null) || $finalidade !== ($dados['finalidade'] ?? null)) {
            return ['reenvioEm' => 0, 'podeReenviar' => true];
        }
        $envios = \is_int($dados['envios'] ?? null) ? $dados['envios'] : 0;

        return [
            'reenvioEm' => (\is_int($dados['enviadoEm'] ?? null) ? $dados['enviadoEm'] : 0) + self::ESPERA_PARA_REENVIAR,
            'podeReenviar' => self::ENTRADA !== $finalidade || $envios < self::ENVIOS_POR_ENTRADA,
        ];
    }

    public static function esquecer(SessionInterface $sessao): void
    {
        $sessao->remove(self::SESSAO);
    }

    /** Só o código da entrada; o das Configurações, se houver, fica. */
    public static function esquecerDaEntrada(SessionInterface $sessao): void
    {
        $dados = $sessao->get(self::SESSAO);
        if (\is_array($dados) && self::ENTRADA === ($dados['finalidade'] ?? null)) {
            $sessao->remove(self::SESSAO);
        }
    }

    /** `f•••@gmail.com`: a primeira letra e o domínio, para a pessoa reconhecer o endereço sem expô-lo inteiro. */
    public static function mascarar(string $email): string
    {
        $arroba = strrpos($email, '@');
        if (false === $arroba || 0 === $arroba) {
            return '•••';
        }

        return mb_substr($email, 0, 1) . '•••' . substr($email, $arroba);
    }

    /** @throws EnvioDoCodigoRecusado quando um dos dois limites acabou; só gasta se os dois têm folga */
    private function gastarEnvio(User $usuario, int $agora): void
    {
        $chave = 'usuario:' . $usuario->getId();
        foreach ([$this->enviosPorHora, $this->enviosPorDia] as $limites) {
            $situacao = $limites->create($chave)->consume(0);
            if (0 >= $situacao->getRemainingTokens()) {
                throw EnvioDoCodigoRecusado::limite($situacao->getRetryAfter()->getTimestamp() - $agora);
            }
        }
        $this->enviosPorHora->create($chave)->consume();
        $this->enviosPorDia->create($chave)->consume();
    }

    private function mandar(User $usuario, #[\SensitiveParameter] string $codigo, string $finalidade): void
    {
        $dados = [
            'nome' => $usuario->getFullName() ?? $usuario->getEmail(),
            'codigo' => $codigo,
            'para' => $this->tradutor->trans('emails.codigo_dois_fatores.para_' . $finalidade),
        ];
        try {
            $email = (new Email())
                ->to((string) $usuario->getEmail())
                ->text($this->twig->render('email/codigo_dois_fatores.txt.twig', $dados))
                ->html($this->twig->render('email/codigo_dois_fatores.html.twig', $dados));
            $this->identidadeDeEmail->aplicar($email, $this->tradutor->trans('emails.codigo_dois_fatores.titulo', ['codigo' => $codigo]));
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            $this->logger->error('Código da verificação em duas etapas: o e-mail não saiu.', ['exception' => $e, 'finalidade' => $finalidade]);

            throw EnvioDoCodigoRecusado::falhou();
        }
    }

    /** @return array{resumo: string, enviadoEm: int, validoAte: int, envios: int}|null */
    private static function guardado(SessionInterface $sessao, User $usuario, string $finalidade): ?array
    {
        $dados = $sessao->get(self::SESSAO);
        if (!\is_array($dados) || $usuario->getId() !== ($dados['usuario'] ?? null) || $finalidade !== ($dados['finalidade'] ?? null)) {
            return null;
        }
        if (!\is_string($dados['resumo'] ?? null) || !\is_int($dados['enviadoEm'] ?? null) || !\is_int($dados['validoAte'] ?? null)) {
            return null;
        }

        return [
            'resumo' => $dados['resumo'],
            'enviadoEm' => $dados['enviadoEm'],
            'validoAte' => $dados['validoAte'],
            'envios' => \is_int($dados['envios'] ?? null) ? $dados['envios'] : 1,
        ];
    }

    private function resumo(User $usuario, string $finalidade, #[\SensitiveParameter] string $codigo): string
    {
        $id = $usuario->getId();
        if (null === $id) {
            throw new \LogicException('Usuário sem id não recebe código por e-mail.');
        }
        $mestra = base64_decode($this->syncCryptoKey, true);
        if (false === $mestra || SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($mestra)) {
            throw new \RuntimeException('SYNC_CRYPTO_KEY ausente ou inválida: o código por e-mail não é gerado.');
        }

        return hash_hmac('sha256', 'usuario:' . $id . ':' . $finalidade . ':' . $codigo, hash_hkdf('sha256', $mestra, 32, self::ROTULO_DA_CHAVE));
    }

    private static function exigirFinalidade(string $finalidade): void
    {
        if (!\in_array($finalidade, [self::ENTRADA, self::ATIVACAO, self::CONFIRMACAO], true)) {
            throw new \InvalidArgumentException('Finalidade do código por e-mail desconhecida: ' . $finalidade . '.');
        }
    }
}
