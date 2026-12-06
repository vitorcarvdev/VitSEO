<?php

declare(strict_types=1);

namespace VitSeo\Analysis;

use VitSeo\Http\FetchResult;
use VitSeo\Http\PageFetcher;
use VitSeo\Support\HtmlParser;
use VitSeo\Support\Text;
use VitSeo\Support\UrlHelper;

/**
 * Avalia a prévia de compartilhamento (Open Graph) como WhatsApp, Facebook e LinkedIn a montam:
 * imagem existe, abre, tem tamanho e peso adequados, não é genérica, e o servidor entrega a página a esses robôs.
 * Quando a imagem precisa ser refeita, o achado leva um briefing completo para a IA criar uma imagem de verdade.
 */
final class SharePreviewAnalyzer
{
    private const IDEAL_WIDTH = 1200;
    private const IDEAL_HEIGHT = 630;
    private const MAX_BYTES = 300000;

    private const ROBOTS = [
        'WhatsApp' => 'WhatsApp/2.24.1.77 A',
        'Facebook' => 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
    ];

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
        $ogImage = trim((string) $page->metaProperty('og:image'));
        $ogUrl = trim((string) $page->metaProperty('og:url'));
        $ogTitle = (string) $page->metaProperty('og:title');
        $ogDescription = (string) $page->metaProperty('og:description');
        $siteName = (string) ($page->metaProperty('og:site_name') ?? '');
        $title = $ogTitle !== '' ? $ogTitle : $page->title();
        $description = $ogDescription !== '' ? $ogDescription : (string) $page->metaByName('description');
        $host = (string) (UrlHelper::host($fetch->finalUrl) ?? '');
        $siteName = $siteName !== '' ? $siteName : $host;

        $problems = [];
        $severity = 'melhoria';
        $classification = 'comprovado';
        $imageInfo = null;

        if ($ogImage === '') {
            $problems[] = 'Não há meta og:image: o WhatsApp, o Facebook e o LinkedIn não têm imagem para a prévia.';
            $severity = 'importante';
            $rows[] = ['label' => 'og:image', 'status' => 'problema', 'detail' => 'Não declarada'];
        } else {
            $absolute = UrlHelper::resolve($fetch->finalUrl, $ogImage) ?? $ogImage;
            if (!preg_match('#^https://#i', $ogImage)) {
                $problems[] = 'A og:image não é uma URL absoluta em HTTPS: ' . $ogImage . '.';
            }
            $imageFetch = $this->fetcher->fetch($absolute, ['timeout' => 10, 'max_bytes' => 3000000]);
            if (!$imageFetch->ok && $imageFetch->errorCode === 'too_large') {
                $problems[] = 'A imagem pesa mais de 3 MB; os aplicativos costumam ignorar imagens tão pesadas.';
                $rows[] = ['label' => 'og:image', 'status' => 'problema', 'detail' => $absolute . ' (mais de 3 MB)'];
            } elseif (!$imageFetch->ok || $imageFetch->status !== 200) {
                $problems[] = 'A imagem não abre: ' . ($imageFetch->ok ? 'HTTP ' . $imageFetch->status : $imageFetch->message) . ' (' . $absolute . ').';
                $severity = 'importante';
                $rows[] = ['label' => 'og:image', 'status' => 'problema', 'detail' => $absolute . ' — não abre'];
            } else {
                $size = @getimagesizefromstring($imageFetch->body);
                $type = strtolower($imageFetch->header('content-type'));
                $bytes = $imageFetch->bytesDownloaded > 0 ? $imageFetch->bytesDownloaded : strlen($imageFetch->body);
                if ($size === false) {
                    $problems[] = 'O arquivo da og:image não é uma imagem legível (' . ($type !== '' ? $type : 'tipo não informado') . ').';
                    $severity = 'importante';
                    $rows[] = ['label' => 'og:image', 'status' => 'problema', 'detail' => $absolute . ' — não é uma imagem'];
                } else {
                    [$w, $h] = [(int) $size[0], (int) $size[1]];
                    $ratio = $h > 0 ? $w / $h : 0;
                    $imageInfo = ['url' => $absolute, 'width' => $w, 'height' => $h, 'bytes' => $bytes];
                    if ($w < 600 || $h < 315) {
                        $problems[] = 'A imagem é pequena demais (' . $w . '×' . $h . '): abaixo de 600×315 o WhatsApp e o Facebook mostram só uma miniatura.';
                        $severity = 'importante';
                    } elseif ($w < self::IDEAL_WIDTH || $h < self::IDEAL_HEIGHT) {
                        $problems[] = 'A imagem tem ' . $w . '×' . $h . '; o ideal é ' . self::IDEAL_WIDTH . '×' . self::IDEAL_HEIGHT . ' para a prévia grande.';
                    }
                    if ($ratio > 0 && ($ratio < 1.6 || $ratio > 2.1)) {
                        $problems[] = 'A proporção é ' . number_format($ratio, 2, ',', '') . ':1; a prévia grande usa 1,91:1 e corta o resto.';
                    }
                    if ($bytes > self::MAX_BYTES) {
                        $problems[] = 'A imagem pesa ' . number_format($bytes / 1024, 0, ',', '.') . ' KB; acima de uns 300 KB o WhatsApp pode não mostrar a prévia.';
                    }
                    $name = strtolower((string) basename((string) parse_url($absolute, PHP_URL_PATH)));
                    $density = $w * $h > 0 ? $bytes / ($w * $h) : 1;
                    $isVector = str_contains($type, 'svg') || str_ends_with($name, '.svg');
                    $genericName = preg_match('/default|placeholder|generic|no-?image|sem-?imagem|blank|dummy|sample|exemplo/', $name) === 1;
                    $lowDetail = !$isVector && $w * $h >= 200000 && $density < 0.012;
                    if ($genericName || $lowDetail) {
                        $problems[] = 'A imagem parece genérica: ' . ($genericName ? 'o nome do arquivo (' . $name . ') indica imagem padrão' : '') . ($genericName && $lowDetail ? ' e ' : '') . ($lowDetail ? 'pesa só ' . number_format($bytes / 1024, 1, ',', '') . ' KB para ' . $w . '×' . $h . ', típico de fundo liso sem foto, logo ou texto' : '') . '.';
                        if ($severity === 'melhoria') {
                            $severity = 'importante';
                            $classification = 'risco_potencial';
                        }
                    }
                    $rows[] = [
                        'label' => 'og:image',
                        'status' => $problems === [] ? 'ok' : 'atencao',
                        'detail' => $absolute . ' — ' . $w . '×' . $h . ', ' . number_format($bytes / 1024, 0, ',', '.') . ' KB',
                    ];
                }
            }
        }

        if ($problems !== []) {
            $findings[] = new Finding(
                'A imagem de compartilhamento precisa ser criada ou refeita',
                $severity,
                $classification,
                "Problemas encontrados:\n" . implode("\n", array_map(static fn (string $p): string => '- ' . $p, $problems)) . "\nImagem atual: " . ($imageInfo['url'] ?? ($ogImage !== '' ? $ogImage : 'nenhuma')) . "\nTítulo da prévia: " . Text::excerpt($title, 120) . "\nDescrição da prévia: " . Text::excerpt($description, 160),
                'A imagem é o que mais chama atenção quando o link é compartilhado. Uma imagem ausente, pesada ou genérica faz o link parecer descuidado e reduz os cliques.',
                $this->brief($siteName, $title, $description, $ogImage),
                'compartilhamento'
            );
        } elseif ($imageInfo !== null) {
            $missing = [];
            foreach (['og:image:width', 'og:image:height', 'og:image:alt'] as $property) {
                if ((string) $page->metaProperty($property) === '') {
                    $missing[] = $property;
                }
            }
            if ($missing !== []) {
                $findings[] = new Finding(
                    'Faltam dimensões e texto alternativo da imagem de compartilhamento',
                    'melhoria',
                    'recomendacao',
                    'Não declarados: ' . implode(', ', $missing) . '.',
                    'Declarar as dimensões ajuda o WhatsApp e o Facebook a montar a prévia na primeira vez que o link é compartilhado, sem esperar o download da imagem.',
                    'Acrescente no head: <meta property="og:image:width" content="' . $imageInfo['width'] . '">, <meta property="og:image:height" content="' . $imageInfo['height'] . '"> e <meta property="og:image:alt" content="descrição curta da imagem">.',
                    'compartilhamento'
                );
            }
        }

        if ($ogUrl !== '') {
            $rows[] = ['label' => 'og:url', 'status' => 'ok', 'detail' => $ogUrl];
            if (UrlHelper::normalizeKey($ogUrl) !== UrlHelper::normalizeKey($fetch->finalUrl)) {
                $rows[count($rows) - 1]['status'] = 'atencao';
                $findings[] = new Finding(
                    'og:url diferente do endereço da página',
                    'melhoria',
                    'comprovado',
                    'og:url: ' . $ogUrl . '. Endereço analisado: ' . $fetch->finalUrl . '.',
                    'O WhatsApp e o Facebook agrupam as curtidas e a prévia pelo og:url; um valor diferente pode mostrar a prévia de outra página.',
                    'Faça o og:url igual ao endereço canônico de cada página.',
                    'compartilhamento'
                );
            }
        } else {
            $rows[] = ['label' => 'og:url', 'status' => 'atencao', 'detail' => 'Não declarado'];
        }

        // O servidor entrega a página a WhatsApp e Facebook?
        if ($fetch->status === 200) {
            $blocked = [];
            foreach (self::ROBOTS as $name => $agent) {
                $robot = $this->fetcher->fetch($fetch->finalUrl, ['user_agent' => $agent, 'timeout' => 10, 'max_bytes' => 300000]);
                $challenge = $robot->ok && preg_match('/<title>[^<]*(?:just a moment|attention required|access denied)/i', $robot->body) === 1;
                $isBlocked = !$robot->ok ? in_array($robot->errorCode, ['timeout', 'network'], true) : ($robot->status >= 400 || $challenge);
                $rows[] = ['label' => 'Entrega ao robô do ' . $name, 'status' => $isBlocked ? 'atencao' : 'ok', 'detail' => $robot->ok ? 'HTTP ' . $robot->status . ($challenge ? ' (página de verificação)' : '') : 'Sem resposta: ' . $robot->message];
                if ($isBlocked) {
                    $blocked[] = $name . ': ' . ($robot->ok ? 'HTTP ' . $robot->status : 'sem resposta');
                }
            }
            if ($blocked !== []) {
                $findings[] = new Finding(
                    'O servidor não entrega a página aos robôs de prévia de link',
                    'importante',
                    'risco_potencial',
                    'Navegador normal: HTTP 200. ' . implode('; ', $blocked) . '.',
                    'Quando o firewall barra o robô do WhatsApp ou do Facebook, o link é compartilhado sem título, descrição nem imagem.',
                    'Libere nos firewalls e plugins de segurança (Cloudflare, Wordfence, regras do servidor) os robôs "WhatsApp" e "facebookexternalhit". Confira também se a página abre em menos de 3 segundos.',
                    'compartilhamento'
                );
            }
        }

        return [
            'findings' => $findings,
            'data' => [
                'image' => $imageInfo,
                'og_image' => $ogImage,
                'title' => $title,
                'description' => $description,
                'rows' => $rows,
            ],
        ];
    }

    private function brief(string $siteName, string $title, string $description, string $currentImage): string
    {
        return implode("\n", [
            'CRIE uma imagem de compartilhamento (Open Graph) de verdade para este site. Não reaproveite uma imagem padrão nem entregue um fundo liso: o objetivo é uma peça visual bem trabalhada, moderna e coerente com o negócio, que faça o link se destacar no WhatsApp, Facebook e LinkedIn.',
            '',
            'CONTEXTO DO SITE',
            '- Nome: ' . $siteName,
            '- Título da prévia: ' . Text::excerpt($title, 120),
            '- Descrição da prévia: ' . Text::excerpt($description, 200),
            '- Imagem atual (substituir): ' . ($currentImage !== '' ? $currentImage : 'nenhuma'),
            '',
            'ESPECIFICAÇÕES TÉCNICAS',
            '- Dimensão exata: 1200 × 630 px (proporção 1,91:1).',
            '- Formato: JPG (preferível quando há foto de fundo) ou PNG otimizado; sRGB.',
            '- Peso: até 300 KB (ideal entre 100 e 250 KB). Otimize a exportação (mozjpeg, oxipng, sharp, Squoosh ou equivalente).',
            '- Nome de arquivo novo e versionado, por exemplo og-' . self::slug($siteName) . '-2026.jpg, para o WhatsApp e o Facebook não usarem a imagem antiga guardada em cache. Salve em pasta pública do projeto.',
            '- A URL final deve ser absoluta e em HTTPS.',
            '',
            'DIREÇÃO CRIATIVA',
            '- Fundo: uma imagem relacionada ao negócio e ao site. Procure no projeto fotos reais (hero, equipe, ambiente, produto, serviços) e escolha a melhor. Se não houver foto utilizável, componha um fundo moderno com a paleta da marca: gradiente suave, formas geométricas ou padrão discreto, com profundidade. Nada de banco de imagens genérico (aperto de mão, mundo, setas).',
            '- Legibilidade: aplique sobre o fundo uma película escura ou um gradiente (cerca de 55 a 70% de opacidade) para o logo e o texto terem contraste forte.',
            '- Logo: use o logo oficial do projeto (SVG ou PNG com fundo transparente), CENTRALIZADO na horizontal e no centro vertical ou levemente acima dele. Largura entre 30% e 45% da imagem, com bastante espaço livre ao redor. Use a versão clara ou monocromática se o fundo for escuro. Não redesenhe, não distorça e não recorte o logo.',
            '- Texto de apoio (opcional): uma única linha curta com a proposta de valor, abaixo do logo (6 a 8 palavras), na tipografia do site, bem legível mesmo em miniatura. Sem parágrafos nem excesso de informação.',
            '- Cores e estilo: extraia as cores e a fonte do CSS do site. O resultado deve passar modernidade, limpeza e profissionalismo, e parecer feito sob medida para este negócio.',
            '- Zona segura: mantenha logo e texto dentro de uma margem de 80 px e dentro do quadrado central de 630 × 630 px, porque algumas prévias cortam as laterais.',
            '',
            'COMO GERAR',
            '- Use o que o ambiente do projeto já oferecer: Sharp, Satori, Playwright ou Puppeteer (Node), Pillow (Python), ou um modelo HTML/CSS de 1200 × 630 px capturado em navegador headless. Prefira uma solução sem instalar dependências pesadas.',
            '- Guarde o script ou o modelo no projeto (por exemplo em /tools/og-image) para a imagem poder ser refeita depois, e documente o comando em uma linha no README.',
            '- Se for impossível gerar o arquivo no ambiente, entregue o modelo HTML/CSS completo e o comando exato para exportar.',
            '',
            'COMO APLICAR',
            '- Atualize og:image e twitter:image com a URL absoluta nova.',
            '- Acrescente og:image:width = 1200, og:image:height = 630, og:image:type (image/jpeg ou image/png) e og:image:alt (descrição curta do que a imagem mostra).',
            '- Mantenha og:title, og:description e og:url; confirme twitter:card = summary_large_image.',
            '- Se o site usar plugin de SEO (Yoast, Rank Math ou similar), defina a imagem social padrão e a da página inicial por ele. Páginas internas que tenham imagem própria mantêm a sua; as demais usam esta.',
            '',
            'VALIDAÇÃO (informe o resultado de cada item)',
            '- O arquivo abre pela URL pública (HTTP 200), tem 1200 × 630 e pesa até 300 KB.',
            '- Visualize a imagem final e confirme que o logo está centralizado e legível, e que o fundo não é liso nem genérico.',
            '- Oriente a revalidar a prévia: Depurador de Compartilhamento do Facebook (developers.facebook.com/tools/debug, "Coletar novamente") e, no WhatsApp, compartilhar o link com ?v=2 no final.',
        ]);
    }

    private static function slug(string $value): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', Text::stripAccents($value)), '-');

        return $slug !== '' ? mb_substr($slug, 0, 30) : 'site';
    }
}
