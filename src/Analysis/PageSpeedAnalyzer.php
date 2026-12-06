<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Http\FetchResult;
use VitSeo\Http\PageFetcher;
use VitSeo\Support\Rules;
use VitSeo\Support\Text;

/**
 * Consulta a API do PageSpeed Insights (Lighthouse, celular) e converte os itens reprovados em achados.
 * Os números vêm do laboratório do Google, não do navegador do visitante, exceto o bloco de dados reais (CrUX).
 */
final class PageSpeedAnalyzer
{
    private const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
    private const MAX_FINDINGS = 12;

    /** Itens que dependem de servidor, hospedagem ou terceiros: aparecem na aba, mas não no prompt. */
    private const NOT_FIXABLE_IN_CODE = ['server-response-time', 'uses-http2', 'uses-text-compression', 'uses-long-cache-ttl', 'redirects', 'cache-insight', 'document-latency-insight'];

    private const METRICS = [
        'first-contentful-paint' => ['FCP', 'Primeira renderização de conteúdo (FCP)', 'Reduza o CSS e o JavaScript que bloqueiam a renderização e carregue fontes com font-display: swap.'],
        'largest-contentful-paint' => ['LCP', 'Maior elemento visível (LCP)', 'Otimize o maior elemento da tela (em geral a imagem principal): comprima, use WebP/AVIF, dimensione corretamente, adicione fetchpriority="high" e não use loading="lazy" nele.'],
        'total-blocking-time' => ['TBT', 'Tempo total de bloqueio (TBT)', 'Reduza e adie JavaScript: remova scripts e plugins que não são usados, use defer/async e carregue terceiros (chat, pixels, mapas) só depois da interação.'],
        'cumulative-layout-shift' => ['CLS', 'Mudança cumulativa de layout (CLS)', 'Declare width e height nas imagens e vídeos, reserve espaço para banners e anúncios e evite inserir conteúdo acima do que já está na tela.'],
        'speed-index' => ['SI', 'Speed Index', 'Priorize o conteúdo da parte superior da página e reduza CSS e JavaScript de carregamento inicial.'],
    ];

    /** Rede de segurança: a API nem sempre traduz os itens novos (insights) para o português. */
    private const TITLES_PT = [
        'render-blocking-resources' => 'Eliminar recursos que bloqueiam a renderização',
        'render-blocking-insight' => 'Eliminar solicitações que bloqueiam a renderização',
        'unused-css-rules' => 'Reduzir CSS não usado',
        'unused-javascript' => 'Reduzir JavaScript não usado',
        'unminified-css' => 'Reduzir o tamanho do CSS',
        'unminified-javascript' => 'Reduzir o tamanho do JavaScript',
        'uses-optimized-images' => 'Codificar imagens com eficiência',
        'modern-image-formats' => 'Exibir imagens em formatos modernos',
        'uses-responsive-images' => 'Dimensionar as imagens corretamente',
        'image-delivery-insight' => 'Melhorar a entrega de imagens',
        'offscreen-images' => 'Adiar imagens fora da tela',
        'efficient-animated-content' => 'Usar vídeo em vez de GIF animado',
        'total-byte-weight' => 'Evitar cargas de rede enormes',
        'dom-size' => 'Evitar um tamanho excessivo de DOM',
        'dom-size-insight' => 'Evitar um tamanho excessivo de DOM',
        'font-display' => 'Exibição de fontes (font-display)',
        'font-display-insight' => 'Exibição de fontes (font-display)',
        'lcp-lazy-loaded' => 'Imagem principal (LCP) com carregamento lento',
        'prioritize-lcp-image' => 'Priorizar a imagem principal (LCP)',
        'lcp-discovery-insight' => 'Descoberta da solicitação do LCP',
        'unsized-images' => 'Imagens sem largura e altura',
        'layout-shifts' => 'Evitar mudanças de layout grandes',
        'cls-culprits-insight' => 'Causas das mudanças de layout',
        'third-party-summary' => 'Reduzir o impacto de código de terceiros',
        'third-parties-insight' => 'Reduzir o impacto de código de terceiros',
        'bootup-time' => 'Reduzir o tempo de execução do JavaScript',
        'mainthread-work-breakdown' => 'Minimizar o trabalho da thread principal',
        'duplicated-javascript' => 'Remover módulos JavaScript duplicados',
        'legacy-javascript' => 'Evitar JavaScript legado',
        'legacy-javascript-insight' => 'Evitar JavaScript legado',
        'duplicated-javascript-insight' => 'Remover módulos JavaScript duplicados',
        'forced-reflow-insight' => 'Evitar refluxo forçado (forced reflow)',
        'lcp-phases-insight' => 'Fases de carregamento do LCP',
        'viewport-insight' => 'Otimizar a viewport para dispositivos móveis',
        'network-dependency-tree-insight' => 'Árvore de dependência de rede',
        'critical-request-chains' => 'Evitar encadear solicitações críticas',
        'cache-insight' => 'Usar ciclos de vida de cache eficientes',
        'uses-long-cache-ttl' => 'Usar ciclos de vida de cache eficientes',
        'document-latency-insight' => 'Atraso na resposta do documento',
        'server-response-time' => 'Reduzir o tempo de resposta do servidor',
        'uses-text-compression' => 'Ativar compressão de texto',
        'uses-http2' => 'Usar HTTP/2',
        'redirects' => 'Evitar redirecionamentos de página',
    ];

    private const FIELD_ADVICE = [
        'LCP' => 'Otimize o maior elemento da tela (em geral a imagem principal): comprima, use WebP/AVIF, adicione fetchpriority="high" e não use loading="lazy" nele.',
        'INP' => 'Reduza JavaScript pesado e tarefas longas: remova scripts e plugins não usados e adie os de terceiros.',
        'CLS' => 'Declare width e height nas imagens e vídeos e reserve espaço para banners, anúncios e fontes web.',
        'FCP' => 'Reduza o CSS e o JavaScript que bloqueiam a renderização e use font-display: swap nas fontes.',
    ];

    private const GUIDANCE = [
        'render-blocking-resources' => 'Carregue o CSS e o JS que não são críticos com defer, async ou media, e mantenha inline só o CSS crítico da parte superior da página.',
        'render-blocking-insight' => 'Carregue o CSS e o JS que não são críticos com defer, async ou media, e mantenha inline só o CSS crítico da parte superior da página.',
        'unused-css-rules' => 'Remova o CSS não usado ou carregue-o só nas páginas em que é necessário.',
        'unused-javascript' => 'Remova ou adie o JavaScript não usado (plugins, bibliotecas e scripts de terceiros que a página não precisa).',
        'unminified-css' => 'Minifique os arquivos CSS.',
        'unminified-javascript' => 'Minifique os arquivos JavaScript.',
        'uses-optimized-images' => 'Comprima as imagens listadas sem perda visível de qualidade.',
        'modern-image-formats' => 'Converta as imagens listadas para WebP ou AVIF.',
        'uses-responsive-images' => 'Sirva imagens no tamanho exibido, com srcset e sizes, em vez de imagens maiores que o necessário.',
        'image-delivery-insight' => 'Comprima as imagens, converta para WebP/AVIF e sirva no tamanho exibido (srcset e sizes).',
        'offscreen-images' => 'Adicione loading="lazy" nas imagens abaixo da primeira tela (nunca na imagem principal).',
        'efficient-animated-content' => 'Troque GIFs animados por vídeo (MP4/WebM).',
        'total-byte-weight' => 'Reduza o peso total da página: imagens menores, menos scripts e fontes.',
        'dom-size' => 'Reduza a quantidade de elementos do HTML: simplifique o layout e evite aninhamento excessivo de contêineres.',
        'dom-size-insight' => 'Reduza a quantidade de elementos do HTML: simplifique o layout e evite aninhamento excessivo de contêineres.',
        'font-display' => 'Use font-display: swap nas fontes web para o texto aparecer imediatamente.',
        'font-display-insight' => 'Use font-display: swap nas fontes web para o texto aparecer imediatamente.',
        'lcp-lazy-loaded' => 'Remova loading="lazy" da imagem principal (LCP).',
        'prioritize-lcp-image' => 'Adicione fetchpriority="high" e pré-carregue a imagem principal (LCP).',
        'lcp-discovery-insight' => 'Faça a imagem principal (LCP) ser descoberta cedo: no HTML (não só no CSS/JS), com fetchpriority="high" e sem loading="lazy".',
        'unsized-images' => 'Declare width e height em todas as imagens.',
        'layout-shifts' => 'Corrija os elementos que mudam de posição durante o carregamento (reserve espaço, dimensione imagens e fontes).',
        'cls-culprits-insight' => 'Corrija os elementos que mudam de posição durante o carregamento (reserve espaço, dimensione imagens e fontes).',
        'third-party-summary' => 'Reduza ou adie scripts de terceiros (chat, pixels, mapas, vídeos embutidos). Carregue-os só após interação.',
        'third-parties-insight' => 'Reduza ou adie scripts de terceiros (chat, pixels, mapas, vídeos embutidos). Carregue-os só após interação.',
        'bootup-time' => 'Reduza o tempo de execução de JavaScript: remova scripts desnecessários e divida o que for pesado.',
        'mainthread-work-breakdown' => 'Reduza o trabalho da thread principal: menos JavaScript e menos CSS complexo no carregamento.',
        'duplicated-javascript' => 'Remova módulos JavaScript duplicados dos pacotes.',
        'legacy-javascript' => 'Não envie JavaScript transpilado para navegadores antigos sem necessidade.',
        'legacy-javascript-insight' => 'Não envie JavaScript transpilado para navegadores antigos sem necessidade (verifique scripts de tema e plugins desatualizados).',
        'duplicated-javascript-insight' => 'Remova módulos JavaScript duplicados dos pacotes.',
        'forced-reflow-insight' => 'Evite ler medidas de layout (offsetWidth, getBoundingClientRect) logo após alterar o DOM; agrupe leituras e escritas.',
        'lcp-phases-insight' => 'Reduza o tempo de cada fase do LCP: resposta do servidor, descoberta do recurso, download e renderização da imagem principal.',
        'network-dependency-tree-insight' => 'Reduza cadeias de requisições: pré-conecte (preconnect) às origens críticas e evite CSS/JS que carregam outros arquivos em sequência.',
        'critical-request-chains' => 'Reduza cadeias de requisições: pré-conecte (preconnect) às origens críticas e evite CSS/JS que carregam outros arquivos em sequência.',
        'cache-insight' => 'Defina cache longo para arquivos estáticos que não mudam.',
        'document-latency-insight' => 'Reduza o atraso da resposta do documento principal (cache de página, menos redirecionamentos).',
    ];

    /** @var array<string, array{label: string, url: string, bytes: int, how: string}> */
    private array $thirdParty = [];

    /** @var array<string, bool> */
    private array $contentCache = [];

    private int $contentFetches = 0;

    private string $siteHost = '';

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly PageFetcher $fetcher,
        private readonly array $config,
    ) {
    }

    /**
     * Roda o PageSpeed (várias vezes, em paralelo) e aplica a régua de config/rules.json.
     *
     * @return array{findings: list<Finding>, data: array<string, mixed>}
     */
    public function analyze(string $url): array
    {
        $this->siteHost = $this->bareHost($url);
        $this->thirdParty = [];
        $this->contentCache = [];
        $this->contentFetches = 0;

        $key = trim((string) ($this->config['pagespeed_key'] ?? ''));
        $query = ['url' => $url, 'strategy' => 'mobile', 'category' => 'performance', 'locale' => 'pt-BR'];
        if ($key !== '') {
            $query['key'] = $key;
        }
        $api = self::ENDPOINT . '?' . http_build_query($query);
        $options = [
            'method' => 'GET',
            'timeout' => (int) ($this->config['pagespeed_timeout'] ?? 75),
            'max_bytes' => (int) ($this->config['pagespeed_max_bytes'] ?? 8000000),
        ];

        $wanted = max(1, min(3, (int) Rules::get('speed.pagespeed_runs', 3)));
        $fetches = $wanted > 1
            ? $this->fetcher->fetchMany(array_fill(0, $wanted, $api), $options)
            : [$this->fetcher->fetch($api, $options)];

        $runs = [];
        $error = null;
        foreach ($fetches as $fetch) {
            $parsed = $this->parseRun($fetch);
            if (isset($parsed['error'])) {
                $error ??= $parsed['error'];
                continue;
            }
            $runs[] = $parsed;
        }
        if ($runs === []) {
            return $this->failed($error ?? 'O PageSpeed Insights não devolveu dados.');
        }

        usort($runs, static fn (array $a, array $b): int => $a['score'] <=> $b['score']);
        $base = $runs[intdiv(count($runs), 2)];
        $count = count($runs);
        $score = (int) $base['score'];

        $lab = [
            'lcp' => $this->median($this->numbers($runs, 'largest-contentful-paint')),
            'tbt' => $this->median($this->numbers($runs, 'total-blocking-time')),
            'cls' => $this->median($this->numbers($runs, 'cumulative-layout-shift')),
            'ttfb' => $this->median($this->numbers($runs, 'server-response-time')),
        ];
        $field = $this->field($base['json']['loadingExperience'] ?? null);

        $findings = [];
        $vitals = $this->vitals($lab, $field, $count, $findings);
        $this->ttfb($lab['ttfb'], $count, $findings);
        $metrics = $this->metricRows($base['audits'], $lab);

        $opportunities = $this->opportunities($base['performance'], $base['audits'], $vitals['lcp_ok']);
        foreach ($opportunities as $opportunity) {
            if ($opportunity['finding'] instanceof Finding) {
                $findings[] = $opportunity['finding'];
            }
        }

        if ($score < 90) {
            array_unshift($findings, new Finding(
                'Nota de desempenho no celular: ' . $score . '/100',
                'informativo',
                'informativo',
                'PageSpeed Insights (Lighthouse), celular, nota ' . $score . '/100 em ' . $url . ' (execução mediana de ' . $count . ").\nRelatório completo: https://pagespeed.web.dev/analysis?form_factor=mobile&url=" . rawurlencode($url),
                'A nota resume LCP, TBT, CLS, FCP e Speed Index medidos em laboratório e oscila entre execuções. Os alertas desta aba usam os limites de LCP, INP/TBT, CLS e TTFB, não a nota.',
                null,
                'velocidade'
            ));
        }

        $order = ['critico' => 0, 'importante' => 1, 'melhoria' => 2, 'informativo' => 3];
        usort($findings, static fn (Finding $a, Finding $b): int => ($order[$a->severity] ?? 9) <=> ($order[$b->severity] ?? 9));
        $findings = array_slice($findings, 0, self::MAX_FINDINGS + 1);

        $third = array_values($this->thirdParty);
        usort($third, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

        return [
            'findings' => $findings,
            'data' => [
                'available' => true,
                'error' => null,
                'url' => $url,
                'strategy' => 'mobile',
                'runs' => $count,
                'score' => $score,
                'tone' => $score >= 90 ? 'ok' : ($score >= 50 ? 'warn' : 'bad'),
                'metrics' => $metrics,
                'field' => $field['rows'] === [] ? null : $field['rows'],
                'third_party' => $third,
                'opportunities' => array_map(static fn (array $o): array => [
                    'title' => $o['title'],
                    'display' => $o['display'],
                    'savings_ms' => $o['savings_ms'],
                    'savings_bytes' => $o['savings_bytes'],
                    'fixable' => $o['fixable'],
                    'status' => $o['status'],
                ], $opportunities),
                'note' => 'Medição de laboratório do Google (Lighthouse) para o celular, mediana de ' . $count . ' execução(ões). Varia de uma execução para outra; quando existem, os dados reais de visitantes (CrUX) têm prioridade.',
            ],
        ];
    }

    /** @return array{findings: list<Finding>, data: array<string, mixed>} */
    private function failed(string $message): array
    {
        return ['findings' => [], 'data' => ['available' => false, 'error' => $message]];
    }

    /**
     * @return array{json: array<string, mixed>, audits: array<string, mixed>, performance: array<string, mixed>, score: int}|array{error: string}
     */
    private function parseRun(FetchResult $fetch): array
    {
        if (!$fetch->ok) {
            return ['error' => 'Não foi possível consultar o PageSpeed Insights: ' . $fetch->message];
        }
        $json = json_decode($fetch->body, true);
        if (!is_array($json)) {
            return ['error' => 'A resposta do PageSpeed Insights não pôde ser lida.'];
        }
        if ($fetch->status === 429) {
            return ['error' => 'O limite de uso da API do PageSpeed foi atingido. Configure uma chave gratuita em VITSEO_PAGESPEED_KEY (veja o README) e tente de novo.'];
        }
        if ($fetch->status !== 200 || isset($json['error'])) {
            $message = (string) ($json['error']['message'] ?? ('HTTP ' . $fetch->status));

            return ['error' => 'O PageSpeed Insights recusou a análise: ' . Text::excerpt($message, 220)];
        }
        $lighthouse = $json['lighthouseResult'] ?? null;
        $performance = is_array($lighthouse) ? ($lighthouse['categories']['performance'] ?? null) : null;
        if (!is_array($lighthouse) || !is_array($performance) || !is_numeric($performance['score'] ?? null)) {
            $reason = (string) ($lighthouse['runtimeError']['message'] ?? 'resposta sem nota de desempenho');

            return ['error' => 'O PageSpeed Insights não devolveu a nota: ' . Text::excerpt($reason, 220)];
        }

        return [
            'json' => $json,
            'audits' => is_array($lighthouse['audits'] ?? null) ? $lighthouse['audits'] : [],
            'performance' => $performance,
            'score' => (int) round(((float) $performance['score']) * 100),
        ];
    }

    /**
     * @param list<array<string, mixed>> $runs
     * @return list<float>
     */
    private function numbers(array $runs, string $auditId): array
    {
        $values = [];
        foreach ($runs as $run) {
            $value = $run['audits'][$auditId]['numericValue'] ?? null;
            if (is_numeric($value)) {
                $values[] = (float) $value;
            }
        }

        return $values;
    }

    /** @param list<float> $values */
    private function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    /** @param array<string, float|int> $thresholds */
    private function grade(float $value, array $thresholds): ?string
    {
        if (isset($thresholds['critico']) && $value > (float) $thresholds['critico']) {
            return 'critico';
        }
        if ($value > (float) $thresholds['importante']) {
            return 'importante';
        }
        if ($value > (float) $thresholds['ok']) {
            return 'melhoria';
        }

        return null;
    }

    private function format(float $value, string $unit): string
    {
        return match ($unit) {
            's' => number_format($value / 1000, 1, ',', '') . ' s',
            'cls' => number_format($value, 2, ',', ''),
            default => (string) (int) round($value) . ' ms',
        };
    }

    /**
     * Core Web Vitals: dado de campo (CrUX) tem prioridade sobre o laboratório.
     *
     * @param array<string, float|null> $lab
     * @param array{rows: list<array<string, string>>, lcp: ?float, inp: ?float, cls: ?float} $field
     * @param list<Finding> $findings
     * @return array{lcp_ok: bool}
     */
    private function vitals(array $lab, array $field, int $runs, array &$findings): array
    {
        $rules = (array) Rules::get('speed', []);
        $labSource = 'mediana de ' . $runs . ($runs === 1 ? ' execução' : ' execuções') . ' no celular (laboratório do Google)';
        $fieldSource = 'dados reais de visitantes (Chrome UX Report, p75, últimos 28 dias)';

        $lcp = $field['lcp'];
        $lcpSource = $fieldSource;
        if ($lcp === null) {
            $lcp = $lab['lcp'];
            $lcpSource = $labSource;
        }
        $checks = [['LCP', 'Maior elemento visível (LCP)', $lcp, $lcpSource, (array) $rules['lcp_ms'], 's', self::METRICS['largest-contentful-paint'][2]]];

        if ($field['inp'] !== null) {
            $checks[] = ['INP', 'Responsividade às interações (INP)', $field['inp'], $fieldSource, (array) $rules['inp_ms'], 'ms', self::FIELD_ADVICE['INP']];
        } else {
            $checks[] = ['TBT', 'Tempo total de bloqueio (TBT)', $lab['tbt'], $labSource, (array) $rules['tbt_ms'], 'ms', self::METRICS['total-blocking-time'][2]];
        }

        $cls = $field['cls'];
        $clsSource = $fieldSource;
        if ($cls === null) {
            $cls = $lab['cls'];
            $clsSource = $labSource;
        }
        $checks[] = ['CLS', 'Mudança cumulativa de layout (CLS)', $cls, $clsSource, (array) $rules['cls'], 'cls', self::METRICS['cumulative-layout-shift'][2]];

        foreach ($checks as [$short, $label, $value, $source, $thresholds, $unit, $advice]) {
            if ($value === null) {
                continue;
            }
            $severity = $this->grade((float) $value, $thresholds);
            if ($severity === null) {
                continue;
            }
            $shown = $this->format((float) $value, $unit);
            $findings[] = new Finding(
                $short . ($severity === 'critico' ? ' crítico' : ' acima do limite') . ' no celular (' . $shown . ')',
                $severity,
                'comprovado',
                $label . ': ' . $shown . ' — ' . $source . '. Faixa boa: até ' . $this->format((float) $thresholds['ok'], $unit) . '; acima de ' . $this->format((float) $thresholds['importante'], $unit) . ' é considerado ruim.',
                'Esta métrica entra nos Core Web Vitals e na experiência do visitante.',
                $advice,
                'velocidade'
            );
        }

        return ['lcp_ok' => $lcp !== null && (float) $lcp <= (float) ($rules['lcp_ms']['ok'] ?? 2500)];
    }

    /** @param list<Finding> $findings */
    private function ttfb(?float $ms, int $runs, array &$findings): void
    {
        if ($ms === null) {
            return;
        }
        $severity = $this->grade($ms, (array) Rules::get('speed.ttfb_ms', ['ok' => 800, 'importante' => 1800]));
        if ($severity === null) {
            return;
        }
        $findings[] = new Finding(
            'Tempo de resposta do servidor (TTFB) alto (' . $this->format($ms, 's') . ')',
            $severity,
            'comprovado',
            'Resposta do documento principal: ' . $this->format($ms, 's') . ' (mediana de ' . $runs . ' execução(ões) do PageSpeed no celular). Faixa boa: até ' . $this->format((float) Rules::get('speed.ttfb_ms.ok', 800), 's') . '.',
            'O visitante só vê algo depois que o servidor responde; um TTFB alto atrasa todo o resto.',
            'Ative cache de página (ex.: plugin de cache ou cache do servidor), reduza consultas e plugins pesados no carregamento e use CDN, se possível.',
            'velocidade'
        );
    }

    /**
     * @param array<string, mixed> $audits
     * @param array<string, float|null> $lab
     * @return list<array<string, mixed>>
     */
    private function metricRows(array $audits, array $lab): array
    {
        $rules = (array) Rules::get('speed', []);
        $tones = [
            'largest-contentful-paint' => [$lab['lcp'], (array) $rules['lcp_ms'], 's'],
            'total-blocking-time' => [$lab['tbt'], (array) $rules['tbt_ms'], 'ms'],
            'cumulative-layout-shift' => [$lab['cls'], (array) $rules['cls'], 'cls'],
        ];
        $rows = [];
        foreach (self::METRICS as $id => [$short, $label]) {
            $audit = $audits[$id] ?? null;
            if (!is_array($audit) || !is_numeric($audit['score'] ?? null)) {
                continue;
            }
            $score = (float) $audit['score'];
            $display = (string) ($audit['displayValue'] ?? '');
            $tone = $score >= 0.9 ? 'ok' : ($score >= 0.5 ? 'warn' : 'bad');
            if (isset($tones[$id]) && $tones[$id][0] !== null) {
                [$value, $thresholds, $unit] = $tones[$id];
                $grade = $this->grade((float) $value, $thresholds);
                $tone = $grade === null ? 'ok' : ($grade === 'melhoria' ? 'warn' : 'bad');
                $display = $this->format((float) $value, $unit);
            }
            $rows[] = ['id' => $id, 'short' => $short, 'label' => $label, 'value' => $display, 'tone' => $tone];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $performance
     * @param array<string, mixed> $audits
     * @return list<array<string, mixed>>
     */
    private function opportunities(array $performance, array $audits, bool $lcpOk): array
    {
        $rules = (array) Rules::get('speed', []);
        $infoOnly = (array) ($rules['info_only_audits'] ?? []);
        $layoutAudits = (array) ($rules['layout_review_audits'] ?? []);
        $found = [];

        foreach ((array) ($performance['auditRefs'] ?? []) as $ref) {
            $id = (string) ($ref['id'] ?? '');
            $group = (string) ($ref['group'] ?? '');
            if ($id === '' || isset(self::METRICS[$id]) || !in_array($group, ['load-opportunities', 'diagnostics', 'insights'], true)) {
                continue;
            }
            $audit = $audits[$id] ?? null;
            if (!is_array($audit) || !is_numeric($audit['score'] ?? null)) {
                continue;
            }
            if (!in_array((string) ($audit['scoreDisplayMode'] ?? ''), ['numeric', 'binary', 'metricSavings'], true)) {
                continue;
            }
            $score = (float) $audit['score'];
            if ($score >= 0.9) {
                continue;
            }

            $details = is_array($audit['details'] ?? null) ? $audit['details'] : [];
            $title = self::TITLES_PT[$id] ?? (string) ($audit['title'] ?? $id);
            $fixable = !in_array($id, self::NOT_FIXABLE_IN_CODE, true);

            $savingsMs = (float) ($details['overallSavingsMs'] ?? 0);
            foreach ((array) ($audit['metricSavings'] ?? []) as $value) {
                $savingsMs = max($savingsMs, is_numeric($value) ? (float) $value : 0.0);
            }
            $savingsBytes = (int) ($details['overallSavingsBytes'] ?? 0);

            $items = $id === 'mainthread-work-breakdown' ? [] : $this->collect($details);
            $own = [];
            $thirdCount = 0;
            $thirdAudit = in_array($id, ['third-party-summary', 'third-parties-insight'], true);
            foreach ($items as $item) {
                $kind = $item['entity'] ? 'url' : $this->thirdPartyKind($item['url']);
                if ($kind !== null || $thirdAudit) {
                    $thirdCount++;
                    $this->registerThirdParty($item, (string) ($kind ?? 'url'));
                    continue;
                }
                $own[] = $item;
            }

            $row = [
                'title' => $title,
                'display' => '',
                'savings_ms' => (int) round($savingsMs),
                'savings_bytes' => $savingsBytes,
                'fixable' => $fixable,
                'status' => 'abaixo do limite',
                'sort' => [$savingsMs, 1 - $score],
                'finding' => null,
            ];

            if ($thirdAudit || ($items !== [] && $own === [])) {
                $row['status'] = 'terceiros (informativo)';
                $found[] = $row;
                continue;
            }

            $ownBytes = (int) array_sum(array_column($own, 'wasted_bytes'));
            $ownMsItems = (float) array_sum(array_column($own, 'wasted_ms'));
            $maxEach = $own === [] ? 0 : (int) max(array_column($own, 'wasted_bytes'));
            $effectiveMs = $thirdCount > 0 ? $ownMsItems : $savingsMs;
            $row['savings_bytes'] = $thirdCount > 0 ? $ownBytes : $savingsBytes;
            $row['savings_ms'] = (int) round($effectiveMs);

            // Refluxo forçado só vale como alerta se apontar script próprio com tempo relevante.
            if ($id === 'forced-reflow-insight') {
                $reflow = $own === [] ? 0.0 : (float) max(array_column($own, 'wasted_ms'));
                if ($reflow >= (float) ($rules['forced_reflow_own_ms'] ?? 100)) {
                    $found[] = $this->withFinding($row, 'melhoria', $title, $id, $own, 0, $reflow, 0, $fixable, true, $lcpOk);
                    continue;
                }
                $row['status'] = 'informativo';
                $found[] = $row;
                continue;
            }

            if (in_array($id, $infoOnly, true) || $own === []) {
                $row['status'] = 'informativo';
                $found[] = $row;
                continue;
            }

            $severity = $this->opportunitySeverity($id, $ownBytes, $maxEach, $effectiveMs, $rules);
            if ($severity === null) {
                $found[] = $row;
                continue;
            }

            $display = $thirdCount > 0 ? '' : (string) ($audit['displayValue'] ?? '');
            if (preg_match('/^Est\s+savings/i', $display)) {
                $display = '';
            }
            $row['display'] = $display;
            $found[] = $this->withFinding(
                $row,
                $severity,
                $title,
                $id,
                $own,
                $ownBytes,
                $effectiveMs,
                $thirdCount,
                $fixable,
                in_array($id, $layoutAudits, true),
                $lcpOk,
                $this->plain((string) ($audit['description'] ?? ''))
            );
        }

        usort($found, static fn (array $a, array $b): int => $b['sort'] <=> $a['sort']);

        return $found;
    }

    /** @param array<string, mixed> $rules */
    private function opportunitySeverity(string $id, int $ownBytes, int $maxEach, float $ms, array $rules): ?string
    {
        $best = 0;

        $ownKb = (array) ($rules['own_script_kb'] ?? ['melhoria' => 50, 'importante' => 150]);
        if (in_array($id, ['unused-javascript', 'legacy-javascript', 'legacy-javascript-insight', 'duplicated-javascript', 'duplicated-javascript-insight', 'unused-css-rules'], true)) {
            if ($ownBytes >= (int) $ownKb['importante'] * 1024) {
                $best = 2;
            } elseif ($ownBytes >= (int) $ownKb['melhoria'] * 1024) {
                $best = 1;
            }
        } elseif (in_array($id, ['unminified-css', 'unminified-javascript'], true)) {
            if ($ownBytes >= (int) ($rules['minify_kb'] ?? 10) * 1024) {
                $best = 1;
            }
        } elseif (in_array($id, ['uses-optimized-images', 'modern-image-formats', 'uses-responsive-images', 'image-delivery-insight', 'offscreen-images', 'efficient-animated-content'], true)) {
            if ($maxEach >= (int) ($rules['image_kb_each'] ?? 50) * 1024 || $ownBytes >= (int) ($rules['image_kb_total'] ?? 150) * 1024) {
                $best = 1;
            }
        }

        $msRules = (array) ($rules['opportunity_ms'] ?? ['melhoria' => 500, 'importante' => 1000]);
        if ($ms >= (float) $msRules['importante']) {
            $best = max($best, 2);
        } elseif ($ms >= (float) $msRules['melhoria']) {
            $best = max($best, 1);
        }

        return [0 => null, 1 => 'melhoria', 2 => 'importante'][$best];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $own
     * @return array<string, mixed>
     */
    private function withFinding(array $row, string $severity, string $title, string $id, array $own, int $bytes, float $ms, int $thirdCount, bool $fixable, bool $layoutReview, bool $lcpOk, string $explanation = ''): array
    {
        $classification = 'comprovado';
        if ($lcpOk) {
            // LCP dentro da faixa boa: a velocidade percebida está ok, então vira dado, não alerta.
            $severity = 'informativo';
            $classification = 'informativo';
        }

        $evidence = $title . ($row['display'] !== '' ? ': ' . $row['display'] : '') . '.';
        if ($ms > 0) {
            $evidence .= ' Economia estimada: ' . number_format($ms / 1000, 1, ',', '') . ' s.';
        }
        if ($bytes > 0) {
            $evidence .= ' Economia de dados em arquivos do site: ' . $this->bytes($bytes) . '.';
        }
        $lines = [];
        foreach ($own as $item) {
            $extra = $item['wasted_bytes'] > 0 ? ' (' . $this->bytes($item['wasted_bytes']) . ' a menos)' : ($item['wasted_ms'] > 0 ? ' (' . (int) round($item['wasted_ms']) . ' ms)' : '');
            $lines[] = '- ' . Text::excerpt($item['label'], 140) . $extra;
            if (count($lines) >= 5) {
                break;
            }
        }
        if ($lines !== []) {
            $evidence .= "\nRecursos:\n" . implode("\n", $lines);
        }
        if ($thirdCount > 0) {
            $evidence .= "\n" . $thirdCount . ' recurso(s) de medição/anúncio/terceiros foram omitidos (veja "Scripts de terceiros" na aba Velocidade).';
        }
        if ($lcpOk) {
            $evidence .= "\nO LCP está na faixa boa; por isso este item é apenas informativo.";
        }

        $row['status'] = $lcpOk ? 'informativo' : 'alerta';
        $row['severity'] = $severity;
        $row['finding'] = new Finding(
            $title,
            $severity,
            $classification,
            $evidence,
            $explanation !== '' ? $explanation : 'Item reprovado na auditoria de desempenho do PageSpeed Insights.',
            self::GUIDANCE[$id] ?? 'Corrija conforme a orientação do PageSpeed Insights para este item, começando pelos recursos listados na evidência.',
            'velocidade',
            $fixable,
            $layoutReview
        );

        return $row;
    }

    /**
     * Lista os recursos (com URL) de um bloco de detalhes do Lighthouse.
     *
     * @return list<array{url: ?string, label: string, wasted_bytes: int, total_bytes: int, wasted_ms: float, entity: bool}>
     */
    private function collect(mixed $node, int $depth = 0): array
    {
        if (!is_array($node) || $depth > 5) {
            return [];
        }
        $out = [];
        if (!array_is_list($node)) {
            $url = $this->urlOf($node);
            $entity = $node['entity'] ?? null;
            if (is_array($entity)) {
                $entity = $entity['text'] ?? $entity['value'] ?? null;
            }
            $snippet = is_array($node['node'] ?? null) ? ($node['node']['snippet'] ?? null) : null;
            if ($url !== null || (is_string($entity) && $entity !== '') || (is_string($snippet) && $snippet !== '')) {
                $ms = 0.0;
                foreach (['wastedMs', 'totalReflowTime', 'reflowTime', 'duration', 'blockingTime'] as $field) {
                    if (isset($node[$field]) && is_numeric($node[$field])) {
                        $ms = max($ms, (float) $node[$field]);
                    }
                }
                $label = $url ?? (is_string($entity) && $entity !== '' ? $entity : (string) $snippet);
                $out[] = [
                    'url' => $url,
                    'label' => $label,
                    'wasted_bytes' => (int) ($node['wastedBytes'] ?? 0),
                    'total_bytes' => (int) ($node['totalBytes'] ?? $node['transferSize'] ?? 0),
                    'wasted_ms' => $ms,
                    'entity' => $url === null && is_string($entity) && $entity !== '',
                ];
            }
        }
        foreach ($node as $k => $child) {
            if ($k === 'subItems' || $k === 'node' || !is_array($child)) {
                continue;
            }
            $out = array_merge($out, $this->collect($child, $depth + 1));
        }

        return $out;
    }

    /** @param array<string, mixed> $node */
    private function urlOf(array $node): ?string
    {
        $candidates = [$node['url'] ?? null];
        if (is_array($node['source'] ?? null)) {
            $candidates[] = $node['source']['url'] ?? null;
        }
        foreach ($candidates as $candidate) {
            if (is_array($candidate)) {
                $candidate = $candidate['value'] ?? $candidate['url'] ?? null;
            }
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /** @param array{url: ?string, label: string, wasted_bytes: int, total_bytes: int, wasted_ms: float, entity: bool} $item */
    private function registerThirdParty(array $item, string $how): void
    {
        $key = $item['url'] ?? $item['label'];
        $bytes = max($item['total_bytes'], $item['wasted_bytes']);
        if (isset($this->thirdParty[$key])) {
            $this->thirdParty[$key]['bytes'] = max($this->thirdParty[$key]['bytes'], $bytes);

            return;
        }
        $this->thirdParty[$key] = [
            'label' => Text::excerpt($item['label'], 110),
            'url' => $item['url'] ?? '',
            'bytes' => $bytes,
            'how' => $how === 'conteudo' ? 'Identificado pelo conteúdo do script (servido pelo próprio domínio)' : ($item['entity'] ? 'Entidade de terceiros' : 'Domínio/serviço conhecido'),
        ];
    }

    /** 'url' | 'conteudo' | null (não é terceiro/medição) */
    private function thirdPartyKind(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $lower = strtolower($url);
        foreach ((array) Rules::get('third_party.url_patterns', []) as $pattern) {
            if (is_string($pattern) && $pattern !== '' && str_contains($lower, strtolower($pattern))) {
                return 'url';
            }
        }
        if ($this->bareHost($url) !== $this->siteHost) {
            return null;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('/\.(css|png|jpe?g|webp|avif|gif|svg|woff2?|ttf|otf|eot|ico|mp4|webm)$/i', $path) === 1) {
            return null;
        }

        return $this->contentIsMeasurement($url) ? 'conteudo' : null;
    }

    /** Detecta GTM/GA/Pixel servidos pelo próprio domínio (ex.: Google Tag Gateway) olhando o conteúdo. */
    private function contentIsMeasurement(string $url): bool
    {
        if (isset($this->contentCache[$url])) {
            return $this->contentCache[$url];
        }
        if ($this->contentFetches >= (int) Rules::get('third_party.content_fetch_max', 8)) {
            return false;
        }
        $this->contentFetches++;
        $kb = max(32, (int) Rules::get('third_party.content_fetch_max_kb', 400));
        $result = $this->fetcher->fetch($url, ['timeout' => 10, 'max_bytes' => $kb * 1024, 'allow_truncated' => true]);
        $hit = false;
        if ($result->ok && $result->status === 200) {
            foreach ((array) Rules::get('third_party.content_markers', []) as $marker) {
                if (is_string($marker) && $marker !== '' && str_contains($result->body, $marker)) {
                    $hit = true;
                    break;
                }
            }
        }

        return $this->contentCache[$url] = $hit;
    }

    private function bareHost(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return (string) preg_replace('/^www\./', '', $host);
    }

    /**
     * @param mixed $loading
     * @return array{rows: list<array<string, string>>, lcp: ?float, inp: ?float, cls: ?float}
     */
    private function field(mixed $loading): array
    {
        $out = ['rows' => [], 'lcp' => null, 'inp' => null, 'cls' => null];
        if (!is_array($loading) || !is_array($loading['metrics'] ?? null)) {
            return $out;
        }
        $labels = [
            'LARGEST_CONTENTFUL_PAINT_MS' => ['LCP', 'ms', 'lcp'],
            'INTERACTION_TO_NEXT_PAINT' => ['INP', 'ms', 'inp'],
            'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['CLS', 'cls', 'cls'],
            'FIRST_CONTENTFUL_PAINT_MS' => ['FCP', 'ms', null],
        ];
        foreach ($labels as $key => [$name, $unit, $slot]) {
            $metric = $loading['metrics'][$key] ?? null;
            if (!is_array($metric) || !is_numeric($metric['percentile'] ?? null)) {
                continue;
            }
            $percentile = (float) $metric['percentile'];
            $number = $unit === 'cls' ? $percentile / 100 : $percentile;
            $out['rows'][] = [
                'name' => $name,
                'value' => $unit === 'cls' ? number_format($number, 2, ',', '') : number_format($number / 1000, 1, ',', '') . ' s',
                'category' => (string) ($metric['category'] ?? ''),
            ];
            if ($slot !== null) {
                $out[$slot] = $number;
            }
        }

        return $out;
    }

    private function plain(string $markdown): string
    {
        $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $markdown) ?? $markdown;
        $text = str_replace('`', '', $text);

        return Text::excerpt($text, 320);
    }

    private function bytes(int $bytes): string
    {
        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1, ',', '') . ' MB'
            : number_format($bytes / 1024, 0, ',', '') . ' KB';
    }
}
