<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Entity\Auth\User;
use App\Shared\Email\IdentidadeDeEmail;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * E-mail "Aviso de segurança do BlueJus" à própria pessoa quando a verificação em duas etapas muda: ativada,
 * desativada, códigos novos, código de recuperação usado (com quantos restam) e zerada pelo suporte. Quem tem só a
 * senha não consegue mexer na verificação sem o aplicativo, mas o aviso faz a dona do acesso saber na hora.
 *
 * Vai depois de a mudança estar gravada: falha no envio fica no log e não desfaz nada nem vira erro na tela.
 */
final class AvisoDeSeguranca
{
    public const ATIVADA = 'ativada';
    public const DESATIVADA = 'desativada';
    public const CODIGOS_NOVOS = 'codigos_novos';
    public const RECUPERACAO_USADA = 'recuperacao_usada';
    public const ZERADA_PELO_SUPORTE = 'zerada_pelo_suporte';

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly Environment $twig,
        private readonly TranslatorInterface $tradutor,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly IdentidadeDeEmail $identidadeDeEmail,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** `$restantes` só vale para RECUPERACAO_USADA. */
    public function enviar(User $usuario, string $aconteceu, int $restantes = 0): void
    {
        $dados = [
            'nome' => $usuario->getFullName() ?? $usuario->getEmail(),
            'aconteceu' => $this->frase($aconteceu, $restantes, $usuario->getFormaDaSegundaEtapa()),
            'link' => $this->urlGenerator->generate('auth_senha_esqueci', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ];

        try {
            $email = (new Email())
                ->to((string) $usuario->getEmail())
                ->text($this->twig->render('email/aviso_dois_fatores.txt.twig', $dados))
                ->html($this->twig->render('email/aviso_dois_fatores.html.twig', $dados));
            $this->identidadeDeEmail->aplicar($email, $this->tradutor->trans('emails.aviso_dois_fatores.titulo'));
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            $this->logger->error('Aviso da verificação em duas etapas: o e-mail não saiu.', ['exception' => $e, 'aconteceu' => $aconteceu]);
        }
    }

    private function frase(string $aconteceu, int $restantes, FormaDaSegundaEtapa $forma): string
    {
        return match ($aconteceu) {
            self::ATIVADA => $this->tradutor->trans(FormaDaSegundaEtapa::Email === $forma ? 'emails.aviso_dois_fatores.ativada_email' : 'emails.aviso_dois_fatores.ativada'),
            self::DESATIVADA => $this->tradutor->trans('emails.aviso_dois_fatores.desativada'),
            self::CODIGOS_NOVOS => $this->tradutor->trans('emails.aviso_dois_fatores.codigos_novos'),
            self::RECUPERACAO_USADA => $this->tradutor->trans('emails.aviso_dois_fatores.recuperacao_usada', ['restantes' => $restantes]),
            self::ZERADA_PELO_SUPORTE => $this->tradutor->trans('emails.aviso_dois_fatores.zerada_pelo_suporte'),
            default => throw new \InvalidArgumentException('Aviso de segurança desconhecido.'),
        };
    }
}
