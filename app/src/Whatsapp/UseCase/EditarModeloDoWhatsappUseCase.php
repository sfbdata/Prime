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
 * O primário troca a categoria e o texto de um modelo (B8). O nome e o idioma não mudam (a Meta não deixa).
 *
 * 1. Só o primário, só modelo do escritório e já registrado na Meta. Em análise não se edita (a Meta recusa). Modelo com
 *    cabeçalho, rodapé ou botões também não: a edição manda só o texto e a Meta apagaria o resto.
 * 2. A Meta recebe primeiro; recusou, nada muda aqui. Aceitou, o modelo volta a pendente até a nova avaliação, e
 *    deixa de ser enviado até lá.
 */
final readonly class EditarModeloDoWhatsappUseCase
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

    public function executar(User $usuario, Tenant $tenant, int $modeloId, ModeloInput $input): ModeloDoWhatsapp
    {
        $this->primario->exigir($usuario, $tenant);
        $modelo = $this->modelos->doEscritorioPorId($tenant, $modeloId)
            ?? throw new PedidoRecusadoNoWhatsapp('Modelo não encontrado.');
        $metaId = $modelo->getMetaId() ?? throw new PedidoRecusadoNoWhatsapp('Este modelo ainda não chegou à Meta. Sincronize os modelos e tente de novo.');
        if (!$modelo->temSoCorpo()) {
            throw new PedidoRecusadoNoWhatsapp('Este modelo tem cabeçalho, rodapé ou botões, que só o WhatsApp Manager edita. Altere por lá e sincronize os modelos.');
        }
        if (SituacaoDoModelo::Pendente === $modelo->getSituacao()) {
            throw new PedidoRecusadoNoWhatsapp('O modelo está em análise na Meta. Espere a resposta para editar.');
        }
        $corpo = trim($input->corpo);
        RegrasDoModelo::conferirCategoria($input->categoria);
        RegrasDoModelo::conferirTexto($corpo, $input->exemplos);

        $acesso = $this->conexao->acessoDe($tenant);
        try {
            $this->meta->editarModelo($acesso, $metaId, new PedidoDeModelo($modelo->getNome(), $modelo->getIdioma(), $input->categoria->value, $corpo, $input->exemplos));
        } catch (FalhaNaMeta $e) {
            throw new PedidoRecusadoNoWhatsapp(\sprintf('A Meta recusou a alteração (código %d). Confira o texto e os exemplos.', $e->codigo), 0, $e);
        }

        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $modelo, $input, $corpo): void {
            $modelo->editar($input->categoria, $corpo, $input->exemplos, \DateTimeImmutable::createFromInterface($this->relogio->now()));
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'modelo_editado', [
                'modelo_id' => $modelo->getId(),
                'nome' => $modelo->getNome(),
            ], $usuario);
            $this->em->flush();
        });

        return $modelo;
    }
}
