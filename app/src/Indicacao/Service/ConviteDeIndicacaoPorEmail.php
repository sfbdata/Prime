<?php

declare(strict_types=1);

namespace App\Indicacao\Service;

use App\Comercial\Envio\MensagemDeEmail;
use App\Comercial\Envio\TipoDeEnvio;
use App\Entity\Auth\User;
use App\Indicacao\Entity\Indicacao;
use Twig\Environment;

/**
 * O e-mail do convite "Indicar o BlueJus" (o primeiro envio e o reenvio da tela Convidar Amigos): modelo FIXO, pela
 * lista `indicacao` do Carteiro. O texto livre da caixa vai só no WhatsApp (e-mail da plataforma com texto livre vira
 * canal de spam); nem o nome digitado do convidado entra, só no registro. O corpo fixo é o do catálogo ou o que o
 * Master gravou no painel (TextoDoConvite); o nome de quem indica e o link entram sozinhos.
 */
final class ConviteDeIndicacaoPorEmail
{
    public const LISTA = 'indicacao';
    public const ORIGEM = 'indicacao';
    public const TEMPLATE = 'email/indicacao/convite.html.twig';

    public function __construct(
        private readonly CodigoDeIndicacao $codigos,
        private readonly Environment $twig,
        private readonly TextoDoConvite $texto,
    ) {
    }

    public function mensagem(Indicacao $indicacao, User $user): MensagemDeEmail
    {
        $quem = RegistroDeIndicacao::nomeDe($user);
        $corpo = $this->twig->render(self::TEMPLATE, [
            'paragrafos' => TextoDoConvite::paragrafosEmHtml($this->texto->vigente(), $quem),
            'link' => $this->codigos->linkCurtoDe($user),
        ]);

        return new MensagemDeEmail(
            para: (string) $indicacao->getEmail(),
            assunto: sprintf('%s convidou você para o BlueJus', $quem),
            corpoHtml: $corpo,
            tipo: TipoDeEnvio::Lista,
            origem: self::ORIGEM,
            lista: self::LISTA,
            escopo: null,
            nome: null, // nem no cabeçalho "Para": o nome digitado é texto livre
            nomeDoRemetente: sprintf('%s via BlueJus', $quem),
            motivoDoEnvio: sprintf('Você recebeu este e-mail porque %s indicou o BlueJus para você.', $quem),
        );
    }
}
