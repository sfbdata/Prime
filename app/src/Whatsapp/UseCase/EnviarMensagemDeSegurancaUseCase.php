<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\AbaDaConexaoOutput;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\ResultadoDoCodigo;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\AvisoDeSeguranca;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Os dois envios do modal "Verificação de segurança do cliente" (F120, desenho 22 L639 e L642), na conversa aberta:
 *
 * - "Enviar nesta conversa" (`segEnviar`): o texto pronto do resultado da conferência (confere, vencido, não confere
 *   ou formato inválido), o mesmo que o modal mostra e o "Copiar" copia;
 * - "Enviar aviso ao cliente" (`segAviso`): o aviso de segurança com o nome do escritório e o número conectado.
 *
 * O texto é montado aqui, nunca vem da tela: a mensagem sai marcada como de segurança. O envio é o da resposta comum
 * ({@see ResponderConversaUseCase}): visibilidade, janela de 24 horas, bloqueio, responsável e trilha.
 */
final readonly class EnviarMensagemDeSegurancaUseCase
{
    public const ORIENTACAO = 'orientacao';
    public const AVISO = 'aviso';

    public function __construct(
        private ResponderConversaUseCase $responder,
        private ConexaoWhatsappRepository $conexoes,
        private TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @param string $tipo      {@see self::ORIENTACAO} ou {@see self::AVISO}
     * @param string $resultado na orientação, o valor de {@see ResultadoDoCodigo}
     *
     * @throws \InvalidArgumentException tipo ou resultado desconhecido
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, string $tipo, string $resultado = ''): MensagemDoWhatsapp
    {
        return $this->responder->executar($usuario, $tenant, $conversaId, $this->texto($tenant, $tipo, $resultado), $tipo);
    }

    private function texto(Tenant $tenant, string $tipo, string $resultado): string
    {
        if (self::AVISO === $tipo) {
            return AvisoDeSeguranca::montar((string) $tenant->getName(), AbaDaConexaoOutput::numeroParaExibir($this->conexoes->doEscritorio($tenant)?->getNumeroE164()) ?? '');
        }
        $conferencia = ResultadoDoCodigo::tryFrom($resultado);
        if (self::ORIENTACAO !== $tipo || null === $conferencia) {
            throw new \InvalidArgumentException('Escolha a mensagem de segurança.');
        }

        return $this->tradutor->trans('whatsapp.codigo_do_dia.resultado.' . $conferencia->value . '.texto_pronto');
    }
}
