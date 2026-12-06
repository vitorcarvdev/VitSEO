<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Support\LocalBusinessSchema;
use VitSeo\Support\OfficialData;
use VitSeo\Support\Text;

/**
 * Compara o que o site publica (CEP, telefones, tempo de atuação, CNPJ, registro, endereço, horário, redes)
 * com os dados oficiais informados pelo usuário e prepara o JSON-LD de negócio local.
 */
final class OfficialDataAnalyzer
{
    private const LOCAL_TYPES = [
        'localbusiness', 'accountingservice', 'legalservice', 'professionalservice', 'physician', 'dentist',
        'medicalbusiness', 'medicalclinic', 'healthandbeautybusiness', 'realestateagent', 'store', 'restaurant',
        'financialservice', 'homeandconstructionbusiness', 'automotivebusiness',
    ];

    /**
     * @param array<string, mixed> $official
     * @param list<array{url: string, facts: array<string, mixed>}> $pages
     * @param list<string> $schemaTypes tipos de JSON-LD encontrados na página inicial
     * @return array{findings: list<Finding>, data: array<string, mixed>}
     */
    public function analyze(array $official, array $pages, array $schemaTypes, string $homeUrl, ?string $image): array
    {
        if (OfficialData::isEmpty($official)) {
            return ['findings' => [], 'data' => []];
        }

        $findings = [];
        $rows = [];
        $add = static function (string $title, string $severity, string $classification, string $evidence, string $explanation, string $recommendation) use (&$findings): void {
            $findings[] = new Finding($title, $severity, $classification, $evidence, $explanation, $recommendation, 'dados');
        };
        $pagesWord = static fn (int $n): string => $n . ' página(s)';
        $first = static fn (array $urls): string => $urls[0] ?? '';

        $texts = array_map(static fn (array $p): string => (string) ($p['facts']['text'] ?? ''), $pages);
        $all = implode(' ', $texts);
        $homeFacts = $pages[0]['facts'] ?? [];

        // CEP
        if ($official['cep'] !== '') {
            $official_cep = OfficialData::formatCep($official['cep']);
            $found = $this->collect($pages, 'ceps');
            $wrong = array_filter($found, static fn (array $urls, string $cep): bool => $cep !== $official_cep, ARRAY_FILTER_USE_BOTH);
            if ($wrong !== []) {
                $lines = [];
                foreach ($wrong as $cep => $urls) {
                    $lines[] = '- ' . $cep . ' (em ' . $pagesWord(count($urls)) . ', por exemplo ' . $first($urls) . ')';
                }
                $add('CEP diferente do oficial no site', 'importante', 'comprovado', 'CEP oficial: ' . $official_cep . ". Encontrado no site:\n" . implode("\n", $lines), 'O mesmo endereço aparece com CEP diferente, inclusive em links de mapa, o que confunde o Google e os clientes.', 'Troque cada CEP divergente por ' . $official_cep . ' (texto do rodapé, página de contato, mapa e links do Google Maps).');
            } elseif (!isset($found[$official_cep])) {
                $add('CEP oficial não encontrado no site', 'melhoria', 'recomendacao', 'CEP oficial: ' . $official_cep . '. Nenhuma página varrida o mostra.', 'O endereço completo, com CEP, ajuda o Google e os clientes a confirmar o local.', 'Publique o endereço completo, com CEP ' . $official_cep . ', no rodapé e na página de contato.');
            }
            $rows[] = ['label' => 'CEP', 'official' => $official_cep, 'found' => $found === [] ? 'não encontrado' : implode(', ', array_keys($found)), 'status' => $wrong !== [] ? 'divergente' : (isset($found[$official_cep]) ? 'ok' : 'ausente')];
        }

        // Telefones
        $officialPhones = array_values(array_filter([$official['whatsapp'], $official['phone']]));
        if ($officialPhones !== []) {
            $found = $this->collect($pages, 'phones');
            $unknown = array_filter($found, static fn (array $urls, string $phone): bool => !in_array($phone, $officialPhones, true), ARRAY_FILTER_USE_BOTH);
            if ($unknown !== []) {
                $lines = [];
                foreach ($unknown as $phone => $urls) {
                    $lines[] = '- ' . OfficialData::formatPhone((string) $phone) . ' (em ' . $pagesWord(count($urls)) . ', por exemplo ' . $first($urls) . ')';
                }
                $add('Telefone diferente dos dados oficiais', 'melhoria', 'comprovado', 'Oficiais: ' . implode(' e ', array_map([OfficialData::class, 'formatPhone'], $officialPhones)) . ". Outros números no site:\n" . implode("\n", $lines), 'O site mostra números que não são os oficiais. Podem ser antigos ou de outra pessoa.', 'Confirme cada número listado: substitua pelos oficiais os que forem antigos e mantenha os que pertencem de fato ao negócio.');
            }
            foreach (['whatsapp' => ['WhatsApp', 'importante', 'comprovado'], 'phone' => ['Telefone fixo', 'melhoria', 'recomendacao']] as $key => [$label, $severity, $classification]) {
                if ($official[$key] !== '' && !isset($found[$official[$key]])) {
                    $add($label . ' oficial não encontrado no site', $severity, $classification, $label . ' oficial: ' . OfficialData::formatPhone($official[$key]) . '. Nenhuma página varrida o mostra.', 'O principal canal de contato precisa estar visível e como link clicável.', 'Publique o ' . $label . ' ' . OfficialData::formatPhone($official[$key]) . ' no cabeçalho, no rodapé e na página de contato, como link (' . ($key === 'whatsapp' ? 'https://wa.me/55' : 'tel:+55') . $official[$key] . ').');
                }
                if ($official[$key] !== '') {
                    $rows[] = ['label' => $label, 'official' => OfficialData::formatPhone($official[$key]), 'found' => isset($found[$official[$key]]) ? 'encontrado em ' . $pagesWord(count($found[$official[$key]])) : 'não encontrado', 'status' => isset($found[$official[$key]]) ? 'ok' : 'ausente'];
                }
            }
        }

        // Tempo de atuação
        if ($official['years'] > 0) {
            $years = [];
            foreach ($pages as $page) {
                foreach ((array) ($page['facts']['years'] ?? []) as $mention) {
                    $years[$mention['n']]['urls'][] = $page['url'];
                    $years[$mention['n']]['ctx'] = $mention['ctx'];
                }
            }
            $wrong = array_filter($years, static fn (array $v, int $n): bool => $n !== $official['years'], ARRAY_FILTER_USE_BOTH);
            if ($wrong !== []) {
                $lines = [];
                foreach ($wrong as $n => $v) {
                    $lines[] = '- ' . $n . ' anos (em ' . $pagesWord(count(array_unique($v['urls']))) . '): "…' . Text::excerpt((string) $v['ctx'], 90) . '…"';
                }
                $add('Tempo de atuação diferente do oficial', 'importante', 'comprovado', 'Oficial: ' . $official['years'] . " anos. No site:\n" . implode("\n", $lines), 'O mesmo escritório aparece com anos de experiência diferentes em páginas distintas.', 'Padronize para ' . $official['years'] . ' anos em todos os textos que citam o tempo de atuação.');
            }
            $rows[] = ['label' => 'Tempo de atuação', 'official' => $official['years'] . ' anos', 'found' => $years === [] ? 'não citado' : implode(', ', array_map(static fn (int $n): string => $n . ' anos', array_keys($years))), 'status' => $wrong !== [] ? 'divergente' : (isset($years[$official['years']]) ? 'ok' : 'nao_se_aplica')];
        }

        // CNPJ, registro, endereço, horário
        if ($official['cnpj'] !== '') {
            $has = str_contains(preg_replace('/\D+/', '', $all) ?? '', $official['cnpj']);
            if (!$has) {
                $add('CNPJ oficial não publicado no site', 'melhoria', 'recomendacao', 'CNPJ oficial: ' . OfficialData::formatCnpj($official['cnpj']) . '. Nenhuma página varrida o mostra.', 'Publicar CNPJ e razão social no rodapé reforça a identificação do negócio.', 'Inclua razão social e CNPJ ' . OfficialData::formatCnpj($official['cnpj']) . ' no rodapé.');
            }
            $rows[] = ['label' => 'CNPJ', 'official' => OfficialData::formatCnpj($official['cnpj']), 'found' => $has ? 'publicado' : 'não encontrado', 'status' => $has ? 'ok' : 'ausente'];
        }
        if ($official['registro'] !== '') {
            $needle = preg_replace('/\s+/', '', Text::stripAccents($official['registro'])) ?? '';
            $has = $needle !== '' && str_contains(preg_replace('/\s+/', '', $all) ?? '', $needle);
            if (!$has) {
                $add('Registro profissional não publicado no site', 'melhoria', 'recomendacao', 'Registro oficial: ' . $official['registro'] . '. Nenhuma página varrida o mostra.', 'Algumas profissões exigem o número do registro na publicidade (por exemplo CRC, CRM, OAB, CREA).', 'Inclua "' . $official['registro'] . '" no rodapé, junto da razão social e do CNPJ.');
            }
            $rows[] = ['label' => 'Registro profissional', 'official' => $official['registro'], 'found' => $has ? 'publicado' : 'não encontrado', 'status' => $has ? 'ok' : 'ausente'];
        }
        if ($official['street'] !== '' && $official['city'] !== '') {
            $words = array_filter(Text::tokens(Text::stripAccents($official['street'])), static fn (string $w): bool => mb_strlen($w) >= 5 && !ctype_digit($w));
            usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $keyword = $words[0] ?? '';
            $city = Text::stripAccents($official['city']);
            $has = false;
            foreach ($texts as $text) {
                if ($keyword !== '' && str_contains($text, $keyword) && str_contains($text, $city)) {
                    $has = true;
                    break;
                }
            }
            if (!$has) {
                $add('Endereço completo não encontrado no site', 'melhoria', 'recomendacao', 'Endereço oficial: ' . $official['street'] . ', ' . $official['city'] . '. Nenhuma página varrida o mostra.', 'O endereço visível, igual ao do Perfil da Empresa no Google, é um sinal de negócio local.', 'Publique o endereço completo, exatamente como acima, no rodapé e na página de contato.');
            }
            $rows[] = ['label' => 'Endereço', 'official' => $official['street'] . ', ' . $official['city'], 'found' => $has ? 'publicado' : 'não encontrado', 'status' => $has ? 'ok' : 'ausente'];
        }
        if ($official['hours'] !== '') {
            $has = preg_match('/horario|segunda|\d\s*h\s*(?:as|a)\s*\d/', $all) === 1;
            if (!$has) {
                $add('Horário de atendimento não encontrado no site', 'melhoria', 'recomendacao', 'Horário oficial: ' . $official['hours'] . '. Nenhuma página varrida o mostra.', 'O horário igual ao do Perfil da Empresa no Google ajuda o cliente e o Google.', 'Publique "' . $official['hours'] . '" no rodapé e na página de contato.');
            }
            $rows[] = ['label' => 'Horário', 'official' => $official['hours'], 'found' => $has ? 'publicado' : 'não encontrado', 'status' => $has ? 'ok' : 'ausente'];
        }

        // Redes sociais
        if ($official['same_as'] !== []) {
            $hrefs = array_map([$this, 'urlKey'], (array) ($homeFacts['hrefs'] ?? []));
            $missing = array_filter($official['same_as'], fn (string $url): bool => !in_array($this->urlKey($url), $hrefs, true));
            if ($missing !== [] && $homeFacts !== []) {
                $add('Link de rede social oficial não encontrado na página inicial', 'melhoria', 'recomendacao', "Não aparecem como link:\n" . implode("\n", array_map(static fn (string $u): string => '- ' . $u, $missing)), 'Os links das redes oficiais ajudam o Google a ligar o site ao perfil do negócio.', 'Inclua os links acima no rodapé (ícones das redes) e no JSON-LD, em sameAs.');
            }
            $rows[] = ['label' => 'Redes sociais', 'official' => count($official['same_as']) . ' link(s)', 'found' => $missing === [] ? 'todas linkadas na página inicial' : count($missing) . ' sem link na página inicial', 'status' => $missing === [] ? 'ok' : 'ausente'];
        }

        // JSON-LD de negócio local
        $schema = LocalBusinessSchema::build($official, $homeUrl, $image);
        $hasLocal = false;
        foreach ($schemaTypes as $type) {
            if (in_array(strtolower($type), self::LOCAL_TYPES, true)) {
                $hasLocal = true;
                break;
            }
        }
        if (!$hasLocal && ($official['street'] !== '' || $official['cep'] !== '' || $official['whatsapp'] !== '' || $official['phone'] !== '')) {
            $add(
                'Dados estruturados de negócio local ausentes',
                'melhoria',
                'recomendacao',
                'Tipos de JSON-LD encontrados na página inicial: ' . ($schemaTypes === [] ? 'nenhum' : implode(', ', $schemaTypes)) . '. Nenhum é de negócio local (' . $official['schema_type'] . ').',
                'Sem marcação de negócio local, o Google recebe só uma "organização" genérica, sem endereço, telefone e horário.',
                "Adicione na página inicial e na de contato (widget HTML do Elementor, plugin de código ou tema) o bloco abaixo, sem alterar os dados. Não inclua nota nem avaliações:\n<script type=\"application/ld+json\">\n" . $schema['json'] . "\n</script>"
            );
        }
        $rows[] = ['label' => 'JSON-LD de negócio local', 'official' => $official['schema_type'], 'found' => $hasLocal ? 'presente (' . implode(', ', $schemaTypes) . ')' : 'ausente', 'status' => $hasLocal ? 'ok' : 'ausente'];

        return [
            'findings' => $findings,
            'data' => [
                'official' => $official,
                'rows' => $rows,
                'pages' => count($pages),
                'schema_json' => $schema['json'],
                'schema_hours' => $schema['hours'],
            ],
        ];
    }

    /**
     * @param list<array{url: string, facts: array<string, mixed>}> $pages
     * @return array<string, list<string>>
     */
    private function collect(array $pages, string $key): array
    {
        $found = [];
        foreach ($pages as $page) {
            foreach ((array) ($page['facts'][$key] ?? []) as $value) {
                $found[(string) $value][] = $page['url'];
            }
        }
        ksort($found);

        return $found;
    }

    private function urlKey(string $url): string
    {
        $parts = parse_url(trim($url));
        $host = preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? '')));

        return $host . rtrim(strtolower((string) ($parts['path'] ?? '')), '/');
    }
}
