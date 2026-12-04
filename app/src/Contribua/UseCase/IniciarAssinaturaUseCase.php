<?php

declare(strict_types=1);

namespace App\Contribua\UseCase;

use App\Contribua\DTO\InicioDaAssinatura;
use App\Contribua\DTO\Solicitante;
use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Entity\Plano;
use App\Contribua\Enum\DesfechoDoPix;
use App\Contribua\Enum\FormaDePagamentoDoEspaco;
use App\Contribua\Gateway\AssinaPorPix;
use App\Contribua\Gateway\AssinaturaPorPix;
use App\Contribua\Gateway\FalhaNoGateway;
use App\Contribua\Gateway\GatewayDeAssinatura;
use App\Contribua\Gateway\GatewaysDeAssinatura;
use App\Contribua\Gateway\InicioDoCheckout;
use App\Contribua\Gateway\Pagador;
use App\Contribua\Gateway\PedidoDeCheckout;
use App\Contribua\Gateway\PixRecorrenteIndisponivel;
use App\Contribua\Gateway\QrDoPix;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use App\Contribua\Repository\AssinaturaDeEspacoRepository;
use App\Contribua\Repository\ConfiguracaoDePagamentoRepository;
use App\Contribua\Repository\ConfiguracaoDoEspacoRepository;
use App\Contribua\Repository\PlanoRepository;
use App\Contribua\Service\AtualizacaoDaAssinatura;
use App\Contribua\Service\AvisoAoMaster;
use App\Contribua\Service\AvisoAoPrimario;
use App\Contribua\Service\EncerramentoDoPix;
use App\Contribua\Service\LiberacaoDasOpcoesDeEspaco;
use App\Contribua\Service\PrazoDoPix;
use App\Contribua\Service\SituacaoDoEspaco;
use App\Shared\Service\DigitoVerificador;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Assinar por R$ X/mês" do checkout (desenho 08). Grava o pedido "aguardando confirmação" e pede ao
 * gateway escolhido pelo Master o começo do checkout. Nenhum dado de cartão passa por aqui.
 *
 * Só o primário assina (D4); só plano pago maior que o limite atual; uma assinatura viva por
 * escritório (para trocar de plano, cancela a atual em Meu Perfil: evita duas cobranças no mesmo cartão).
 *
 * Multiplicador (desenho 08 VS 03.11.26, botões + e − do maior pacote): 1, 2, 4, 8... sem limite de vezes. Acima de 1 só no
 * maior pacote pago do catálogo; o espaço e o valor mensal saem multiplicados e o gateway recebe o valor
 * cheio (nunca o "Link do pacote" fixo, que tem o preço de uma vez só).
 *
 * Forma `pix` (Pix recorrente, spec contribua-pix-automatico-m12-1): só com a chave do Master ligada e um gateway que
 * assina por Pix (`AssinaPorPix`). O CPF/CNPJ do pagador é obrigatório; o pedido nasce ligado à assinatura do gateway e
 * a resposta traz o QR que autoriza o débito e paga a primeira mensalidade. O cartão não muda.
 */
final class IniciarAssinaturaUseCase
{
    public const FALHA_NO_GATEWAY = 'O gateway de pagamento não respondeu. Tente de novo em instantes.';
    public const JA_ASSINA = 'Este escritório já tem uma assinatura ativa. Para trocar de plano, cancele a atual em Meu Perfil.';
    public const EM_CONFIRMACAO = 'Seu pagamento anterior ainda está sendo confirmado pelo gateway. Aguarde alguns minutos e tente de novo.';
    public const SO_O_MAIOR_DOBRA = 'Só o maior pacote pode ser dobrado.';
    public const PIX_INDISPONIVEL = 'O Pix recorrente não está disponível.';
    public const PIX_ANTERIOR_NAO_CANCELADO = 'Não conseguimos cancelar o Pix anterior no gateway. Tente de novo em alguns minutos.';
    public const DOCUMENTO_DO_PAGADOR = 'Informe o CPF ou CNPJ do pagador.';
    public const DOCUMENTO_INVALIDO = 'CPF ou CNPJ inválido. Confira os números.';
    /** O gateway (Asaas) não documenta se aceita o CNPJ com letras (formato novo): recusa antes de chamar. */
    public const CNPJ_COM_LETRAS = 'O pagamento ainda não aceita CNPJ com letras. Use o CPF do responsável pelo escritório.';
    public const FORMA_INVALIDA = 'Escolha a forma de pagamento: Pix recorrente ou cartão.';
    private const MINUTOS_DO_CHECKOUT = 60;
    /** Primeira chave da trava consultiva (a segunda é o escritório): só o checkout do Contribua a usa (o encerramento do Pix vencido também). */
    public const TRAVA = 8722;

    public function __construct(
        private readonly GatewaysDeAssinatura $gateways,
        private readonly PlanoRepository $planos,
        private readonly SituacaoDoEspaco $situacao,
        private readonly AssinaturaDeEspacoRepository $assinaturas,
        private readonly ConfiguracaoDePagamentoRepository $configuracao,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
        private readonly Connection $conexao,
        private readonly LiberacaoDasOpcoesDeEspaco $liberacao,
        private readonly ConfiguracaoDoEspacoRepository $configuracaoDoEspaco,
        private readonly AvisoAoMaster $avisoAoMaster,
        private readonly AtualizacaoDaAssinatura $atualizacao,
        private readonly DefinirAmpliacaoAutomaticaUseCase $ampliacao,
        private readonly EncerramentoDoPix $encerramento,
        private readonly PrazoDoPix $prazo,
    ) {
    }

    /**
     * Um checkout por escritório de cada vez (trava consultiva do Postgres por escritório): dois cliques
     * simultâneos não criam dois pedidos nem dois checkouts no gateway; o segundo espera e reaproveita.
     */
    public function executar(Solicitante $quem, string $codigoDoPlano, string $documento, ?string $ip, int $multiplicador = 1, string $forma = 'cartao', ?bool $ampliacaoAutomatica = null): InicioDaAssinatura
    {
        AssinaturaDeEspaco::exigirMultiplicadorValido($multiplicador);
        self::recusarCnpjComLetras($documento);
        $formaDePagamento = FormaDePagamentoDoEspaco::tryFrom($forma) ?? throw new \DomainException(self::FORMA_INVALIDA);
        $this->conexao->executeStatement('SELECT pg_advisory_lock(?, ?)', [self::TRAVA, $quem->tenantId()]);
        try {
            $inicio = $formaDePagamento === FormaDePagamentoDoEspaco::Pix
                ? $this->iniciarPorPix($quem, $codigoDoPlano, $documento, $ip, $multiplicador)
                : $this->iniciar($quem, $codigoDoPlano, $documento, $ip, $multiplicador);
            $this->gravarAmpliacaoAutomatica($quem, $ampliacaoAutomatica ?? true);

            return $inicio;
        } finally {
            $this->conexao->executeStatement('SELECT pg_advisory_unlock(?, ?)', [self::TRAVA, $quem->tenantId()]);
        }
    }

    /**
     * A chave "Ampliação de GB automática" vale no momento de assinar: grava a escolha só depois que o pedido foi criado
     * (qualquer falha antes lança e não grava). Parâmetro ausente é ligada. A repetição do mesmo pedido Pix também grava.
     */
    private function gravarAmpliacaoAutomatica(Solicitante $quem, bool $ligada): void
    {
        try {
            $this->ampliacao->executar($quem, $ligada);
        } catch (\Throwable $erro) {
            // O pedido já existe no gateway: falhar aqui mostraria erro com a cobrança criada.
            $this->logger->error('Contribua: a escolha da ampliação automática não foi gravada', ['tenant' => $quem->tenantId(), 'ligada' => $ligada, 'erro' => $erro->getMessage()]);
        }
    }

    private function iniciar(Solicitante $quem, string $codigoDoPlano, string $documento, ?string $ip, int $multiplicador): InicioDaAssinatura
    {
        $gateway = $this->exigirGateway($quem);
        $plano = $this->planoQueAmplia($quem->tenantId(), $codigoDoPlano, $multiplicador);
        $valor = $plano->getPrecoCentavos() * $multiplicador;
        $this->trocarPixAbandonado($quem->tenantId());
        $this->exigirSemAssinaturaViva($quem->tenantId());
        $pagador = new Pagador($quem->escritorio->getName() ?? $quem->nome(), self::documentoDoTitular($gateway, $documento), (string) $quem->usuario->getEmail());

        $pedido = $this->pedidoAberto($quem, $gateway, $plano, $valor);
        if ($pedido?->getUrlDoCheckout() !== null) {
            return new InicioDaAssinatura((int) $pedido->getId(), InicioDoCheckout::REDIRECIONAR, $pedido->getUrlDoCheckout(), null, $gateway->codigo());
        }

        $pedido ??= new AssinaturaDeEspaco($quem->escritorio, $plano, $gateway->codigo(), $valor, $quem->usuario, $multiplicador);
        $this->assinaturas->salvar($pedido, flush: true);
        $inicio = $this->iniciarNoGateway($gateway, $pedido, $this->pedidoDeCheckout($pedido, $pagador, $ip));
        $pedido->registrarInicio($inicio->idNoGateway, $inicio->urlDeRedirecionamento);
        $this->assinaturas->salvar($pedido, flush: true);

        return new InicioDaAssinatura((int) $pedido->getId(), $inicio->modo, $inicio->urlDeRedirecionamento, $inicio->chavePublica, $gateway->codigo());
    }

    private function iniciarPorPix(Solicitante $quem, string $codigoDoPlano, string $documento, ?string $ip, int $multiplicador): InicioDaAssinatura
    {
        $gateway = $this->exigirGateway($quem);
        if (!$this->configuracaoDoEspaco->atual()->isPixRecorrente() || !$gateway instanceof AssinaPorPix) {
            throw new \DomainException(self::PIX_INDISPONIVEL);
        }
        $cpfCnpj = preg_replace('/\D/', '', $documento) ?? '';
        if (preg_match('/^(\d{11}|\d{14})$/', $cpfCnpj) !== 1) {
            throw new \DomainException(self::DOCUMENTO_DO_PAGADOR);
        }
        self::exigirDocumentoValido($cpfCnpj);
        $plano = $this->planoQueAmplia($quem->tenantId(), $codigoDoPlano, $multiplicador);
        $valor = $plano->getPrecoCentavos() * $multiplicador;

        // Repetição (clique duplo, aba reaberta): o pedido Pix que aguarda o pagamento, ainda dentro do prazo, volta com o QR e a
        // contagem de onde estava, sem segunda assinatura. Vencido não volta: cai no encerramento abaixo e nasce outro.
        $aguardando = $this->pixParaReaproveitar($gateway, $this->pedidoPixAguardando($quem->tenantId(), $gateway, $plano, $valor));
        if ($aguardando !== null) {
            return $this->inicioDoPixReaproveitado($gateway, $aguardando);
        }

        $this->trocarPixAbandonado($quem->tenantId());
        $this->exigirSemAssinaturaViva($quem->tenantId());
        $pagador = new Pagador($quem->escritorio->getName() ?? $quem->nome(), $cpfCnpj, (string) $quem->usuario->getEmail());
        $pedido = new AssinaturaDeEspaco($quem->escritorio, $plano, $gateway->codigo(), $valor, $quem->usuario, $multiplicador, FormaDePagamentoDoEspaco::Pix);
        $this->assinaturas->salvar($pedido, flush: true);

        $assinatura = $this->assinarPorPix($gateway, $pedido, $this->pedidoDeCheckout($pedido, $pagador, $ip));
        $pedido->vincularNoGateway($assinatura->idDaAssinatura, $assinatura->idDoCliente);
        $this->assinaturas->salvar($pedido, flush: true);
        // O pedido já nasce ligado: o webhook não verá a "primeira vez", então a nota mensal é ligada aqui.
        $this->atualizacao->ligarNotaFiscal($gateway, $assinatura->idDaAssinatura);

        return new InicioDaAssinatura((int) $pedido->getId(), InicioDaAssinatura::MODO_PIX, null, null, $gateway->codigo(), $assinatura->qr, $this->prazo->segundosRestantes($pedido));
    }

    /** O pedido Pix do escritório, do mesmo pacote e valor, ligado ao gateway e ainda sem pagamento (vencido ou não: quem decide é `pixParaReaproveitar`). */
    private function pedidoPixAguardando(int $tenantId, GatewayDeAssinatura $gateway, Plano $plano, int $valor): ?AssinaturaDeEspaco
    {
        foreach ($this->assinaturas->doTenant($tenantId) as $pedido) {
            if ($pedido->porPix() && $pedido->getSituacao() === SituacaoDaAssinatura::Aguardando && $pedido->getIdDaAssinatura() !== null
                && $pedido->getGateway() === $gateway->codigo() && $pedido->getPlano()->getId() === $plano->getId() && $pedido->getValorCentavos() === $valor) {
                return $pedido;
            }
        }

        return null;
    }

    /**
     * Dentro do prazo, o mesmo pedido volta. Vencido: o servidor o encerra (e nasce outro) só se nada foi pago; se o Pix
     * já está autorizado no banco, continua aguardando a 1ª cobrança (sem outra cobrança) e volta o mesmo pedido. Pago: JA_ASSINA.
     */
    private function pixParaReaproveitar(AssinaPorPix&GatewayDeAssinatura $gateway, ?AssinaturaDeEspaco $pedido): ?AssinaturaDeEspaco
    {
        if ($pedido === null || !$this->prazo->venceu($pedido)) {
            return $pedido;
        }
        try {
            $desfecho = $this->encerramento->encerrar($gateway, $pedido, respeitarAutorizacao: true);
        } catch (FalhaNoGateway $falha) {
            $this->logger->error('Contribua: o Pix vencido não foi encerrado no gateway', ['pedido' => $pedido->getId(), 'erro' => $falha->getMessage()]);

            throw new \DomainException(self::PIX_ANTERIOR_NAO_CANCELADO, 0, $falha);
        }
        if ($desfecho === DesfechoDoPix::Pago) {
            throw new \DomainException(self::JA_ASSINA);
        }

        return $desfecho === DesfechoDoPix::Autorizado ? $pedido : null;
    }

    private function inicioDoPixReaproveitado(AssinaPorPix&GatewayDeAssinatura $gateway, AssinaturaDeEspaco $pedido): InicioDaAssinatura
    {
        // Autorizado e vencido: sem QR novo (a tela só mostra o pagamento em confirmação).
        $vencido = $this->prazo->venceu($pedido);
        $qr = $vencido ? null : $this->qrDoPedido($gateway, $pedido);

        return new InicioDaAssinatura((int) $pedido->getId(), InicioDaAssinatura::MODO_PIX, null, null, $gateway->codigo(), $qr, $this->prazo->segundosRestantes($pedido));
    }

    private function qrDoPedido(AssinaPorPix $gateway, AssinaturaDeEspaco $pedido): ?QrDoPix
    {
        try {
            return $gateway->qrDoPix((string) $pedido->getIdDaAssinatura());
        } catch (FalhaNoGateway $falha) {
            $this->logger->error('Contribua: o gateway não devolveu o QR do Pix', ['pedido' => $pedido->getId(), 'erro' => $falha->getMessage()]);

            throw new \DomainException(self::FALHA_NO_GATEWAY, 0, $falha);
        }
    }

    /**
     * Pix indisponível ou gateway fora do ar: o pedido sai, como no cartão. Se o gateway criou a assinatura fora do Pix e
     * não conseguiu apagá-la, ela continua cobrando lá: log crítico e aviso ao Master para cancelar no painel do gateway.
     */
    private function assinarPorPix(AssinaPorPix&GatewayDeAssinatura $gateway, AssinaturaDeEspaco $pedido, PedidoDeCheckout $checkout): AssinaturaPorPix
    {
        try {
            return $gateway->assinarPorPix($checkout);
        } catch (PixRecorrenteIndisponivel $indisponivel) {
            $escritorio = $pedido->getTenant();
            $this->assinaturas->remover($pedido, flush: true);
            $naoApagada = $indisponivel->assinaturaNaoApagada;
            if ($naoApagada !== null) {
                $this->logger->critical('Contribua: assinatura criada fora do Pix e não apagada no gateway', ['gateway' => $gateway->codigo(), 'assinatura' => $naoApagada, 'referencia' => $checkout->referencia]);
                $this->avisoAoMaster->avisar($escritorio, AvisoAoPrimario::TIPO_ASSINATURA, sprintf('Assinatura criada fora do Pix e não apagada: %s, %s (%s). Cancele no painel do gateway.', (string) $escritorio->getName(), $naoApagada, $gateway->codigo()), $this->urls->generate('contribua_index') . '#espaco');
            }

            throw new \DomainException(PixRecorrenteIndisponivel::MENSAGEM, 0, $indisponivel);
        } catch (FalhaNoGateway $falha) {
            $this->assinaturas->remover($pedido, flush: true);
            $this->logger->error('Contribua: o gateway recusou a assinatura por Pix', ['gateway' => $gateway->codigo(), 'referencia' => $checkout->referencia, 'erro' => $falha->getMessage()]);

            throw new \DomainException(self::FALHA_NO_GATEWAY, 0, $falha);
        }
    }

    /**
     * O checkout aberto há menos de uma hora (o do gateway expira em 60 minutos) que ainda não foi pago:
     * do mesmo plano, é reaproveitado (a página hospedada reabre; no formulário, nova tentativa depois de
     * um cartão recusado). De outro plano: no formulário (nada foi ao gateway) é substituído; na página
     * hospedada fica como está, porque pode ter sido pago e o aviso ainda não chegou (o vínculo é pelo checkout
     * de origem, que este pedido guardou), e se o pagador já voltou de lá a compra nova espera a confirmação.
     */
    private function pedidoAberto(Solicitante $quem, GatewayDeAssinatura $gateway, Plano $plano, int $valor): ?AssinaturaDeEspaco
    {
        $desde = new \DateTimeImmutable('-' . self::MINUTOS_DO_CHECKOUT . ' minutes');
        foreach ($this->assinaturas->doTenant($quem->tenantId()) as $aberto) {
            if (!$aberto->semNadaNoGateway() || $aberto->getCriadaEm() < $desde || $aberto->getGateway() !== $gateway->codigo()) {
                continue;
            }
            // Pedido Pix que não chegou a ser ligado (o processo caiu entre gravar e assinar) não serve ao cartão: seguiria
            // pelo fluxo do cartão com a forma Pix. Nem é cancelado aqui, porque a assinatura pode existir no Asaas.
            if ($aberto->porPix()) {
                continue;
            }
            if ($aberto->getPlano()->getId() === $plano->getId() && $aberto->getValorCentavos() === $valor) {
                return $aberto;
            }
            if ($aberto->getRetornouEm() !== null) {
                throw new \DomainException(self::EM_CONFIRMACAO);
            }
            if ($aberto->getUrlDoCheckout() === null) {
                $aberto->cancelar();
                $this->assinaturas->salvar($aberto, flush: true);
            }
        }

        return null;
    }

    /**
     * Q5 (spec contribua-pix-automatico-m12-1): o Pix ligado ao gateway que ficou aguardando sem pagamento (ou venceu) não
     * prende o escritório no "em confirmação" quando ele pede outro plano, outro valor ou o cartão (o mesmo plano e valor no
     * Pix, dentro do prazo, nem chega aqui: volta com o QR). A segurança (reconsulta aplicada, cancelamento só sem pagamento,
     * leitura depois do DELETE) está em {@see EncerramentoDoPix}. Pago: barra com JA_ASSINA. Se o gateway não responde, nada
     * novo é criado (sem cobrança dupla).
     */
    private function trocarPixAbandonado(int $tenantId): void
    {
        foreach ($this->assinaturas->doTenant($tenantId) as $pedido) {
            if (!$pedido->porPix() || $pedido->getSituacao() !== SituacaoDaAssinatura::Aguardando || $pedido->getIdDaAssinatura() === null) {
                continue;
            }
            $gateway = $this->gateways->porCodigo($pedido->getGateway());
            if ($gateway === null) {
                continue;
            }
            try {
                $desfecho = $this->encerramento->encerrar($gateway, $pedido);
            } catch (FalhaNoGateway $falha) {
                $this->logger->error('Contribua: o Pix aguardando não foi cancelado no gateway', ['pedido' => $pedido->getId(), 'erro' => $falha->getMessage()]);

                throw new \DomainException(self::PIX_ANTERIOR_NAO_CANCELADO, 0, $falha);
            }
            if ($desfecho === DesfechoDoPix::Pago) {
                throw new \DomainException(self::JA_ASSINA);
            }
        }
    }

    private function exigirGateway(Solicitante $quem): GatewayDeAssinatura
    {
        // D4: quem compra é o primário. O Master não assina pelo cliente: o pedido sairia em nome dele.
        if (!$quem->ehPrimario) {
            throw new \DomainException('Quem amplia o espaço é o usuário primário do escritório.');
        }

        // D2: sem liberação (Master ou 97% de uso) não há checkout, salvo quem já paga um plano.
        $this->liberacao->exigirParaComprar($quem);

        return $this->gateways->configurado() ?? throw new \DomainException('A assinatura por cartão ainda não foi liberada.');
    }

    private function planoQueAmplia(int $tenantId, string $codigo, int $multiplicador): Plano
    {
        $plano = $this->planos->findOneBy(['codigo' => $codigo, 'ativo' => true]);
        $limite = $this->situacao->doEscritorio($tenantId)->bytesLimite;
        if (!$plano instanceof Plano || $plano->ehGratuito() || $limite === null || $plano->getCotaGb() * $multiplicador * 1024 ** 3 <= $limite) {
            throw new \DomainException('Escolha um plano maior que o espaço atual.');
        }
        if ($multiplicador > 1 && !$this->ehOMaiorPago($plano)) {
            throw new \DomainException(self::SO_O_MAIOR_DOBRA);
        }

        return $plano;
    }

    private function ehOMaiorPago(Plano $plano): bool
    {
        foreach ($this->planos->findBy(['ativo' => true]) as $outro) {
            if (!$outro->ehGratuito() && $outro->getCotaGb() > $plano->getCotaGb()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Uma assinatura viva por escritório: a que ainda vale e a que continua ligada no gateway (Ativa ou
     * Inadimplente, mesmo depois da carência: o gateway seguiria cobrando o cartão antigo). Para trocar,
     * cancela antes.
     */
    private function exigirSemAssinaturaViva(int $tenantId): void
    {
        $agora = new \DateTimeImmutable();
        $carencia = $this->configuracao->atual()->getDiasDeCarencia();
        foreach ($this->assinaturas->doTenant($tenantId) as $assinatura) {
            $situacao = $assinatura->getSituacao();
            $ligada = $assinatura->getIdDaAssinatura() !== null;
            if ($ligada && $situacao === SituacaoDaAssinatura::Aguardando) {
                throw new \DomainException(self::EM_CONFIRMACAO);
            }
            if ($ligada && $situacao === SituacaoDaAssinatura::Inadimplente && $assinatura->getPagaAte() === null) {
                $this->encerrarPrimeiraRecusada($assinatura);
                continue;
            }
            $ligadaNoGateway = $ligada && \in_array($situacao, [SituacaoDaAssinatura::Ativa, SituacaoDaAssinatura::Inadimplente], true);
            if ($ligadaNoGateway || ($situacao !== SituacaoDaAssinatura::Cancelada && $assinatura->vigenteEm($agora, $carencia))) {
                throw new \DomainException(self::JA_ASSINA);
            }
        }
    }

    /**
     * A primeira cobrança foi recusada e nada foi pago: a nova tentativa ("tente de novo com outro cartão")
     * encerra essa assinatura no gateway antes, para ele não seguir tentando o cartão recusado.
     */
    private function encerrarPrimeiraRecusada(AssinaturaDeEspaco $assinatura): void
    {
        $gateway = $this->gateways->porCodigo($assinatura->getGateway());
        try {
            $gateway?->cancelar((string) $assinatura->getIdDaAssinatura());
        } catch (FalhaNoGateway $falha) {
            throw new \DomainException(self::FALHA_NO_GATEWAY, 0, $falha);
        }
        $assinatura->cancelar();
        $this->assinaturas->salvar($assinatura, flush: true);
    }

    /**
     * O CPF/CNPJ do titular só é exigido no formulário de cartão (Stripe, Mercado Pago, Pagar.me), que o
     * envia ao gateway. Na página hospedada (Asaas) o pagador o digita lá: a janela não mostra o campo e o
     * que vier no pedido é ignorado (null no `Pagador`).
     */
    private static function documentoDoTitular(GatewayDeAssinatura $gateway, string $documento): ?string
    {
        if (MontarPagamentoDoContribuaUseCase::modoDoGateway($gateway->codigo()) === InicioDoCheckout::REDIRECIONAR) {
            return null;
        }

        $digitos = preg_replace('/\D/', '', $documento) ?? '';
        if ($digitos !== '') {
            self::exigirDocumentoValido($digitos);
        }

        return $digitos;
    }

    /** Recusa, antes de qualquer chamada ao gateway, o CNPJ alfanumérico (formato novo): o pagamento ainda não o aceita. */
    public static function recusarCnpjComLetras(string $documento): void
    {
        if (DigitoVerificador::ehCnpjAlfanumerico($documento)) {
            throw new \DomainException(self::CNPJ_COM_LETRAS);
        }
    }

    /** CPF (11) ou CNPJ (14) com o dígito verificador certo (outro tamanho passa: é recusado adiante); o gateway recusaria o número errado só depois. */
    public static function exigirDocumentoValido(string $digitos): void
    {
        if (!\in_array(\strlen($digitos), [11, 14], true)) {
            return; // o tamanho errado já tem a mensagem própria (Pagador e o controller)
        }
        $valido = \strlen($digitos) === 11 ? DigitoVerificador::cpfValido($digitos) : DigitoVerificador::cnpjValido($digitos);
        if (!$valido) {
            throw new \DomainException(self::DOCUMENTO_INVALIDO);
        }
    }

    private function pedidoDeCheckout(AssinaturaDeEspaco $pedido, Pagador $pagador, ?string $ip): PedidoDeCheckout
    {
        $plano = $pedido->getPlano();
        $pagina = $this->urls->generate('contribua_index', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return new PedidoDeCheckout(
            $pedido->referencia(),
            (int) $pedido->getTenant()->getId(),
            $plano->getCodigo(),
            $plano->getNome(),
            $pedido->getValorCentavos(),
            $pagador,
            $pagina . '?assinatura=ok',
            $pagina . '#espaco',
            $ip,
            $pedido->getMultiplicador() === 1 ? $this->configuracao->atual()->linkDoPacote($plano->getCodigo()) : null,
        );
    }

    /** Gateway fora do ar: o pedido sai (não fica um "aguardando" que o Master poderia confirmar por engano). */
    private function iniciarNoGateway(GatewayDeAssinatura $gateway, AssinaturaDeEspaco $pedido, PedidoDeCheckout $checkout): InicioDoCheckout
    {
        try {
            return $gateway->iniciar($checkout);
        } catch (FalhaNoGateway $falha) {
            $this->assinaturas->remover($pedido, flush: true);
            $this->logger->error('Contribua: o gateway recusou o início do checkout', ['gateway' => $gateway->codigo(), 'referencia' => $checkout->referencia, 'erro' => $falha->getMessage()]);

            throw new \DomainException(self::FALHA_NO_GATEWAY, 0, $falha);
        }
    }
}
