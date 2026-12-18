<?php

declare(strict_types=1);

namespace App\Shared\Command;

use App\Shared\Service\ConferenteDeSegredos;
use App\Shared\Service\SegredosDoWhatsappNoAmbiente;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Falha (código 1) quando um segredo de produção é fraco ou o do modelo público (auditoria 4.11). Chamado pelo
 * scripts/go-live-check.sh. O que é só aviso (o token do validador de PDF, o token do serviço facial do Ponto, a chave
 * do template facial ou os segredos do WhatsApp vazios) aparece sem mudar o código de saída.
 * Nunca imprime valor de segredo: só o nome e o que está errado. Os do WhatsApp chegam pelo
 * {@see SegredosDoWhatsappNoAmbiente} (spec whatsapp-api-oficial-1812, §3.3).
 */
#[AsCommand(
    name: 'app:conferir-segredos',
    description: 'Confere APP_SECRET, SYNC_CRYPTO_KEY, CONTRIBUA_CRYPTO_KEY, ASSINATURA_SEGREDO, ASSINATURA_SELFIE_CHAVE, ASSINATURA_SELO_SEGREDO, ASSINATURA_VALIDADOR_TOKEN, PONTO_FACIAL_TOKEN, PONTO_FACIAL_CHAVE, a senha do banco, DATAJUD_API_KEY, MAILER_DSN, PONTO_HMAC_SECRET, VOTO_APP_SECRET e os segredos do WhatsApp sem mostrar os valores',
)]
final class ConferirSegredosCommand extends Command
{
    public function __construct(
        private readonly ConferenteDeSegredos $conferente,
        #[Autowire('%env(string:default::APP_SECRET)%')]
        private readonly string $segredoDaAplicacao,
        #[Autowire('%env(string:default::SYNC_CRYPTO_KEY)%')]
        private readonly string $chaveDeCifraDoSync,
        #[Autowire('%env(string:default::CONTRIBUA_CRYPTO_KEY)%')]
        private readonly string $chaveDeCifraDoContribua,
        // Os mesmos parâmetros que a Assinatura lê, para conferir o valor que o sistema usa.
        #[Autowire(param: 'assinatura.segredo')]
        #[\SensitiveParameter]
        private readonly string $segredoDaAssinatura,
        #[Autowire(param: 'assinatura.selfie_chave')]
        #[\SensitiveParameter]
        private readonly string $chaveDaSelfie,
        #[Autowire(param: 'assinatura.selo_segredo')]
        #[\SensitiveParameter]
        private readonly string $segredoDoSelo,
        // Token do validador de PDF (etapa 6): o mesmo valor que o php manda no cabeçalho e o validador_pdf confere.
        #[Autowire('%env(string:default::ASSINATURA_VALIDADOR_TOKEN)%')]
        #[\SensitiveParameter]
        private readonly string $tokenDoValidador,
        // Token do serviço facial do Ponto (M19.1): o mesmo valor que o php manda no cabeçalho e o facial confere.
        #[Autowire('%env(string:default::PONTO_FACIAL_TOKEN)%')]
        #[\SensitiveParameter]
        private readonly string $tokenDoFacial,
        // Chave do template facial do Ponto (M19.1): o mesmo parâmetro que o CofreDoTemplateFacial lê.
        #[Autowire(param: 'ponto.facial_chave')]
        #[\SensitiveParameter]
        private readonly string $chaveDoFacial,
        #[Autowire('%kernel.project_dir%/../.env.prod.example')]
        private readonly string $caminhoDoModelo,
        // NOME => valor da senha do banco, da Datajud, do DSN do e-mail, dos segredos do Ponto e do Voto e do WhatsApp.
        // Nulo = lê do ambiente (a execução de verdade); os testes passam o array.
        #[\SensitiveParameter]
        private readonly ?array $ambiente = null,
        private readonly ?SegredosDoWhatsappNoAmbiente $segredosDoWhatsapp = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'modelo',
            null,
            InputOption::VALUE_REQUIRED,
            'Caminho do .env.prod.example para comparar; "-" lê da entrada padrão (o contêiner de produção não tem o arquivo)',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $modelo = $this->lerModelo($input);
        if ($modelo === null) {
            $io->error('Não consegui ler o .env.prod.example para comparar. Passe o caminho em --modelo, ou --modelo=- com o arquivo na entrada padrão.');

            return Command::FAILURE;
        }

        $problemas = $this->problemasDeTodos($modelo);
        $avisos = $this->avisos();

        if ($avisos !== []) {
            $io->warning($avisos);
        }

        if ($problemas !== []) {
            $io->listing($problemas);
            $io->error('Segredos de produção recusados. Corrija o .env.prod e recrie o contêiner.');

            return Command::FAILURE;
        }

        $io->success('APP_SECRET, SYNC_CRYPTO_KEY, CONTRIBUA_CRYPTO_KEY, ASSINATURA_SEGREDO, ASSINATURA_SELFIE_CHAVE, ASSINATURA_SELO_SEGREDO, ASSINATURA_VALIDADOR_TOKEN, PONTO_FACIAL_TOKEN e PONTO_FACIAL_CHAVE conferidos, além da senha do banco, DATAJUD_API_KEY, MAILER_DSN, PONTO_HMAC_SECRET, VOTO_APP_SECRET e os segredos do WhatsApp (WHATSAPP_CRYPTO_KEY, META_APP_ID, META_APP_SECRET, META_CONFIG_ID e WHATSAPP_VERIFY_TOKEN).' . ($avisos !== [] ? ' Veja o aviso acima.' : ''));

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function problemasDeTodos(string $modelo): array
    {
        return array_merge(
            $this->conferente->conferir(
                $this->segredoDaAplicacao,
                $this->chaveDeCifraDoSync,
                $this->chaveDeCifraDoContribua,
                $modelo,
            ),
            $this->conferente->conferirAssinatura($this->segredoDaAssinatura, $this->chaveDaSelfie, $modelo),
            $this->conferente->conferirSelo($this->segredoDoSelo, $this->segredoDaAssinatura, $this->segredoDaAplicacao, $modelo),
            $this->problemasDosServicosInternos($modelo),
            $this->conferente->conferirAmbiente($this->valoresDoAmbiente(), $modelo),
            $this->problemasDoWhatsapp($modelo),
        );
    }

    /**
     * Senha do banco, chave da Datajud, DSN do e-mail e segredos do Ponto e do Voto, como estão no ambiente. Só o
     * que ainda é o placeholder do modelo (ou curto demais, nos dois segredos) é recusado; vazio é ignorado.
     *
     * @return array<string, string>
     */
    private function valoresDoAmbiente(): array
    {
        if ($this->ambiente !== null) {
            return $this->ambiente;
        }

        $valores = [];
        foreach (['POSTGRES_PASSWORD', 'DATABASE_URL', 'VOTO_DATABASE_URL', 'DATAJUD_API_KEY', 'MAILER_DSN', 'PONTO_HMAC_SECRET', 'VOTO_APP_SECRET', 'WHATSAPP_CRYPTO_KEY'] as $nome) {
            $valor = $_SERVER[$nome] ?? $_ENV[$nome] ?? getenv($nome);
            $valores[$nome] = \is_string($valor) ? $valor : '';
        }

        return $valores;
    }

    /**
     * Aviso não recusa: os tokens do validador e do facial e a chave do facial vazios são estados válidos e não
     * derrubam o go-live-check.sh.
     *
     * @return list<string>
     */
    private function avisos(): array
    {
        return [
            ...$this->conferente->avisosDoValidador($this->tokenDoValidador),
            ...$this->conferente->avisosDoFacial($this->tokenDoFacial),
            ...$this->conferente->avisosDaChaveDoFacial($this->chaveDoFacial),
            ...$this->conferente->avisosDaChaveDoWhatsapp($this->chaveDoWhatsapp()),
            ...$this->conferente->avisosDoWhatsapp($this->valoresDoWhatsapp()),
        ];
    }

    /**
     * Os segredos do WhatsApp comparados com todas as outras chaves que este comando lê: cada um precisa ser próprio.
     *
     * @return list<string>
     */
    private function problemasDoWhatsapp(string $modelo): array
    {
        return $this->conferente->conferirWhatsapp(
            $this->valoresDoWhatsapp(),
            [
                'APP_SECRET' => $this->segredoDaAplicacao,
                'SYNC_CRYPTO_KEY' => $this->chaveDeCifraDoSync,
                'CONTRIBUA_CRYPTO_KEY' => $this->chaveDeCifraDoContribua,
                'ASSINATURA_SEGREDO' => $this->segredoDaAssinatura,
                'ASSINATURA_SELFIE_CHAVE' => $this->chaveDaSelfie,
                'ASSINATURA_SELO_SEGREDO' => $this->segredoDoSelo,
                'ASSINATURA_VALIDADOR_TOKEN' => $this->tokenDoValidador,
                'PONTO_FACIAL_TOKEN' => $this->tokenDoFacial,
                'PONTO_FACIAL_CHAVE' => $this->chaveDoFacial,
            ],
            $modelo,
        );
    }

    /** @return array<string, string> NOME => valor das cinco variáveis do WhatsApp (sem o leitor, todas vazias) */
    private function valoresDoWhatsapp(): array
    {
        return $this->segredosDoWhatsapp?->valores() ?? array_fill_keys(ConferenteDeSegredos::VARIAVEIS_DO_WHATSAPP, '');
    }

    /**
     * Os tokens dos serviços internos (validador de PDF e serviço facial do Ponto), a chave do template facial e a
     * chave do WhatsApp.
     *
     * @return list<string>
     */
    private function problemasDosServicosInternos(string $modelo): array
    {
        return [
            ...$this->problemasDoValidador($modelo),
            ...$this->problemasDoFacial($modelo),
            ...$this->problemasDaChaveDoFacial($modelo),
            ...$this->problemasDaChaveDoWhatsapp($modelo),
        ];
    }

    /**
     * A chave do template facial comparada com todas as outras chaves que este comando lê: ela só cifra o template, e
     * a chave da selfie e o token do facial saem do mesmo gerador.
     *
     * @return list<string>
     */
    private function problemasDaChaveDoFacial(string $modelo): array
    {
        return $this->conferente->conferirChaveDoFacial(
            $this->chaveDoFacial,
            [
                'APP_SECRET' => $this->segredoDaAplicacao,
                'SYNC_CRYPTO_KEY' => $this->chaveDeCifraDoSync,
                'CONTRIBUA_CRYPTO_KEY' => $this->chaveDeCifraDoContribua,
                'ASSINATURA_SEGREDO' => $this->segredoDaAssinatura,
                'ASSINATURA_SELFIE_CHAVE' => $this->chaveDaSelfie,
                'ASSINATURA_SELO_SEGREDO' => $this->segredoDoSelo,
                'ASSINATURA_VALIDADOR_TOKEN' => $this->tokenDoValidador,
                'PONTO_FACIAL_TOKEN' => $this->tokenDoFacial,
            ],
            $modelo,
        );
    }

    /**
     * A chave do token da Meta no WhatsApp (spec whatsapp-api-oficial-1812, §3.3), lida do ambiente como a senha do
     * banco: a mesma variável que o CofreDoWhatsapp lê. Ausente vale vazia (só aviso).
     */
    private function chaveDoWhatsapp(): string
    {
        return $this->valoresDoAmbiente()['WHATSAPP_CRYPTO_KEY'] ?? '';
    }

    /**
     * A chave do WhatsApp comparada com todas as outras chaves que este comando lê: ela só cifra o token da Meta.
     *
     * @return list<string>
     */
    private function problemasDaChaveDoWhatsapp(string $modelo): array
    {
        return $this->conferente->conferirChaveDoWhatsapp(
            $this->chaveDoWhatsapp(),
            [
                'APP_SECRET' => $this->segredoDaAplicacao,
                'SYNC_CRYPTO_KEY' => $this->chaveDeCifraDoSync,
                'CONTRIBUA_CRYPTO_KEY' => $this->chaveDeCifraDoContribua,
                'ASSINATURA_SEGREDO' => $this->segredoDaAssinatura,
                'ASSINATURA_SELFIE_CHAVE' => $this->chaveDaSelfie,
                'ASSINATURA_SELO_SEGREDO' => $this->segredoDoSelo,
                'ASSINATURA_VALIDADOR_TOKEN' => $this->tokenDoValidador,
                'PONTO_FACIAL_TOKEN' => $this->tokenDoFacial,
                'PONTO_FACIAL_CHAVE' => $this->chaveDoFacial,
            ],
            $modelo,
        );
    }

    /**
     * O token do validador comparado com todas as outras chaves que este comando lê: o contêiner do validador não
     * recebe nenhuma delas, então o token precisa ser próprio.
     *
     * @return list<string>
     */
    private function problemasDoValidador(string $modelo): array
    {
        return $this->conferente->conferirValidador(
            $this->tokenDoValidador,
            [
                'APP_SECRET' => $this->segredoDaAplicacao,
                'SYNC_CRYPTO_KEY' => $this->chaveDeCifraDoSync,
                'CONTRIBUA_CRYPTO_KEY' => $this->chaveDeCifraDoContribua,
                'ASSINATURA_SEGREDO' => $this->segredoDaAssinatura,
                'ASSINATURA_SELFIE_CHAVE' => $this->chaveDaSelfie,
                'ASSINATURA_SELO_SEGREDO' => $this->segredoDoSelo,
            ],
            $modelo,
        );
    }

    /**
     * O token do serviço facial comparado com todas as outras chaves que este comando lê, inclusive o token do
     * validador: o contêiner facial não recebe nenhuma delas.
     *
     * @return list<string>
     */
    private function problemasDoFacial(string $modelo): array
    {
        return $this->conferente->conferirFacial(
            $this->tokenDoFacial,
            [
                'APP_SECRET' => $this->segredoDaAplicacao,
                'SYNC_CRYPTO_KEY' => $this->chaveDeCifraDoSync,
                'CONTRIBUA_CRYPTO_KEY' => $this->chaveDeCifraDoContribua,
                'ASSINATURA_SEGREDO' => $this->segredoDaAssinatura,
                'ASSINATURA_SELFIE_CHAVE' => $this->chaveDaSelfie,
                'ASSINATURA_SELO_SEGREDO' => $this->segredoDoSelo,
                'ASSINATURA_VALIDADOR_TOKEN' => $this->tokenDoValidador,
            ],
            $modelo,
        );
    }

    private function lerModelo(InputInterface $input): ?string
    {
        $caminho = $input->getOption('modelo') ?? $this->caminhoDoModelo;

        if ($caminho === '-') {
            $entrada = $input instanceof StreamableInputInterface ? $input->getStream() : null;
            $conteudo = stream_get_contents($entrada ?? \STDIN);

            return $conteudo === false ? null : $conteudo;
        }

        if (!is_file($caminho) || !is_readable($caminho)) {
            return null;
        }

        $conteudo = file_get_contents($caminho);

        return $conteudo === false ? null : $conteudo;
    }
}
