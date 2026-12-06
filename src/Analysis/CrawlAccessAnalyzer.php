<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Http\FetchResult;
use VitSeo\Http\PageFetcher;
use VitSeo\Support\HtmlParser;
use VitSeo\Support\RobotsParser;
use VitSeo\Support\Text;
use VitSeo\Support\UrlHelper;

/**
 * Avalia se o site bloqueia os buscadores: robots.txt (site inteiro, esta página, CSS/JS), noindex/none,
 * WordPress com "Desencorajar mecanismos de busca" e respostas diferentes para Googlebot e Bingbot.
 */
final class CrawlAccessAnalyzer
{
    private const BOTS = [
        'Googlebot' => ['googlebot', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
        'Bingbot' => ['bingbot', 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)'],
    ];

    private const CHALLENGE = '/just a moment|cf-browser-verification|challenge-platform|attention required|access denied|enable javascript and cookies|are you a robot|captcha/i';

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly PageFetcher $fetcher,
        private readonly array $config,
    ) {
    }

    /**
     * @return array{findings: list<Finding>, data: array<string, mixed>}
     */
    public function analyze(HtmlParser $page, FetchResult $fetch): array
    {
        $findings = [];
        $rows = [];
        $blocked = false;
        $attention = false;
        $add = static function (string $title, string $severity, string $classification, string $evidence, string $explanation, string $recommendation) use (&$findings): void {
            $findings[] = new Finding($title, $severity, $classification, $evidence, $explanation, $recommendation, 'indexacao');
        };

        $origin = UrlHelper::origin($fetch->finalUrl) ?? '';
        $path = (string) (parse_url($fetch->finalUrl, PHP_URL_PATH) ?: '/');
        $query = parse_url($fetch->finalUrl, PHP_URL_QUERY);
        $target = $path . (is_string($query) && $query !== '' ? '?' . $query : '');

        // robots.txt
        $robots = $this->fetcher->fetch($origin . '/robots.txt', [
            'timeout' => (int) ($this->config['aux_timeout'] ?? 8),
            'max_bytes' => (int) ($this->config['aux_max_bytes'] ?? 400000),
        ]);
        if (!$robots->ok) {
            $rows[] = ['label' => 'robots.txt', 'status' => 'info', 'detail' => 'Não foi possível consultar: ' . $robots->message];
        } elseif ($robots->status >= 500) {
            $attention = true;
            $rows[] = ['label' => 'robots.txt', 'status' => 'atencao', 'detail' => 'HTTP ' . $robots->status . ' (erro do servidor)'];
            $add(
                'robots.txt responde com erro do servidor',
                'importante',
                'comprovado',
                $origin . '/robots.txt retornou HTTP ' . $robots->status . '.',
                'Quando o robots.txt falha com erro 5xx, o Google pode suspender o rastreamento do site inteiro até o arquivo voltar a responder.',
                'Faça o /robots.txt responder HTTP 200 com um arquivo válido (verifique plugin de SEO, regra de servidor ou cache que esteja quebrando a URL).'
            );
        } elseif ($robots->status !== 200 || preg_match('/<\s*(html|body|head)\b/i', substr($robots->body, 0, 1000)) === 1) {
            $rows[] = ['label' => 'robots.txt', 'status' => 'ok', 'detail' => 'Não encontrado: sem robots.txt, nada é bloqueado por ele.'];
        } else {
            $groups = RobotsParser::parse($robots->body)['groups'];
            $google = $this->evaluate($groups, 'googlebot', $target);
            $bing = $this->evaluate($groups, 'bingbot', $target);
            $everyone = $this->evaluate($groups, '*', $target);

            $siteBlocked = array_filter(['Google' => $google, 'Bing' => $bing], static fn (array $r): bool => $r['root_blocked']);
            $pageBlocked = array_filter(['Google' => $google, 'Bing' => $bing], static fn (array $r): bool => $r['page_blocked'] && !$r['root_blocked']);
            if ($siteBlocked !== []) {
                $blocked = true;
                $who = implode(' e ', array_keys($siteBlocked));
                $first = reset($siteBlocked);
                $rows[] = ['label' => 'robots.txt', 'status' => 'problema', 'detail' => 'Bloqueia o site inteiro para ' . $who . ' (' . $first['root_rule'] . ')'];
                $add(
                    'robots.txt bloqueia o site inteiro para buscadores',
                    isset($siteBlocked['Google']) ? 'critico' : 'importante',
                    'comprovado',
                    'Bloqueado para: ' . $who . '. Regra: ' . $first['root_rule'] . ' (grupo User-agent: ' . $first['agent'] . ').',
                    'Com essa regra os buscadores não rastreiam nenhuma página e o site some dos resultados.',
                    'Remova "Disallow: /" do grupo indicado. Se for WordPress, desmarque Configurações > Leitura > "Desencorajar mecanismos de busca de indexar este site". Se o bloqueio é de um ambiente de teste, ele deve ser removido antes da publicação.'
                );
            } elseif ($pageBlocked !== []) {
                $blocked = true;
                $first = reset($pageBlocked);
                $rows[] = ['label' => 'robots.txt', 'status' => 'problema', 'detail' => 'Bloqueia esta página (' . $first['page_rule'] . ')'];
                $add(
                    'robots.txt bloqueia esta página para buscadores',
                    'critico',
                    'comprovado',
                    'A URL ' . $target . ' casa com a regra ' . $first['page_rule'] . ' (grupo User-agent: ' . $first['agent'] . ').',
                    'Página bloqueada no robots.txt não é rastreada e pode aparecer sem descrição ou nem aparecer.',
                    'Remova ou restrinja a regra ' . $first['page_rule'] . ' para que esta URL possa ser rastreada.'
                );
            }

            $resources = $this->resourceRules($google['group'] ?? $everyone['group'] ?? []);
            if ($resources !== []) {
                $attention = true;
                $add(
                    'robots.txt bloqueia arquivos que o Google usa para exibir a página',
                    'melhoria',
                    'comprovado',
                    "Regras Disallow encontradas:\n" . implode("\n", array_map(static fn (string $r): string => '- ' . $r, $resources)),
                    'O Google precisa carregar CSS, JavaScript e imagens para entender a página como o visitante vê. Bloqueá-los pode prejudicar a avaliação do layout e do mobile.',
                    'Remova essas regras Disallow ou acrescente Allow para os arquivos de CSS, JS e imagens usados pelo tema.'
                );
            }
            if ($siteBlocked === [] && $pageBlocked === []) {
                $rows[] = ['label' => 'robots.txt', 'status' => $resources !== [] ? 'atencao' : 'ok', 'detail' => $resources !== [] ? 'Não bloqueia a página, mas bloqueia ' . count($resources) . ' regra(s) de arquivos de renderização' : 'Não bloqueia esta página para Googlebot e Bingbot'];
            }
        }

        // noindex / none / nofollow (meta e header)
        $meta = implode('; ', array_merge($page->metasByName('robots'), $page->metasByName('googlebot'), $page->metasByName('bingbot')));
        $header = $fetch->header('x-robots-tag');
        $directives = Text::lower($meta . ' ' . $header);
        $hasNoindex = (bool) preg_match('/(?:^|[\s,;=:])noindex(?:$|[\s,;=])/', $directives);
        $hasNone = (bool) preg_match('/(?:^|[\s,;=:])none(?:$|[\s,;=])/', $directives);
        $hasNofollow = (bool) preg_match('/(?:^|[\s,;=:])nofollow(?:$|[\s,;=])/', $directives);
        $isWordPress = str_contains($fetch->body, '/wp-content/') || str_contains($fetch->body, '/wp-includes/');

        if ($hasNoindex || $hasNone) {
            $blocked = true;
            $rows[] = ['label' => 'Meta robots / X-Robots-Tag', 'status' => 'problema', 'detail' => 'Pede para não indexar: ' . trim($meta . ' ' . $header)];
            if ($hasNone && !$hasNoindex) {
                $add('A página declara "none" (equivale a noindex + nofollow)', 'importante', 'comprovado', 'Meta robots: ' . ($meta !== '' ? $meta : 'não declarada') . '. X-Robots-Tag: ' . ($header !== '' ? $header : 'não declarado') . '.', 'O valor "none" faz os buscadores não indexarem a página nem seguirem os links dela.', 'Remova o "none" se a página deve aparecer no Google.');
            }
            if ($isWordPress && $hasNoindex && $hasNofollow) {
                $add(
                    'WordPress possivelmente com "Desencorajar mecanismos de busca" ativo',
                    'importante',
                    'risco_potencial',
                    'A página declara noindex e nofollow e o HTML é de WordPress. Meta robots: ' . ($meta !== '' ? $meta : 'não declarada') . '.',
                    'Essa combinação é a que o WordPress aplica a todo o site quando a opção de desencorajar buscadores está marcada (comum em sites que vieram de um ambiente de teste).',
                    'Em Configurações > Leitura, desmarque "Desencorajar mecanismos de busca de indexar este site" e confira o plugin de SEO (Yoast: Aparência de pesquisa).'
                );
            }
        } elseif ($hasNofollow) {
            $attention = true;
            $rows[] = ['label' => 'Meta robots / X-Robots-Tag', 'status' => 'atencao', 'detail' => 'Indexável, mas pede nofollow: ' . trim($meta . ' ' . $header)];
            $add('A página pede nofollow para todos os links', 'melhoria', 'comprovado', 'Meta robots: ' . ($meta !== '' ? $meta : 'não declarada') . '. X-Robots-Tag: ' . ($header !== '' ? $header : 'não declarado') . '.', 'O nofollow na página inteira impede que os buscadores sigam os links, inclusive os internos.', 'Remova o nofollow da meta robots, a menos que seja intencional.');
        } else {
            $rows[] = ['label' => 'Meta robots / X-Robots-Tag', 'status' => 'ok', 'detail' => $meta !== '' || $header !== '' ? 'Sem noindex: ' . trim($meta . ' ' . $header) : 'Não declarados: a página é indexável por padrão'];
        }

        // Resposta ao Googlebot e Bingbot (User-Agent declarado; o Google verifica o bot real por IP)
        $botResults = [];
        if ($fetch->status === 200) {
            foreach (self::BOTS as $name => [$token, $agent]) {
                $botFetch = $this->fetcher->fetch($fetch->finalUrl, ['user_agent' => $agent, 'timeout' => 10, 'max_bytes' => 300000]);
                $challenge = $botFetch->ok && preg_match(self::CHALLENGE, substr($botFetch->body, 0, 6000)) === 1 && ($botFetch->status !== 200 || preg_match('/<title>[^<]*(?:just a moment|attention required|access denied)/i', $botFetch->body) === 1);
                $isBlocked = !$botFetch->ok ? in_array($botFetch->errorCode, ['timeout', 'network'], true) : (in_array($botFetch->status, [401, 403, 406, 429, 503], true) || $challenge);
                $botResults[$name] = ['status' => $botFetch->ok ? $botFetch->status : 0, 'blocked' => $isBlocked, 'challenge' => $challenge, 'message' => $botFetch->message];
                $rows[] = [
                    'label' => 'Resposta ao ' . $name,
                    'status' => $isBlocked ? 'atencao' : 'ok',
                    'detail' => $botFetch->ok ? 'HTTP ' . $botFetch->status . ($challenge ? ' (página de verificação)' : '') : 'Sem resposta: ' . $botFetch->message,
                ];
            }
            $blockedBots = array_filter($botResults, static fn (array $r): bool => $r['blocked']);
            if ($blockedBots !== []) {
                $attention = true;
                $lines = [];
                foreach ($blockedBots as $name => $r) {
                    $lines[] = '- ' . $name . ': ' . ($r['status'] > 0 ? 'HTTP ' . $r['status'] : 'sem resposta') . ($r['challenge'] ? ' com página de verificação' : '');
                }
                $add(
                    'O servidor bloqueia ou desafia o User-Agent de buscadores',
                    isset($blockedBots['Googlebot']) ? 'importante' : 'melhoria',
                    'risco_potencial',
                    'Navegador normal: HTTP ' . $fetch->status . ".\n" . implode("\n", $lines),
                    'O site responde diferente quando a visita se identifica como buscador. É um indício, não uma prova: firewalls e plugins de segurança costumam barrar quem só finge ser o Googlebot, e o Google real pode passar por verificação de IP.',
                    'Confira no firewall (Cloudflare, Wordfence, regras do servidor) se os bots verificados de Google e Bing estão liberados. Não libere apenas por User-Agent, que é falsificável: use a verificação de bots do próprio serviço ou a lista de IPs oficiais. Valide no Search Console (Inspeção de URL > Testar URL ao vivo).'
                );
            }
        } else {
            $rows[] = ['label' => 'Resposta ao Googlebot e Bingbot', 'status' => 'info', 'detail' => 'Não testada: a página já responde HTTP ' . $fetch->status . ' ao acesso normal.'];
        }

        $verdict = $blocked ? 'bloqueado' : ($attention ? 'atencao' : 'ok');

        return [
            'findings' => $findings,
            'data' => [
                'verdict' => $verdict,
                'summary' => match ($verdict) {
                    'bloqueado' => 'Foi encontrado bloqueio a buscadores.',
                    'atencao' => 'Não há bloqueio direto, mas há pontos de atenção.',
                    default => 'Nenhum bloqueio a buscadores foi encontrado.',
                },
                'rows' => $rows,
            ],
        ];
    }

    /**
     * Regras do grupo mais específico para o agente (como o Google faz) e resultado para a URL analisada.
     *
     * @param list<array{agents: list<string>, disallow: list<string>, allow: list<string>}> $groups
     * @return array{group: array{disallow: list<string>, allow: list<string>}|null, agent: string, root_blocked: bool, root_rule: string, page_blocked: bool, page_rule: string}
     */
    private function evaluate(array $groups, string $token, string $target): array
    {
        $best = -1;
        $selected = [];
        $agentLabel = '*';
        foreach ($groups as $group) {
            foreach ($group['agents'] as $agent) {
                $name = strtolower($agent);
                $score = $name === '*' ? 0 : ($name === $token && $token !== '*' ? strlen($name) : -1);
                if ($score < 0) {
                    continue;
                }
                if ($score > $best) {
                    $best = $score;
                    $selected = [];
                    $agentLabel = $agent;
                }
                if ($score === $best) {
                    $selected[] = $group;
                }
            }
        }
        $merged = ['disallow' => [], 'allow' => []];
        foreach ($selected as $group) {
            $merged['disallow'] = array_merge($merged['disallow'], $group['disallow']);
            $merged['allow'] = array_merge($merged['allow'], $group['allow']);
        }
        if ($selected === []) {
            return ['group' => null, 'agent' => '*', 'root_blocked' => false, 'root_rule' => '', 'page_blocked' => false, 'page_rule' => ''];
        }

        [$rootAllowed, $rootRule] = $this->allowed($merged, '/');
        [$pageAllowed, $pageRule] = $this->allowed($merged, $target);

        return [
            'group' => $merged,
            'agent' => $agentLabel,
            'root_blocked' => !$rootAllowed && in_array($rootRule, ['/', '/*'], true),
            'root_rule' => 'Disallow: ' . $rootRule,
            'page_blocked' => !$pageAllowed,
            'page_rule' => 'Disallow: ' . $pageRule,
        ];
    }

    /**
     * Regra mais longa vence; em empate, Allow vence.
     *
     * @param array{disallow: list<string>, allow: list<string>} $rules
     * @return array{0: bool, 1: string}
     */
    private function allowed(array $rules, string $path): array
    {
        $bestLength = -1;
        $allowed = true;
        $matched = '';
        foreach (['disallow' => false, 'allow' => true] as $kind => $isAllow) {
            foreach ($rules[$kind] as $pattern) {
                if ($pattern === '') {
                    continue;
                }
                if (!$this->matches($pattern, $path)) {
                    continue;
                }
                $length = strlen(str_replace('*', '', $pattern));
                if ($length > $bestLength || ($length === $bestLength && $isAllow)) {
                    $bestLength = $length;
                    $allowed = $isAllow;
                    $matched = $pattern;
                }
            }
        }

        return [$allowed, $matched];
    }

    private function matches(string $pattern, string $path): bool
    {
        $regex = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($pattern, '#')) . '#';

        return preg_match($regex, $path) === 1;
    }

    /**
     * @param array{disallow: list<string>, allow: list<string>}|array<empty> $group
     * @return list<string>
     */
    private function resourceRules(array $group): array
    {
        $found = [];
        foreach ((array) ($group['disallow'] ?? []) as $rule) {
            if (preg_match('#^/?(?:wp-content|wp-includes|assets|static|css|js|images?|img|media|uploads|fonts)\b|\*\.(?:css|js)\b#i', $rule) === 1) {
                $found[] = 'Disallow: ' . $rule;
            }
        }

        return array_values(array_unique($found));
    }
}
