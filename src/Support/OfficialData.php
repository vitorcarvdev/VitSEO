<?php

declare(strict_types=1);

namespace VitSeo\Support;

/**
 * Dados oficiais do negócio informados pelo usuário. O VitSEO não os descobre: serve de referência
 * para conferir o site e para montar o JSON-LD de negócio local.
 */
final class OfficialData
{
    public const SCHEMA_TYPES = [
        'LocalBusiness' => 'Negócio local (genérico)',
        'AccountingService' => 'Contabilidade',
        'LegalService' => 'Advocacia / jurídico',
        'ProfessionalService' => 'Serviço profissional',
        'Physician' => 'Médico(a)',
        'Dentist' => 'Dentista',
        'MedicalBusiness' => 'Clínica / saúde',
        'HealthAndBeautyBusiness' => 'Beleza e bem-estar',
        'RealEstateAgent' => 'Imobiliária',
        'Store' => 'Loja',
        'Restaurant' => 'Restaurante',
    ];

    public const FIELDS = ['name', 'legal_name', 'cnpj', 'registro', 'street', 'city', 'state', 'cep', 'whatsapp', 'phone', 'hours', 'years', 'schema_type', 'same_as'];

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function fromInput(array $input): array
    {
        $text = static fn (string $key, int $max): string => mb_substr(Text::normalizeSpace(strip_tags((string) ($input[$key] ?? ''))), 0, $max);

        $cnpj = preg_replace('/\D+/', '', $text('cnpj', 30)) ?? '';
        $cep = preg_replace('/\D+/', '', $text('cep', 12)) ?? '';
        $type = $text('schema_type', 40);
        $sameAs = [];
        foreach (preg_split('/\R+/', (string) ($input['same_as'] ?? '')) ?: [] as $line) {
            $line = trim(strip_tags($line));
            if (preg_match('#^https?://[^\s]+$#i', $line) && count($sameAs) < 8) {
                $sameAs[] = mb_substr($line, 0, 300);
            }
        }

        return [
            'name' => $text('name', 100),
            'legal_name' => $text('legal_name', 120),
            'cnpj' => strlen($cnpj) === 14 ? $cnpj : '',
            'registro' => $text('registro', 60),
            'street' => $text('street', 150),
            'city' => $text('city', 80),
            'state' => strtoupper(preg_replace('/[^A-Za-z]/', '', $text('state', 4)) ?? ''),
            'cep' => strlen($cep) === 8 ? $cep : '',
            'whatsapp' => PageFacts::normalizePhone($text('whatsapp', 30)),
            'phone' => PageFacts::normalizePhone($text('phone', 30)),
            'hours' => $text('hours', 200),
            'years' => min(99, max(0, (int) preg_replace('/\D+/', '', $text('years', 4)))),
            'schema_type' => isset(self::SCHEMA_TYPES[$type]) ? $type : 'LocalBusiness',
            'same_as' => $sameAs,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function isEmpty(array $data): bool
    {
        foreach (self::FIELDS as $field) {
            if ($field === 'schema_type') {
                continue;
            }
            $value = $data[$field] ?? '';
            if ($value !== '' && $value !== 0 && $value !== []) {
                return false;
            }
        }

        return true;
    }

    public static function formatCnpj(string $digits): string
    {
        return strlen($digits) === 14
            ? substr($digits, 0, 2) . '.' . substr($digits, 2, 3) . '.' . substr($digits, 5, 3) . '/' . substr($digits, 8, 4) . '-' . substr($digits, 12, 2)
            : $digits;
    }

    public static function formatCep(string $digits): string
    {
        return strlen($digits) === 8 ? substr($digits, 0, 5) . '-' . substr($digits, 5) : $digits;
    }

    public static function formatPhone(string $digits): string
    {
        if (strlen($digits) === 11) {
            return '(' . substr($digits, 0, 2) . ') ' . substr($digits, 2, 5) . '-' . substr($digits, 7);
        }
        if (strlen($digits) === 10) {
            return '(' . substr($digits, 0, 2) . ') ' . substr($digits, 2, 4) . '-' . substr($digits, 6);
        }

        return $digits;
    }
}
