<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\DTO\RegistroValidadoOutput;
use App\Whatsapp\Repository\RegistroExportadoDoWhatsappRepository;
use App\Whatsapp\Service\CodigoDoRegistroExportado;

/**
 * Validação pública do registro exportado (§9 O5), pelo código digitado ou pelo token do QR. Código fora do formato,
 * token fora do formato e registro que não existe dão a mesma resposta: null ("não encontrado"). Só leitura.
 */
final readonly class ValidarRegistroDoWhatsappUseCase
{
    public function __construct(private RegistroExportadoDoWhatsappRepository $registros)
    {
    }

    public function porCodigo(string $digitado): ?RegistroValidadoOutput
    {
        $codigo = CodigoDoRegistroExportado::normalizar($digitado);
        $registro = null === $codigo ? null : $this->registros->porCodigo($codigo);

        return null === $registro ? null : RegistroValidadoOutput::de($registro);
    }

    public function porToken(string $token): ?RegistroValidadoOutput
    {
        $registro = 1 === preg_match('/^[a-f0-9]{64}$/', $token) ? $this->registros->porTokenDeValidacao($token) : null;

        return null === $registro ? null : RegistroValidadoOutput::de($registro);
    }
}
