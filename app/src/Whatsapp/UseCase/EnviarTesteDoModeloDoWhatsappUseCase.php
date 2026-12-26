<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Shared\Telefone\TelefoneInvalidoException;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\DestinoNaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\EventoDaTrilhaDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\RegrasDoModelo;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Enviar teste" da aba Envios (desenho 22): o primário manda o modelo, já preenchido, para o próprio telefone e vê
 * como chega. `{nome}` vira o nome de quem testa.
 *
 * 1. Só o primário (§5), com um modelo aprovado que já está na Meta e um telefone válido.
 * 2. No máximo 30 testes por hora no escritório: cada teste conta como contato na cota de 24 horas da Meta.
 * 3. A Meta recebe o modelo; recusou, o motivo volta em texto simples. A trilha registra o teste sem o telefone. O
 *    teste não vira conversa nem contato: é para quem testa, não para um cliente.
 */
final readonly class EnviarTesteDoModeloDoWhatsappUseCase
{
    public const ACAO = 'teste_de_envio';

    public const TETO_POR_HORA = 30;

    public function __construct(
        private EntityManagerInterface $em,
        private ModeloDoWhatsappRepository $modelos,
        private EventoDaTrilhaDoWhatsappRepository $eventos,
        private ConexaoAtivaDoWhatsapp $conexao,
        private ClienteDaMeta $meta,
        private NormalizadorDeTelefone $telefones,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    /** @param list<string> $valores um para cada variável `{{n}}` do corpo, na ordem */
    public function executar(User $usuario, Tenant $tenant, int $modeloId, array $valores, string $telefone): void
    {
        $this->primario->exigir($usuario, $tenant);
        $modelo = $this->modelos->doEscritorioPorId($tenant, $modeloId)
            ?? throw new PedidoRecusadoNoWhatsapp('Modelo não encontrado.');
        if (null === $modelo->getMetaId() || !$modelo->getSituacao()->podeSerEnviado()) {
            throw new PedidoRecusadoNoWhatsapp('Só modelo aprovado pela Meta é enviado.');
        }
        $valores = RegrasDoModelo::conferirValores($modelo, $valores);
        try {
            $destino = DestinoNaMeta::doTelefone($this->telefones->normalizar($telefone));
        } catch (TelefoneInvalidoException) {
            throw new PedidoRecusadoNoWhatsapp('Confira o telefone do teste: DDD e número.');
        }
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        if ($this->eventos->quantasDesde($tenant, self::ACAO, $agora->modify('-1 hour')) >= self::TETO_POR_HORA) {
            throw new PedidoRecusadoNoWhatsapp(\sprintf('São no máximo %d testes por hora. Tente de novo mais tarde.', self::TETO_POR_HORA));
        }
        $acesso = $this->conexao->acessoDe($tenant);
        $preenchidos = CampanhaDoWhatsapp::comNome($valores, $usuario->getFullName() ?? 'Teste');
        try {
            $this->meta->enviarModelo($acesso, $destino, $modelo->getNome(), $modelo->getIdioma(), $preenchidos);
        } catch (FalhaNaMeta $e) {
            $this->registrar($usuario, $tenant, $modelo->getId(), $e->codigo);

            throw new PedidoRecusadoNoWhatsapp($e->textoSimples(), 0, $e);
        }
        $this->registrar($usuario, $tenant, $modelo->getId(), null);
    }

    private function registrar(User $usuario, Tenant $tenant, ?int $modeloId, ?int $erro): void
    {
        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $modeloId, $erro): void {
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Envio, self::ACAO, array_filter(['modelo_id' => $modeloId, 'erro' => $erro], static fn ($v): bool => null !== $v), $usuario);
            $this->em->flush();
        });
    }
}
