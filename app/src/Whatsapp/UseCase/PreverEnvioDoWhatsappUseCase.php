<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Enum\MotivoForaDoEnvio;
use App\Whatsapp\Envio\PublicoDoEnvio;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;

/**
 * Os números e a prévia da aba Envios (desenho 22), antes de enviar: quantos contatos recebem, quantos ficam fora e
 * por quê (descadastro, bloqueio, sem número, conversa arquivada), o limite de contatos novos em 24 horas da conta na
 * Meta e o texto do modelo como o primeiro contato elegível vai receber. Não grava nada.
 *
 * Só o primário usa a aba Envios (§5). O consentimento não tira ninguém (B14).
 */
final readonly class PreverEnvioDoWhatsappUseCase
{
    public function __construct(
        private ModeloDoWhatsappRepository $modelos,
        private PublicoDoEnvio $publico,
        private ConexaoAtivaDoWhatsapp $conexao,
        private PrimarioDoWhatsapp $primario,
    ) {
    }

    /**
     * @param list<string> $valores os campos já preenchidos (a prévia deixa `{{n}}` onde falta)
     *
     * @return array{elegiveis: int, fora: int, fora_por_motivo: list<array{motivo: string, rotulo: string, quantos: int}>, limite: ?int, previa: ?string, contato_da_previa: ?string}
     */
    public function executar(User $usuario, Tenant $tenant, ?int $modeloId = null, array $valores = []): array
    {
        $this->primario->exigir($usuario, $tenant);
        $contagem = $this->publico->contar($tenant);
        $primeiro = $contagem['primeiro_elegivel'];
        $previa = null;
        if (null !== $modeloId) {
            $modelo = $this->modelos->doEscritorioPorId($tenant, $modeloId)
                ?? throw new PedidoRecusadoNoWhatsapp('Modelo não encontrado.');
            $previa = $modelo->preencher(CampanhaDoWhatsapp::comNome($valores, $primeiro?->getNomeParaMostrar() ?? 'Cliente'));
        }
        $fora = [];
        foreach (MotivoForaDoEnvio::cases() as $motivo) {
            $quantos = $contagem['fora_por_motivo'][$motivo->value] ?? 0;
            if ($quantos > 0) {
                $fora[] = ['motivo' => $motivo->value, 'rotulo' => $motivo->rotulo(), 'quantos' => $quantos];
            }
        }

        return [
            'elegiveis' => $contagem['elegiveis'],
            'fora' => $contagem['fora'],
            'fora_por_motivo' => $fora,
            'limite' => $this->conexao->doEscritorio($tenant)->getLimiteDeDestinatarios(),
            'previa' => $previa,
            'contato_da_previa' => $primeiro?->getNomeParaMostrar(),
        ];
    }
}
