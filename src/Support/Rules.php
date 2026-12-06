<?php

declare(strict_types=1);

namespace VitSeo\Support;

/**
 * Limites de alerta lidos de config/rules.json (ajustáveis sem mexer no código).
 * Se o arquivo faltar ou estiver inválido, valem os padrões abaixo.
 */
final class Rules
{
    private const DEFAULTS = [
        'third_party' => [
            'url_patterns' => ['googletagmanager.com', 'google-analytics.com', 'googleadservices.com', 'googlesyndication.com', 'doubleclick.net', 'google.com/recaptcha', 'gstatic.com/recaptcha', 'connect.facebook.net', 'static.cloudflareinsights.com', '/cdn-cgi/', 'challenges.cloudflare.com', 'clarity.ms', 'hotjar.com', 'analytics.tiktok.com', 'snap.licdn.com', 'ct.pinterest.com', 'tawk.to', 'jivosite.com', 'rdstation.com'],
            'content_markers' => ['google_tag_manager', 'gtag(', 'dataLayer', 'fbq('],
            'content_fetch_max' => 8,
            'content_fetch_max_kb' => 400,
        ],
        'speed' => [
            'pagespeed_runs' => 3,
            'lcp_ms' => ['ok' => 2500, 'importante' => 4000, 'critico' => 6000],
            'tbt_ms' => ['ok' => 300, 'importante' => 600],
            'inp_ms' => ['ok' => 200, 'importante' => 500],
            'cls' => ['ok' => 0.1, 'importante' => 0.25],
            'ttfb_ms' => ['ok' => 800, 'importante' => 1800],
            'opportunity_ms' => ['melhoria' => 500, 'importante' => 1000],
            'own_script_kb' => ['melhoria' => 50, 'importante' => 150],
            'image_kb_each' => 50,
            'image_kb_total' => 150,
            'minify_kb' => 10,
            'forced_reflow_own_ms' => 100,
            'info_only_audits' => ['forced-reflow-insight', 'lcp-phases-insight', 'network-dependency-tree-insight', 'critical-request-chains', 'third-party-summary', 'third-parties-insight'],
            'layout_review_audits' => ['render-blocking-resources', 'render-blocking-insight'],
        ],
        'title' => ['min' => 30, 'max' => 65],
        'description' => ['min' => 50, 'max' => 170],
        'mobile' => ['css_text_scan' => false],
    ];

    /** @var array<string, mixed>|null */
    private static ?array $loaded = null;

    /** @var array<string, mixed>|null */
    private static ?array $override = null;

    /** Útil em testes: substitui as regras lidas do arquivo (null volta ao arquivo). */
    public static function override(?array $rules): void
    {
        self::$override = $rules;
        self::$loaded = null;
    }

    public static function get(string $path, mixed $default = null): mixed
    {
        $node = self::all();
        foreach (explode('.', $path) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }

        return $node;
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }
        $file = (defined('VITSEO_ROOT') ? VITSEO_ROOT : dirname(__DIR__, 2)) . '/config/rules.json';
        $custom = self::$override ?? [];
        if (self::$override === null && is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded)) {
                $custom = $decoded;
            }
        }

        return self::$loaded = self::merge(self::DEFAULTS, $custom);
    }

    /**
     * Listas do arquivo substituem as dos padrões; mapas se mesclam chave a chave.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $extra): array
    {
        foreach ($extra as $key => $value) {
            if (is_string($key) && str_starts_with($key, '_')) {
                continue;
            }
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value)) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
