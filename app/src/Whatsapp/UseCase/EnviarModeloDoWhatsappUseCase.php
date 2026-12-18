<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\DestinoNaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Envia um modelo aprovado ao cliente de uma conversa ("Usar modelo aprovado", desenho 22). É o envio que vale fora
 * da janela de 24 horas (§9 O2).
 *
 * 1. A conversa e o modelo são do escritório; cada variável do corpo recebe um valor (até 1.024 caracteres).
 * 2. A guarda de envio confere o bloqueio pelo escritório, o modelo aprovado e, fora da janela, o limite de
 *    destinatários. Consentimento e descadastro não travam (decisões B14 e B15). Recusou: nada é gravado e o motivo
 *    volta (EnvioRecusado).
 * 3. A mensagem é gravada pendente (com o texto já preenchido) antes de chamar a Meta, sob a trava da cota do
 *    escritório (auditoria de 18/12/2026, B5): dentro da trava a guarda confere de novo (bloqueio, modelo e a vaga no
 *    limite de destinatários) e só então a pendente é gravada; dois envios ao mesmo tempo não passam juntos do limite,
 *    porque o segundo espera e conta a pendente do primeiro. Logo antes da chamada, o bloqueio é conferido de novo com o
 *    contato relido do banco. A cota não é conferida depois disso: a própria pendente já conta, e a Meta segura o
 *    excesso do limite dela. A Meta aceitou: a mensagem ganha o wamid. Recusou: fica com o
 *    erro, em texto simples, e a trilha registra a falha. A Meta não respondeu: fica em falha com a frase que manda
 *    conferir antes de reenviar, porque o modelo pode ter saído.
 * 4. Junto com a pendente, a conversa fica respondida e ganha a hora e o resumo da última mensagem (o texto
 *    preenchido), como na resposta de texto: é o que a lista da central mostra, inclusive na conversa nova (2.5c).
 *
 * A permissão do módulo e a regra de quem responde a conversa ficam no controller (PR 2.2 e 2.3).
 */
final readonly class EnviarModeloDoWhatsappUseCase
{
    private const TAMANHO_DO_VALOR = 1024;

    public const SEM_CONFIRMACAO = 'A Meta não confirmou o envio. O modelo pode ter chegado ao cliente: confira antes de mandar de novo.';

    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private ModeloDoWhatsappRepository $modelos,
        private ConexaoAtivaDoWhatsapp $conexao,
        private ClienteDaMeta $meta,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @param list<string> $valores um para cada variável `{{n}}` do corpo, na ordem
     *
     * @throws EnvioRecusado
     * @throws PedidoRecusadoNoWhatsapp
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, int $modeloId, array $valores): MensagemDoWhatsapp
    {
        $conversa = $this->conversas->doEscritorioPorId($tenant, $conversaId)
            ?? throw new PedidoRecusadoNoWhatsapp('Conversa não encontrada.');
        $modelo = $this->modelos->doEscritorioPorId($tenant, $modeloId)
            ?? throw new PedidoRecusadoNoWhatsapp('Modelo não encontrado.');
        if (null === $modelo->getMetaId()) {
            throw new PedidoRecusadoNoWhatsapp('Este modelo ainda não chegou à Meta. Sincronize os modelos e tente de novo.');
        }
        $valores = self::conferirValores($modelo, $valores);
        $this->guarda->exigirModelo($conversa, $modelo->getSituacao());
        $acesso = $this->conexao->acessoDe($tenant);

        $mensagem = $this->gravarPendente($usuario, $conversa, $modelo, $valores);
        if (!$mensagem instanceof MensagemDoWhatsapp) {
            throw new EnvioRecusado($mensagem);
        }

        // O bloqueio pode ter chegado entre a tela e aqui: relê o contato antes de chamar a Meta.
        $this->em->refresh($conversa->getContato());
        if ($conversa->getContato()->estaBloqueado()) {
            $this->concluir($usuario, $tenant, $conversa, $mensagem, $modelo, null, null, MotivoDaRecusaDoEnvio::Bloqueado->texto());

            throw new EnvioRecusado(MotivoDaRecusaDoEnvio::Bloqueado);
        }
        try {
            $wamid = $this->meta->enviarModelo($acesso, DestinoNaMeta::doContato($conversa->getContato()), $modelo->getNome(), $modelo->getIdioma(), $valores);
        } catch (FalhaNaMeta $e) {
            $this->concluir($usuario, $tenant, $conversa, $mensagem, $modelo, null, $e);

            return $mensagem;
        }
        $this->confirmar($usuario, $tenant, $conversa, $mensagem, $modelo, $wamid);

        return $mensagem;
    }

    /**
     * Confere a guarda e grava a pendente sob a trava da cota do escritório (B5). Recusou dentro da trava: devolve o
     * motivo sem gravar nada (a transação termina vazia e solta a trava), e quem chama lança o {@see EnvioRecusado} fora
     * dela, para o EntityManager não ser fechado pelo erro.
     *
     * @param list<string> $valores
     */
    private function gravarPendente(User $usuario, ConversaDoWhatsapp $conversa, ModeloDoWhatsapp $modelo, array $valores): MensagemDoWhatsapp|MotivoDaRecusaDoEnvio
    {
        return $this->em->wrapInTransaction(function () use ($usuario, $conversa, $modelo, $valores): MensagemDoWhatsapp|MotivoDaRecusaDoEnvio {
            $this->guarda->travarACota($conversa);
            $motivo = $this->guarda->motivoParaModelo($conversa, $modelo->getSituacao());
            if (null !== $motivo) {
                return $motivo;
            }
            $atendimento = $conversa->getAtendimentoAtual();
            $agora = $this->agora();
            $mensagem = MensagemDoWhatsapp::modeloEnviado(
                $conversa,
                null !== $atendimento && $atendimento->estaAberto() ? $atendimento : null,
                $modelo,
                $modelo->preencher($valores),
                $usuario,
                $agora,
            );
            $this->em->persist($mensagem);
            // Como na resposta de texto: a conversa sobe na lista da central com o texto preenchido como resumo.
            $conversa->responder($agora, (string) $mensagem->getTexto());
            $this->em->flush();

            return $mensagem;
        });
    }

    /**
     * A Meta já aceitou: o wamid não pode se perder, senão a pendente fica órfã e os carimbos de entrega não a acham.
     * Se a gravação normal falhar, grava só o wamid e a situação direto no banco e devolve o erro.
     */
    private function confirmar(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa, MensagemDoWhatsapp $mensagem, ModeloDoWhatsapp $modelo, string $wamid): void
    {
        try {
            $this->concluir($usuario, $tenant, $conversa, $mensagem, $modelo, $wamid, null);
        } catch (\Throwable $erro) {
            try {
                $this->em->getConnection()->executeStatement(
                    'UPDATE whatsapp_mensagem SET wamid = :wamid, situacao = :situacao WHERE id = :id AND wamid IS NULL',
                    ['wamid' => mb_substr($wamid, 0, 128), 'situacao' => SituacaoDaMensagem::Enviada->value, 'id' => $mensagem->getId()],
                );
            } catch (\Throwable) {
                // O banco caiu de vez: o erro que vale é o primeiro, que sobe abaixo.
            }

            throw $erro;
        }
    }

    private function concluir(
        User $usuario,
        Tenant $tenant,
        ConversaDoWhatsapp $conversa,
        MensagemDoWhatsapp $mensagem,
        ModeloDoWhatsapp $modelo,
        ?string $wamid,
        ?FalhaNaMeta $falha,
        ?string $recusa = null,
    ): void {
        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $mensagem, $modelo, $wamid, $falha, $recusa): void {
            if (null !== $wamid) {
                $mensagem->confirmarNaMeta($wamid);
            } else {
                $mensagem->falharNoEnvio($falha?->codigo, null === $falha ? (string) $recusa : self::textoDaFalha($falha));
            }
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Envio,
                null !== $wamid ? 'modelo_enviado' : 'modelo_nao_enviado',
                array_filter(['mensagem_id' => $mensagem->getId(), 'modelo_id' => $modelo->getId(), 'erro' => $falha?->codigo], static fn ($v): bool => null !== $v),
                $usuario,
                conversaId: $conversa->getId(),
            );
            $this->em->flush();
        });
    }

    /**
     * @param list<string> $valores
     *
     * @return list<string>
     */
    private static function conferirValores(ModeloDoWhatsapp $modelo, array $valores): array
    {
        $valores = array_map(static fn (string $v): string => trim($v), $valores);
        if (\count($valores) !== $modelo->quantidadeDeVariaveis()) {
            throw new PedidoRecusadoNoWhatsapp('Preencha cada campo do modelo.');
        }
        foreach ($valores as $valor) {
            if ('' === $valor || mb_strlen($valor) > self::TAMANHO_DO_VALOR) {
                throw new PedidoRecusadoNoWhatsapp(\sprintf('Cada campo do modelo tem de 1 a %d caracteres.', self::TAMANHO_DO_VALOR));
            }
        }

        return $valores;
    }

    /** Sem resposta ou com erro 5xx da Meta, o modelo pode ter saído: a frase manda conferir em vez de reenviar às cegas. */
    private static function textoDaFalha(FalhaNaMeta $falha): string
    {
        return FalhaNaMeta::SEM_RESPOSTA === $falha->codigo || ($falha->status ?? 0) >= 500 ? self::SEM_CONFIRMACAO : $falha->textoSimples();
    }

    private function agora(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->relogio->now());
    }
}
