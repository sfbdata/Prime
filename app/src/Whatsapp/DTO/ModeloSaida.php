<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Service\RegrasDoModelo;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Um modelo de mensagem do WhatsApp como a tela o recebe (modal "Modelos aprovados" e a gestão do primário). Os
 * rótulos vêm do catálogo `whatsapp` (`whatsapp.modelos.*`), nunca do código.
 *
 * `situacaoTag` é a variação do selo `.waTag` do desenho 22: `verde` (aprovado), `amarelo` (em análise), `vermelho`
 * (rejeitado), `azul` (pausado) e `cinza` (desativado). `editavel` diz que o modelo só tem texto (sem cabeçalho,
 * rodapé nem botões); `podeEditar` soma a isso o que o servidor também exige (já registrado na Meta e fora da análise).
 */
final readonly class ModeloSaida
{
    /**
     * @param list<string>|null $exemplos
     */
    public function __construct(
        public int $id,
        public string $nome,
        public string $categoria,
        public string $categoriaRotulo,
        public string $idioma,
        public string $idiomaRotulo,
        public string $texto,
        public int $quantidadeDeVariaveis,
        public ?array $exemplos,
        public string $situacao,
        public string $situacaoRotulo,
        public string $situacaoTag,
        public ?string $motivoDaRejeicao,
        public bool $editavel,
        public bool $podeEditar,
        public bool $podeSerEnviado,
    ) {
    }

    public static function fromEntity(ModeloDoWhatsapp $modelo, TranslatorInterface $tradutor): self
    {
        $situacao = $modelo->getSituacao();
        $idioma = $modelo->getIdioma();
        $registrado = null !== $modelo->getMetaId();

        return new self(
            (int) $modelo->getId(),
            $modelo->getNome(),
            $modelo->getCategoria()->value,
            $tradutor->trans('whatsapp.modelos.categoria.' . $modelo->getCategoria()->value),
            $idioma,
            \array_key_exists($idioma, RegrasDoModelo::IDIOMAS) ? $tradutor->trans('whatsapp.modelos.idioma.' . $idioma) : $idioma,
            $modelo->getCorpo(),
            $modelo->quantidadeDeVariaveis(),
            $modelo->getExemplos(),
            $situacao->value,
            $tradutor->trans('whatsapp.modelos.situacao.' . $situacao->value),
            self::tag($situacao),
            $modelo->getMotivoDaRejeicao(),
            $modelo->temSoCorpo(),
            $modelo->temSoCorpo() && $registrado && SituacaoDoModelo::Pendente !== $situacao,
            $registrado && $situacao->podeSerEnviado(),
        );
    }

    private static function tag(SituacaoDoModelo $situacao): string
    {
        return match ($situacao) {
            SituacaoDoModelo::Aprovado => 'verde',
            SituacaoDoModelo::Pendente => 'amarelo',
            SituacaoDoModelo::Rejeitado => 'vermelho',
            SituacaoDoModelo::Pausado => 'azul',
            SituacaoDoModelo::Desativado => 'cinza',
        };
    }
}
