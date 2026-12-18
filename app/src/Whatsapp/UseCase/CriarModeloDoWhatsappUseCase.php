<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ModeloInput;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\PedidoDeModelo;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\RegrasDoModelo;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * O primário cria um modelo dentro do BlueJus (B8) e ele vai para a Meta avaliar.
 *
 * 1. Só o primário (§5). As regras da Meta são conferidas antes (nome, idioma, categoria, variáveis com exemplo), e o
 *    mesmo nome no mesmo idioma não se repete no escritório.
 * 2. A Meta recebe o pedido primeiro: se ela recusa, nada fica gravado e o motivo volta para a tela.
 * 3. Aceito, o modelo é gravado com o id da Meta, pendente, e a trilha registra (sem o texto). A aprovação chega depois
 *    pelo aviso `message_template_status_update`.
 */
final readonly class CriarModeloDoWhatsappUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ModeloDoWhatsappRepository $modelos,
        private ConexaoAtivaDoWhatsapp $conexao,
        private ClienteDaMeta $meta,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant, ModeloInput $input): ModeloDoWhatsapp
    {
        $this->primario->exigir($usuario, $tenant);
        $corpo = trim($input->corpo);
        RegrasDoModelo::conferirNome($input->nome);
        RegrasDoModelo::conferirIdioma($input->idioma);
        RegrasDoModelo::conferirCategoria($input->categoria);
        RegrasDoModelo::conferirTexto($corpo, $input->exemplos);
        if (null !== $this->modelos->porNomeEIdioma($tenant, $input->nome, $input->idioma)) {
            throw new PedidoRecusadoNoWhatsapp('Já existe um modelo com este nome neste idioma.');
        }

        $acesso = $this->conexao->acessoDe($tenant);
        try {
            $criado = $this->meta->criarModelo($acesso, new PedidoDeModelo($input->nome, $input->idioma, $input->categoria->value, $corpo, $input->exemplos));
        } catch (FalhaNaMeta $e) {
            throw new PedidoRecusadoNoWhatsapp(\sprintf('A Meta recusou o modelo (código %d). Confira o nome, o texto e os exemplos.', $e->codigo), 0, $e);
        }

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $input, $corpo, $criado): ModeloDoWhatsapp {
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            $modelo = ModeloDoWhatsapp::criadoNoBluejus($tenant, $input->nome, $input->idioma, $input->categoria, $corpo, $input->exemplos, $usuario, $agora);
            $modelo->registrarNaMeta($criado->metaId, SituacaoDoModelo::daMeta($criado->situacao), $agora);
            $this->em->persist($modelo);
            $this->em->flush();
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'modelo_criado', [
                'modelo_id' => $modelo->getId(),
                'nome' => $modelo->getNome(),
                'idioma' => $modelo->getIdioma(),
            ], $usuario);
            $this->em->flush();

            return $modelo;
        });
    }
}
