<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\AnexoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\CodigoDoRegistroExportado;
use App\Whatsapp\Service\FolhaDoRegistroDeAtendimento;
use App\Whatsapp\Service\ImpressaoDoConteudo;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Exportar a conversa em PDF com selo (PR 2.6; F51, F104, E23; spec §4.5 e §9 O5), pelo modal "Exportar conversa":
 * "Documento completo" (com as notas internas) ou "Documento sem notas internas".
 *
 * 1. A conversa tem de ser do escritório e visível para a pessoa (B4); senão, "não encontrada".
 * 2. As mensagens em ordem (momento, id); sem notas, as notas internas ficam de fora da folha e da impressão.
 * 3. Código `WA-<ano>-<8>`, token do QR de 64 hex e a impressão do conteúdo ({@see ImpressaoDoConteudo}).
 * 4. O PDF é gerado no servidor, gravado por chave, e o registro, a nota na conversa (texto do desenho) e a trilha entram
 *    numa transação só ({@see TransacaoComArquivoNovo}: sem COMMIT, o arquivo sai). A trilha não guarda texto.
 */
final readonly class ExportarConversaDoWhatsappUseCase
{
    public const NOTA_COM = 'Registro de atendimento exportado com notas internas. Código de validação %s.';
    public const NOTA_SEM = 'Registro de atendimento exportado sem notas internas. Código de validação %s.';

    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private MensagemDoWhatsappRepository $mensagens,
        private AnexoDoWhatsappRepository $anexos,
        private VisibilidadeDasConversas $visibilidade,
        private CodigoDoRegistroExportado $codigos,
        private FolhaDoRegistroDeAtendimento $folha,
        private ArmazenamentoDeArquivos $armazenamento,
        private TransacaoComArquivoNovo $transacao,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /** @throws ConversaNaoEncontrada */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, bool $comNotas): RegistroExportadoDoWhatsapp
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $mensagens = $this->mensagens->daConversaEmOrdem($tenant, $conversa, $comNotas);
        $anexos = $this->anexos->dasMensagens($tenant, $mensagens);

        $registro = new RegistroExportadoDoWhatsapp(
            $conversa,
            $this->codigos->novo($agora),
            bin2hex(random_bytes(32)),
            ImpressaoDoConteudo::calcular($conversa, $mensagens, $anexos, $comNotas),
            $comNotas,
            $usuario,
            $agora,
        );
        $pdf = $this->folha->pdf($registro, $mensagens, $anexos);
        $chave = $this->armazenamento->gravar(ChavesDeWhatsapp::novoRegistroExportado($registro), FonteDeConteudo::deTexto($pdf))->chave;
        $registro->guardarArquivo($chave->nome, hash('sha256', $pdf));

        $this->transacao->executar(
            fn () => $this->registrar($usuario, $tenant, $conversa, $registro, $agora),
            static fn (): array => [$chave],
            'whatsapp: registro de atendimento exportado',
        );

        return $registro;
    }

    private function registrar(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa, RegistroExportadoDoWhatsapp $registro, \DateTimeImmutable $agora): void
    {
        $texto = sprintf($registro->isComNotasInternas() ? self::NOTA_COM : self::NOTA_SEM, $registro->getCodigo());
        $this->em->persist($registro);
        $this->em->persist(MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), $texto, $usuario, $agora));
        $this->em->flush();
        $this->trilha->acrescentar(
            $tenant,
            CategoriaDaTrilha::Exportacao,
            'registro_exportado',
            ['registro_id' => $registro->getId(), 'codigo' => $registro->getCodigo(), 'com_notas' => $registro->isComNotasInternas()],
            $usuario,
            $this->papel->de($usuario, $tenant),
            $conversa->getId(),
        );
    }
}
