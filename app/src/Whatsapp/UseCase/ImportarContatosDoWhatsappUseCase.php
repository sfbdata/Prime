<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\DTO\LinhaDaPlanilhaDeContatos;
use App\Whatsapp\DTO\PreviaDaImportacao;
use App\Whatsapp\DTO\ResultadoDaImportacao;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\OrigemDoConsentimento;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Exception\SomenteOPrimario;
use App\Whatsapp\Importacao\PlanilhaDeContatos;
use App\Whatsapp\Importacao\PlanoDaImportacao;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\RegistroDeConsentimento;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Importa contatos do WhatsApp por planilha CSV (3.1, aba Envios, desenho 22), em dois passos: `prever()` mostra o que
 * vai acontecer sem gravar nada; `confirmar()` grava, depois de o usuário marcar a declaração. Só o usuário primário
 * (spec §5). Leitura e limites da planilha em {@see PlanilhaDeContatos}.
 *
 * 1. Cada linha útil tem o telefone normalizado ({@see NormalizadorDeTelefone}). Sem telefone, telefone inválido ou
 *    repetido na própria planilha: a linha é inválida, com o número e o motivo.
 * 2. Telefone que já é de um contato do escritório: o contato fica como está (nome e situação não mudam).
 * 3. Os novos nascem com o nome e o telefone da planilha.
 * 4. Consentimento "sim" vira registro em `whatsapp_consentimento` ({@see RegistroDeConsentimento}), com a declaração,
 *    a origem informada na linha e a chave da planilha guardada como prova. Consentimento não exclui ninguém (B14):
 *    quem vem sem ele é importado do mesmo jeito. Regra de quem ganha o registro em
 *    {@see PlanoDaImportacao::registraConsentimento()}.
 * 5. A planilha é guardada ANTES da transação, só quando algum consentimento vai apontar para ela, e a transação é
 *    confirmada pela {@see TransacaoComArquivoNovo}: se o COMMIT comprovadamente não aconteceu, o arquivo sai.
 * 6. A trilha registra só contagens e a chave da planilha, nunca nome nem telefone.
 */
final readonly class ImportarContatosDoWhatsappUseCase
{
    public const DECLARACAO = 'Declaro que os contatos desta lista autorizaram receber mensagens do escritório, e que a origem dessa autorização está indicada na planilha.';
    public const SEM_DECLARACAO = 'Marque a declaração para liberar a importação.';
    public const SEM_TELEFONE = 'Sem telefone.';
    public const TELEFONE_INVALIDO = 'Telefone inválido.';
    public const TELEFONE_REPETIDO = 'Telefone repetido na planilha (igual ao da linha %d).';
    public const ACAO_NA_TRILHA = 'contatos_importados';
    private const POR_CONSULTA = 1000;

    public function __construct(
        private EntityManagerInterface $em,
        private NormalizadorDeTelefone $normalizador,
        private RegistroDeConsentimento $consentimentos,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private ArmazenamentoDeArquivos $armazenamento,
        private TransacaoComArquivoNovo $transacao,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws SomenteOPrimario
     * @throws PedidoRecusadoNoWhatsapp planilha grande, longa ou vazia
     */
    public function prever(User $usuario, Tenant $tenant, string $csv): PreviaDaImportacao
    {
        $this->primario->exigir($usuario, $tenant);

        return PreviaDaImportacao::doPlano($this->planejar($tenant, PlanilhaDeContatos::ler($csv)));
    }

    /**
     * @throws SomenteOPrimario
     * @throws PedidoRecusadoNoWhatsapp declaração não marcada; planilha grande, longa ou vazia
     */
    public function confirmar(User $usuario, Tenant $tenant, string $csv, bool $declaracaoAceita): ResultadoDaImportacao
    {
        $this->primario->exigir($usuario, $tenant);
        if (!$declaracaoAceita) {
            throw new PedidoRecusadoNoWhatsapp(self::SEM_DECLARACAO);
        }
        $plano = $this->planejar($tenant, PlanilhaDeContatos::ler($csv));
        $planilha = $this->guardarPlanilha($tenant, $csv, $plano);

        return $this->transacao->executar(
            fn (): ResultadoDaImportacao => $this->gravar($usuario, $tenant, $plano, $planilha),
            static fn (): array => null === $planilha ? [] : [$planilha],
            'whatsapp: importação de contatos',
        );
    }

    /** @param list<LinhaDaPlanilhaDeContatos> $linhas */
    private function planejar(Tenant $tenant, array $linhas): PlanoDaImportacao
    {
        $plano = new PlanoDaImportacao();
        $vistos = [];
        foreach ($linhas as $linha) {
            $plano->etiquetas += $linha->temEtiqueta ? 1 : 0;
            $telefone = $this->normalizador->tentarNormalizar($linha->telefone);
            $motivo = $this->motivoDeInvalida($linha, $telefone, $vistos);
            if (null !== $motivo || null === $telefone) {
                $plano->invalidos[] = ['linha' => $linha->numero, 'motivo' => (string) $motivo];
                continue;
            }
            $vistos[$telefone->digitos] = $linha->numero;
            $plano->validas[] = ['linha' => $linha, 'telefone' => $telefone, 'contato' => null];
        }
        $this->acharOsQueJaExistem($tenant, $plano);

        return $plano;
    }

    /** @param array<string, int> $vistos telefone já lido => número da linha */
    private function motivoDeInvalida(LinhaDaPlanilhaDeContatos $linha, ?TelefoneE164 $telefone, array $vistos): ?string
    {
        return match (true) {
            '' === $linha->telefone => self::SEM_TELEFONE,
            null === $telefone => self::TELEFONE_INVALIDO,
            isset($vistos[$telefone->digitos]) => sprintf(self::TELEFONE_REPETIDO, $vistos[$telefone->digitos]),
            default => null,
        };
    }

    /** Liga cada linha válida ao contato do escritório com o mesmo telefone: uma consulta a cada mil telefones. */
    private function acharOsQueJaExistem(Tenant $tenant, PlanoDaImportacao $plano): void
    {
        $existentes = [];
        $telefones = array_map(static fn (array $item): string => $item['telefone']->digitos, $plano->validas);
        foreach (array_chunk($telefones, self::POR_CONSULTA) as $lote) {
            /** @var list<ContatoDoWhatsapp> $contatos */
            $contatos = $this->em->createQueryBuilder()
                ->select('c')
                ->from(ContatoDoWhatsapp::class, 'c')
                ->andWhere('c.tenant = :tenant')
                ->andWhere('c.telefoneE164 IN (:telefones)')
                ->setParameter('tenant', $tenant)
                ->setParameter('telefones', $lote)
                ->getQuery()
                ->getResult();
            foreach ($contatos as $contato) {
                $existentes[(string) $contato->getTelefoneE164()] = $contato;
            }
        }
        foreach ($plano->validas as $i => $item) {
            $plano->validas[$i]['contato'] = $existentes[$item['telefone']->digitos] ?? null;
        }
    }

    /** A prova só é guardada se algum registro de consentimento vai apontar para ela (sem arquivo órfão). */
    private function guardarPlanilha(Tenant $tenant, string $csv, PlanoDaImportacao $plano): ?ChaveDeArquivo
    {
        if (0 === $plano->consentimentos()) {
            return null;
        }

        return $this->armazenamento->gravar(ChavesDeWhatsapp::novaPlanilhaDeImportacao($tenant), FonteDeConteudo::deTexto($csv))->chave;
    }

    /**
     * Roda dentro da transação: cria os novos, registra os consentimentos e escreve a trilha. O resultado sai do plano
     * ANTES de gravar: depois, o contato que ganhou consentimento já não está "sem" e a contagem mudaria.
     */
    private function gravar(User $usuario, Tenant $tenant, PlanoDaImportacao $plano, ?ChaveDeArquivo $planilha): ResultadoDaImportacao
    {
        $resultado = ResultadoDaImportacao::doPlano($plano);
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        foreach ($plano->validas as $item) {
            $contato = $item['contato'] ?? $this->criarContato($tenant, $item['linha'], $item['telefone'], $agora);
            if (PlanoDaImportacao::registraConsentimento($item)) {
                $this->consentimentos->registrar(
                    $contato,
                    TipoDeConsentimento::Concedido,
                    OrigemDoConsentimento::Importacao,
                    $usuario,
                    self::declaracaoDa($item['linha']),
                    $planilha?->nome,
                );
            }
        }
        $this->em->flush();
        $this->registrarNaTrilha($usuario, $tenant, $resultado, $planilha);

        return $resultado;
    }

    private function criarContato(Tenant $tenant, LinhaDaPlanilhaDeContatos $linha, TelefoneE164 $telefone, \DateTimeImmutable $agora): ContatoDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($tenant, $telefone, null, $agora);
        $contato->definirNome($linha->nome);
        $this->em->persist($contato);

        return $contato;
    }

    /** A declaração marcada na tela, mais a origem que a linha informou. */
    private static function declaracaoDa(LinhaDaPlanilhaDeContatos $linha): string
    {
        return null === $linha->origem ? self::DECLARACAO : self::DECLARACAO . ' Origem informada: ' . $linha->origem;
    }

    private function registrarNaTrilha(User $usuario, Tenant $tenant, ResultadoDaImportacao $resultado, ?ChaveDeArquivo $planilha): void
    {
        $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Importacao, self::ACAO_NA_TRILHA, [
            'importados' => $resultado->importados,
            'ja_existiam' => $resultado->jaExistiam,
            'invalidos' => $resultado->totalDeInvalidos,
            'consentimentos' => $resultado->consentimentosRegistrados,
            'descadastros_mantidos' => $resultado->descadastrosMantidos,
            'etiquetas_nao_usadas' => $resultado->etiquetasNaoUsadas,
            'planilha' => $planilha?->nome,
        ], $usuario);
    }
}
