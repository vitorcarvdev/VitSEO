<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Http\FetchResult;
use VitSeo\Http\PageFetcher;
use VitSeo\Support\HtmlParser;
use VitSeo\Support\Rules;
use VitSeo\Support\Text;
use VitSeo\Support\UrlHelper;

final class MobileAnalyzer
{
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
        $viewport = $page->metaByName('viewport');
        $cssNotes = [];
        $css = $page->inlineCss() . "\n" . implode("\n", $page->styleAttributes());
        $chunks = [['label' => 'CSS inline', 'css' => $page->inlineCss()]];
        $sources = [];
        if (str_contains($css, '@media')) {
            $sources[] = 'CSS inline ou atributo style';
        }

        $fetched = 0;
        foreach ($page->stylesheetHrefs() as $href) {
            if ($fetched >= (int) ($this->config['css_files'] ?? 2)) {
                break;
            }
            if (!UrlHelper::isSameSite($fetch->finalUrl, $href)) {
                $cssNotes[] = 'CSS de outro domínio não analisado: ' . $href;
                continue;
            }
            $result = $this->fetcher->fetch($href, [
                'timeout' => (int) ($this->config['aux_timeout'] ?? 8),
                'max_bytes' => (int) ($this->config['css_max_bytes'] ?? 200000),
            ]);
            $fetched++;
            if (!$result->ok || $result->status !== 200) {
                $cssNotes[] = 'CSS não lido: ' . $href;
                continue;
            }
            $css .= "\n" . $result->body;
            $chunks[] = ['label' => basename((string) parse_url($href, PHP_URL_PATH)) ?: $href, 'css' => $result->body];
            if (str_contains($result->body, '@media')) {
                $sources[] = $href;
            }
        }

        // Análise de CSS por texto desligada por padrão (rules.json → mobile.css_text_scan): gera falso positivo.
        $fixed = Rules::get('mobile.css_text_scan', false) ? $this->fixedWidths($page, $chunks) : [];
        $menu = $this->menu($page);
        $findings = [];
        $render = $this->renderTest($fetch->finalUrl);
        $overflowing = [];
        foreach ((array) ($render['results'] ?? []) as $row) {
            if (!empty($row['overflow'])) {
                $overflowing[] = $row;
            }
        }
        if ($overflowing !== []) {
            $lines = [];
            foreach ($overflowing as $row) {
                $who = array_map(static fn (array $o): string => $o['el'] . ' (termina em ' . $o['right'] . ' px)', array_slice((array) $row['offenders'], 0, 3));
                $lines[] = 'Em ' . $row['width'] . ' px a página tem ' . $row['scrollWidth'] . ' px de largura (tela de ' . $row['clientWidth'] . ' px)' . ($who !== [] ? '. Elementos: ' . implode(', ', $who) : '. Nenhum elemento isolado foi identificado.');
            }
            $findings[] = new Finding(
                'Rolagem horizontal no celular',
                'importante',
                'comprovado',
                implode("\n", $lines),
                'A página renderizada num celular é mais larga que a tela, então o visitante precisa rolar para o lado.',
                'Faça os elementos listados caberem na tela: use max-width: 100%, quebre textos longos, e evite larguras fixas ou margens negativas. Confirme em 360 e 390 px.',
                'mobile'
            );
        }
        if ($viewport === null || trim($viewport) === '') {
            $findings[] = new Finding(
                'Viewport ausente',
                'importante',
                'comprovado',
                'Não há meta name="viewport".',
                'A página não declara viewport. Isso não comprova, sozinho, como ela aparece em um aparelho.',
                'Inclua uma meta viewport se a página deve se adaptar a telas menores.',
                'mobile'
            );
        }
        if ($fixed !== []) {
            $findings[] = new Finding(
                'Larguras fixas grandes no código',
                'melhoria',
                'risco_potencial',
                implode(' · ', array_slice($fixed, 0, 5)),
                'Larguras fixas grandes podem causar overflow em telas menores. Isto é um indício no código, não uma comprovação de falha visual.',
                'Troque larguras fixas grandes por max-width, %, clamp() ou media queries para não estourar em telas pequenas. Valide em um celular ou no modo responsivo do navegador.',
                'mobile'
            );
        }

        $hasStructural = $viewport === null || $viewport === '';
        if ($overflowing !== []) {
            $summary = 'A página renderizada num celular é mais larga que a tela (rolagem horizontal real).';
            $status = 'Rolagem horizontal';
        } elseif (!$hasStructural && $fixed === []) {
            $summary = 'Nenhum problema estrutural evidente detectado. Validação visual em dispositivo/browser continua recomendada.';
            $status = 'Sem evidência de falha';
        } elseif ($hasStructural) {
            $summary = 'A meta viewport não foi encontrada.';
            $status = 'Viewport ausente';
        } else {
            $summary = 'Há larguras fixas grandes no código. Isso é risco potencial, não prova de que o site não seja responsivo.';
            $status = 'Risco potencial';
        }

        $maxWidth = preg_match_all('/img[^{}]*\{[^}]*max-width\s*:/i', $css) ?: 0;
        $imgMax = 0;
        foreach ($page->styleAttributes() as $style) {
            if (preg_match('/max-width\s*:/i', $style)) {
                $imgMax++;
            }
        }

        return [
            'findings' => $findings,
            'data' => [
                'viewport' => $viewport,
                'viewport_present' => $viewport !== null && trim($viewport) !== '',
                'media_queries' => ['found' => $sources !== [], 'sources' => $sources],
                'fixed_widths' => $fixed,
                'tables' => $page->countTag('table'),
                'iframes' => $page->countTag('iframe'),
                'overflow' => preg_match_all('/overflow-x\s*:/i', $css) ?: 0,
                'max_width_hints' => $maxWidth + $imgMax,
                'mobile_menu' => $menu,
                'css_notes' => array_slice(array_values(array_unique($cssNotes)), 0, 6),
                'summary' => $summary,
                'status' => $status,
                'render' => $render,
                'note' => $render === null
                    ? 'O teste de renderização em 360/390 px está desligado (rules.json → mobile.render_test), então não mede rolagem horizontal real e não alerta larguras de CSS (isso gerava falsos positivos). Confira no modo responsivo do navegador.'
                    : (isset($render['error'])
                        ? 'O teste de renderização falhou: ' . $render['error']
                        : 'Página renderizada num Chrome headless em ' . implode(' e ', array_column((array) $render['results'], 'width')) . ' px; alerta só se houver rolagem horizontal real.'),
            ],
        ];
    }

    /** Permite trocar a execução do navegador (testes). */
    public static ?\Closure $runner = null;

    /**
     * Renderiza a página em 360/390 px num Chrome headless (bin/mobile-render.mjs) e mede rolagem horizontal real.
     * Desligado por padrão: exige Node 22+ e Chrome/Chromium no servidor (rules.json → mobile.render_test).
     *
     * @return array{results?: list<array<string, mixed>>, error?: string}|null null = desligado
     */
    private function renderTest(string $url): ?array
    {
        $cfg = (array) Rules::get('mobile.render_test', []);
        if (empty($cfg['enabled'])) {
            return null;
        }
        $widths = implode(',', array_map('intval', (array) ($cfg['widths'] ?? [360, 390])));
        if (self::$runner !== null) {
            return (self::$runner)($url, $widths);
        }
        $script = (defined('VITSEO_ROOT') ? VITSEO_ROOT : dirname(__DIR__, 2)) . '/bin/mobile-render.mjs';
        $cmd = [(string) ($cfg['node'] ?? 'node'), $script, $url, (string) ($cfg['chrome'] ?? ''), $widths];
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return ['error' => 'Não foi possível iniciar o Node.'];
        }
        stream_set_blocking($pipes[1], false);
        $output = '';
        $deadline = microtime(true) + (float) ($cfg['timeout'] ?? 80);
        while (microtime(true) < $deadline) {
            $chunk = (string) stream_get_contents($pipes[1]);
            $output .= $chunk;
            if (!proc_get_status($proc)['running']) {
                $output .= (string) stream_get_contents($pipes[1]);
                break;
            }
            usleep(100000);
        }
        $running = proc_get_status($proc)['running'];
        if ($running) {
            proc_terminate($proc, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $decoded = json_decode(trim($output), true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            return ['error' => (string) ($decoded['error'] ?? 'O teste de renderização não respondeu.')];
        }

        return ['results' => (array) $decoded['results']];
    }

    /**
     * Larguras fixas grandes em regras que valem para todas as telas. Não contam: condições de media query
     * (breakpoints), regras que só valem em telas grandes (min-width a partir de 600px), regras protegidas por
     * max-width relativo, keyframes e fontes.
     *
     * @param list<array{label: string, css: string}> $chunks
     * @return list<string>
     */
    private function fixedWidths(HtmlParser $page, array $chunks): array
    {
        $examples = [];
        $add = static function (string $text) use (&$examples): void {
            if (count($examples) < 8 && !in_array($text, $examples, true)) {
                $examples[] = $text;
            }
        };
        foreach ($chunks as $chunk) {
            foreach ($this->rules($chunk['css']) as [$selector, $body, $conditions]) {
                if ($this->desktopOnly($conditions) || preg_match('/wpadminbar|wp-admin|elementor-editor|block-editor|customize|\.mce-|\.cke_/i', $selector) === 1) {
                    continue;
                }
                foreach ($this->largeWidths($body) as [$property, $value]) {
                    $add(Text::excerpt((string) preg_replace('/\s+/', ' ', $selector), 70) . ' { ' . $property . ': ' . $value . 'px } (' . $chunk['label'] . ')');
                }
            }
        }
        foreach ($page->styleAttributes() as $style) {
            foreach ($this->largeWidths($style) as [$property, $value]) {
                $add('style="' . $property . ': ' . $value . 'px"');
            }
        }
        foreach (['table', 'iframe'] as $tag) {
            foreach ($page->dom->getElementsByTagName($tag) as $node) {
                if (!$node instanceof \DOMElement) {
                    continue;
                }
                $width = $node->getAttribute('width');
                if (is_numeric($width) && (int) $width >= 700 && count($examples) < 8) {
                    $examples[] = '<' . $tag . ' width="' . $width . '">';
                }
            }
        }

        return array_values(array_unique($examples));
    }

    /** @return list<array{0: string, 1: int}> */
    private function largeWidths(string $body): array
    {
        // width fixo dentro de um bloco com max-width relativo (100%, vw) não estoura a tela.
        if (preg_match('/(?<![-\w])max-width\s*:\s*(?:\d+(?:\.\d+)?%|\d+vw)/i', $body) === 1) {
            return [];
        }
        $found = [];
        if (preg_match_all('/(?<![-\w])(min-width|width)\s*:\s*(\d{3,4})px\b/i', $body, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if ((int) $match[2] >= 700) {
                    $found[] = [strtolower($match[1]), (int) $match[2]];
                }
            }
        }

        return $found;
    }

    /** Regra dentro de @media que só vale a partir de uma largura de tela (min-width de 600px em diante) ou na impressão. */
    private function desktopOnly(string $conditions): bool
    {
        if ($conditions === '') {
            return false;
        }
        if (preg_match('/\bprint\b/i', $conditions) === 1) {
            return true;
        }
        if (preg_match_all('/min-width\s*:\s*(\d+(?:\.\d+)?)\s*(px|em|rem)?/i', $conditions, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $pixels = (float) $match[1] * (isset($match[2]) && in_array(strtolower($match[2]), ['em', 'rem'], true) ? 16 : 1);
                if ($pixels >= 600) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Percorre o CSS e entrega cada regra com o seu bloco e as condições de @media que a envolvem.
     *
     * @return \Generator<int, array{0: string, 1: string, 2: string}>
     */
    private function rules(string $css): \Generator
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
        $stack = [];
        $buffer = '';
        $length = strlen($css);
        for ($i = 0; $i < $length; $i++) {
            $char = $css[$i];
            if ($char === '{') {
                $prelude = trim($buffer);
                $buffer = '';
                $insideSkip = array_filter($stack, static fn (array $f): bool => $f['type'] === 'skip') !== [];
                if ($insideSkip) {
                    $stack[] = ['type' => 'skip'];
                } elseif ($prelude !== '' && $prelude[0] === '@') {
                    $name = strtolower((string) strtok(ltrim($prelude, '@'), " (\t\r\n"));
                    $stack[] = in_array($name, ['media', 'supports', 'layer', 'container', 'document'], true)
                        ? ['type' => 'group', 'text' => $prelude]
                        : ['type' => 'skip'];
                } else {
                    $stack[] = ['type' => 'rule', 'selector' => $prelude, 'body' => ''];
                }
                continue;
            }
            if ($char === '}') {
                $frame = array_pop($stack);
                $buffer = '';
                if (($frame['type'] ?? '') === 'rule') {
                    $groups = array_filter($stack, static fn (array $f): bool => $f['type'] === 'group');
                    yield [$frame['selector'], $frame['body'], implode(' ', array_map(static fn (array $f): string => (string) $f['text'], $groups))];
                }
                continue;
            }
            $last = array_key_last($stack);
            if ($last === null || $stack[$last]['type'] === 'group') {
                $buffer .= $char;
            } elseif ($stack[$last]['type'] === 'rule') {
                $stack[$last]['body'] .= $char;
            }
        }
    }

    /** @return array{found: bool, evidence: string} */
    private function menu(HtmlParser $page): array
    {
        $nodes = $page->xpath->query('//*[contains(translate(@class, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "hamburger") or contains(translate(@class, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "menu-toggle") or contains(translate(@class, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "nav-toggle") or contains(translate(@class, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "navbar-toggler") or contains(translate(@class, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "menu-mobile") or contains(translate(@class, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "mobile-menu")]');
        if ($nodes && $nodes->length > 0) {
            $node = $nodes->item(0);

            return ['found' => true, 'evidence' => 'Classe identificada: ' . ($node instanceof \DOMElement ? $node->getAttribute('class') : 'elemento')];
        }
        foreach ($page->dom->getElementsByTagName('button') as $button) {
            if (!$button instanceof \DOMElement) {
                continue;
            }
            $label = Text::stripAccents($button->getAttribute('aria-label') . ' ' . $button->textContent);
            if (preg_match('/\b(menu|navegacao)\b/', $label)) {
                return ['found' => true, 'evidence' => 'Botão com rótulo relacionado a menu.'];
            }
        }

        return ['found' => false, 'evidence' => 'Nenhum controle de menu móvel foi identificado. A ausência desse sinal não comprova que ele não exista.'];
    }
}
