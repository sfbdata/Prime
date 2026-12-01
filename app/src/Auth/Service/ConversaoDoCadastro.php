<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Master\Service\GoogleAds;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * A conversão do Google Ads do cadastro que veio da página pública de vagas (spec cookies-google-ads-m6-2, §4).
 *
 * `GET /cadastro?origem=link&vagas=<token ou geral>` deixa a marca na sessão. Quando a conta nasce, os três caminhos
 * (e-mail, Google, Facebook) pedem o `send_to` aqui: ele só sai com a marca e com ID e rótulo configurados, e a marca
 * é consumida (uma conversão por cadastro). Sem configuração a marca fica, para o caso de o Master configurar depois.
 */
final class ConversaoDoCadastro
{
    public const CHAVE_SESSAO = 'cadastro_origem';
    public const ORIGEM_VAGAS = 'vagas';

    public function __construct(private readonly GoogleAds $googleAds)
    {
    }

    /** Grava a marca se a URL tem `origem=link` e `vagas` preenchido (qualquer valor, até 64 caracteres). */
    public function marcarOrigem(Request $request): void
    {
        $query = $request->query->all();
        $vagas = $query['vagas'] ?? null;
        if (($query['origem'] ?? null) === 'link' && is_string($vagas) && $vagas !== '' && mb_strlen($vagas) <= 64) {
            $request->getSession()->set(self::CHAVE_SESSAO, self::ORIGEM_VAGAS);
        }
    }

    /** O `send_to` a devolver na resposta, ou null; ao devolver, remove a marca. */
    public function consumir(SessionInterface $sessao): ?string
    {
        if ($sessao->get(self::CHAVE_SESSAO) !== self::ORIGEM_VAGAS) {
            return null;
        }
        $sendTo = $this->googleAds->sendTo();
        if ($sendTo === null) {
            return null;
        }
        $sessao->remove(self::CHAVE_SESSAO);

        return $sendTo;
    }

    /**
     * O pedaço da resposta JSON do cadastro: `['conversao' => send_to]` quando `consumir()` devolve algo; senão vazio.
     *
     * @return array{conversao?: string}
     */
    public function paraResposta(SessionInterface $sessao): array
    {
        $sendTo = $this->consumir($sessao);

        return $sendTo === null ? [] : ['conversao' => $sendTo];
    }
}
