<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\LinhaDeUnidade;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\LeitorDaListaDeUnidades;
use App\Voto\Service\SerializacaoDaConfiguracao;

/**
 * Edita o cadastro de uma unidade (menu ⋮ "Editar" da lista de links), enquanto nenhuma pauta foi aberta: a mesma regra
 * da importação e da remoção. Valida com as regras do leitor da lista (fração, e-mail, telefone, tamanhos) e recusa
 * a troca que repete outra unidade (bloco e identificação). O link da unidade continua o mesmo.
 */
final class EditarUnidadeUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly LeitorDaListaDeUnidades $leitor,
        private readonly SerializacaoDaConfiguracao $serializacao,
        private readonly HistoricoDoEnvioDeLinks $historico,
    ) {
    }

    /** @param array{identificacao: string, bloco: string, situacao: string, fracao: string, responsavel: string, email: string, telefone: string, cpf: string} $campos */
    public function executar(Tenant $tenant, int $assembleiaId, int $unidadeId, array $campos, ?User $ator = null): void
    {
        $this->serializacao->executar($tenant, $assembleiaId, function () use ($tenant, $assembleiaId, $unidadeId, $campos, $ator): void {
            $this->executarComConfiguracaoReservada($tenant, $assembleiaId, $unidadeId, $campos, $ator);
        });
    }

    /** @param array{identificacao: string, bloco: string, situacao: string, fracao: string, responsavel: string, email: string, telefone: string, cpf: string} $campos */
    private function executarComConfiguracaoReservada(Tenant $tenant, int $assembleiaId, int $unidadeId, array $campos, ?User $ator): void
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        $assembleia->exigirUnidadesAlteraveis();
        $unidade = $this->unidades->buscarDaAssembleia($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();

        if ('' === trim($campos['identificacao'])) {
            throw new OperacaoInvalidaNaAssembleiaException('Informe a unidade.');
        }
        $linha = $this->leitor->lerUmaLinha([
            $campos['identificacao'], $campos['bloco'], $campos['situacao'], $campos['fracao'],
            $campos['responsavel'], $campos['email'], $campos['telefone'], '', $campos['cpf'],
        ], $assembleia->getPeso());
        foreach ($assembleia->getUnidades() as $outra) {
            if ($outra !== $unidade && LinhaDeUnidade::chaveDe($outra->getBloco(), $outra->getIdentificacao()) === $linha->chave()) {
                throw new OperacaoInvalidaNaAssembleiaException('Já existe outra unidade com essa identificação e esse bloco.');
            }
        }
        $trocouEmail = $linha->email !== $unidade->getEmail();
        $unidade->editarCadastro($linha);
        if ($trocouEmail && EstadoDaAssembleia::Publicada === $assembleia->getEstado()) {
            // Só depois de publicada existe envio: o histórico marca que o que saiu antes foi para outro endereço.
            $this->historico->registrar($unidade, HistoricoDoEnvioDeLinks::MODO_EMAIL_TROCADO, HistoricoDoEnvioDeLinks::EMAIL_TROCADO, $ator);
        }
        $this->unidades->salvar($unidade, flush: true);
        if ($trocouEmail) {
            // Um envio ao e-mail antigo pode ter marcado a unidade entre a leitura e a gravação: ela volta a "ainda não recebeu".
            $this->unidades->zerarMarcaDoEnvio($unidadeId, (int) $tenant->getId());
        }
    }
}
