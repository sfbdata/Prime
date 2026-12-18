<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\CampanhaInput;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Entity\DestinoDaCampanha;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Envio\FilaDaCampanha;
use App\Whatsapp\Envio\PublicoDoEnvio;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Repository\CampanhaDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\RegrasDoModelo;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * O primário envia (ou agenda) um modelo aprovado para "Todos os contatos" (aba Envios, desenho 22; spec §3.2 e O6).
 *
 * 1. Só o primário (§5), com o WhatsApp conectado e um modelo aprovado que já está na Meta. Cada variável recebe um
 *    valor (até 1.024 caracteres; `{nome}` vira o nome de cada contato). A data do agendamento fica no futuro.
 * 2. O escritório tem uma fila por vez: com outra campanha enviando ou pausada, o envio imediato é recusado (o
 *    agendado espera a vez sozinho).
 * 3. Cada contato vira um destino: na fila, ou fora com o motivo (descadastro, bloqueio, sem número, conversa
 *    arquivada). O consentimento não tira ninguém (B14). Ninguém elegível: nada é gravado.
 * 4. A trilha registra (sem o texto) e a fila recebe os contatos com o ritmo, ou a mensagem do agendamento, na mesma
 *    transação (a fila `whatsapp` mora no mesmo banco).
 */
final readonly class CriarCampanhaDoWhatsappUseCase
{
    public const NINGUEM_ELEGIVEL = 'Nenhum contato elegível neste público. Ajuste o público ou importe contatos.';

    public const EM_ANDAMENTO = 'Já há um envio em andamento. Aguarde terminar, ou cancele, para começar outro.';

    private const LOTE = 200;

    public function __construct(
        private EntityManagerInterface $em,
        private ModeloDoWhatsappRepository $modelos,
        private CampanhaDoWhatsappRepository $campanhas,
        private PublicoDoEnvio $publico,
        private FilaDaCampanha $fila,
        private ConexaoAtivaDoWhatsapp $conexao,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant, CampanhaInput $input): CampanhaDoWhatsapp
    {
        $this->primario->exigir($usuario, $tenant);
        $this->conexao->doEscritorio($tenant);
        $modelo = $this->modeloParaEnviar($tenant, $input->modeloId);
        $valores = RegrasDoModelo::conferirValores($modelo, $input->valores);
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        if (null !== $input->agendadaPara && $input->agendadaPara <= $agora) {
            throw new PedidoRecusadoNoWhatsapp('Escolha uma data e hora no futuro para agendar.');
        }

        // As recusas vêm antes da transação: exceção dentro dela fecha o EntityManager da requisição.
        if (null === $input->agendadaPara && null !== $this->campanhas->ativaDoEscritorio($tenant)) {
            throw new PedidoRecusadoNoWhatsapp(self::EM_ANDAMENTO);
        }
        if (0 === $this->publico->contar($tenant)['elegiveis']) {
            throw new PedidoRecusadoNoWhatsapp(self::NINGUEM_ELEGIVEL);
        }

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $modelo, $valores, $input, $agora): CampanhaDoWhatsapp {
            $campanha = CampanhaDoWhatsapp::nova($tenant, $modelo, $valores, ['tipo' => CampanhaDoWhatsapp::PUBLICO_TODOS], $usuario, $agora, $input->agendadaPara);
            $this->em->persist($campanha);
            $this->em->flush();
            $naFila = $this->gravarDestinos($campanha, $agora);
            if (0 === $naFila) {
                throw new PedidoRecusadoNoWhatsapp(self::NINGUEM_ELEGIVEL);
            }
            $campanha->definirTotal($naFila);
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Envio, 'campanha_criada', array_filter([
                'campanha_id' => $campanha->getId(),
                'modelo_id' => $modelo->getId(),
                'total' => $naFila,
                'agendada_para' => $input->agendadaPara?->format(\DATE_ATOM),
            ], static fn ($v): bool => null !== $v), $usuario);
            $this->em->flush();
            null === $input->agendadaPara
                ? $this->fila->enfileirar($campanha)
                : $this->fila->agendarInicio($campanha, $input->agendadaPara, $agora);

            return $campanha;
        });
    }

    private function modeloParaEnviar(Tenant $tenant, int $modeloId): ModeloDoWhatsapp
    {
        $modelo = $this->modelos->doEscritorioPorId($tenant, $modeloId)
            ?? throw new PedidoRecusadoNoWhatsapp('Modelo não encontrado.');
        if (null === $modelo->getMetaId() || !$modelo->getSituacao()->podeSerEnviado()) {
            throw new PedidoRecusadoNoWhatsapp('Só modelo aprovado pela Meta é enviado.');
        }

        return $modelo;
    }

    /** Grava um destino para cada contato, em lotes. Devolve quantos entraram na fila. */
    private function gravarDestinos(CampanhaDoWhatsapp $campanha, \DateTimeImmutable $agora): int
    {
        $naFila = 0;
        $gravados = 0;
        foreach ($this->publico->avaliar($campanha->getTenant()) as ['contato' => $contato, 'motivo' => $motivo]) {
            $this->em->persist(null === $motivo
                ? DestinoDaCampanha::naFila($campanha, $contato, $naFila++, $agora)
                : DestinoDaCampanha::fora($campanha, $contato, $motivo, $agora));
            if (0 === ++$gravados % self::LOTE) {
                $this->em->flush();
            }
        }
        $this->em->flush();

        return $naFila;
    }
}
