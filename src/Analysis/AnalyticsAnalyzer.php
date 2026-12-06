<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Http\FetchResult;
use VitSeo\Support\HtmlParser;

final class AnalyticsAnalyzer
{
    /**
     * @return array{findings: list<Finding>, data: array<string, mixed>}
     */
    public function analyze(HtmlParser $page, FetchResult $fetch): array
    {
        $html = $fetch->body . "\n" . $page->rawScriptsText();
        $tags = [];

        if (preg_match_all('/GTM-[A-Z0-9]{4,}/', $html, $matches) && $this->hasAny($html, ['googletagmanager.com', 'gtm.js', 'ns.html?id=GTM-'])) {
            foreach (array_unique($matches[0]) as $id) {
                $tags[] = $this->tag('Google Tag Manager', $id);
            }
        }

        if ($this->hasAny($html, ['gtag/js', 'googletagmanager.com/gtag', 'google-analytics.com', 'gtag('])) {
            if (preg_match_all('/\bG-[A-Z0-9]{6,}\b/', $html, $matches)) {
                foreach (array_unique($matches[0]) as $id) {
                    $tags[] = $this->tag('Google Analytics 4', $id);
                }
            }
            if (preg_match_all('/\bUA-\d{4,}-\d+\b/', $html, $matches)) {
                foreach (array_unique($matches[0]) as $id) {
                    $tags[] = $this->tag('Universal Analytics', $id);
                }
            }
            if (preg_match_all('/\bAW-\d{6,}\b/', $html, $matches)) {
                foreach (array_unique($matches[0]) as $id) {
                    $tags[] = $this->tag('Google Ads', $id);
                }
            }
        }

        if ($this->hasAny($html, ['connect.facebook.net', 'fbevents.js', 'fbq('])) {
            $id = null;
            if (preg_match('/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"](\d{5,})[\'"]/', $html, $matches)) {
                $id = $matches[1];
            }
            $tags[] = $this->tag('Meta Pixel', $id);
        }

        if ($this->hasAny($html, ['clarity.ms'])) {
            $id = null;
            if (preg_match('#clarity\.ms/tag/([a-z0-9]+)#i', $html, $matches)) {
                $id = $matches[1];
            }
            $tags[] = $this->tag('Microsoft Clarity', $id);
        }

        if ($this->hasAny($html, ['static.hotjar.com', 'hotjar.com'])) {
            $tags[] = $this->tag('Hotjar', null);
        }
        if ($this->hasAny($html, ['js.hs-scripts.com', 'hs-scripts.com'])) {
            $tags[] = $this->tag('HubSpot', null);
        }
        if ($this->hasAny($html, ['d335luupugsy2.cloudfront.net', 'rdstation.com.br'])) {
            $tags[] = $this->tag('RD Station', null);
        }

        $summary = $tags === [] ? 'Nenhuma tag detectada' : count($tags) . ' tag(s) detectada(s)';

        return [
            'findings' => $this->findings($tags, $html),
            'data' => [
                'tags' => $tags,
                'summary' => $summary,
                'stack' => $this->stack($page, $html),
                'note' => 'Tag detectada significa que o identificador ou o script apareceu no HTML. Isso não comprova que a ferramenta esteja recebendo dados.',
            ],
        ];
    }

    /**
     * @param list<array{name: string, id: ?string, source: string}> $tags
     * @return list<Finding>
     */
    private function findings(array $tags, string $html): array
    {
        $ids = static fn (string $name): array => array_values(array_filter(array_map(
            static fn (array $t): ?string => $t['name'] === $name ? $t['id'] : null,
            $tags
        )));
        $gtm = $ids('Google Tag Manager');
        $ga4 = $ids('Google Analytics 4');
        $ua = $ids('Universal Analytics');
        $findings = [];

        if (count($gtm) > 1) {
            $findings[] = new Finding(
                'Mais de um contêiner do Google Tag Manager no código',
                'importante',
                'comprovado',
                count($gtm) . ' contêineres carregados na mesma página: ' . implode(', ', $gtm) . '.',
                'Dois contêineres podem disparar as mesmas tags duas vezes ou enviar dados para contas que ninguém acompanha.',
                'Confirme com o responsável qual contêiner é o oficial, mantenha só ele e remova os outros (tema, plugin ou código do cabeçalho). Não remova sem essa confirmação.',
                'analytics'
            );
        }
        if (count($ga4) > 1) {
            $findings[] = new Finding(
                'Mais de um identificador do Google Analytics 4 no código',
                'importante',
                'comprovado',
                count($ga4) . ' identificadores na mesma página: ' . implode(', ', $ga4) . '.',
                'Visitas e contatos podem ser contados em dobro ou em propriedades que ninguém acompanha.',
                'Confirme com o responsável qual propriedade é a oficial e mantenha só ela. Instale o Analytics por um caminho só (plugin Site Kit ou Tag Manager, nunca os dois) e remova os demais identificadores.',
                'analytics'
            );
        }
        if ($ua !== []) {
            $findings[] = new Finding(
                'Tag do Universal Analytics (descontinuado) no código',
                'melhoria',
                'comprovado',
                'Identificador(es): ' . implode(', ', $ua) . '.',
                'O Universal Analytics parou de coletar dados em julho de 2023; a tag só adiciona peso à página.',
                'Remova a tag do Universal Analytics e mantenha apenas o Google Analytics 4.',
                'analytics'
            );
        }
        if ($gtm !== [] && $ga4 !== [] && str_contains($html, 'googletagmanager.com/gtag/js')) {
            $findings[] = new Finding(
                'Google Analytics carregado pelo código e por Tag Manager ao mesmo tempo',
                'melhoria',
                'risco_potencial',
                'O HTML carrega gtag.js (' . implode(', ', $ga4) . ') e também o Tag Manager (' . implode(', ', $gtm) . ').',
                'Se o Analytics também estiver configurado dentro do contêiner, cada visita pode ser contada duas vezes. É um indício: o VitSEO não vê as tags dentro do contêiner.',
                'Confira no Tag Manager se há uma tag do GA4 e, se houver, deixe só um caminho (plugin Site Kit ou Tag Manager).',
                'analytics'
            );
        }

        return $findings;
    }

    /**
     * Tecnologia visível no HTML (generator, tema e plugins de WordPress). Só informativo.
     *
     * @return array{generators: list<string>, theme: list<string>, plugins: list<string>}
     */
    private function stack(HtmlParser $page, string $html): array
    {
        $generators = [];
        foreach ($page->metasByName('generator') as $value) {
            foreach (explode(';', $value) as $part) {
                $part = trim($part);
                if ($part !== '' && !str_starts_with(strtolower($part), 'features') && !str_starts_with(strtolower($part), 'landing')) {
                    $generators[] = mb_substr($part, 0, 80);
                }
            }
        }
        if (preg_match('/optimized with the Yoast SEO(?: Premium)? plugin v?([\d.]+)/i', $html, $m)) {
            $generators[] = 'Yoast SEO ' . $m[1];
        }
        preg_match_all('#/wp-content/themes/([A-Za-z0-9_.-]+)/#', $html, $themes);
        preg_match_all('#/wp-content/plugins/([A-Za-z0-9_.-]+)/#', $html, $plugins);

        return [
            'generators' => array_values(array_unique($generators)),
            'theme' => array_values(array_unique($themes[1])),
            'plugins' => array_slice(array_values(array_unique($plugins[1])), 0, 40),
        ];
    }

    /** @param list<string> $needles */
    private function hasAny(string $html, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($html, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{name: string, id: ?string, source: string} */
    private function tag(string $name, ?string $id): array
    {
        return [
            'name' => $name,
            'id' => $id,
            'source' => 'Detectado no HTML ou em script da página.',
        ];
    }
}
