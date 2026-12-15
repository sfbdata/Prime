<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\DTO\RegistrarVotoInput;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Entity\VotoNominal;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Message\EnviarComprovanteDoVoto;
use App\Voto\Repository\OpcaoDaPautaRepository;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Repository\VotoNominalRepository;
use App\Voto\Service\ComprovanteDoVoto;
use App\Voto\Service\TransacaoDoVoto;
use App\Voto\Service\UnidadeDoLink;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * O morador vota numa pauta pelo link pessoal da unidade (spec docs/specs/voto-assembleia-condominio.md, seções 1 e 2).
 *
 * Quem: o morador, sem conta, pela cédula `/votar/{token}`. Pré-condições: link válido e escritório com o Voto
 * liberado; unidade apta; pauta da mesma assembleia, aberta e dentro do prazo; opções da pauta (uma só, ou até o
 * número de vagas; abstenção só sozinha); a unidade ainda não votou nela. Tudo numa transação:
 *  1. trava a linha da pauta (SELECT ... FOR UPDATE), para o voto se serializar com o encerramento pela mesa;
 *  2. prazo vencido: grava o encerramento ("Prazo definido pela mesa"), confirma a transação e recusa o voto;
 *  3. confere aberta, a lista de opções inteira (antes de gravar qualquer coisa) e voto anterior;
 *  4. INSERT da participação (unidade, pauta, hora): o UNIQUE(unidade, pauta) barra o segundo voto;
 *  5. soma o peso no contador de cada opção escolhida por SQL direto (fração da unidade, ou 1 por unidade); uma só
 *     participação, não importa quantos nomes.
 *
 * SIGILO (seção 2): nenhuma linha liga a unidade à opção. A participação não guarda a opção, e o contador só muda por
 * UPDATE direto, fora da unidade de trabalho do Doctrine (sem audit_log com a hora da mudança). Única exceção: a
 * pauta configurada com VOTO ABERTO antes de publicar (SigiloDoVoto), que grava também o registro nominal
 * ({@see VotoNominal}) na mesma transação. A pauta secreta nunca grava linha nominal.
 *
 * Grupos: a pauta com grupos aptos só aceita a unidade de um deles (comparação do bloco, sem caixa).
 *
 * Devolve o código de comprovante da participação ({@see ComprovanteDoVoto}): prova que a unidade votou, nunca em quê.
 * Depois do COMMIT, unidade com e-mail cadastrado fora de simulação: pede o envio automático do comprovante
 * ({@see EnviarComprovanteDoVoto}, fila `comercial`), só com o id da participação.
 *
 * A transação é a {@see TransacaoDoVoto}: uma recusa de negócio desfaz sem fechar o EntityManager.
 */
final class RegistrarVotoUseCase
{
    public const JA_VOTOU = 'Você já votou nesta pauta.';
    public const UNIDADE_INAPTA = 'Sua unidade não está apta a votar nesta assembleia.';
    public const PAUTA_NAO_ENCONTRADA = 'Pauta não encontrada nesta assembleia.';
    public const PAUTA_NAO_ABERTA = 'A votação desta pauta não está aberta.';
    public const PAUTA_SUSPENSA = 'Votação suspensa pela mesa. Aguarde a retomada.';
    public const PAUTA_CANCELADA = 'Votação cancelada pela comissão.';
    public const PRAZO_ENCERRADO = 'O prazo desta votação terminou. A pauta foi encerrada.';
    public const OPCAO_INVALIDA = 'Escolha uma das opções desta pauta.';
    public const NOMES_DEMAIS = 'Você escolheu mais nomes do que as vagas desta pauta.';
    public const NUMERO_REPETIDO = 'Você escolheu o mesmo número mais de uma vez.';
    public const NOME_REPETIDO = 'Você escolheu o mesmo nome mais de uma vez.';
    public const UNIDADE_FORA_DO_GRUPO = 'Sua unidade não participa desta votação.';
    public const ABSTENCAO_EXCLUSIVA = 'A abstenção não pode ser escolhida junto com um nome.';

    public function __construct(
        private readonly UnidadeDoLink $link,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly OpcaoDaPautaRepository $opcoes,
        private readonly ParticipacaoNaPautaRepository $participacoes,
        private readonly TransacaoDoVoto $transacao,
        private readonly ClockInterface $relogio,
        private readonly ComprovanteDoVoto $comprovante,
        private readonly VotoNominalRepository $nominais,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws CedulaNaoEncontradaException          link inexistente ou escritório sem o Voto liberado (404)
     * @throws OperacaoInvalidaNaAssembleiaException voto recusado; a mensagem vai para a tela
     */
    public function executar(RegistrarVotoInput $input): string
    {
        $unidade = $this->link->localizar($input->token) ?? throw new CedulaNaoEncontradaException();
        $this->exigirUnidadeApta($unidade);
        [$recusa, $codigo, $participacao] = $this->votarNumaTransacao($unidade, $input, $this->relogio->now());
        if (null !== $recusa || null === $codigo) {
            throw new OperacaoInvalidaNaAssembleiaException($recusa ?? self::PAUTA_NAO_ABERTA);
        }
        $this->pedirEnvioDoComprovante($unidade, $participacao);

        return $codigo;
    }

    /** Já confirmado o voto (fora da transação): o worker envia o comprovante ao e-mail cadastrado. */
    private function pedirEnvioDoComprovante(UnidadeDaAssembleia $unidade, ?ParticipacaoNaPauta $participacao): void
    {
        $id = $participacao?->getId();
        if (null === $id || '' === trim((string) $unidade->getEmail()) || $unidade->getAssembleia()->isSimulacao()) {
            return;
        }
        try {
            $this->bus->dispatch(new EnviarComprovanteDoVoto($id));
        } catch (\Throwable $falha) {
            // O voto já está confirmado: a fila fora do ar não vira erro na cédula. O eleitor ainda reenvia por lá.
            $this->logger->warning('Voto: pedido do envio automático do comprovante falhou.', ['participacao' => $id, 'erro' => $falha::class]);
        }
    }

    /** @return array{0: string|null, 1: string|null, 2: ParticipacaoNaPauta|null} [motivo da recusa que precisou gravar algo (o encerramento pelo prazo), código do comprovante, participação gravada]; recusa nula = voto registrado */
    private function votarNumaTransacao(UnidadeDaAssembleia $unidade, RegistrarVotoInput $input, \DateTimeImmutable $agora): array
    {
        $codigo = null;
        $participacao = null;
        try {
            $recusa = $this->transacao->executar(function () use ($unidade, $input, $agora, &$codigo, &$participacao): ?string {
                [$motivo, $codigo, $participacao] = $this->votarNaPautaTravada($unidade, $input, $agora);

                return $motivo;
            });

            return [$recusa, $codigo, $participacao];
        } catch (UniqueConstraintViolationException $repetido) {
            // Corrida que escapou da conferência: o UNIQUE(unidade, pauta) decide.
            throw new OperacaoInvalidaNaAssembleiaException(self::JA_VOTOU, 0, $repetido);
        }
    }

    /** @return array{0: string|null, 1: string|null, 2: ParticipacaoNaPauta|null} */
    private function votarNaPautaTravada(UnidadeDaAssembleia $unidade, RegistrarVotoInput $input, \DateTimeImmutable $agora): array
    {
        $pauta = $this->pautas->buscarTravadaDaAssembleia($input->pautaId, $unidade->getAssembleia())
            ?? throw new OperacaoInvalidaNaAssembleiaException(self::PAUTA_NAO_ENCONTRADA);
        // Ordem única de bloqueio: pauta (acima) e depois a linha desta unidade, que serializa o voto com a correção do contato.
        $this->participacoes->travarUnidade($unidade);
        if ($pauta->encerrarSePrazoVenceu($agora)) {
            // A transação grava o encerramento e confirma; a recusa sai depois dela.
            return [self::PRAZO_ENCERRADO, null, null];
        }
        if (!$pauta->aceitaBloco($unidade->getBloco())) {
            throw new OperacaoInvalidaNaAssembleiaException(self::UNIDADE_FORA_DO_GRUPO);
        }
        $escolhidas = $this->opcoesQueAceitamVoto($pauta, $input->opcoesIds, $agora, [] !== $input->numerosNulos);
        $this->exigirNulosPermitidos($pauta, $escolhidas, $input->numerosNulos);
        $this->exigirPrimeiroVoto($unidade, $pauta);
        $participacao = new ParticipacaoNaPauta($unidade, $pauta, $agora);
        $this->participacoes->salvar($participacao);
        // O INSERT vai antes do contador: um segundo voto para no UNIQUE sem ter somado nada.
        $this->transacao->gravar();
        $this->opcoes->somarVotos($escolhidas, $unidade->pesoDoVoto(), $pauta);
        $this->pautas->somarNulos($pauta, \count($input->numerosNulos), $unidade->pesoDoVoto());
        $this->registrarVotoAberto($pauta, $unidade, $escolhidas, $input->numerosNulos, $agora);

        // O código usa a hora em segundos, como o banco a guarda: a conferência o refaz a partir da participação gravada.
        return [null, $this->comprovante->codigo((int) $unidade->getId(), (int) $pauta->getId(), $agora), $participacao];
    }

    /**
     * Só o voto aberto guarda quem votou em quê (uma linha por escolha); a pauta secreta sai daqui sem tocar em nada.
     *
     * @param list<OpcaoDaPauta> $escolhidas
     * @param list<string>       $numerosNulos
     */
    private function registrarVotoAberto(PautaDaAssembleia $pauta, UnidadeDaAssembleia $unidade, array $escolhidas, array $numerosNulos, \DateTimeImmutable $agora): void
    {
        if (!$pauta->votoAberto()) {
            return;
        }
        foreach ($escolhidas as $opcao) {
            $this->nominais->salvar(new VotoNominal($unidade, $pauta, $opcao, null, $unidade->pesoDoVoto(), $agora));
        }
        foreach ($numerosNulos as $numero) {
            $this->nominais->salvar(new VotoNominal($unidade, $pauta, null, $numero, $unidade->pesoDoVoto(), $agora));
        }
    }

    /**
     * Valida a lista inteira antes de qualquer gravação: pauta aberta, lista não vazia, sem repetida, todas da pauta,
     * no máximo as vagas e a abstenção sozinha.
     *
     * @param list<int> $opcoesIds
     *
     * @return list<OpcaoDaPauta>
     */
    private function opcoesQueAceitamVoto(PautaDaAssembleia $pauta, array $opcoesIds, \DateTimeImmutable $agora, bool $temNulos = false): array
    {
        if ($pauta->retirada()) {
            throw new OperacaoInvalidaNaAssembleiaException(self::PAUTA_NAO_ENCONTRADA);
        }
        if ($pauta->cancelada()) {
            throw new OperacaoInvalidaNaAssembleiaException(self::PAUTA_CANCELADA);
        }
        if ($pauta->suspensa()) {
            throw new OperacaoInvalidaNaAssembleiaException(self::PAUTA_SUSPENSA);
        }
        if (!$pauta->aceitaVotoEm($agora)) {
            throw new OperacaoInvalidaNaAssembleiaException(self::PAUTA_NAO_ABERTA);
        }
        if ([] === $opcoesIds && !$temNulos) {
            throw new OperacaoInvalidaNaAssembleiaException(self::OPCAO_INVALIDA);
        }
        if ([] !== array_filter($opcoesIds, static fn (int $id): bool => $id < 1)) {
            throw new OperacaoInvalidaNaAssembleiaException(self::OPCAO_INVALIDA);
        }
        if (\count($opcoesIds) !== \count(array_unique($opcoesIds))) {
            throw new OperacaoInvalidaNaAssembleiaException(self::NOME_REPETIDO);
        }
        $escolhidas = [];
        foreach ($opcoesIds as $id) {
            $escolhidas[] = $this->opcoes->buscarDaPauta($id, $pauta)
                ?? throw new OperacaoInvalidaNaAssembleiaException(self::OPCAO_INVALIDA);
        }
        $this->exigirListaPermitida($pauta, $escolhidas);

        return $escolhidas;
    }

    /** @param list<OpcaoDaPauta> $escolhidas */
    private function exigirListaPermitida(PautaDaAssembleia $pauta, array $escolhidas): void
    {
        if (\count($escolhidas) > 1 && array_filter($escolhidas, static fn (OpcaoDaPauta $o): bool => $o->isAbstencao()) !== []) {
            throw new OperacaoInvalidaNaAssembleiaException(self::ABSTENCAO_EXCLUSIVA);
        }
        if (\count($escolhidas) > $pauta->getVagas()) {
            throw new OperacaoInvalidaNaAssembleiaException(self::NOMES_DEMAIS);
        }
    }

    /** @param list<OpcaoDaPauta> $escolhidas @param list<string> $numeros */
    private function exigirNulosPermitidos(PautaDaAssembleia $pauta, array $escolhidas, array $numeros): void
    {
        if ([] === $numeros) {
            return;
        }
        if (\count($numeros) !== \count(array_unique($numeros, SORT_REGULAR))) {
            throw new OperacaoInvalidaNaAssembleiaException(self::NUMERO_REPETIDO);
        }
        foreach ($numeros as $numero) {
            $this->exigirNumeroNulo($pauta, $numero);
        }
        if (array_filter($escolhidas, static fn (OpcaoDaPauta $o): bool => $o->isAbstencao()) !== []) {
            throw new OperacaoInvalidaNaAssembleiaException(self::ABSTENCAO_EXCLUSIVA);
        }
        if (\count($escolhidas) + \count($numeros) > $pauta->getVagas()) {
            throw new OperacaoInvalidaNaAssembleiaException(self::NOMES_DEMAIS);
        }
    }

    private function exigirNumeroNulo(PautaDaAssembleia $pauta, mixed $numero): void
    {
        if (!\is_string($numero) || 1 !== preg_match('/^[0-9]{' . $pauta->getDigitos() . '}$/D', $numero)) {
            throw new OperacaoInvalidaNaAssembleiaException(self::OPCAO_INVALIDA);
        }
        foreach ($pauta->getOpcoesDeVoto() as $opcao) {
            if ($opcao->getNumero() === (int) $numero) {
                throw new OperacaoInvalidaNaAssembleiaException(self::OPCAO_INVALIDA);
            }
        }
    }

    private function exigirUnidadeApta(UnidadeDaAssembleia $unidade): void
    {
        if (!$unidade->isApta()) {
            throw new OperacaoInvalidaNaAssembleiaException(self::UNIDADE_INAPTA);
        }
    }

    private function exigirPrimeiroVoto(UnidadeDaAssembleia $unidade, PautaDaAssembleia $pauta): void
    {
        if ($this->participacoes->jaVotou($unidade, $pauta)) {
            throw new OperacaoInvalidaNaAssembleiaException(self::JA_VOTOU);
        }
    }
}
