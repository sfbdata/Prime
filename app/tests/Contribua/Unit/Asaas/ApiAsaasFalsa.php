<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit\Asaas;

use App\Contribua\Gateway\Asaas\GatewayAsaas;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A API do Asaas de mentira para os testes do adaptador: responde por rota ('POST /checkouts') com os
 * exemplos da documentação oficial e guarda cada chamada recebida para conferência.
 *
 * As fixtures foram montadas a partir dos exemplos de resposta da documentação (outubro de 2026), com os
 * ids trocados por ids de teste; a URL de cada exemplo está acima do método que o devolve.
 */
final class ApiAsaasFalsa
{
    public const URL = 'https://api-sandbox.asaas.com/v3';
    public const CHAVE = 'chave-de-teste-sandbox';
    public const TOKEN_DO_WEBHOOK = 'token-do-webhook-de-teste-com-mais-de-32-caracteres';
    public const ID_DO_CLIENTE = 'cus_000005401844';
    public const ID_DA_ASSINATURA = 'sub_VXJBYgP2u0eO';
    public const ID_DO_CHECKOUT = '5bf7ac24-0b3b-4b64-9b5f-6c12e7a6f2a1';
    public const REFERENCIA_DO_PEDIDO = 'BJ000007-essencial-42';
    public const ID_DA_ASSINATURA_PIX = 'sub_PixAuto0001';
    public const ID_DA_COBRANCA_PIX = 'pay_pix0000000001';

    /** @var list<array{metodo: string, caminho: string, query: array<mixed>, corpo: mixed, cabecalhos: list<string>}> */
    public array $chamadas = [];

    /**
     * @param array<string, array{0: int, 1: array<mixed>|string}|\Closure(array<mixed>): array{0: int, 1: array<mixed>|string}> $rotas
     *        'METODO /caminho' => [status, corpo], ou uma função da query que devolve [status, corpo]
     */
    public function __construct(private readonly array $rotas = [])
    {
    }

    public function http(): MockHttpClient
    {
        return new MockHttpClient(fn (string $metodo, string $url, array $opcoes): MockResponse => $this->responder($metodo, $url, $opcoes));
    }

    /** @param array<string, string> $nfse argumentos nomeados de nota fiscal do construtor */
    public function gateway(array $nfse = [], string $token = self::TOKEN_DO_WEBHOOK): GatewayAsaas
    {
        return self::gatewaySobre($this->http(), $nfse, $token);
    }

    /** @param array<string, string> $nfse */
    public static function gatewaySobre(MockHttpClient $http, array $nfse = [], string $token = self::TOKEN_DO_WEBHOOK): GatewayAsaas
    {
        $argumentos = array_merge(
            [$http, new MockClock('2026-10-19 12:00:00', 'America/Sao_Paulo')],
            ['urlDaApi' => self::URL, 'chaveDaApi' => self::CHAVE, 'tokenDoWebhook' => $token],
            $nfse,
        );

        return new GatewayAsaas(...$argumentos);
    }

    /** Gateway cujo transporte falha em qualquer chamada (host fora do ar). */
    public static function gatewayForaDoAr(): GatewayAsaas
    {
        return self::gatewaySobre(new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'Não foi possível conectar ao host.'])));
    }

    /** @return list<string> 'METODO /caminho' de cada chamada, na ordem */
    public function rotasChamadas(): array
    {
        return array_map(static fn (array $c): string => $c['metodo'] . ' ' . $c['caminho'], $this->chamadas);
    }

    /** @return array<mixed> o corpo JSON da primeira chamada à rota */
    public function corpoEnviado(string $rota): array
    {
        foreach ($this->chamadas as $chamada) {
            if ($chamada['metodo'] . ' ' . $chamada['caminho'] === $rota) {
                return \is_array($chamada['corpo']) ? $chamada['corpo'] : [];
            }
        }

        throw new \LogicException('A rota ' . $rota . ' não foi chamada.');
    }

    /** @param array<string, mixed> $opcoes */
    private function responder(string $metodo, string $url, array $opcoes): MockResponse
    {
        $caminho = substr((string) parse_url($url, \PHP_URL_PATH), \strlen('/v3'));
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $corpo = \is_string($opcoes['body'] ?? null) && $opcoes['body'] !== '' ? json_decode($opcoes['body'], true) : null;
        $this->chamadas[] = ['metodo' => $metodo, 'caminho' => $caminho, 'query' => $query, 'corpo' => $corpo, 'cabecalhos' => $opcoes['headers'] ?? []];

        $rota = $metodo . ' ' . $caminho;
        if (!isset($this->rotas[$rota])) {
            throw new \LogicException('Chamada inesperada à API do Asaas: ' . $rota);
        }
        $definicao = $this->rotas[$rota];
        [$status, $resposta] = $definicao instanceof \Closure ? $definicao($query) : $definicao;

        return new MockResponse(\is_string($resposta) ? $resposta : (string) json_encode($resposta), ['http_code' => $status]);
    }

    // ------------------------------------------------------------------ fixtures da documentação

    /**
     * Checkout criado sem cliente (o pagador preenche os dados na página do Asaas), com a referência do pedido.
     * Doc: https://docs.asaas.com/reference/create-new-checkout
     * Doc: https://docs.asaas.com/docs/checkout-com-assinatura-recorrente
     *
     * @return array<mixed>
     */
    public static function checkoutCriado(bool $comLink = true, ?string $cliente = null): array
    {
        $checkout = [
            'id' => self::ID_DO_CHECKOUT, 'status' => 'ACTIVE', 'minutesToExpire' => 60,
            'billingTypes' => ['CREDIT_CARD'], 'chargeTypes' => ['RECURRENT'],
            'callback' => ['successUrl' => 'https://bluejus.com.br/contribua?assinatura=ok', 'cancelUrl' => 'https://bluejus.com.br/contribua#espaco', 'expiredUrl' => 'https://bluejus.com.br/contribua#espaco'],
            'items' => [['name' => 'BlueJus Essencial', 'description' => 'Espaço do plano Essencial', 'quantity' => 1, 'value' => 19.9]],
            'subscription' => ['cycle' => 'MONTHLY', 'nextDueDate' => '2026-10-19', 'endDate' => null],
            'customer' => $cliente, 'customerData' => null, 'installment' => null, 'externalReference' => self::REFERENCIA_DO_PEDIDO,
        ];
        if ($comLink) {
            $checkout['link'] = 'https://sandbox.asaas.com/checkoutSession/show?id=' . self::ID_DO_CHECKOUT;
        }

        return $checkout;
    }

    /**
     * Uma assinatura nascida do checkout (`checkoutSession` é o id do checkout). O `externalReference` vem
     * null por padrão: a doc não garante que o Asaas leve a referência do checkout para a assinatura.
     * Doc: https://docs.asaas.com/reference/retrieve-a-single-subscription
     *
     * @return array<mixed>
     */
    public static function assinatura(string $status = 'ACTIVE', bool $removida = false, ?string $referencia = null, ?string $checkout = self::ID_DO_CHECKOUT): array
    {
        return [
            'object' => 'subscription', 'id' => self::ID_DA_ASSINATURA, 'dateCreated' => '2026-09-19',
            'customer' => self::ID_DO_CLIENTE, 'paymentLink' => null, 'billingType' => 'CREDIT_CARD', 'cycle' => 'MONTHLY',
            'value' => 19.9, 'nextDueDate' => '2026-11-19', 'endDate' => null, 'description' => 'BlueJus Essencial',
            'status' => $status, 'discount' => ['value' => 0, 'limitDate' => null, 'dueDateLimitDays' => 0, 'type' => 'FIXED'],
            'fine' => ['value' => 0, 'type' => 'FIXED'], 'interest' => ['value' => 0, 'type' => 'PERCENTAGE'],
            'deleted' => $removida, 'maxPayments' => null, 'externalReference' => $referencia, 'checkoutSession' => $checkout,
        ];
    }

    /**
     * Cobranças de uma assinatura.
     * Doc: https://docs.asaas.com/reference/list-payments-of-a-subscription
     *
     * @param list<array<mixed>> $cobrancas
     *
     * @return array<mixed>
     */
    public static function cobrancasDaAssinatura(array $cobrancas): array
    {
        return ['object' => 'list', 'hasMore' => false, 'totalCount' => \count($cobrancas), 'limit' => 100, 'offset' => 0, 'data' => $cobrancas];
    }

    /**
     * Uma cobrança (objeto payment).
     * Doc: https://docs.asaas.com/reference/retrieve-a-single-payment
     *
     * @return array<mixed>
     */
    public static function cobranca(string $id, string $status, string $vencimento): array
    {
        return [
            'object' => 'payment', 'id' => $id, 'dateCreated' => $vencimento, 'customer' => self::ID_DO_CLIENTE,
            'subscription' => self::ID_DA_ASSINATURA, 'installment' => null, 'checkoutSession' => null, 'paymentLink' => null,
            'value' => 19.9, 'netValue' => 18.92, 'originalValue' => null, 'interestValue' => null, 'description' => 'BlueJus Essencial',
            'billingType' => 'CREDIT_CARD', 'canBePaidAfterDueDate' => true, 'pixTransaction' => null, 'status' => $status,
            'dueDate' => $vencimento, 'originalDueDate' => $vencimento, 'paymentDate' => null,
            'clientPaymentDate' => \in_array($status, ['CONFIRMED', 'RECEIVED'], true) ? $vencimento : null,
            'installmentNumber' => null, 'invoiceUrl' => 'https://sandbox.asaas.com/i/' . substr($id, 4), 'invoiceNumber' => '07855054',
            'externalReference' => null, 'deleted' => false, 'anticipated' => false, 'anticipable' => false,
            'creditDate' => null, 'estimatedCreditDate' => null, 'transactionReceiptUrl' => null, 'nossoNumero' => null,
            'bankSlipUrl' => null, 'discount' => ['value' => 0, 'limitDate' => null, 'dueDateLimitDays' => 0, 'type' => 'FIXED'],
            'fine' => ['value' => 0, 'type' => 'FIXED'], 'interest' => ['value' => 0, 'type' => 'PERCENTAGE'],
            'postalService' => false, 'custody' => null, 'refunds' => null,
        ];
    }

    /**
     * Assinatura removida.
     * Doc: https://docs.asaas.com/reference/remove-subscription
     *
     * @return array<mixed>
     */
    public static function assinaturaRemovida(): array
    {
        return ['deleted' => true, 'id' => self::ID_DA_ASSINATURA];
    }

    /**
     * Erro 404 do Asaas.
     * Doc: https://docs.asaas.com/docs/c%C3%B3digos-de-erro
     *
     * @return array<mixed>
     */
    public static function naoEncontrado(): array
    {
        return ['errors' => [['code' => 'not_found', 'description' => 'O recurso solicitado não foi encontrado.']]];
    }

    /**
     * Webhook de assinatura (SUBSCRIPTION_CREATED e afins).
     * Doc: https://docs.asaas.com/docs/eventos-para-assinaturas
     */
    public static function avisoDeAssinatura(string $evento = 'SUBSCRIPTION_CREATED'): string
    {
        return (string) json_encode([
            'id' => 'evt_6561b631fa5580caadd00bf4fc4ef4dc&9193',
            'event' => $evento,
            'dateCreated' => '2026-10-19 11:11:04',
            'subscription' => array_merge(self::assinatura(), ['dateCreated' => '19/10/2026', 'nextDueDate' => '19/11/2026']),
        ]);
    }

    /**
     * Webhook de cobrança (PAYMENT_CONFIRMED e afins).
     * Doc: https://docs.asaas.com/docs/webhook-para-cobrancas
     */
    public static function avisoDeCobranca(string $evento, ?string $assinatura, ?string $cliente): string
    {
        $cobranca = self::cobranca('pay_080225913252', 'CONFIRMED', '2026-10-19');
        $cobranca['subscription'] = $assinatura;
        $cobranca['customer'] = $cliente;

        return (string) json_encode([
            'id' => 'evt_05b708f961d739ea7eba7e4db318f621&368604920',
            'event' => $evento,
            'dateCreated' => '2026-10-19 16:45:03',
            'payment' => $cobranca,
        ]);
    }

    /**
     * Webhook do Checkout (CHECKOUT_PAID e afins). `customer` só vem quando o checkout tem cliente.
     * Doc: https://docs.asaas.com/docs/checkout-events
     */
    public static function avisoDeCheckout(string $evento = 'CHECKOUT_PAID', ?string $cliente = null): string
    {
        return (string) json_encode([
            'id' => 'evt_37260be8159d4472b4458d3de13efc2d&15370',
            'event' => $evento,
            'dateCreated' => '2026-10-19 12:01:51',
            'checkout' => array_merge(self::checkoutCriado(true, $cliente), ['status' => 'PAID']),
        ]);
    }

    // ------------------------------------------------------------------ Pix Automático (spec contribua-pix-automatico-m12-1)

    /**
     * Lista de clientes (`GET /customers?cpfCnpj=`).
     * Doc: https://docs.asaas.com/reference/list-customers
     *
     * @param list<array<mixed>> $clientes
     *
     * @return array<mixed>
     */
    public static function clientes(array $clientes = []): array
    {
        return ['object' => 'list', 'hasMore' => false, 'totalCount' => \count($clientes), 'limit' => 10, 'offset' => 0, 'data' => $clientes];
    }

    /**
     * Cliente (objeto customer).
     * Doc: https://docs.asaas.com/reference/create-new-customer
     *
     * @return array<mixed>
     */
    public static function cliente(string $id = self::ID_DO_CLIENTE, bool $apagado = false): array
    {
        return [
            'object' => 'customer', 'id' => $id, 'dateCreated' => '2026-10-19', 'name' => 'Escritório de Teste',
            'email' => 'financeiro@escritorio.test', 'cpfCnpj' => '12345678000195', 'notificationDisabled' => false,
            'externalReference' => 'BJ000007', 'deleted' => $apagado,
        ];
    }

    /**
     * Assinatura criada com `billingType` PIX (ou o que o Asaas devolver: BOLETO quando a conta não tem Pix Automático).
     * Doc: https://docs.asaas.com/reference/create-new-subscription
     *
     * @return array<mixed>
     */
    /**
     * Lista de assinaturas (GET /subscriptions?externalReference=...).
     *
     * @param list<array<mixed>> $assinaturas
     *
     * @return array<mixed>
     */
    public static function assinaturas(array $assinaturas = []): array
    {
        return ['object' => 'list', 'hasMore' => false, 'totalCount' => \count($assinaturas), 'limit' => 10, 'offset' => 0, 'data' => $assinaturas];
    }

    public static function assinaturaPix(string $billingType = 'PIX', string $status = 'ACTIVE'): array
    {
        return array_merge(self::assinatura($status, false, self::REFERENCIA_DO_PEDIDO, null), [
            'id' => self::ID_DA_ASSINATURA_PIX, 'billingType' => $billingType, 'nextDueDate' => '2026-10-19',
        ]);
    }

    /**
     * Cobrança de uma assinatura por Pix.
     *
     * @return array<mixed>
     */
    public static function cobrancaPix(string $id = self::ID_DA_COBRANCA_PIX, string $status = 'PENDING', string $vencimento = '2026-10-19'): array
    {
        return array_merge(self::cobranca($id, $status, $vencimento), ['subscription' => self::ID_DA_ASSINATURA_PIX, 'billingType' => 'PIX']);
    }

    /**
     * QR Code Pix de uma cobrança.
     * Doc: https://docs.asaas.com/reference/get-qr-code-for-pix-payments
     *
     * @return array<mixed>
     */
    public static function pixQrCode(?string $expiracao = '2026-10-20 23:59:59'): array
    {
        $qr = ['success' => true, 'encodedImage' => 'iVBORw0KGgoAAAANSUhEUgAA', 'payload' => '00020126580014br.gov.bcb.pix0136teste'];
        if ($expiracao !== null) {
            $qr['expirationDate'] = $expiracao;
        }

        return $qr;
    }

    /**
     * Lista de autorizações do Pix Automático de uma assinatura.
     * Doc: https://docs.asaas.com/docs/pix-automatico
     *
     * @param list<array<mixed>> $autorizacoes
     *
     * @return array<mixed>
     */
    public static function autorizacoesPix(array $autorizacoes): array
    {
        return ['object' => 'list', 'hasMore' => false, 'totalCount' => \count($autorizacoes), 'limit' => 10, 'offset' => 0, 'data' => $autorizacoes];
    }

    /** @return array<mixed> */
    public static function autorizacaoPix(string $status, string $criadaEm = '2026-10-19 12:00:00'): array
    {
        return ['id' => 'aut_' . strtolower($status), 'status' => $status, 'subscriptionId' => self::ID_DA_ASSINATURA_PIX, 'dateCreated' => $criadaEm];
    }

    /** Webhook PIX_AUTOMATIC_RECURRING_AUTHORIZATION_*. */
    public static function avisoDeAutorizacaoPix(string $evento, ?string $assinatura = self::ID_DA_ASSINATURA_PIX): string
    {
        return (string) json_encode([
            'id' => 'evt_pixauth_' . strtolower($evento),
            'event' => $evento,
            'dateCreated' => '2026-10-19 12:05:00',
            'authorization' => ['id' => 'aut_1', 'status' => 'ACTIVE', 'subscriptionId' => $assinatura],
        ]);
    }

    /** Webhook PIX_AUTOMATIC_RECURRING_PAYMENT_INSTRUCTION_* e ELIGIBILITY_UPDATED (não usados pelo BlueJus). */
    public static function avisoDePixAutomaticoSemUso(string $evento): string
    {
        return (string) json_encode([
            'id' => 'evt_pixoutro_' . strtolower($evento),
            'event' => $evento,
            'dateCreated' => '2026-10-19 12:06:00',
            'paymentInstruction' => ['id' => 'ins_1', 'subscriptionId' => self::ID_DA_ASSINATURA_PIX],
            'authorization' => ['id' => 'aut_1', 'subscriptionId' => self::ID_DA_ASSINATURA_PIX],
        ]);
    }
}
