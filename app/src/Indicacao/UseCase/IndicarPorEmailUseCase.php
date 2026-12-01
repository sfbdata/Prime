<?php

declare(strict_types=1);

namespace App\Indicacao\UseCase;

use App\Comercial\Envio\CarteiroInterface;
use App\Comercial\Envio\MensagemDeEmail;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Indicacao\DTO\IndicarPorEmailInput;
use App\Indicacao\Entity\Indicacao;
use App\Indicacao\Exception\IndicacaoRecusada;
use App\Indicacao\Repository\IndicacaoRepository;
use App\Indicacao\Service\ConviteDeIndicacaoPorEmail;
use App\Indicacao\Service\RegistroDeIndicacao;
use Psr\Clock\ClockInterface;

/**
 * "Enviar convite por e-mail" (spec `indicar-bluejus.md`, comportamento 4; bj-contas.js L130).
 *
 * Quem: qualquer logado, com ou sem escritório. Na trava da pessoa: cadastro completo e sem trava (ver
 * {@see RegistroDeIndicacao}); e-mail com formato válido; não é de quem já está no MEU escritório (só ele é consultado:
 * olhar contas de fora deixaria descobrir quem tem conta). Grava a indicação e manda pelo Carteiro, lista `indicacao`,
 * com o modelo FIXO (o texto livre da caixa vai só no WhatsApp: e-mail da plataforma com texto livre vira canal de
 * spam; nem o nome digitado do convidado entra no corpo, só no registro). Descadastrado (`bloqueado_descadastro`): a indicação fica gravada e a resposta é o mesmo sucesso, para não
 * revelar quem saiu da lista. Tudo numa transação: falha no envio desfaz a indicação.
 */
final class IndicarPorEmailUseCase
{
    public const LISTA = ConviteDeIndicacaoPorEmail::LISTA;
    public const ORIGEM = ConviteDeIndicacaoPorEmail::ORIGEM;
    public const TEMPLATE = ConviteDeIndicacaoPorEmail::TEMPLATE;

    public const EMAIL_INVALIDO = 'Informe um e-mail válido.';
    public const JA_FAZ_PARTE = 'Esta pessoa já faz parte da sua conta.';
    public const JA_ACEITOU = 'Esse amigo já aceitou o convite.';
    public const JA_EM_ABERTO = 'Já existe um convite em aberto para esse e-mail. Use Reenviar.';

    public function __construct(
        private readonly RegistroDeIndicacao $registro,
        private readonly IndicacaoRepository $indicacoes,
        private readonly ConviteDeIndicacaoPorEmail $convites,
        private readonly CarteiroInterface $carteiro,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** Devolve a mensagem de sucesso; recusa com {@see IndicacaoRecusada} e o texto do desenho. */
    public function executar(IndicarPorEmailInput $input, User $user, ?Tenant $escritorio): string
    {
        $email = MensagemDeEmail::normalizar($input->email);

        return $this->registro->comTrava($user, function () use ($email, $input, $user, $escritorio): string {
            $this->exigirEmailValido($email);
            $this->exigirQueNaoEhDaMinhaConta($email, $escritorio);
            $this->exigirQueNaoHaConviteVigente($email, $user);
            $indicacao = Indicacao::porEmail($user, $escritorio, $email, $input->nome, $this->relogio->now());
            $this->registro->gravar($indicacao, $user, $escritorio);
            $this->carteiro->enviar($this->convites->mensagem($indicacao, $user));

            return sprintf('Convite enviado para %s. Obrigado por indicar o BlueJus!', $email);
        });
    }

    private function exigirEmailValido(string $email): void
    {
        if ($email === '' || mb_strlen($email) > 180 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new IndicacaoRecusada(self::EMAIL_INVALIDO);
        }
    }

    /** Tela Convidar Amigos (desenho 19 VS 30.11.26): o mesmo e-mail não recebe outro convite enquanto um está aberto ou foi aceito. */
    private function exigirQueNaoHaConviteVigente(string $email, User $user): void
    {
        $barra = $this->indicacoes->conviteQueBarraONovo((int) $user->getId(), $email, $this->relogio->now());
        if ($barra !== null) {
            throw new IndicacaoRecusada($barra === 'aceito' ? self::JA_ACEITOU : self::JA_EM_ABERTO);
        }
    }

    private function exigirQueNaoEhDaMinhaConta(string $email, ?Tenant $escritorio): void
    {
        if ($escritorio !== null && $this->indicacoes->emailEhMembroDoEscritorio($email, (int) $escritorio->getId())) {
            throw new IndicacaoRecusada(self::JA_FAZ_PARTE);
        }
    }
}
