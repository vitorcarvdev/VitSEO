<?php

declare(strict_types=1);

namespace VitSeo\Support;

/** Monta o JSON-LD de negócio local a partir dos dados oficiais. Só usa dados informados. */
final class LocalBusinessSchema
{
    private const DAYS = [
        'segunda' => 'Monday', 'terca' => 'Tuesday', 'quarta' => 'Wednesday', 'quinta' => 'Thursday',
        'sexta' => 'Friday', 'sabado' => 'Saturday', 'domingo' => 'Sunday',
    ];

    /**
     * @param array<string, mixed> $official
     * @return array{json: string, hours: bool}
     */
    public static function build(array $official, string $url, ?string $image): array
    {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => $official['schema_type'] !== '' ? $official['schema_type'] : 'LocalBusiness',
        ];
        if ($official['name'] !== '') {
            $schema['name'] = $official['name'];
        }
        if ($official['legal_name'] !== '') {
            $schema['legalName'] = $official['legal_name'];
        }
        $schema['url'] = $url;
        if ($image !== null && $image !== '') {
            $schema['image'] = $image;
        }
        $phone = $official['whatsapp'] !== '' ? $official['whatsapp'] : $official['phone'];
        if ($phone !== '') {
            $schema['telephone'] = '+55-' . substr($phone, 0, 2) . '-' . substr($phone, 2, strlen($phone) === 11 ? 5 : 4) . '-' . substr($phone, strlen($phone) === 11 ? 7 : 6);
        }
        $address = array_filter([
            '@type' => 'PostalAddress',
            'streetAddress' => $official['street'],
            'addressLocality' => $official['city'],
            'addressRegion' => $official['state'],
            'postalCode' => OfficialData::formatCep($official['cep']),
            'addressCountry' => 'BR',
        ], static fn (string $v): bool => $v !== '');
        if (count($address) > 2) {
            $schema['address'] = $address;
        }

        $hours = self::hours($official['hours']);
        if ($hours !== []) {
            $schema['openingHoursSpecification'] = $hours;
        }
        if ($official['same_as'] !== []) {
            $schema['sameAs'] = $official['same_as'];
        }

        return [
            'json' => (string) json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            'hours' => $hours !== [],
        ];
    }

    /**
     * Entende textos como "Segunda a sexta, das 8h às 12h e das 13h30 às 17h30".
     *
     * @return list<array<string, mixed>>
     */
    public static function hours(string $text): array
    {
        $plain = Text::stripAccents($text);
        $names = implode('|', array_keys(self::DAYS));
        $days = [];
        if (preg_match('/(' . $names . ')(?:-feira)?\s*(?:a|ate)\s*(' . $names . ')/', $plain, $m)) {
            $keys = array_keys(self::DAYS);
            $from = array_search($m[1], $keys, true);
            $to = array_search($m[2], $keys, true);
            if ($from !== false && $to !== false && $from <= $to) {
                $days = array_slice(array_values(self::DAYS), $from, $to - $from + 1);
            }
        } elseif (preg_match_all('/(' . $names . ')/', $plain, $m)) {
            foreach (array_unique($m[1]) as $day) {
                $days[] = self::DAYS[$day];
            }
        }
        if ($days === [] || !preg_match_all('/(\d{1,2})\s*h\s*(\d{2})?\s*(?:as|a|ate|-)\s*(\d{1,2})\s*h\s*(\d{2})?/', $plain, $ranges, PREG_SET_ORDER)) {
            return [];
        }

        $specs = [];
        foreach ($ranges as $r) {
            $specs[] = [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => $days,
                'opens' => sprintf('%02d:%02d', (int) $r[1], (int) ($r[2] ?? 0)),
                'closes' => sprintf('%02d:%02d', (int) $r[3], (int) ($r[4] ?? 0)),
            ];
        }

        return $specs;
    }
}
