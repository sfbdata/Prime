<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Envia o POST de nova pasta como o navegador: o token `ajax` da sessão vai no cabeçalho
 * X-CSRF-Token (o interceptador de base.html.twig). Chamar depois do login do teste.
 */
trait EnviaNovaPastaTrait
{
    private function tokenDaSessao(KernelBrowser $client, string $intencao): string
    {
        $client->disableReboot();
        $sessao = $client->getSession();
        $requisicao = new Request();
        $requisicao->setSession($sessao);
        $pilha = static::getContainer()->get(RequestStack::class);
        $pilha->push($requisicao);

        try {
            $token = (string) static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken($intencao);
            $sessao->save();

            return $token;
        } finally {
            $pilha->pop();
        }
    }

    /**
     * @param array<string, mixed> $dados
     * @param array<string, string> $servidor
     */
    private function postarNova(KernelBrowser $client, array $dados, array $servidor = [], ?string $token = null): Crawler
    {
        $servidor += ['HTTP_X_CSRF_TOKEN' => $token ?? $this->tokenDaSessao($client, 'ajax')];

        return $client->request('POST', '/pasta/nova', $dados, [], $servidor);
    }
}
