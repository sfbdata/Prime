<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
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
 * 2. A guarda de envio confere bloqueio, descadastro, modelo aprovado e, fora da janela, consentimento e o limite de
 *    destinatários. Recusou: nada é gravado e o motivo volta (EnvioRecusado).
 * 3. A mensagem é gravada pendente (com o texto já preenchido) antes de chamar a Meta; a guarda roda de novo logo
 *    antes da chamada, com o estado gravado. A Meta aceitou: a mensagem ganha o wamid. Recusou: fica com o erro, em
 *    texto simples, e a trilha registra a falha.
 *
 * A permissão do módulo e a regra de quem responde a conversa ficam no controller (PR 2.2 e 2.3).
 */
final readonly class EnviarModeloDoWhatsappUseCase
{
    private const TAMANHO_DO_VALOR = 1024;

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

        // De novo, com o estado já gravado: o bloqueio pode ter chegado entre a tela e aqui.
        $this->em->refresh($conversa->getContato());
        $motivo = $this->guarda->motivoParaModelo($conversa, $modelo->getSituacao());
        if (null !== $motivo) {
            $this->concluir($usuario, $tenant, $conversa, $mensagem, $modelo, null, null, $motivo->texto());

            throw new EnvioRecusado($motivo);
        }
        try {
            $wamid = $this->meta->enviarModelo($acesso, DestinoNaMeta::doContato($conversa->getContato()), $modelo->getNome(), $modelo->getIdioma(), $valores);
            $this->concluir($usuario, $tenant, $conversa, $mensagem, $modelo, $wamid, null);
        } catch (FalhaNaMeta $e) {
            $this->concluir($usuario, $tenant, $conversa, $mensagem, $modelo, null, $e);
        }

        return $mensagem;
    }

    /** @param list<string> $valores */
    private function gravarPendente(User $usuario, ConversaDoWhatsapp $conversa, ModeloDoWhatsapp $modelo, array $valores): MensagemDoWhatsapp
    {
        return $this->em->wrapInTransaction(function () use ($usuario, $conversa, $modelo, $valores): MensagemDoWhatsapp {
            $atendimento = $conversa->getAtendimentoAtual();
            $mensagem = MensagemDoWhatsapp::modeloEnviado(
                $conversa,
                null !== $atendimento && $atendimento->estaAberto() ? $atendimento : null,
                $modelo,
                $modelo->preencher($valores),
                $usuario,
                $this->agora(),
            );
            $this->em->persist($mensagem);
            $this->em->flush();

            return $mensagem;
        });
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
                $mensagem->falharNoEnvio($falha?->codigo, $falha?->textoSimples() ?? (string) $recusa);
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

    private function agora(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->relogio->now());
    }
}
