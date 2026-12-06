<?php

declare(strict_types=1);

namespace VitSeo\Support;

/**
 * Fatos de uma página usados para comparar com os dados oficiais do negócio:
 * CEPs, telefones, tempo de atuação citado e o texto normalizado (sem acento, minúsculo).
 */
final class PageFacts
{
    private const TEXT_LIMIT = 40000;

    /**
     * @return array{text: string, ceps: list<string>, phones: list<string>, years: list<array{n: int, ctx: string}>, hrefs: list<string>}
     */
    public static function extract(HtmlParser $page): array
    {
        $root = $page->dom->documentElement;
        $text = $root !== null ? Text::stripAccents($page->nodeText($root)) : '';
        $text = mb_substr(Text::normalizeSpace($text), 0, self::TEXT_LIMIT);

        $hrefs = [];
        foreach ($page->dom->getElementsByTagName('a') as $anchor) {
            if ($anchor instanceof \DOMElement && $anchor->hasAttribute('href')) {
                $hrefs[] = trim(rawurldecode($anchor->getAttribute('href')));
            }
        }
        $hrefs = array_slice(array_values(array_unique($hrefs)), 0, 400);
        $haystack = $text . ' ' . implode(' ', $hrefs);

        return [
            'text' => $text,
            'ceps' => self::ceps($haystack),
            'phones' => self::phones($text, $hrefs),
            'years' => self::years($text),
            'hrefs' => $hrefs,
        ];
    }

    /** @return list<string> */
    public static function ceps(string $haystack): array
    {
        if (!preg_match_all('/(?<![\d-])(\d{5})-(\d{3})(?![\d-])/', $haystack, $m, PREG_SET_ORDER)) {
            return [];
        }

        return array_values(array_unique(array_map(static fn (array $x): string => $x[1] . '-' . $x[2], $m)));
    }

    /**
     * @param list<string> $hrefs
     * @return list<string> números só com dígitos (DDD + número, sem 55)
     */
    public static function phones(string $text, array $hrefs): array
    {
        $found = [];
        foreach ($hrefs as $href) {
            if (preg_match('/^tel:(.+)$/i', $href, $m)) {
                $found[] = $m[1];
            } elseif (preg_match('#wa\.me/(\d+)|[?&]phone=(\d+)#i', $href, $m)) {
                $found[] = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
            }
        }
        if (preg_match_all('/(?<![\d\/.-])(?:\+?55[\s.-]?)?\(?([1-9][1-9])\)?[\s.-]?(9?\d{4})[\s.-]?(\d{4})(?![\d\/-])/', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $found[] = $x[1] . $x[2] . $x[3];
            }
        }

        $out = [];
        foreach ($found as $raw) {
            $digits = self::normalizePhone($raw);
            if ($digits !== '') {
                $out[$digits] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    public static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ((strlen($digits) === 12 || strlen($digits) === 13) && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }

        return in_array(strlen($digits), [10, 11], true) ? $digits : '';
    }

    /** @return list<array{n: int, ctx: string}> */
    private static function years(string $text): array
    {
        $out = [];
        if (preg_match_all('/(?<![\d.])(\d{1,2})\s*anos?\b/u', $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $match) {
                $n = (int) $match[0];
                $offset = (int) $match[1];
                $ctx = mb_strcut($text, max(0, $offset - 40), 90);
                if ($n >= 2 && preg_match('/experienc|atuamos|atuacao|atua |mercado|historia|tradicao|fundad|desde|de vida/u', $ctx) === 1) {
                    $out[$n] = ['n' => $n, 'ctx' => trim($ctx)];
                }
            }
        }

        return array_values($out);
    }
}
