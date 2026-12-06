<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Http\FetchResult;
use VitSeo\Http\PageFetcher;
use VitSeo\Support\Text;
use VitSeo\Support\UrlHelper;

/**
 * Organização do blog de sites WordPress (API REST pública) e amostra de artigos varridos:
 * categorias vazias ou repetidas, tags demais, WhatsApp e autoria nos artigos.
 */
final class BlogAnalyzer
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly PageFetcher $fetcher,
        private readonly array $config,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows linhas da varredura do site
     * @return array{findings: list<Finding>, data: array<string, mixed>}
     */
    public function analyze(FetchResult $home, array $rows): array
    {
        $findings = [];
        $origin = UrlHelper::origin($home->finalUrl);
        $data = ['available' => false, 'categories' => [], 'tags_total' => null, 'posts_total' => null, 'sample' => null];
        $add = static function (string $title, string $evidence, string $explanation, string $recommendation) use (&$findings): void {
            $findings[] = new Finding($title, 'melhoria', 'recomendacao', $evidence, $explanation, $recommendation, 'blog');
        };

        $categories = $origin !== null ? $this->rest($origin . '/wp-json/wp/v2/categories?per_page=100&_fields=id,name,slug,count') : null;
        if ($categories !== null) {
            $data['available'] = true;
            $list = [];
            foreach ($categories['items'] as $item) {
                if (is_array($item) && isset($item['name'])) {
                    $list[] = ['name' => html_entity_decode((string) $item['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'count' => (int) ($item['count'] ?? 0)];
                }
            }
            $data['categories'] = $list;
            $data['posts_total'] = $this->total($origin . '/wp-json/wp/v2/posts?per_page=1&_fields=id');

            $isDefault = static fn (string $name): bool => preg_match('/^(sem categoria|uncategorized)$/iu', Text::normalizeSpace($name)) === 1;
            // A categoria padrão do WordPress não pode ser excluída; mas se há duas "padrão" (ex.: "Sem categoria" e
            // "Uncategorized"), só uma é a real e a vazia pode sair.
            $defaults = count(array_filter($list, static fn (array $c): bool => $isDefault($c['name'])));
            $empty = array_values(array_filter($list, static fn (array $c): bool => $c['count'] === 0 && (!$isDefault($c['name']) || $defaults > 1)));
            if ($empty !== []) {
                $add(
                    'Categorias do blog vazias',
                    count($empty) . " categoria(s) sem nenhum artigo:\n" . implode("\n", array_map(static fn (array $c): string => '- ' . $c['name'], $empty)),
                    'Categorias vazias geram páginas de arquivo sem conteúdo e poluem o menu e o sitemap.',
                    'Exclua as categorias vazias (Posts > Categorias), ou publique conteúdo nelas se forem estratégicas.'
                );
            }
            $uncategorized = array_values(array_filter($list, static fn (array $c): bool => $isDefault($c['name']) && $c['count'] > 0));
            if ($uncategorized !== []) {
                $add(
                    'Artigos na categoria padrão "' . $uncategorized[0]['name'] . '"',
                    $uncategorized[0]['count'] . ' artigo(s) sem classificação.',
                    'Artigos sem categoria temática perdem organização e relevância no arquivo do blog.',
                    'Reclassifique esses artigos em uma categoria temática. A categoria padrão do WordPress não pode ser excluída, mas pode deixar de ser usada.'
                );
            }
            $groups = $this->overlaps($list);
            if ($groups !== []) {
                $lines = [];
                foreach ($groups as $names) {
                    $lines[] = '- ' . implode(' / ', $names);
                }
                $add(
                    'Categorias do blog possivelmente sobrepostas',
                    count($list) . " categorias no total. Grupos com tema parecido:\n" . implode("\n", $lines),
                    'Categorias com nomes muito parecidos dividem os artigos e a relevância do mesmo assunto.',
                    'Avalie unir cada grupo em uma única categoria e criar redirecionamento 301 do endereço da categoria antiga para a que ficar (Yoast faz isso ao excluir).'
                );
            }

            $tags = $origin . '/wp-json/wp/v2/tags?per_page=100&orderby=count&order=desc&_fields=id,name,count';
            $tagData = $this->rest($tags);
            if ($tagData !== null) {
                $total = $tagData['total'] ?? count($tagData['items']);
                $data['tags_total'] = $total;
                $thin = array_filter($tagData['items'], static fn (mixed $t): bool => is_array($t) && (int) ($t['count'] ?? 0) <= 1);
                if ($total >= 30 && count($thin) >= 0.7 * count($tagData['items'])) {
                    $add(
                        'Muitas tags com um artigo ou nenhum',
                        $total . ' tags; ' . count($thin) . ' das ' . count($tagData['items']) . ' consultadas têm no máximo 1 artigo.',
                        'Cada tag gera uma página de arquivo; as que têm 1 artigo repetem conteúdo e diluem o site.',
                        'Remova as tags com 0 ou 1 artigo e marque os arquivos de tag como noindex (Yoast: Aparência de pesquisa > Taxonomias).'
                    );
                }
            }
        }

        $posts = array_values(array_filter($rows, static fn (array $r): bool => ($r['group'] ?? '') === 'other' && $r['html'] === true && !$r['noindex']));
        if (count($posts) >= 3) {
            $siteHasWhatsapp = array_filter($rows, static fn (array $r): bool => $r['whatsapp'] === true) !== [];
            $noWhats = array_filter($posts, static fn (array $r): bool => !$r['whatsapp']);
            $noAuthor = array_filter($posts, static fn (array $r): bool => !$r['author']);
            $noArticle = array_filter($posts, static fn (array $r): bool => !$r['article']);
            $data['sample'] = [
                'posts' => count($posts),
                'without_whatsapp' => count($noWhats),
                'without_author' => count($noAuthor),
                'without_article_schema' => count($noArticle),
            ];
            $list = static fn (array $items): string => implode("\n", array_map(static fn (array $r): string => '- ' . $r['url'], array_slice(array_values($items), 0, 8))) . (count($items) > 8 ? "\n+ " . (count($items) - 8) . ' outros' : '');

            if ($siteHasWhatsapp && $noWhats !== []) {
                $add(
                    'Artigos do blog sem link de WhatsApp (amostra)',
                    count($noWhats) . ' de ' . count($posts) . " artigos da amostra não têm link de WhatsApp:\n" . $list($noWhats),
                    'O artigo é uma porta de entrada: sem chamada para contato, o leitor não tem o próximo passo.',
                    'Inclua no final de todo artigo (no modelo do tema) um bloco com botão de WhatsApp.'
                );
            }
            if (count($noArticle) === count($posts)) {
                $add(
                    'Artigos sem dados estruturados de artigo (amostra)',
                    'Nenhum dos ' . count($posts) . " artigos da amostra declara Article/BlogPosting em JSON-LD:\n" . $list($noArticle),
                    'Os dados estruturados de artigo ajudam o Google a entender autor, data e título.',
                    'Ative os dados estruturados de artigo do plugin de SEO (Yoast: Aparência de pesquisa > Tipo de conteúdo > Artigos) ou adicione Article/BlogPosting no modelo.'
                );
            } elseif ($noAuthor !== []) {
                $add(
                    'Artigos sem autor identificado nos dados estruturados (amostra)',
                    count($noAuthor) . ' de ' . count($posts) . " artigos não declaram o autor:\n" . $list($noAuthor),
                    'Em assuntos de dinheiro e saúde, o Google dá peso a quem assina o conteúdo.',
                    'Mostre no fim de cada artigo um bloco de autoria (nome, profissão, empresa, registro profissional) e confirme que o autor aparece no JSON-LD.'
                );
            }
        }

        return ['findings' => $findings, 'data' => $data];
    }

    /** @return array{items: list<mixed>, total: ?int}|null */
    private function rest(string $url): ?array
    {
        $fetch = $this->fetcher->fetch($url, ['timeout' => (int) ($this->config['aux_timeout'] ?? 8), 'max_bytes' => (int) ($this->config['aux_max_bytes'] ?? 400000)]);
        if (!$fetch->ok || $fetch->status !== 200) {
            return null;
        }
        $json = json_decode($fetch->body, true);
        if (!is_array($json) || ($json !== [] && !array_is_list($json))) {
            return null;
        }
        $total = $fetch->header('x-wp-total');

        return ['items' => $json, 'total' => is_numeric($total) ? (int) $total : null];
    }

    private function total(string $url): ?int
    {
        return $this->rest($url)['total'] ?? null;
    }

    /**
     * Agrupa categorias com pelo menos um artigo que começam pela mesma palavra de conteúdo.
     *
     * @param list<array{name: string, count: int}> $list
     * @return list<list<string>>
     */
    private function overlaps(array $list): array
    {
        $groups = [];
        foreach ($list as $category) {
            $tokens = array_values(array_filter(Text::tokens(Text::stripAccents($category['name'])), static fn (string $t): bool => mb_strlen($t) >= 4));
            if ($tokens === [] || $category['count'] === 0) {
                continue;
            }
            $groups[$tokens[0]][] = ['label' => $category['name'] . ' (' . $category['count'] . ')', 'norm' => implode(' ', $tokens)];
        }

        // Três ou mais categorias com a mesma palavra inicial, ou duas com nomes muito parecidos.
        $out = [];
        foreach ($groups as $members) {
            $similar = false;
            if (count($members) === 2) {
                similar_text($members[0]['norm'], $members[1]['norm'], $percent);
                $similar = $percent >= 88;
            }
            if (count($members) >= 3 || $similar) {
                $out[] = array_column($members, 'label');
            }
        }

        return $out;
    }
}
