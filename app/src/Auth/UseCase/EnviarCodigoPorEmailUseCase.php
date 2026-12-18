<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DoisFatores\CodigoPorEmail;
use App\Auth\DoisFatores\EnvioDoCodigoRecusado;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;

/**
 * História: quem usa a forma e-mail recebe o código de seis dígitos na entrada (depois da senha ou do Google
 * conferidos), ao pedir outro na janela, e nas Configurações para desativar ou gerar códigos novos. Quem vai ativar
 * a forma e-mail recebe um código para provar que o e-mail chega (spec entrada-google-apple-codigo-por-email).
 *
 * Fluxo: confere que a finalidade cabe no estado da conta (ativar só sem a verificação ativa e nunca para o Master;
 * entrada e confirmação só com a forma e-mail ativa) e envia pelo {@see CodigoPorEmail}, que aplica a espera de 60 s,
 * os 3 envios por entrada e os limites por usuário. Nada grava no banco: o código mora na sessão.
 */
final class EnviarCodigoPorEmailUseCase
{
    public function __construct(
        private readonly CodigoPorEmail $codigo,
        private readonly RegraDosMasters $regraDosMasters,
    ) {
    }

    /**
     * @param int|null $validoAte o fim da pendência, na entrada
     *
     * @return int quando o reenvio fica livre (segundos Unix)
     *
     * @throws ForaDeOrdem           a finalidade não cabe no estado da conta
     * @throws EnvioDoCodigoRecusado cedo demais, limite alcançado ou falha do e-mail
     * @throws \RuntimeException     a chave do servidor faltou
     */
    public function executar(User $usuario, string $finalidade, ?int $validoAte = null): int
    {
        if (CodigoPorEmail::ATIVACAO === $finalidade) {
            if ($this->regraDosMasters->ehMaster($usuario)) {
                throw new ForaDeOrdem(ForaDeOrdem::SO_APLICATIVO);
            }
            if ($usuario->temDoisFatores()) {
                throw new ForaDeOrdem(ForaDeOrdem::JA_ATIVA);
            }
        } else {
            if (!$usuario->temDoisFatores()) {
                throw new ForaDeOrdem(ForaDeOrdem::NAO_ATIVA);
            }
            if (FormaDaSegundaEtapa::Email !== $usuario->getFormaDaSegundaEtapa()) {
                throw new ForaDeOrdem(ForaDeOrdem::OUTRA_FORMA);
            }
        }

        return $this->codigo->enviar($usuario, $finalidade, $validoAte);
    }
}
