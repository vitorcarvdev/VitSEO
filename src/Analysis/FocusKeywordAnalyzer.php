<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Http\FetchResult;
use VitSeo\Support\HtmlParser;
use VitSeo\Support\Stopwords;
use VitSeo\Support\Text;

/**
 * Confere onde a palavra-chave principal informada pelo usuário aparece na página.
 * O VitSEO não descobre a palavra-chave: ela é uma meta declarada, e cada ausência é um fato medido no HTML.
 */
final class FocusKeywordAnalyzer
{
    private const INTRO_WORDS = 100;

    public static function clean(string $keyword): string
    {
        $keyword = strip_tags($keyword);
        $keyword = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $keyword) ?? $keyword;
        $keyword = Text::normalizeSpace($keyword);
        $keyword = mb_substr($keyword, 0, 120);

        return $keyword;
    }

    /**
     * @return array{findings: list<Finding>, data: array<string, mixed>}
     */
    public function analyze(HtmlParser $page, FetchResult $fetch, string $keyword): array
    {
        $needle = $this->tokens($keyword);
        if ($needle === []) {
            return ['findings' => [], 'data' => []];
        }

        $title = $page->title();
        $description = (string) $page->metaByName('description');
        $headings = $page->headings();
        $h1Text = implode(' ', array_map(static fn (array $h): string => $h['level'] === 1 ? $h['text'] : '', $headings));
        $subText = implode(' ', array_map(static fn (array $h): string => in_array($h['level'], [2, 3], true) ? $h['text'] : '', $headings));
        $hasH1 = $this->hasLevel($headings, 1);
        $hasSub = $this->hasLevel($headings, 2) || $this->hasLevel($headings, 3);

        $paragraphs = implode(' ', $page->paragraphs());
        $introSource = count($this->tokens($paragraphs)) >= 30 ? $paragraphs : $page->contentText();
        $introTokens = array_slice($this->tokens($introSource), 0, self::INTRO_WORDS);
        $bodyText = implode(' ', array_merge([$h1Text, $subText], $page->paragraphs(), $page->listItems()));
        $bodyTokens = $this->tokens($bodyText);
        $occurrences = $this->countPhrase($bodyTokens, $needle);
        $density = $bodyTokens !== [] ? ($occurrences / count($bodyTokens)) * 100 : 0.0;

        $altStatus = 'ausente';
        $altCount = 0;
        $informative = 0;
        foreach ($page->images() as $image) {
            $alt = (string) ($image['alt'] ?? '');
            if ($alt === '' || $image['aria_hidden'] === true || in_array($image['role'], ['presentation', 'none'], true)) {
                continue;
            }
            $informative++;
            $status = $this->status($this->tokens($alt), $needle);
            if ($status !== 'ausente') {
                $altCount++;
                if ($status === 'exata') {
                    $altStatus = 'exata';
                } elseif ($altStatus !== 'exata') {
                    $altStatus = 'parcial';
                }
            }
        }

        $ogTitle = (string) $page->metaProperty('og:title');
        $ogDescription = (string) $page->metaProperty('og:description');
        $ogStatus = $this->best([$this->status($this->tokens($ogTitle), $needle), $this->status($this->tokens($ogDescription), $needle)]);

        $path = (string) (parse_url($fetch->finalUrl, PHP_URL_PATH) ?? '/');
        $urlStatus = trim($path, '/') === '' ? 'nao_se_aplica' : $this->status($this->tokens(str_replace(['-', '_', '/'], ' ', $path)), $needle);

        $titleStatus = $this->status($this->tokens($title), $needle);
        $descStatus = $this->status($this->tokens($description), $needle);
        $h1Status = $this->status($this->tokens($h1Text), $needle);
        $subStatus = $this->status($this->tokens($subText), $needle);
        $introStatus = $this->status($introTokens, $needle);

        $findings = [];
        $zones = [
            ['title', 'no title', $titleStatus, $title !== '' ? 'Title: ' . Text::excerpt($title, 180) : 'A página não tem title.', 'importante', 'comprovado',
                'Reescreva o title para incluir "%s" de forma natural, de preferência no início, mantendo entre 30 e 65 caracteres.'],
            ['meta description', 'na meta description', $descStatus, $description !== '' ? 'Description: ' . Text::excerpt($description, 200) : 'A página não tem meta description.', 'melhoria', 'comprovado',
                'Escreva uma meta description de 50 a 170 caracteres que inclua "%s" de forma natural e convide ao clique.'],
            ['H1', 'no H1', $h1Status, $hasH1 ? 'H1: ' . Text::excerpt($h1Text, 180) : 'A página não tem H1.', 'importante', 'comprovado',
                'Use um único H1 que contenha "%s" de forma natural e descreva o assunto principal da página.'],
            ['subtítulos (H2/H3)', 'nos subtítulos (H2/H3)', $subStatus, $hasSub ? 'Subtítulos: ' . Text::excerpt(trim($subText), 220) : 'A página não tem H2 nem H3.', 'melhoria', 'recomendacao',
                'Inclua "%s" (ou uma variação natural) em ao menos um H2 ou H3 relevante, sem repetir em todos.'],
            ['início do texto', 'nas primeiras ' . self::INTRO_WORDS . ' palavras do texto', $introStatus, 'Início do texto: ' . Text::excerpt(implode(' ', $introTokens), 220), 'melhoria', 'recomendacao',
                'Mencione "%s" naturalmente no primeiro parágrafo visível da página.'],
        ];
        foreach ($zones as [$key, $label, $status, $evidence, $severity, $classification, $recommendation]) {
            if ($status === 'exata') {
                continue;
            }
            $partial = $status === 'parcial';
            $findings[] = new Finding(
                $partial ? 'Palavra-chave principal incompleta ' . $label : 'Palavra-chave principal ausente ' . $label,
                $partial ? 'melhoria' : $severity,
                $partial ? 'recomendacao' : $classification,
                $evidence . '. Palavra-chave principal: "' . $keyword . '".',
                $partial
                    ? 'As palavras aparecem, mas não como a expressão "' . $keyword . '".'
                    : 'A expressão "' . $keyword . '" não foi encontrada ' . $label . '.',
                sprintf($recommendation, $keyword),
                'palavra-chave'
            );
        }

        if ($occurrences === 0) {
            $findings[] = new Finding(
                'Palavra-chave principal não aparece no conteúdo da página',
                'importante',
                'comprovado',
                'Nenhuma ocorrência de "' . $keyword . '" em parágrafos, listas e subtítulos (' . count($bodyTokens) . ' palavras analisadas).',
                'O texto da página não usa a expressão-alvo.',
                'Inclua "' . $keyword . '" em 2 a 4 pontos do texto principal, de forma natural, em frases que façam sentido para o leitor.',
                'palavra-chave'
            );
        } elseif ($occurrences === 1 && count($bodyTokens) >= 200) {
            $findings[] = new Finding(
                'Palavra-chave principal aparece uma única vez no texto',
                'melhoria',
                'recomendacao',
                '1 ocorrência de "' . $keyword . '" em ' . count($bodyTokens) . ' palavras.',
                'Uma única menção costuma ser pouco para reforçar o assunto da página.',
                'Acrescente mais 1 a 3 menções naturais de "' . $keyword . '" (ou variações) ao longo do texto.',
                'palavra-chave'
            );
        } elseif ($occurrences >= 4 && count($bodyTokens) >= 100 && $density > 3.0) {
            $findings[] = new Finding(
                'Possível excesso da palavra-chave principal',
                'melhoria',
                'risco_potencial',
                $occurrences . ' ocorrências de "' . $keyword . '" em ' . count($bodyTokens) . ' palavras (' . number_format($density, 1, ',', '') . '% do texto).',
                'Repetição muito alta pode soar artificial. É um indício, não uma punição comprovada.',
                'Reduza repetições forçadas de "' . $keyword . '" e use sinônimos e variações naturais.',
                'palavra-chave'
            );
        }

        if ($informative > 0 && $altCount === 0) {
            $findings[] = new Finding(
                'Palavra-chave principal ausente nos textos alternativos das imagens',
                'melhoria',
                'recomendacao',
                $informative . ' imagem(ns) informativa(s) com alt; nenhuma menciona "' . $keyword . '".',
                'Os atributos alt ajudam a reforçar o assunto da página, quando descrevem a imagem de fato.',
                'Inclua "' . $keyword . '" no alt de 1 ou 2 imagens em que isso descreva a imagem de forma verdadeira (ex.: foto da clínica, do consultório ou do profissional). Não repita em todas.',
                'palavra-chave'
            );
        }

        $hasOg = $ogTitle !== '' || $ogDescription !== '';
        if ($hasOg && $ogStatus === 'ausente') {
            $findings[] = new Finding(
                'Open Graph sem a palavra-chave principal',
                'melhoria',
                'recomendacao',
                trim(($ogTitle !== '' ? 'og:title: ' . Text::excerpt($ogTitle, 120) . '. ' : '') . ($ogDescription !== '' ? 'og:description: ' . Text::excerpt($ogDescription, 160) . '.' : '')),
                'O título e a descrição de compartilhamento não mencionam a expressão-alvo.',
                'Alinhe og:title e og:description ao title e à description da página, incluindo "' . $keyword . '".',
                'palavra-chave'
            );
        }

        $rows = [
            ['label' => 'Title', 'status' => $titleStatus, 'detail' => $title !== '' ? Text::excerpt($title, 120) : 'ausente'],
            ['label' => 'Meta description', 'status' => $descStatus, 'detail' => $description !== '' ? Text::excerpt($description, 120) : 'ausente'],
            ['label' => 'H1', 'status' => $h1Status, 'detail' => $hasH1 ? Text::excerpt($h1Text, 120) : 'ausente'],
            ['label' => 'Subtítulos H2/H3', 'status' => $subStatus, 'detail' => $hasSub ? 'presentes' : 'ausentes'],
            ['label' => 'Início do texto', 'status' => $introStatus, 'detail' => 'primeiras ' . self::INTRO_WORDS . ' palavras'],
            ['label' => 'Corpo do texto', 'status' => $occurrences > 0 ? 'exata' : 'ausente', 'detail' => $occurrences . ' ocorrência(s) · ' . number_format($density, 1, ',', '') . '% do texto'],
            ['label' => 'Alt das imagens', 'status' => $informative > 0 ? $altStatus : 'nao_se_aplica', 'detail' => $informative > 0 ? $altCount . ' de ' . $informative . ' com a palavra-chave' : 'sem imagens com alt'],
            ['label' => 'Open Graph', 'status' => $hasOg ? $ogStatus : 'nao_se_aplica', 'detail' => $hasOg ? 'og:title / og:description' : 'não declarado'],
            ['label' => 'URL', 'status' => $urlStatus, 'detail' => $urlStatus === 'nao_se_aplica' ? 'página inicial' : Text::excerpt($path, 120)],
        ];

        return [
            'findings' => $findings,
            'data' => [
                'keyword' => $keyword,
                'occurrences' => $occurrences,
                'density' => $density,
                'rows' => $rows,
            ],
        ];
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $tokens = [];
        foreach (Text::tokens(Text::stripAccents($text)) as $token) {
            $tokens[] = $this->stem($token);
        }

        return $tokens;
    }

    private function stem(string $token): string
    {
        return mb_strlen($token) > 3 && str_ends_with($token, 's') ? mb_substr($token, 0, -1) : $token;
    }

    /**
     * @param list<string> $hay
     * @param list<string> $needle
     */
    private function status(array $hay, array $needle): string
    {
        if ($this->countPhrase($hay, $needle) > 0) {
            return 'exata';
        }
        $content = array_values(array_filter($needle, static fn (string $token): bool => !Stopwords::isStopword($token)));
        if ($content === []) {
            $content = $needle;
        }
        foreach ($content as $token) {
            if (!in_array($token, $hay, true)) {
                return 'ausente';
            }
        }

        return 'parcial';
    }

    /**
     * @param list<string> $hay
     * @param list<string> $needle
     */
    private function countPhrase(array $hay, array $needle): int
    {
        $length = count($needle);
        if ($length === 0 || count($hay) < $length) {
            return 0;
        }
        $count = 0;
        for ($i = 0, $max = count($hay) - $length; $i <= $max; $i++) {
            if (array_slice($hay, $i, $length) === $needle) {
                $count++;
                $i += $length - 1;
            }
        }

        return $count;
    }

    /** @param list<string> $statuses */
    private function best(array $statuses): string
    {
        foreach (['exata', 'parcial'] as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }

        return 'ausente';
    }

    /** @param list<array{level: int, text: string}> $headings */
    private function hasLevel(array $headings, int $level): bool
    {
        foreach ($headings as $heading) {
            if ($heading['level'] === $level && $heading['text'] !== '') {
                return true;
            }
        }

        return false;
    }
}
