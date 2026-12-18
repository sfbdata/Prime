<?php

declare(strict_types=1);

namespace App\Whatsapp\Importacao;

use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\DTO\LinhaDaPlanilhaDeContatos;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDoConsentimento;

/**
 * O que a importação vai fazer com cada linha, decidido UMA vez e usado pela prévia (que só conta) e pela confirmação
 * (que grava): duas implementações da mesma decisão divergem (a lição do `ImportarCadastroCondominosUseCase`).
 *
 * Cada linha válida aponta para o contato que já existe no escritório com o mesmo telefone, ou para nenhum (vai ser
 * criado). As inválidas guardam o número da linha e o motivo.
 */
final class PlanoDaImportacao
{
    public const MAXIMO_DE_INVALIDOS_LISTADOS = 50;

    /** @var list<array{linha: LinhaDaPlanilhaDeContatos, telefone: TelefoneE164, contato: ?ContatoDoWhatsapp}> */
    public array $validas = [];

    /** @var list<array{linha: int, motivo: string}> */
    public array $invalidos = [];

    public int $etiquetas = 0;

    /**
     * O consentimento da linha é gravado quando ela diz "sim" e o contato ainda não tem situação: o novo, ou o que
     * existe sem consentimento. Quem já consentiu não ganha registro repetido; quem pediu para sair (retirado) não volta
     * por planilha: a retirada é do próprio contato e só ele a desfaz.
     *
     * @param array{linha: LinhaDaPlanilhaDeContatos, telefone: TelefoneE164, contato: ?ContatoDoWhatsapp} $item
     */
    public static function registraConsentimento(array $item): bool
    {
        return $item['linha']->consentimento
            && (null === $item['contato'] || SituacaoDoConsentimento::Sem === $item['contato']->getConsentimento());
    }

    /** @param array{linha: LinhaDaPlanilhaDeContatos, telefone: TelefoneE164, contato: ?ContatoDoWhatsapp} $item */
    public static function mantemDescadastro(array $item): bool
    {
        return $item['linha']->consentimento && null !== $item['contato'] && $item['contato']->estaDescadastrado();
    }

    public function novos(): int
    {
        return \count(array_filter($this->validas, static fn (array $item): bool => null === $item['contato']));
    }

    public function jaExistiam(): int
    {
        return \count($this->validas) - $this->novos();
    }

    public function consentimentos(): int
    {
        return \count(array_filter($this->validas, self::registraConsentimento(...)));
    }

    public function descadastrosMantidos(): int
    {
        return \count(array_filter($this->validas, self::mantemDescadastro(...)));
    }

    /** @return list<array{linha: int, motivo: string}> */
    public function invalidosListados(): array
    {
        return \array_slice($this->invalidos, 0, self::MAXIMO_DE_INVALIDOS_LISTADOS);
    }
}
