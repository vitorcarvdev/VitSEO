<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Http\FetchResult;
use VitSeo\Http\PageFetcher;
use VitSeo\Support\HtmlParser;
use VitSeo\Support\JsonLd;
use VitSeo\Support\PageFacts;
use VitSeo\Support\Rules;
use VitSeo\Support\Text;
use VitSeo\Support\UrlHelper;

/**
 * Varredura limitada do site a partir do sitemap: confere cada página listada (status, title, description,
 * H1, imagens sem alt, noindex, canônico) e os links internos. Não é um rastreador recursivo.
 */
final class SiteCrawler
{
    private const ARCHIVE_SITEMAP = '#(?:^|[/_-])(?:post_tag|tag|tags|author|authors|autor|etiqueta|category|categories|categoria|post_format)[-_]sitemap#i';
    private const ARCHIVE_PATH = '#/(?:tag|tags|author|autor|etiqueta)/#i';

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly PageFetcher $fetcher,
        private readonly array $config,
    ) {
    }

    /**
     * @return array{findings: list<Finding>, data: array<string, mixed>}
     */
    public function analyze(FetchResult $home): array
    {
        $started = microtime(true);
        $limit = (int) ($this->config['crawl_limit'] ?? 60);
        $homeKey = UrlHelper::normalizeKey($home->finalUrl);

        $discovery = $this->discover($home, $limit);
        $queue = $discovery['urls'];
        if ($queue === []) {
            return [
                'findings' => [],
                'data' => ['ran' => true, 'sitemap_found' => $discovery['found'], 'rows' => [], 'note' => 'Não foi possível montar a lista de páginas a partir do sitemap.'] + $this->emptyData(),
            ];
        }

        [$rows, $links, $malformed, $partial] = $this->crawl($queue, $started);
        $statusByKey = [];
        foreach ($rows as $row) {
            $statusByKey[UrlHelper::normalizeKey($row['url'])] = $row['status'];
        }
        $broken = $this->brokenLinks($links, $statusByKey);

        $findings = $this->findings($rows, $broken, $malformed, $discovery['archives'], $homeKey);

        return [
            'findings' => $findings,
            'data' => [
                'ran' => true,
                'sitemap_found' => $discovery['found'],
                'sitemaps' => $discovery['sitemaps'],
                'listed' => $discovery['listed'],
                'crawled' => count($rows),
                'partial' => $partial,
                'rows' => $rows,
                'broken_links' => $broken,
                'malformed_links' => array_values($malformed),
                'archives' => $discovery['archives'],
                'seconds' => round(microtime(true) - $started, 1),
                'note' => 'Varredura limitada a ' . $limit . ' páginas a partir do sitemap' . ($partial ? ' e interrompida pelo limite de tempo' : '') . '. As páginas do blog entram por amostra.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function emptyData(): array
    {
        return ['sitemaps' => [], 'listed' => 0, 'crawled' => 0, 'partial' => false, 'broken_links' => [], 'malformed_links' => [], 'archives' => [], 'seconds' => 0.0];
    }

    /**
     * @return array{urls: list<array{url: string, in_sitemap: bool, group: string}>, found: bool, sitemaps: list<string>, archives: list<string>, listed: int}
     */
    private function discover(FetchResult $home, int $limit): array
    {
        $origin = UrlHelper::origin($home->finalUrl);
        $sitemaps = [];
        $archives = [];
        $selected = [];
        $found = false;
        $listed = 0;
        if ($origin === null) {
            return ['urls' => [], 'found' => false, 'sitemaps' => [], 'archives' => [], 'listed' => 0];
        }

        $candidates = [];
        $robots = $this->fetcher->fetch($origin . '/robots.txt', $this->auxOptions());
        if ($robots->ok && $robots->status === 200 && preg_match_all('/^\s*sitemap:\s*(\S+)/im', $robots->body, $m)) {
            foreach ($m[1] as $url) {
                $candidates[] = $url;
            }
        }
        foreach (['/sitemap_index.xml', '/sitemap.xml', '/wp-sitemap.xml'] as $path) {
            $candidates[] = $origin . $path;
        }

        $root = null;
        foreach (array_unique($candidates) as $candidate) {
            $fetch = $this->fetcher->fetch($candidate, $this->auxOptions());
            if ($fetch->ok && $fetch->status === 200 && preg_match('/<(sitemapindex|urlset)\b/i', $fetch->body)) {
                $root = [$candidate, $fetch->body];
                break;
            }
        }

        if ($root !== null) {
            $found = true;
            $sitemaps[] = $root[0];
            if (preg_match('/<sitemapindex\b/i', $root[1])) {
                $children = array_slice($this->locs($root[1]), 0, 10);
                $crawlable = [];
                foreach ($children as $child) {
                    $sitemaps[] = $child;
                    if (preg_match(self::ARCHIVE_SITEMAP, $child)) {
                        $archives[] = $child;
                        continue;
                    }
                    $crawlable[] = $child;
                }
                $results = $crawlable === [] ? [] : $this->fetcher->fetchMany($crawlable, $this->auxOptions() + ['method' => 'GET']);
                $pages = [];
                $others = [];
                foreach ($crawlable as $index => $child) {
                    $result = $results[$index] ?? null;
                    if (!$result instanceof FetchResult || !$result->ok || $result->status !== 200) {
                        continue;
                    }
                    $urls = $this->locs($result->body);
                    $listed += count($urls);
                    if (preg_match('#(?:^|[/_-])(?:page|pagina|paginas|servico|servicos|landing)[-_]sitemap#i', $child)) {
                        $pages[] = $urls;
                    } else {
                        $others[] = array_slice($urls, 0, 12);
                    }
                }
                foreach ($pages as $list) {
                    foreach ($list as $url) {
                        $selected[] = [$url, 'page'];
                    }
                }
                foreach ($others as $list) {
                    foreach ($list as $url) {
                        $selected[] = [$url, 'other'];
                    }
                }
            } else {
                foreach ($this->locs($root[1]) as $url) {
                    $selected[] = [$url, 'page'];
                }
                $listed = count($selected);
            }
        } else {
            foreach ($this->homeLinks($home) as $url) {
                $selected[] = [$url, 'page'];
            }
        }

        $urls = [[ 'url' => $home->finalUrl, 'in_sitemap' => $found, 'group' => 'page' ]];
        $seen = [UrlHelper::normalizeKey($home->finalUrl) => true];
        foreach ($selected as [$url, $group]) {
            if (!UrlHelper::isSameSite($home->finalUrl, $url)) {
                continue;
            }
            $key = UrlHelper::normalizeKey($url);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if (preg_match(self::ARCHIVE_PATH, $url)) {
                $archives[] = $url;
                continue;
            }
            $urls[] = ['url' => $url, 'in_sitemap' => $found, 'group' => $group];
            if (count($urls) >= $limit) {
                break;
            }
        }

        return ['urls' => $urls, 'found' => $found, 'sitemaps' => $sitemaps, 'archives' => array_values(array_unique($archives)), 'listed' => $listed];
    }

    /** @return list<string> */
    private function locs(string $xml): array
    {
        if (!preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s][^<\]]*?)\s*(?:\]\]>)?\s*</loc>#i', $xml, $matches)) {
            return [];
        }

        return array_map(static fn (string $url): string => html_entity_decode($url, ENT_QUOTES | ENT_XML1, 'UTF-8'), $matches[1]);
    }

    /** @return list<string> */
    private function homeLinks(FetchResult $home): array
    {
        $parser = new HtmlParser($home->body, $home->finalUrl);
        $urls = [];
        foreach ($parser->anchors() as $anchor) {
            $absolute = (string) ($anchor['absolute'] ?? '');
            if ($absolute !== '' && preg_match('#^https?://#i', $absolute) && UrlHelper::isSameSite($home->finalUrl, $absolute)) {
                $urls[UrlHelper::normalizeKey($absolute)] = $absolute;
            }
        }

        return array_values($urls);
    }

    /** @return array<string, mixed> */
    private function auxOptions(): array
    {
        return [
            'timeout' => (int) ($this->config['aux_timeout'] ?? 8),
            'max_bytes' => (int) ($this->config['sitemap_max_bytes'] ?? 500000),
        ];
    }

    /**
     * @param list<array{url: string, in_sitemap: bool, group: string}> $queue
     * @return array{0: list<array<string, mixed>>, 1: array<string, array{url: string, from: string, count: int}>, 2: array<string, array{href: string, reason: string, pages: list<string>}>, 3: bool}
     */
    private function crawl(array $queue, float $started): array
    {
        $batchSize = max(1, (int) ($this->config['crawl_batch'] ?? 8));
        $budget = (float) ($this->config['crawl_budget_seconds'] ?? 90);
        $rows = [];
        $links = [];
        $malformed = [];
        $partial = false;

        foreach (array_chunk($queue, $batchSize) as $batch) {
            if (microtime(true) - $started > $budget) {
                $partial = true;
                break;
            }
            $results = $this->fetcher->fetchMany(array_column($batch, 'url'), [
                'method' => 'GET',
                'timeout' => (int) ($this->config['crawl_timeout'] ?? 10),
                'max_bytes' => (int) ($this->config['crawl_max_bytes'] ?? 1500000),
            ]);
            foreach ($batch as $index => $item) {
                $result = $results[$index] ?? FetchResult::failure('network', 'Sem resposta.', $item['url']);
                $rows[] = $this->inspect($item, $result, $links, $malformed);
            }
        }

        return [$rows, $links, $malformed, $partial];
    }

    /**
     * @param array{url: string, in_sitemap: bool, group: string} $item
     * @param array<string, array{url: string, from: string, count: int}> $links
     * @param array<string, array{href: string, reason: string, pages: list<string>}> $malformed
     * @return array<string, mixed>
     */
    private function inspect(array $item, FetchResult $result, array &$links, array &$malformed): array
    {
        $row = [
            'url' => $item['url'],
            'in_sitemap' => $item['in_sitemap'],
            'group' => $item['group'] ?? 'page',
            'whatsapp' => false,
            'article' => false,
            'author' => false,
            'status' => $result->ok ? $result->status : 0,
            'error' => $result->ok ? '' : $result->message,
            'location' => $result->ok ? $result->header('location') : '',
            'title' => '',
            'description' => '',
            'h1' => 0,
            'words' => 0,
            'images' => 0,
            'no_alt' => 0,
            'no_alt_srcs' => [],
            'empty_alt' => 0,
            'empty_alt_srcs' => [],
            'facts' => [],
            'noindex' => false,
            'canonical' => null,
            'html' => false,
        ];
        if (!$result->ok || $result->status !== 200 || $result->body === '') {
            return $row;
        }
        $type = strtolower($result->header('content-type'));
        if ($type !== '' && !str_contains($type, 'html')) {
            return $row;
        }

        $page = new HtmlParser($result->body, $item['url']);
        if (!$page->valid) {
            return $row;
        }

        $row['html'] = true;
        $row['facts'] = PageFacts::extract($page);
        $row['whatsapp'] = preg_match('#wa\.me/|api\.whatsapp\.com|web\.whatsapp\.com|whatsapp://#i', implode(' ', $row['facts']['hrefs'])) === 1;
        $schema = JsonLd::parse($page->jsonLdRaw());
        $row['article'] = array_intersect(['Article', 'BlogPosting', 'NewsArticle'], $schema['types']) !== [];
        foreach ($schema['entities'] as $entity) {
            if (preg_match('/Article|BlogPosting|NewsArticle/', $entity['type']) === 1 && array_filter($entity['properties'], static fn (array $p): bool => $p['name'] === 'author') !== []) {
                $row['author'] = true;
            }
        }
        $row['title'] = $page->title();
        $row['description'] = (string) $page->metaByName('description');
        $headings = $page->headings();
        $row['h1'] = count(array_filter($headings, static fn (array $h): bool => $h['level'] === 1 && $h['text'] !== ''));
        $row['words'] = count(Text::tokens(implode(' ', array_merge(
            array_map(static fn (array $h): string => $h['text'], $headings),
            $page->paragraphs(),
            $page->listItems()
        ))));
        foreach ($page->images() as $image) {
            // Pixels de rastreamento (Meta, Google) não são imagens de conteúdo e não precisam de alt.
            $src = (string) ($image['absolute'] ?? $image['src']);
            if (($image['width'] === '1' && $image['height'] === '1') || preg_match('#facebook\.com/tr\b|google-analytics\.com|doubleclick\.net|googletagmanager\.com#i', $src) === 1) {
                continue;
            }
            $row['images']++;
            $decorative = $image['aria_hidden'] === true || in_array($image['role'], ['presentation', 'none'], true);
            if ($image['has_alt'] === false && !$decorative) {
                $row['no_alt']++;
                $row['no_alt_srcs'][] = $src;
            } elseif ($image['has_alt'] === true && trim((string) $image['alt']) === '' && !$decorative) {
                $row['empty_alt']++;
                $row['empty_alt_srcs'][] = $src;
            }
        }
        $robots = implode(' ', array_merge($page->metasByName('robots'), $page->metasByName('googlebot'))) . ' ' . $result->header('x-robots-tag');
        $row['noindex'] = (bool) preg_match('/(?:^|[\s,;=])noindex(?:$|[\s,;=])/i', $robots);
        $row['canonical'] = $page->canonical();

        foreach ($page->anchors() as $anchor) {
            $absolute = (string) ($anchor['absolute'] ?? '');
            if ($absolute === '' || !preg_match('#^https?://#i', $absolute) || !UrlHelper::isSameSite($item['url'], $absolute)) {
                continue;
            }
            $key = UrlHelper::normalizeKey($absolute);
            if (!isset($links[$key])) {
                $links[$key] = ['url' => $absolute, 'from' => $item['url'], 'count' => 0];
            }
            $links[$key]['count']++;
        }
        foreach ($page->dom->getElementsByTagName('a') as $anchor) {
            if (!$anchor instanceof \DOMElement || !$anchor->hasAttribute('href')) {
                continue;
            }
            $href = $anchor->getAttribute('href');
            $reason = $this->malformedReason($href);
            if ($reason === null) {
                continue;
            }
            // O mesmo link costuma se repetir em todas as páginas (rodapé, menu): agrupa por endereço.
            $key = $reason . '|' . $href;
            if (!isset($malformed[$key])) {
                $malformed[$key] = ['href' => $href, 'reason' => $reason, 'pages' => []];
            }
            if (!in_array($item['url'], $malformed[$key]['pages'], true)) {
                $malformed[$key]['pages'][] = $item['url'];
            }
        }

        return $row;
    }

    private function malformedReason(string $href): ?string
    {
        if ($href === '' || str_starts_with($href, '#')) {
            return null;
        }
        if (preg_match('/^tel:/i', $href) && preg_match('/(\s|%20)/', substr($href, 4))) {
            return 'número de telefone com espaços';
        }
        if (preg_match('#^https?://(?:%20|\s)*[^/\s@%]+@[^/\s]+#i', $href)) {
            return 'e-mail escrito como link http (use mailto:)';
        }
        if (preg_match('/^(\s|%20)|(\s|%20)$/i', $href)) {
            return 'espaço no começo ou no fim do endereço';
        }
        if (preg_match('#^(?:mailto|tel|javascript|data):#i', $href) || str_starts_with($href, '//')) {
            return null;
        }
        $path = preg_replace('#^[a-z][a-z0-9+.-]*://[^/?\#]+#i', '', $href) ?? $href;
        $path = preg_split('/[?\#]/', $path, 2)[0] ?? $path;
        if (str_contains($path, '//')) {
            return 'barras duplicadas no caminho';
        }

        return null;
    }

    /**
     * @param array<string, array{url: string, from: string, count: int}> $links
     * @param array<string, int> $statusByKey
     * @return list<array{url: string, from: string, status: int}>
     */
    private function brokenLinks(array $links, array $statusByKey): array
    {
        $broken = [];
        $toCheck = [];
        foreach ($links as $key => $link) {
            if (isset($statusByKey[$key])) {
                if (in_array($statusByKey[$key], [404, 410], true)) {
                    $broken[] = ['url' => $link['url'], 'from' => $link['from'], 'status' => $statusByKey[$key]];
                }
                continue;
            }
            if (preg_match('#/(?:wp-admin|wp-login|wp-json|xmlrpc|feed)\b|\?replytocom=#i', $link['url'])) {
                continue;
            }
            $toCheck[] = $link;
        }
        usort($toCheck, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $toCheck = array_slice($toCheck, 0, (int) ($this->config['crawl_link_checks'] ?? 30));

        $confirmed = 0;
        foreach (array_chunk($toCheck, max(1, (int) ($this->config['crawl_batch'] ?? 8))) as $batch) {
            $results = $this->fetcher->fetchMany(array_column($batch, 'url'), ['method' => 'HEAD', 'timeout' => 6, 'max_bytes' => 2048]);
            foreach ($batch as $index => $link) {
                $result = $results[$index] ?? null;
                if (!$result instanceof FetchResult || !$result->ok || !in_array($result->status, [404, 410], true) || $confirmed >= 10) {
                    continue;
                }
                $confirmed++;
                $again = $this->fetcher->fetch($link['url'], ['timeout' => 8, 'max_bytes' => 200000]);
                if ($again->ok && in_array($again->status, [404, 410], true)) {
                    $broken[] = ['url' => $link['url'], 'from' => $link['from'], 'status' => $again->status];
                }
            }
        }

        return $broken;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array{url: string, from: string, status: int}> $broken
     * @param array<string, array{href: string, reason: string, pages: list<string>}> $malformed
     * @param list<string> $archives
     * @return list<Finding>
     */
    private function findings(array $rows, array $broken, array $malformed, array $archives, string $homeKey): array
    {
        $findings = [];
        $add = static function (string $title, string $severity, string $classification, string $evidence, string $explanation, string $recommendation) use (&$findings): void {
            $findings[] = new Finding($title, $severity, $classification, $evidence, $explanation, $recommendation, 'site');
        };
        $listUrls = static function (array $urls, int $max = 8): string {
            $urls = array_values(array_unique($urls));
            $text = implode("\n", array_map(static fn (string $u): string => '- ' . $u, array_slice($urls, 0, $max)));

            return $text . (count($urls) > $max ? "\n+ " . (count($urls) - $max) . ' outras' : '');
        };

        $errors = array_filter($rows, static fn (array $r): bool => $r['status'] >= 400);
        if ($errors !== []) {
            $add(
                'Páginas do sitemap que respondem com erro',
                'importante',
                'comprovado',
                count($errors) . " página(s) retornaram erro:\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ' (HTTP ' . $r['status'] . ')', $errors)),
                'URLs com erro no sitemap desperdiçam o rastreamento do Google e sinalizam site mal mantido.',
                'Corrija a página ou remova-a do sitemap. Se o conteúdo mudou de endereço, crie um redirecionamento 301 para a página correta.'
            );
        }

        $redirects = array_filter($rows, static fn (array $r): bool => $r['status'] >= 300 && $r['status'] < 400 && $r['in_sitemap']);
        if ($redirects !== []) {
            $add(
                'Páginas do sitemap que redirecionam',
                'melhoria',
                'comprovado',
                count($redirects) . " página(s) do sitemap redirecionam para outro endereço:\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ' → ' . ($r['location'] !== '' ? $r['location'] : '(sem destino)'), $redirects)),
                'O sitemap deve listar só URLs finais, que respondem 200.',
                'Remova essas URLs do sitemap (no Yoast, exclua o conteúdo do sitemap ou ajuste o redirecionamento) e mantenha apenas o endereço de destino.'
            );
        }

        $ok = array_filter($rows, static fn (array $r): bool => $r['html'] === true && UrlHelper::normalizeKey($r['url']) !== $homeKey);
        $indexable = array_filter($ok, static fn (array $r): bool => !$r['noindex']);

        $noindexListed = array_filter($rows, static fn (array $r): bool => $r['html'] === true && $r['noindex'] && $r['in_sitemap']);
        if ($noindexListed !== []) {
            $add(
                'Páginas com noindex listadas no sitemap',
                'melhoria',
                'comprovado',
                count($noindexListed) . " página(s) pedem para não serem indexadas, mas estão no sitemap:\n" . $listUrls(array_column($noindexListed, 'url')),
                'O sitemap e o noindex dão sinais contraditórios ao Google.',
                'Se a página deve ficar fora do Google, remova-a do sitemap (ou exclua páginas de teste e duplicadas, com redirecionamento 301 se houver tráfego). Se deve ser indexada, remova o noindex.'
            );
        }

        $conflict = array_filter($indexable, static fn (array $r): bool => $r['in_sitemap'] && is_string($r['canonical']) && $r['canonical'] !== '' && UrlHelper::normalizeKey($r['canonical']) !== UrlHelper::normalizeKey($r['url']));
        if ($conflict !== []) {
            $add(
                'Páginas do sitemap com canônico apontando para outra URL',
                'melhoria',
                'comprovado',
                count($conflict) . " página(s):\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ' → canônico ' . $r['canonical'], $conflict)),
                'Uma página no sitemap deveria ser a própria versão canônica.',
                'Deixe cada página com canônico apontando para ela mesma, ou remova do sitemap as que são cópias.'
            );
        }

        $noTitle = array_filter($indexable, static fn (array $r): bool => $r['title'] === '');
        if ($noTitle !== []) {
            $add('Páginas sem title', 'importante', 'comprovado', count($noTitle) . " página(s) sem <title>:\n" . $listUrls(array_column($noTitle, 'url')), 'Sem title o Google escolhe um texto por conta própria.', 'Defina um title único e descritivo em cada uma.');
        }
        $titleMin = (int) Rules::get('title.min', 30);
        $titleMax = (int) Rules::get('title.max', 65);
        $longTitle = array_filter($indexable, static fn (array $r): bool => mb_strlen($r['title']) > $titleMax);
        if ($longTitle !== []) {
            $add('Títulos acima de ' . $titleMax . ' caracteres', 'melhoria', 'recomendacao', count($longTitle) . ' página(s) com title acima de ' . $titleMax . " caracteres:\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ' (' . mb_strlen($r['title']) . ' caracteres): ' . Text::excerpt($r['title'], 90), $longTitle)), 'O Google costuma cortar títulos longos no resultado da busca. Títulos de até ' . $titleMax . ' caracteres não são contados.', 'Reduza cada title para no máximo ' . $titleMax . ' caracteres, mantendo a palavra principal no início.');
        }
        $shortTitle = array_filter($indexable, static fn (array $r): bool => $r['title'] !== '' && mb_strlen($r['title']) < $titleMin);
        if ($shortTitle !== []) {
            $add('Títulos abaixo de ' . $titleMin . ' caracteres', 'melhoria', 'recomendacao', count($shortTitle) . ' página(s) com title abaixo de ' . $titleMin . " caracteres:\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ' (' . mb_strlen($r['title']) . ' caracteres): ' . Text::excerpt($r['title'], 90), $shortTitle)), 'Títulos muito curtos costumam ser vagos e desperdiçam espaço no resultado da busca.', 'Amplie cada title para entre ' . $titleMin . ' e ' . $titleMax . ' caracteres, descrevendo a página com a palavra principal no início.');
        }
        $dashTitle = array_filter($indexable, static fn (array $r): bool => $r['title'] !== '' && preg_match('/[:|\-–—]\s*$/u', $r['title']) === 1);
        if ($dashTitle !== []) {
            $add('Títulos que terminam em separador', 'melhoria', 'comprovado', count($dashTitle) . " página(s):\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ': ' . Text::excerpt($r['title'], 90), $dashTitle)), 'O título termina com ":", "-" ou "|", o que indica texto incompleto.', 'Complete ou remova o separador no fim de cada title.');
        }
        $dupTitles = $this->duplicates($indexable, 'title');
        if ($dupTitles !== []) {
            $add('Títulos repetidos entre páginas', 'importante', 'comprovado', $this->groups($dupTitles), 'Páginas diferentes com o mesmo title competem entre si.', 'Escreva um title exclusivo para cada página.');
        }

        $noDescription = array_filter($indexable, static fn (array $r): bool => $r['description'] === '');
        if ($noDescription !== []) {
            $add('Páginas sem meta description', 'melhoria', 'recomendacao', count($noDescription) . " página(s):\n" . $listUrls(array_column($noDescription, 'url')), 'O Google pode gerar o resumo sozinho, mas uma descrição específica melhora o resultado na busca.', 'Escreva uma meta description de 50 a 170 caracteres, única para cada página.');
        }
        $descMin = (int) Rules::get('description.min', 50);
        $descMax = (int) Rules::get('description.max', 170);
        $oddDescription = array_filter($indexable, static fn (array $r): bool => $r['description'] !== '' && (mb_strlen($r['description']) < $descMin || mb_strlen($r['description']) > $descMax));
        if ($oddDescription !== []) {
            $add('Meta descriptions fora da faixa de ' . $descMin . ' a ' . $descMax . ' caracteres', 'melhoria', 'recomendacao', count($oddDescription) . " página(s):\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ' (' . mb_strlen($r['description']) . ' caracteres)', $oddDescription)), 'Descrições muito curtas dizem pouco e as muito longas são cortadas no resultado da busca.', 'Reescreva cada meta description para ficar entre ' . $descMin . ' e ' . $descMax . ' caracteres.');
        }
        $dupDescriptions = $this->duplicates($indexable, 'description');
        if ($dupDescriptions !== []) {
            $add('Meta descriptions repetidas entre páginas', 'melhoria', 'comprovado', $this->groups($dupDescriptions), 'Descrições iguais em páginas diferentes não ajudam o leitor a escolher.', 'Escreva uma meta description exclusiva para cada página.');
        }

        $noH1 = array_filter($indexable, static fn (array $r): bool => $r['h1'] === 0);
        if ($noH1 !== []) {
            $add('Páginas sem H1', 'melhoria', 'recomendacao', count($noH1) . " página(s):\n" . $listUrls(array_column($noH1, 'url')), 'O H1 é o título visível que identifica o assunto da página.', 'Inclua um único H1 que descreva o assunto principal, com a palavra-chave da página.');
        }
        $manyH1 = array_filter($indexable, static fn (array $r): bool => $r['h1'] > 1);
        if ($manyH1 !== []) {
            $add('Páginas com mais de um H1', 'melhoria', 'comprovado', count($manyH1) . " página(s):\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ' (' . $r['h1'] . ' H1)', $manyH1)), 'Mais de um H1 confunde a estrutura da página.', 'Mantenha um único H1 e transforme os demais em H2 ou H3.');
        }

        $noAlt = array_filter($ok, static fn (array $r): bool => $r['no_alt'] > 0);
        if ($noAlt !== []) {
            [$count, $imageLines] = $this->imageLines($noAlt, 'no_alt_srcs');
            $add(
                'Imagens sem atributo alt nas páginas do site',
                'importante',
                'comprovado',
                $count . ' arquivo(s) de imagem sem alt, em ' . count($noAlt) . " página(s):\n" . $imageLines,
                'Imagens sem alt perdem acessibilidade e contexto para o Google. Quando a mesma imagem aparece em várias páginas (logo, ícone), basta corrigi-la uma vez no modelo.',
                'Inclua alt descrevendo cada imagem de conteúdo (corrija no modelo/cabeçalho/rodapé quando for um elemento repetido). Ícones e imagens decorativas recebem alt vazio (alt="").'
            );
        }

        $emptyAlt = array_filter($ok, static fn (array $r): bool => $r['empty_alt'] > 0);
        if ($emptyAlt !== []) {
            [$count, $imageLines] = $this->imageLines($emptyAlt, 'empty_alt_srcs');
            $add(
                'Imagens com alt vazio nas páginas do site',
                'melhoria',
                'recomendacao',
                $count . ' arquivo(s) de imagem com alt="" sem marcação de decorativa, em ' . count($emptyAlt) . " página(s):\n" . $imageLines,
                'Alt vazio é correto em imagem decorativa, mas imagens que mostram conteúdo (foto, equipe, selo, banner) ficam sem descrição para leitores de tela e para o Google.',
                'Revise cada imagem: se mostra conteúdo, escreva um alt curto e descritivo; se é só enfeite (ícone, linha, fundo), mantenha alt="" e acrescente aria-hidden="true" ou role="presentation".'
            );
        }

        $testPages = array_filter($rows, static fn (array $r): bool => $r['status'] === 200 && preg_match('#/(?:home\d*|teste[\w-]*|[\w-]*-teste|copia[\w-]*|[\w-]*-copia|test|demo|rascunho)/?$#i', (string) parse_url($r['url'], PHP_URL_PATH)) === 1);
        if ($testPages !== []) {
            $add(
                'Possíveis páginas de teste ou cópia publicadas',
                'melhoria',
                'recomendacao',
                count($testPages) . " página(s) com endereço típico de teste ou cópia:\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ($r['noindex'] ? ' (noindex)' : ' (indexável)') . ($r['in_sitemap'] ? ' (no sitemap)' : ''), $testPages)),
                'Cópias da página inicial e páginas de teste abertas ao Google geram conteúdo duplicado.',
                'Confirme que a página não é destino de anúncio nem de link externo; então exclua e redirecione (301) para a página oficial, ou volte para rascunho.'
            );
        }

        $thin = array_filter($indexable, static fn (array $r): bool => $r['words'] > 0 && $r['words'] < 250);
        if ($thin !== []) {
            $add('Páginas com pouco texto', 'melhoria', 'recomendacao', count($thin) . " página(s) com menos de 250 palavras de conteúdo:\n" . $listUrls(array_map(static fn (array $r): string => $r['url'] . ' (' . $r['words'] . ' palavras)', $thin)), 'Páginas muito curtas têm pouco para o Google entender e ranquear.', 'Amplie o conteúdo das páginas que vendem um serviço, com informação útil e específica (sem texto repetido).');
        }

        if ($broken !== []) {
            $add('Links internos quebrados (404)', 'importante', 'comprovado', count($broken) . " link(s) apontam para páginas que não existem:\n" . $listUrls(array_map(static fn (array $b): string => $b['url'] . ' (na página ' . $b['from'] . ')', $broken)), 'Links quebrados prejudicam a navegação e o rastreamento.', 'Aponte cada link para a página correta (ou crie redirecionamento 301 do endereço antigo).');
        }
        if ($malformed !== []) {
            $items = array_values($malformed);
            usort($items, static fn (array $a, array $b): int => count($b['pages']) <=> count($a['pages']));
            $add(
                'Links com endereço malformado',
                'melhoria',
                'comprovado',
                count($items) . " endereço(s) diferente(s):\n" . $listUrls(array_map(static fn (array $m): string => '"' . $m['href'] . '" — ' . $m['reason'] . ' (em ' . count($m['pages']) . ' página(s), por exemplo ' . $m['pages'][0] . ')', $items), 10),
                'Endereços com espaço, barras duplicadas, telefone com espaços ou e-mail escrito como link http podem falhar ou gerar erro. Costumam estar no cabeçalho ou no rodapé e se repetem em todas as páginas.',
                'Corrija o endereço de cada link uma vez no modelo (cabeçalho, rodapé, menu): sem espaços, telefone no formato tel:+55DDDNUMERO e e-mail como mailto:endereco@dominio.'
            );
        }
        if ($archives !== []) {
            $add('Arquivos de tag, autor ou categoria no sitemap', 'melhoria', 'recomendacao', count($archives) . " item(ns):\n" . $listUrls($archives), 'Esses arquivos repetem os mesmos artigos do blog e dividem a relevância.', 'Marque os arquivos de tag e de autor extras como noindex e remova-os do sitemap (no Yoast: Aparência de pesquisa). Mantenha só o que tem tráfego e conteúdo próprio.');
        }

        return $findings;
    }

    /**
     * Agrupa por arquivo de imagem: um logo ou ícone se repete em todas as páginas.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{0: int, 1: string} total de arquivos distintos e as linhas da evidência
     */
    private function imageLines(array $rows, string $key): array
    {
        $bySrc = [];
        foreach ($rows as $row) {
            foreach (array_unique($row[$key]) as $src) {
                $bySrc[$src][] = (string) $row['url'];
            }
        }
        uasort($bySrc, static fn (array $a, array $b): int => count($b) <=> count($a));
        $lines = [];
        foreach (array_slice($bySrc, 0, 10, true) as $src => $pages) {
            $lines[] = '- ' . Text::excerpt((string) $src, 160) . ' (em ' . count($pages) . ' página(s)' . (count($pages) <= 2 ? ': ' . implode(', ', $pages) : '') . ')';
        }
        if (count($bySrc) > 10) {
            $lines[] = '+ ' . (count($bySrc) - 10) . ' outras imagens';
        }

        return [count($bySrc), implode("\n", $lines)];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, list<string>>
     */
    private function duplicates(array $rows, string $field): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $value = Text::lower(Text::normalizeSpace((string) $row[$field]));
            if ($value === '') {
                continue;
            }
            $groups[$value][] = (string) $row['url'];
        }

        return array_filter($groups, static fn (array $urls): bool => count($urls) > 1);
    }

    /** @param array<string, list<string>> $groups */
    private function groups(array $groups): string
    {
        $lines = [];
        foreach (array_slice($groups, 0, 5, true) as $text => $urls) {
            $lines[] = '"' . Text::excerpt($text, 80) . '" em: ' . implode(', ', array_slice($urls, 0, 4)) . (count($urls) > 4 ? ' (+' . (count($urls) - 4) . ')' : '');
        }

        return implode("\n", $lines);
    }
}
