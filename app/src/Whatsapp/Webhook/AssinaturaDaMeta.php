<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Confere o `X-Hub-Signature-256` que a Meta manda em cada aviso (spec whatsapp-api-oficial-1812, §3.1): HMAC-SHA256 do
 * corpo BRUTO com o App Secret, no formato `sha256=<hex>`. A conta é feita sobre os bytes como chegaram, antes de
 * qualquer leitura do JSON: um byte a mais, a menos ou reformatado já recusa.
 *
 * Também confere o `hub.verify_token` da verificação do cadastro do webhook contra `WHATSAPP_VERIFY_TOKEN`.
 *
 * Sem App Secret (ou sem o token de verificação) configurado nada é aceito (falha fechada), e as comparações são por
 * `hash_equals`.
 */
final readonly class AssinaturaDaMeta
{
    private const PREFIXO = 'sha256=';

    public function __construct(
        #[Autowire(env: 'default::META_APP_SECRET')]
        #[\SensitiveParameter]
        private ?string $segredoDoApp,
        #[Autowire(env: 'default::WHATSAPP_VERIFY_TOKEN')]
        #[\SensitiveParameter]
        private ?string $tokenDeVerificacao = null,
    ) {
    }

    public function tokenDeVerificacaoConfere(string $recebido): bool
    {
        return null !== $this->tokenDeVerificacao && '' !== $this->tokenDeVerificacao
            && hash_equals($this->tokenDeVerificacao, $recebido);
    }

    public function confere(string $corpoBruto, ?string $cabecalho): bool
    {
        if (null === $this->segredoDoApp || '' === $this->segredoDoApp || null === $cabecalho || !str_starts_with($cabecalho, self::PREFIXO)) {
            return false;
        }
        $recebida = strtolower(substr($cabecalho, \strlen(self::PREFIXO)));
        $esperada = hash_hmac('sha256', $corpoBruto, $this->segredoDoApp);

        return hash_equals($esperada, $recebida);
    }
}
