<?php

declare(strict_types=1);

namespace App\Ponto\Exception;

/**
 * O aceite mensal da folha não pôde ser gravado (spec ponto-desenho-0811, E16, P33; decisões 1, 16 e 19). O `motivo`
 * decide a resposta; a mensagem é escrita para quem está na tela. "Descreva a ressalva." é a do desenho (L809); as
 * outras são novas, sem travessão. As da selfie e da localização são da M16.1 (spec ponto-folha-code128-e-selfie, §4).
 */
final class AssinaturaDaFolhaRecusadaException extends \DomainException
{
    /** A função `ponto-aceite` desligada (Master ou escritório) ou o selo da folha indisponível. */
    public const FUNCAO_DESLIGADA = 'funcao_desligada';

    /** A competência é o mês corrente ou um mês futuro, pelo relógio do servidor. */
    public const MES_ABERTO = 'mes_aberto';

    /** A competência é anterior ao início da contagem da pessoa neste escritório (fora da lista da folha). */
    public const FORA_DA_FOLHA = 'fora_da_folha';

    /** Já há aceite que vale e a folha não mudou depois dele (inclusive o segundo de dois envios ao mesmo tempo). */
    public const JA_ASSINADA = 'ja_assinada';

    /** Ressalva sem texto ou com mais de 1.000 caracteres. */
    public const RESSALVA_INVALIDA = 'ressalva_invalida';

    /** A regra pede selfie e localização (M16.1) e faltou uma das duas, ou as duas. */
    public const SEM_SELFIE_E_LOCALIZACAO = 'sem_selfie_e_localizacao';

    /** A foto enviada não é um JPEG ou PNG legível, ou o tamanho dela não serve ({@see \App\AssinaturaEletronica\Service\RegravacaoDaSelfie}). */
    public const SELFIE_INVALIDA = 'selfie_invalida';

    /** A localização enviada não tem latitude, longitude e precisão válidas, ou o horário da leitura. */
    public const LOCALIZACAO_INVALIDA = 'localizacao_invalida';

    /** O horário da leitura da posição está no futuro (mais de 2 min) ou mais de 30 min antes do recebimento. */
    public const LOCALIZACAO_DESATUALIZADA = 'localizacao_desatualizada';

    /** A regra pede selfie e o cofre da selfie está sem chave no servidor: nunca grava aceite sem a selfie exigida. */
    public const SELFIE_SEM_CHAVE = 'selfie_sem_chave';

    private const MENSAGENS = [
        self::FUNCAO_DESLIGADA          => 'O aceite da folha não está disponível neste escritório.',
        self::MES_ABERTO                => 'Só dá para assinar a folha de um mês já fechado.',
        self::FORA_DA_FOLHA             => 'Este mês não está na sua folha de ponto.',
        self::JA_ASSINADA               => 'Esta folha já foi assinada.',
        // Desenho de 01/12 (`ponto-assinatura-01-12-26`), L840.
        self::SEM_SELFIE_E_LOCALIZACAO  => 'Para assinar, tire a selfie e registre a localização.',
        self::SELFIE_INVALIDA           => 'A selfie não pôde ser usada. Tire a foto de novo.',
        self::LOCALIZACAO_INVALIDA      => 'A localização recebida não é válida. Registre a localização de novo.',
        self::LOCALIZACAO_DESATUALIZADA => 'A localização registrada está desatualizada. Registre a localização de novo.',
        // O mesmo texto da Assinatura de documentos (`assinatura_eletronica.erro.reforcada_sem_chave`).
        self::SELFIE_SEM_CHAVE          => 'Assinatura reforçada sem chave configurada. Fale com o suporte.',
    ];

    private function __construct(public readonly string $motivo, string $mensagem, ?\Throwable $anterior = null)
    {
        parent::__construct($mensagem, 0, $anterior);
    }

    /** Uma das recusas de {@see self::MENSAGENS}, pelo motivo. */
    public static function por(string $motivo, ?\Throwable $anterior = null): self
    {
        return new self($motivo, self::MENSAGENS[$motivo] ?? throw new \LogicException(sprintf('Motivo de recusa desconhecido: %s.', $motivo)), $anterior);
    }

    public static function jaAssinada(?\Throwable $anterior = null): self
    {
        return new self(self::JA_ASSINADA, self::MENSAGENS[self::JA_ASSINADA], $anterior);
    }

    /** A ressalva fora da regra da entidade, com a mensagem dela ("Descreva a ressalva." ou o limite de 1.000). */
    public static function ressalvaInvalida(\DomainException $regra): self
    {
        return new self(self::RESSALVA_INVALIDA, $regra->getMessage(), $regra);
    }
}
