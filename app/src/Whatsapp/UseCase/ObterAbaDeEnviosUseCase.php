<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\AbaDeEnviosOutput;
use App\Whatsapp\DTO\AndamentoDaCampanhaOutput;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Envio\FilaDaCampanha;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Exception\WhatsappDesconectado;
use App\Whatsapp\Repository\CampanhaDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;

/**
 * Monta a aba Envios (desenho 22) para o primário do escritório da sessão. Só leitura: junta o que o PR 3.1 já calcula
 * ({@see PreverEnvioDoWhatsappUseCase} e {@see ConsultarCampanhaDoWhatsappUseCase}), sem regra nova.
 *
 * - Modelos: os aprovados que já estão na Meta (os únicos que a campanha aceita), na ordem do repositório, com o texto,
 *   quantas variáveis `{{n}}` ele tem e os exemplos de cada uma (os campos das variáveis e a prévia a cada tecla).
 * - Prévia e KPIs: do primeiro modelo da lista (sem modelo, só os números).
 * - Andamento: o envio que segura a fila do escritório (enviando ou pausado), se houver.
 * - Agendadas: todas as do escritório, da mais próxima para a mais distante, cada uma com Cancelar na aba.
 */
final readonly class ObterAbaDeEnviosUseCase
{
    public function __construct(
        private PrimarioDoWhatsapp $primario,
        private ModeloDoWhatsappRepository $modelos,
        private CampanhaDoWhatsappRepository $campanhas,
        private PreverEnvioDoWhatsappUseCase $prever,
        private ConsultarCampanhaDoWhatsappUseCase $consultar,
    ) {
    }

    /**
     * @throws SoOPrimarioConectaOWhatsappException
     * @throws WhatsappDesconectado
     */
    public function executar(User $usuario, Tenant $tenant): AbaDeEnviosOutput
    {
        $this->primario->exigir($usuario, $tenant);
        $modelos = array_values(array_filter(
            $this->modelos->aprovados($tenant),
            static fn (ModeloDoWhatsapp $m): bool => null !== $m->getMetaId() && $m->getSituacao()->podeSerEnviado(),
        ));
        $ativa = $this->campanhas->ativaDoEscritorio($tenant);

        return new AbaDeEnviosOutput(
            array_map(static fn (ModeloDoWhatsapp $m): array => [
                'id' => (int) $m->getId(),
                'nome' => $m->getNome(),
                'categoria' => $m->getCategoria()->rotulo(),
                'texto' => $m->getCorpo(),
                'variaveis' => $m->quantidadeDeVariaveis(),
                'exemplos' => $m->getExemplos() ?? [],
            ], $modelos),
            $this->prever->executar($usuario, $tenant, [] === $modelos ? null : $modelos[0]->getId()),
            null === $ativa ? null : AndamentoDaCampanhaOutput::daConsulta($this->consultar->executar($usuario, $tenant, (int) $ativa->getId())),
            array_map(fn (CampanhaDoWhatsapp $c): AndamentoDaCampanhaOutput => AndamentoDaCampanhaOutput::daConsulta($this->consultar->executar($usuario, $tenant, (int) $c->getId())), $this->campanhas->agendadasDoEscritorio($tenant)),
            intdiv(FilaDaCampanha::RITMO_MS, 1000),
        );
    }
}
