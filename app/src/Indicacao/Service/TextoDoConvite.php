<?php

declare(strict_types=1);

namespace App\Indicacao\Service;

use App\Master\Repository\ConfiguracaoGlobalRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O corpo fixo do e-mail de convite "Convidar Amigos" (decisão do Samuel, 01/12/2026): quem convida não escreve texto
 * livre; o Master pode trocar o texto padrão no painel (Indicações do BlueJus), gravado em configuracao_global.
 * `{nome}` vira o nome de quem indica, em negrito; linha em branco separa parágrafos. O botão "Criar minha conta" e
 * o link continuam automáticos, fora do texto.
 */
final class TextoDoConvite
{
    public const MARCADOR_DO_NOME = '{nome}';
    public const LIMITE = 1500;

    public function __construct(
        private readonly ConfiguracaoGlobalRepository $configuracoes,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /** O texto do catálogo, no idioma da requisição, com o marcador `{nome}` preservado. */
    public function padrao(): string
    {
        return $this->tradutor->trans('emails.indicacao.convite.texto_padrao', ['nome' => self::MARCADOR_DO_NOME]);
    }

    /** O texto gravado pelo Master, ou null se ainda vale o padrão. */
    public function personalizado(): ?string
    {
        return $this->configuracoes->textoDoConvite();
    }

    public function vigente(): string
    {
        return $this->personalizado() ?? $this->padrao();
    }

    /**
     * Limpa o que o Master digitou: quebras de linha do Windows, espaços nas pontas de cada linha e mais de uma linha
     * em branco seguida. Vazio vira string vazia (quem chama decide que é "voltar ao padrão").
     */
    public static function normalizar(string $texto): string
    {
        $texto = str_replace(["\r\n", "\r"], "\n", $texto);
        $texto = (string) preg_replace('/[^\P{Cc}\n]/u', '', $texto);
        $linhas = array_map('trim', explode("\n", $texto));

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $linhas)));
    }

    /**
     * Os parágrafos do e-mail em HTML já escapado: o texto passa por htmlspecialchars antes de o nome (também
     * escapado) entrar em negrito no lugar de `{nome}` e de cada quebra simples virar `<br>`.
     *
     * @return list<string>
     */
    public static function paragrafosEmHtml(string $texto, string $nome): array
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $paragrafos = [];
        foreach (explode("\n\n", self::normalizar($texto)) as $bloco) {
            if ($bloco === '') {
                continue;
            }
            $html = str_replace(self::MARCADOR_DO_NOME, '<b>' . $esc($nome) . '</b>', $esc($bloco));
            $paragrafos[] = str_replace("\n", '<br>', $html);
        }

        return $paragrafos;
    }
}
