<?php

declare(strict_types=1);

use VitSeo\Analysis\EeatAnalyzer;
use VitSeo\Analysis\Finding;
use VitSeo\Analysis\FocusKeywordAnalyzer;
use VitSeo\Analysis\GeoAnalyzer;
use VitSeo\Analysis\ImageAnalyzer;
use VitSeo\Analysis\AnalyticsAnalyzer;
use VitSeo\Analysis\BlogAnalyzer;
use VitSeo\Analysis\CrawlAccessAnalyzer;
use VitSeo\Analysis\SharePreviewAnalyzer;
use VitSeo\Analysis\MobileAnalyzer;
use VitSeo\Analysis\OfficialDataAnalyzer;
use VitSeo\Analysis\PageSpeedAnalyzer;
use VitSeo\Support\LocalBusinessSchema;
use VitSeo\Support\OfficialData;
use VitSeo\Support\PageFacts;
use VitSeo\Analysis\ProblemAnalyzer;
use VitSeo\Analysis\SiteCrawler;
use VitSeo\Http\FetchResult;
use VitSeo\Http\PageFetcher;
use VitSeo\Analysis\ScoreCalculator;
use VitSeo\Analysis\SeoAnalyzer;
use VitSeo\Http\IpGuard;
use VitSeo\Http\UrlFetcher;
use VitSeo\Http\UrlValidator;
use VitSeo\Support\HtmlParser;
use VitSeo\Support\ReportUi;

require dirname(__DIR__) . '/bootstrap.php';
require __DIR__ . '/fakes.php';

$failures = 0;
$passes = 0;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function test(string $name, callable $fn): void
{
    global $failures, $passes;
    try {
        $fn();
        $passes++;
        echo "PASS {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL {$name}\n  {$e->getMessage()}\n";
    }
}

function titles(array $findings): array
{
    return array_map(static fn (Finding $finding): string => $finding->title, $findings);
}

function find_title(array $findings, string $needle): ?Finding
{
    foreach ($findings as $finding) {
        if (str_contains($finding->title, $needle)) {
            return $finding;
        }
    }

    return null;
}

$seo = new SeoAnalyzer();
$images = new ImageAnalyzer();
$eeat = new EeatAnalyzer();
$scores = new ScoreCalculator(require dirname(__DIR__) . '/config/scoring.php');

test('H1 existente não é reportado como ausente', function () use ($seo): void {
    $url = 'https://exemplo.com.br/servicos';
    $html = '<!doctype html><html lang="pt-BR"><head><title>Serviços de criação de sites</title></head><body><div><section><h1>Serviços de criação</h1><p>Conteúdo da página.</p></section></div></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    check(find_title($result['findings'], 'H1 não encontrado') === null, 'H1 presente foi marcado como ausente: ' . implode(' | ', titles($result['findings'])));
    check($result['data']['h1']['count'] === 1, 'contagem de H1 deveria ser 1');
    check($result['data']['h1']['items'][0] === 'Serviços de criação', 'texto do H1 não foi lido');
});

test('Um único H1 fica ok', function () use ($seo): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><head><title>Página institucional da empresa</title></head><body><h1>Bem-vindo ao estúdio</h1></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    check(find_title($result['findings'], 'H1 não encontrado') === null, 'H1 único marcado como ausente');
    check(find_title($result['findings'], 'Mais de um H1') === null, 'H1 único marcado como múltiplo');
    check($result['data']['checks'][3]['tone'] === 'ok', 'checklist de H1 não ficou ok');
});

test('Múltiplos H1 são detectados sem penalização automática', function () use ($seo): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><head><title>Página com dois títulos principais</title></head><body><h1>Primeiro</h1><h1>Segundo</h1></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    $finding = find_title($result['findings'], 'Mais de um H1');
    check($finding instanceof Finding, 'múltiplos H1 não foram detectados');
    check($finding->classification === 'comprovado', 'classificação deveria ser comprovado');
    check($finding->severity === 'melhoria', 'severidade não deveria ser crítica');
    check(str_contains($finding->explanation, 'não indica'), 'explicação deveria deixar claro que não há punição automática');
    check(!str_contains(mb_strtolower($finding->explanation), 'será penaliz'), 'explicação afirma penalização');
});

test('alt vazio com aria-hidden é decorativo', function () use ($images): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><body><img src="/decor.svg" alt="" aria-hidden="true"><div aria-hidden="true"><img src="/ico.svg" alt=""></div><p>Texto.</p></body></html>';
    $result = $images->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    check($result['data']['decorativas'] === 2, 'decorativas = ' . $result['data']['decorativas']);
    check($result['data']['sem_alt'] === 0, 'decorativa entrou como sem alt');
    check(find_title($result['findings'], 'sem atributo alt') === null, 'decorativa virou erro de alt');
});

test('alt vazio sem contexto decorativo pede revisão', function () use ($images): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><body><img src="/foto.jpg" alt=""></body></html>';
    $result = $images->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    $finding = find_title($result['findings'], 'revisão manual');
    check($finding instanceof Finding, 'alt vazio não gerou revisão');
    check($finding->classification === 'recomendacao', 'deveria ser recomendação');
    check(find_title($result['findings'], 'sem atributo alt') === null, 'alt vazio foi tratado como ausência do atributo');
});

test('imagem informativa sem alt é comprovada', function () use ($images): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><body><img src="/equipe.jpg" width="800" height="600"></body></html>';
    $result = $images->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    $finding = find_title($result['findings'], 'sem atributo alt');
    check($finding instanceof Finding, 'imagem sem alt não foi detectada');
    check($finding->classification === 'comprovado', 'deveria ser comprovado');
    check($finding->severity === 'importante', 'deveria ser importante');
    check(str_contains($finding->evidence, '/equipe.jpg'), 'evidência sem o src');
});

test('canonical auto-referente é reconhecido', function () use ($seo): void {
    $url = 'https://exemplo.com.br/pagina';
    $html = '<html><head><link rel="canonical" href="https://exemplo.com.br/pagina"><title>Página canônica de exemplo</title></head><body><h1>Página</h1></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    check($result['data']['canonical']['self'] === true, 'canonical idêntico não foi auto-referente');
    check(find_title($result['findings'], 'Canonical aponta') === null, 'canonical idêntico foi marcado como diferente');

    $slash = 'https://exemplo.com.br/pagina/';
    $htmlSlash = '<html><head><link rel="canonical" href="https://exemplo.com.br/pagina"></head><body><h1>Página</h1></body></html>';
    $slashResult = $seo->analyze(new HtmlParser($htmlSlash, $slash), fetch_of($slash, $htmlSlash));
    check($slashResult['data']['canonical']['self'] === true, 'barra final impediu reconhecer o canonical');
});

test('canonical diferente é evidência e não é crítico', function () use ($seo, $scores): void {
    $url = 'https://exemplo.com.br/pasta/item';
    $html = '<html><head><link rel="canonical" href="/outra"><title>Item de exemplo para canonical</title></head><body><h1>Item</h1></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    $finding = find_title($result['findings'], 'Canonical aponta');
    check($finding instanceof Finding, 'canonical diferente não apareceu');
    check($finding->classification === 'comprovado', 'deveria ser comprovado');
    check($finding->severity === 'informativo', 'não deveria ser crítico');
    check(str_contains($finding->evidence, 'https://exemplo.com.br/outra'), 'URL do canonical ausente na evidência');
    check(str_contains($finding->evidence, $url), 'URL analisada ausente na evidência');
    check($scores->calculate([$finding])['score'] === 10.0, 'canonical diferente reduziu a nota');
});

test('noindex em meta e header é detectado', function () use ($seo): void {
    $url = 'https://exemplo.com.br/privada';
    $html = '<html><head><meta name="robots" content="noindex, nofollow"><title>Página privada de exemplo</title></head><body><h1>Privada</h1></body></html>';
    $meta = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    $finding = find_title($meta['findings'], 'noindex');
    check($finding instanceof Finding, 'noindex da meta não foi detectado');
    check($finding->classification === 'comprovado', 'noindex deveria ser comprovado');
    check(str_contains($finding->evidence, 'noindex'), 'evidência sem a diretiva');

    $plain = '<html><head><title>Outra página privada</title></head><body><h1>Privada</h1></body></html>';
    $header = $seo->analyze(new HtmlParser($plain, $url), fetch_of($url, $plain, ['x-robots-tag' => 'noindex']));
    check(find_title($header['findings'], 'noindex') instanceof Finding, 'X-Robots-Tag noindex não foi detectado');
});

test('JSON-LD válido lista os @type', function () use ($seo): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><head><title>Página com dados estruturados</title><script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"WebPage","name":"Home"},{"@type":"Organization","name":"Exemplo"}]}</script></head><body><h1>Home</h1></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    check(in_array('WebPage', $result['data']['schema']['types'], true), 'WebPage não listado');
    check(in_array('Organization', $result['data']['schema']['types'], true), 'Organization não listado');
    check(find_title($result['findings'], 'JSON-LD inválido') === null, 'JSON válido marcado como inválido');
});

test('Open Graph e Twitter Cards são lidos e a ausência não é erro', function () use ($seo, $scores): void {
    $url = 'https://exemplo.com.br/';
    $present = '<html><head><title>Página com compartilhamento social</title>'
        . '<meta property="og:title" content="Título social">'
        . '<meta property="og:description" content="Descrição social">'
        . '<meta property="og:image" content="https://exemplo.com.br/og.jpg">'
        . '<meta property="og:url" content="https://exemplo.com.br/">'
        . '<meta property="og:type" content="website">'
        . '<meta property="og:site_name" content="Exemplo">'
        . '<meta name="twitter:card" content="summary_large_image">'
        . '<meta name="twitter:title" content="Título no X">'
        . '<meta name="twitter:image" content="https://exemplo.com.br/x.jpg">'
        . '</head><body><h1>Página</h1></body></html>';
    $result = $seo->analyze(new HtmlParser($present, $url), fetch_of($url, $present));
    check($result['data']['open_graph']['og:title'] === 'Título social', 'og:title não foi lido');
    check($result['data']['open_graph']['og:image'] === 'https://exemplo.com.br/og.jpg', 'og:image não foi lido');
    check($result['data']['open_graph']['og:site_name'] === 'Exemplo', 'og:site_name presente não entrou na exibição');
    check($result['data']['twitter']['twitter:card'] === 'summary_large_image', 'twitter:card não foi lido');
    check($result['data']['twitter']['twitter:title'] === 'Título no X', 'twitter:title não foi lido');
    check(find_title($result['findings'], 'Open Graph incompleto') === null, 'Open Graph completo foi marcado como incompleto');

    $bare = '<html><head><title>Página sem compartilhamento social</title></head><body><h1>Página</h1></body></html>';
    $absent = $seo->analyze(new HtmlParser($bare, $url), fetch_of($url, $bare));
    $graph = find_title($absent['findings'], 'Open Graph incompleto');
    $cards = find_title($absent['findings'], 'Twitter Cards não declarados');
    check($graph instanceof Finding && $graph->classification === 'recomendacao', 'ausência de Open Graph virou erro comprovado');
    check($cards instanceof Finding && $cards->classification === 'informativo' && $cards->severity === 'informativo', 'ausência de Twitter Cards virou erro');
    check($scores->calculate([$graph, $cards])['proven_deduction'] === 0.0, 'ausência social descontou como erro comprovado');
    $prompt = ReportUi::aiPrompt($url, $absent['findings']);
    check(is_string($prompt) && str_contains($prompt, 'Open Graph incompleto'), 'ausência de Open Graph corrigível não entrou no prompt');
    check(is_string($prompt) && !str_contains($prompt, 'Twitter Cards não declarados'), 'informativo (Twitter Cards) não deveria entrar no prompt');
});

test('Schema mostra tipos e propriedades e só o JSON inválido é comprovado', function () use ($seo): void {
    $url = 'https://exemplo.com.br/artigo';
    $html = '<html><head><title>Página com dados estruturados completos</title>'
        . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"Como auditar","description":"Texto do artigo","image":{"@type":"ImageObject","url":"https://exemplo.com.br/capa.jpg"},"author":{"@type":"Person","name":"Ana"}}</script>'
        . '</head><body><h1>Artigo</h1></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    foreach (['Article', 'ImageObject', 'Person'] as $type) {
        check(in_array($type, $result['data']['schema']['types'], true), $type . ' não foi detectado');
    }
    $article = null;
    foreach ($result['data']['schema']['entities'] as $entity) {
        if ($entity['type'] === 'Article') {
            $article = $entity;
        }
    }
    check(is_array($article), 'entidade Article não foi listada');
    $props = [];
    foreach ($article['properties'] as $property) {
        $props[$property['name']] = $property['value'];
    }
    check(($props['headline'] ?? '') === 'Como auditar', 'headline não foi extraído');
    check(($props['image'] ?? '') === 'https://exemplo.com.br/capa.jpg', 'imagem do schema não foi extraída');
    check(($props['author'] ?? '') === 'Ana', 'autor do schema não foi extraído');
    check($result['data']['schema']['invalid'] === [], 'JSON válido gerou erro de parse');
    check(!str_contains((string) ReportUi::aiPrompt($url, $result['findings']), 'JSON-LD'), 'schema válido entrou no prompt como erro');

    $broken = '<html><head><title>Página com JSON quebrado e outro válido</title><script type="application/ld+json">{invalid</script></head><body><h1>Página</h1></body></html>';
    $invalid = $seo->analyze(new HtmlParser($broken, $url), fetch_of($url, $broken));
    $finding = find_title($invalid['findings'], 'JSON-LD inválido');
    check($finding instanceof Finding && $finding->classification === 'comprovado' && $finding->severity === 'importante', 'JSON inválido deixou de ser problema comprovado');
    $prompt = ReportUi::aiPrompt($url, $invalid['findings']);
    check(is_string($prompt) && str_contains($prompt, 'JSON-LD inválido'), 'JSON inválido não entrou no prompt');
    check(!str_contains($prompt, 'Nenhum JSON-LD'), 'ausência de schema entrou no prompt junto do JSON inválido');
});

test('JSON-LD inválido é detectado', function () use ($seo): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><head><title>Página com JSON quebrado</title><script type="application/ld+json">{invalid</script></head><body><h1>Home</h1></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    $finding = find_title($result['findings'], 'JSON-LD inválido');
    check($finding instanceof Finding, 'JSON inválido não foi detectado');
    check($finding->classification === 'comprovado', 'deveria ser comprovado');
});

test('WhatsApp não vira página Sobre', function () use ($eeat): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><body><a href="https://wa.me/5511999999999">Sobre</a><a href="https://api.whatsapp.com/send?phone=5511">Quem somos</a></body></html>';
    $result = $eeat->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    $about = $result['data']['pages']['about'];
    check($about['status'] !== 'detectado', 'WhatsApp foi identificado como Sobre');
    check($about['url'] === null || !str_contains((string) $about['url'], 'wa.me'), 'URL de Sobre aponta para WhatsApp');
    check($about['url'] === null || !str_contains((string) $about['url'], 'whatsapp'), 'URL de Sobre aponta para WhatsApp');

    $real = '<html><body><a href="/sobre">Sobre</a></body></html>';
    $positive = $eeat->analyze(new HtmlParser($real, $url), fetch_of($url, $real));
    check($positive['data']['pages']['about']['status'] === 'detectado', 'link /sobre não foi reconhecido');
    check(str_contains((string) $positive['data']['pages']['about']['url'], '/sobre'), 'evidência sem a URL /sobre');
});

test('ausência de llms.txt é corrigível pela IA', function () use ($scores): void {
    $url = 'https://exemplo.com.br/pagina';
    $html = '<html><body><main><h1>Página</h1><p>Conteúdo rastreável da página de exemplo.</p></main></body></html>';
    $map = [];
    foreach (['/robots.txt', '/llms.txt', '/llms-full.txt', '/sitemap.xml', '/sitemap_index.xml'] as $path) {
        $map['https://exemplo.com.br' . $path] = http_document('https://exemplo.com.br' . $path, 404);
    }
    $fetcher = new MapFetcher($map);
    $result = (new GeoAnalyzer($fetcher, []))->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    foreach ($result['findings'] as $finding) {
        check($finding->severity !== 'critico', 'achado crítico indevido: ' . $finding->title);
    }
    $llms = find_title($result['findings'], 'llms');
    check($llms instanceof Finding, 'llms.txt ausente não foi registrado');
    check($llms->severity === 'melhoria', 'llms.txt ausente deveria ser Melhoria');
    check($llms->classification === 'recomendacao', 'classificação de llms incorreta');
    check(str_contains($llms->explanation, 'não comprova'), 'explicação não limita o significado da ausência');
    check(in_array('llms.txt e llms-full.txt não encontrados', array_map(static fn (Finding $f): string => $f->title, ReportUi::actionableFindings([$llms])), true), 'llms.txt ausente não entrou no prompt da IA');
    check($scores->calculate([$llms])['score'] === 9.9, 'ausência de llms deveria reduzir a nota em 0,1');
});

test('localhost, IP privado e protocolos são bloqueados', function (): void {
    $validator = new UrlValidator(new ExplodingDns());
    $blocked = [
        'http://localhost/admin',
        'http://127.0.0.1/',
        'http://127.0.0.8/painel',
        'http://10.1.2.3/',
        'http://192.168.0.20/',
        'http://172.16.5.5/',
        'http://169.254.169.254/latest/meta-data',
        'http://[::1]/',
        'http://2130706433/',
        'http://0177.0.0.1/',
        'file:///etc/passwd',
        'ftp://example.com/arquivo',
        'gopher://example.com/',
        'data:text/html,teste',
    ];
    foreach ($blocked as $url) {
        $result = $validator->validate($url);
        check(!$result->ok, $url . ' deveria ser bloqueada');
        check(in_array($result->errorCode, ['blocked', 'invalid_url'], true), $url . ' código ' . $result->errorCode);
    }

    $transport = new FakeTransport([]);
    $fetcher = new UrlFetcher($validator, $transport, ['max_redirects' => 5, 'timeout' => 5, 'max_bytes' => 1000]);
    $local = $fetcher->fetch('http://localhost/secreto');
    check(!$local->ok && $local->errorCode === 'blocked', 'fetcher aceitou localhost');
    check($transport->calls === [], 'localhost chegou a gerar requisição');
    $file = $fetcher->fetch('file:///C:/segredo');
    check(!$file->ok && $file->errorCode === 'blocked', 'file:// não foi bloqueado');
    check($transport->calls === [], 'file:// chegou a gerar requisição');
});

test('DNS privado e redirect para IP privado são bloqueados', function (): void {
    $dns = new FakeDns([
        'example.com' => ['93.184.216.34'],
        'evil.example' => ['10.0.0.8'],
    ]);
    $validator = new UrlValidator($dns);
    $evil = $validator->validate('https://evil.example/painel');
    check(!$evil->ok && $evil->errorCode === 'blocked', 'domínio com IP privado passou');

    $transport = new FakeTransport([
        'https://example.com/' => http_response(302, ['location' => 'http://127.0.0.1/secret']),
    ]);
    $fetcher = new UrlFetcher($validator, $transport, ['max_redirects' => 5, 'timeout' => 5, 'max_bytes' => 1000]);
    $redirect = $fetcher->fetch('https://example.com/');
    check(!$redirect->ok && $redirect->errorCode === 'blocked', 'redirect para IP privado passou: ' . $redirect->message);
    check($transport->calls === ['https://example.com/'], 'destino privado foi requisitado: ' . implode(', ', $transport->calls));

    check(IpGuard::isBlocked('100.64.1.1'), 'CGNAT deveria ser bloqueado');
    check(!IpGuard::isBlocked('8.8.8.8'), 'IP público foi bloqueado');
    check(!IpGuard::isBlocked('172.32.1.1'), '172.32 está fora da faixa privada');
    check($validator->validate('https://8.8.8.8/')->ok, 'IP público literal foi recusado');
});

test('nota não penaliza informativo e limita recomendações', function () use ($scores): void {
    $info = new Finding('llms.txt não encontrado', 'informativo', 'informativo', 'ausente', 'não comprova', null, 'geo');
    $unknown = new Finding('Autoria', 'informativo', 'nao_verificavel', 'sem marca', 'incerto', null, 'eeat');
    check($scores->calculate([$info, $unknown])['score'] === 10.0, 'informativo ou não verificável reduziu a nota');

    $recommendations = [];
    for ($i = 0; $i < 30; $i++) {
        $recommendations[] = new Finding('Ajuste ' . $i, 'melhoria', 'recomendacao', 'exemplo', 'oportunidade', null, 'seo');
    }
    $capped = $scores->calculate($recommendations);
    check($capped['score'] === 9.0, 'teto de recomendação falhou: ' . $capped['score']);

    $critical = new Finding('Status HTTP 500', 'critico', 'comprovado', 'HTTP 500', 'falha', null, 'velocidade');
    check($scores->calculate([$critical])['score'] === 8.5, 'crítico comprovado não descontou 1,5');
    $risk = new Finding('Largura fixa', 'melhoria', 'risco_potencial', '960px', 'indício', null, 'mobile');
    check($scores->calculate([$risk])['score'] === 9.9, 'desconto pequeno desapareceu na nota exibida');
});

test('faixas visuais não alteram a nota e não tratam llms como erro', function (): void {
    check(ReportUi::scoreTone(10.0) === 'ok', 'nota 10 deveria ser verde');
    check(ReportUi::scoreTone(8.0) === 'ok', 'nota 8 deveria ser verde');
    check(ReportUi::scoreTone(7.9) === 'warn', 'nota 7,9 deveria ser amarela');
    check(ReportUi::scoreTone(6.0) === 'warn', 'nota 6 deveria ser amarela');
    check(ReportUi::scoreTone(5.9) === 'bad', 'nota 5,9 deveria ser vermelha');

    check(ReportUi::httpPace(0.41)['label'] === 'Excelente', '0,41 s não ficou excelente');
    check(ReportUi::httpPace(1.5)['label'] === 'Excelente', '1,5 s deveria continuar excelente');
    check(ReportUi::httpPace(1.51)['label'] === 'Bom', '1,51 s deveria ser bom');
    check(ReportUi::httpPace(2.5)['label'] === 'Bom', '2,5 s deveria ser bom');
    check(ReportUi::httpPace(2.51)['label'] === 'Regular', '2,51 s deveria ser regular');
    check(ReportUi::httpPace(4.5)['label'] === 'Regular', '4,5 s deveria ser regular');
    check(ReportUi::httpPace(4.51)['label'] === 'Lento', '4,51 s deveria ser lento');
    check(ReportUi::httpPace(0.41)['tone'] !== 'bad', 'tempo baixo não pode parecer erro');

    $marks = ReportUi::geoMarks([
        'robots' => ['found' => true],
        'sitemaps' => [['found' => true]],
        'schema_types' => ['Organization'],
        'llms' => [
            'llms.txt' => ['state' => 'nao_encontrado'],
            'llms-full.txt' => ['state' => 'nao_encontrado'],
        ],
    ]);
    foreach ($marks as $mark) {
        if (str_contains($mark['label'], 'llms')) {
            check($mark['tone'] === 'info', 'llms ausente virou ' . $mark['tone']);
        }
    }
    $seo = ReportUi::seoMarks([
        'title' => ['present' => true],
        'description' => ['present' => true],
        'h1' => ['count' => 1],
        'canonical' => ['present' => true, 'self' => true],
        'robots' => ['noindex' => false],
        'schema' => ['types' => ['Organization'], 'invalid' => []],
    ]);
    $byLabel = [];
    foreach ($seo as $mark) {
        $byLabel[$mark['label']] = $mark['tone'];
    }
    check($byLabel['H1'] === 'ok', 'H1 único não ficou positivo');
    check($byLabel['Canonical'] === 'ok', 'canonical self não ficou positivo');
    $different = ReportUi::seoMarks([
        'title' => ['present' => true],
        'description' => ['present' => true],
        'h1' => ['count' => 1],
        'canonical' => ['present' => true, 'self' => false],
        'robots' => ['noindex' => false],
        'schema' => ['types' => [], 'invalid' => []],
    ]);
    foreach ($different as $mark) {
        if ($mark['label'] === 'Canonical') {
            check($mark['tone'] === 'info', 'canonical diferente virou ' . $mark['tone']);
        }
    }
    $eeat = ReportUi::eeatMarks([
        'pages' => [
            'contact' => ['status' => 'detectado'],
            'privacy' => ['status' => 'detectado'],
            'about' => ['status' => 'nao_detectado'],
            'terms' => ['status' => 'nao_detectado'],
        ],
        'phones' => ['11999999999'],
        'emails' => [],
        'cnpj' => ['detected' => false],
    ]);
    $eeatLabels = array_column($eeat, 'label', 'label');
    check(isset($eeatLabels['Sobre não encontrada']), 'sobre ausente deveria continuar informativo');
    check(isset($eeatLabels['Termos não encontrados']), 'termos ausentes ficaram com concordância errada');
    check(isset($eeatLabels['CNPJ não detectado']), 'CNPJ ausente deveria continuar informativo');
    foreach ($eeat as $mark) {
        if (str_contains($mark['label'], 'Sobre') || str_contains($mark['label'], 'CNPJ')) {
            check($mark['tone'] === 'info', $mark['label'] . ' virou ' . $mark['tone']);
        }
    }

    $clear = ReportUi::verdict(0, 0);
    check($clear['tone'] === 'ok', 'página sem crítico/importante não ficou positiva');
    check(ReportUi::verdict(1, 0)['tone'] === 'bad', 'crítico não ficou vermelho');
    check(ReportUi::verdict(0, 2)['tone'] === 'warn', 'importante não ficou em atenção');
});

test('ausência de H1, description e canonical não é correção obrigatória', function () use ($seo, $scores): void {
    $url = 'https://exemplo.com.br/pagina';
    $html = '<html><head><title>Página de exemplo com título suficiente</title></head><body><p>Texto da página.</p></body></html>';
    $result = $seo->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    $expected = [
        'H1 não encontrado' => 'Um H1 claro pode melhorar a estrutura semântica',
        'Meta description ausente' => 'pode gerar o snippet automaticamente',
        'Canonical ausente' => 'pode funcionar sem canonical explícito',
    ];
    $absent = [];
    foreach ($expected as $title => $explanation) {
        $finding = find_title($result['findings'], $title);
        check($finding instanceof Finding, $title . ' deixou de ser detectado');
        if (!$finding instanceof Finding) {
            continue;
        }
        $absent[] = $finding;
        check($finding->classification === 'recomendacao', $title . ' continuou como ' . $finding->classification);
        check($finding->severity === 'melhoria', $title . ' continuou como ' . $finding->severity);
        check(str_contains($finding->explanation, $explanation), $title . ' perdeu a explicação de recomendação');
        check($finding->evidence !== '', $title . ' ficou sem evidência');
    }
    check($result['data']['checks'][2]['tone'] === 'attention', 'description ausente ficou como erro no checklist');
    check($result['data']['checks'][3]['tone'] === 'attention', 'H1 ausente ficou como erro no checklist');
    check($result['data']['checks'][5]['tone'] === 'attention', 'canonical ausente ficou como erro no checklist');

    $groups = (new ProblemAnalyzer())->group($result['findings']);
    foreach (array_keys($expected) as $title) {
        check(find_title($groups['melhoria'], $title) instanceof Finding, $title . ' saiu do grupo de melhorias do relatório');
        check(find_title($groups['importante'], $title) === null, $title . ' continuou entre os importantes');
        check(find_title($groups['critico'], $title) === null, $title . ' entrou entre os críticos');
    }

    $scored = $scores->calculate($absent);
    check($scored['proven_deduction'] === 0.0, 'ausência simples ainda desconta como erro comprovado');
    check($scored['recommendation_deduction'] === 0.18, 'recomendação/melhoria não usou 0,06 por item: ' . $scored['recommendation_deduction']);

    $selected = array_map(static fn (Finding $finding): string => $finding->title, ReportUi::actionableFindings($result['findings']));
    foreach (array_keys($expected) as $title) {
        check(in_array($title, $selected, true), $title . ' é corrigível mas não entrou no filtro do botão');
    }

    $broken = '<html><head></head><body><h1>Página</h1><img src="/foto.jpg" width="800" height="600"></body></html>';
    $proven = $seo->analyze(new HtmlParser($broken, $url), fetch_of($url, $broken));
    $prompt = ReportUi::aiPrompt($url, $proven['findings']);
    check(is_string($prompt) && str_contains($prompt, 'Title ausente'), 'title ausente deixou de entrar no prompt');
    check(!str_contains((string) $prompt, 'H1 não encontrado'), 'H1 presente entrou como ausência');
    check(str_contains((string) $prompt, 'Meta description ausente'), 'description ausente corrigível não entrou no prompt');
    check(str_contains((string) $prompt, 'Canonical ausente'), 'canonical ausente corrigível não entrou no prompt');
});

test('prompt de IA inclui tudo que é corrigível e exclui o que não dá para ajustar', function (): void {
    $findings = [
        new Finding('Title ausente', 'importante', 'comprovado', 'Não há elemento <title> com texto.', 'O título não foi encontrado.', 'Defina um title.', 'seo'),
        new Finding('Larguras fixas grandes no código', 'melhoria', 'risco_potencial', '960px', 'Indício, não prova visual.', null, 'mobile'),
        new Finding('llms.txt não encontrado', 'informativo', 'informativo', 'ausente', 'Não comprova perda de visibilidade.', null, 'geo'),
        new Finding('Comprimento do title fora da faixa usual', 'melhoria', 'recomendacao', 'Title com 80 caracteres.', 'Não é regra absoluta.', null, 'seo'),
        new Finding('Canonical aponta para outra URL', 'informativo', 'comprovado', 'Canonical diferente.', 'Pode ser intencional.', null, 'seo', false),
        new Finding('CNPJ não detectado', 'informativo', 'informativo', 'Nenhum CNPJ.', 'Não é requisito de ranking.', null, 'eeat', false),
        new Finding('Imagem informativa sem atributo alt', 'importante', 'comprovado', '1 imagem sem o atributo alt. Exemplos: /foto.jpg', 'O atributo alt não existe.', 'Inclua alt quando a imagem transmitir conteúdo.', 'imagens'),
    ];

    $selected = ReportUi::actionableFindings($findings);
    $titles = array_map(static fn (Finding $finding): string => $finding->title, $selected);
    check($titles === ['Title ausente', 'Imagem informativa sem atributo alt', 'Larguras fixas grandes no código', 'Comprimento do title fora da faixa usual'], 'seleção do prompt incorreta: ' . implode(' | ', $titles));

    $groups = (new ProblemAnalyzer())->group($findings);
    $shown = array_map(static fn (Finding $finding): string => $finding->title, array_merge(...array_values($groups)));
    check(!in_array('CNPJ não detectado', $shown, true) && !in_array('Canonical aponta para outra URL', $shown, true), 'item não corrigível apareceu no relatório');
    check(in_array('llms.txt não encontrado', $shown, true), 'item corrigível sumiu do relatório');

    $prompt = ReportUi::aiPrompt('https://exemplo.com.br/pagina', $findings);
    check(is_string($prompt), 'prompt não foi gerado');
    check(str_contains($prompt, 'SITE ANALISADO:' . "\n" . 'https://exemplo.com.br/pagina'), 'URL analisada ausente');
    check(str_contains($prompt, '1. Title ausente'), 'title ausente não entrou');
    check(str_contains($prompt, "Categoria:\nSEO"), 'categoria ausente');
    check(str_contains($prompt, "Severidade:\nImportante"), 'severidade ausente');
    check(str_contains($prompt, "Evidência:\nNão há elemento <title> com texto."), 'evidência ausente');
    check(str_contains($prompt, "Correção recomendada:\nDefina um title."), 'correção ausente');
    check(str_contains($prompt, '2. Imagem informativa sem atributo alt'), 'imagem sem alt não entrou');
    check(str_contains($prompt, '/foto.jpg'), 'evidência da imagem ausente');
    foreach (['Larguras fixas', 'faixa usual'] as $included) {
        check(str_contains($prompt, $included), $included . ' corrigível não entrou no prompt');
    }
    foreach (['Canonical aponta', 'CNPJ não detectado', 'llms.txt não encontrado'] as $excluded) {
        check(!str_contains($prompt, $excluded), $excluded . ' não corrigível entrou no prompt');
    }
    check(str_contains($prompt, "Tipo:\nComprovado"), 'tipo do achado ausente');
    check(ReportUi::aiPrompt('https://exemplo.com.br/', [
        new Finding('CNPJ não detectado', 'informativo', 'informativo', 'Nenhum CNPJ.', 'não é requisito', null, 'eeat', false),
    ]) === null, 'prompt foi gerado sem nada corrigível');
});

test('palavra-chave principal: presença correta não gera achados', function (): void {
    $url = 'https://exemplo.com.br/';
    $filler = str_repeat('Atendimento acolhedor para crianças, adolescentes e adultos com foco no seu bem-estar. ', 14);
    $html = '<!doctype html><html lang="pt-BR"><head><title>Psicóloga em Ribeirão Preto | Clínica Exemplo</title>'
        . '<meta name="description" content="Psicóloga em Ribeirão Preto com atendimento para crianças, adolescentes e adultos. Agende sua consulta na clínica."></head>'
        . '<body><h1>Psicóloga em Ribeirão Preto</h1><p>Somos uma psicóloga em Ribeirão Preto dedicada ao seu cuidado. ' . $filler . '</p>'
        . '<h2>Psicóloga em Ribeirão Preto para adultos</h2><p>Mais um texto com psicóloga em Ribeirão Preto.</p>'
        . '<img src="/a.jpg" alt="Consultório da psicóloga em Ribeirão Preto"></body></html>';
    $result = (new FocusKeywordAnalyzer())->analyze(new HtmlParser($html, $url), fetch_of($url, $html), 'psicóloga em Ribeirão Preto');
    check($result['findings'] === [], 'palavra-chave bem aplicada gerou achados: ' . implode(' | ', titles($result['findings'])));
    check($result['data']['occurrences'] >= 3, 'ocorrências não foram contadas');
});

test('palavra-chave principal: ausências e parciais viram achados corrigíveis', function (): void {
    $url = 'https://exemplo.com.br/';
    $filler = str_repeat('Atendimento acolhedor para crianças, adolescentes e adultos com foco no seu bem-estar. ', 6);
    $html = '<!doctype html><html lang="pt-BR"><head><title>Clínica Exemplo</title>'
        . '<meta name="description" content="Cuidado com a saúde emocional de toda a família."></head>'
        . '<body><h1>Bem-vindo à Clínica Exemplo</h1><p>' . $filler . '</p><h2>Ribeirão Preto e região</h2>'
        . '<img src="/a.jpg" alt="Sala de atendimento"></body></html>';
    $result = (new FocusKeywordAnalyzer())->analyze(new HtmlParser($html, $url), fetch_of($url, $html), 'psicóloga em Ribeirão Preto');
    $title = find_title($result['findings'], 'ausente no title');
    check($title instanceof Finding && $title->severity === 'importante' && $title->classification === 'comprovado' && $title->fixable, 'title sem palavra-chave não virou problema importante');
    check(find_title($result['findings'], 'ausente no H1') instanceof Finding, 'H1 sem palavra-chave não foi apontado');
    check(find_title($result['findings'], 'ausente na meta description') instanceof Finding, 'description sem palavra-chave não foi apontada');
    check(find_title($result['findings'], 'não aparece no conteúdo') instanceof Finding, 'ausência no texto não foi apontada');
    check(find_title($result['findings'], 'textos alternativos') instanceof Finding, 'alt sem palavra-chave não foi apontado');
    check(find_title($result['findings'], 'subtítulos') instanceof Finding, 'H2 sem a expressão completa não foi apontado');

    $prompt = ReportUi::aiPrompt($url, $result['findings'], 'psicóloga em Ribeirão Preto');
    check(is_string($prompt) && str_contains($prompt, "PALAVRA-CHAVE PRINCIPAL:\npsicóloga em Ribeirão Preto"), 'palavra-chave não entrou no prompt');
    check(str_contains($prompt, 'Palavra-chave principal ausente no title'), 'achado de palavra-chave não entrou no prompt');
});

test('palavra-chave principal: sem palavra-chave nada é analisado e entrada é limpa', function (): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><head><title>Teste</title></head><body><h1>Teste</h1></body></html>';
    $result = (new FocusKeywordAnalyzer())->analyze(new HtmlParser($html, $url), fetch_of($url, $html), '');
    check($result['findings'] === [] && $result['data'] === [], 'palavra-chave vazia gerou análise');
    check(FocusKeywordAnalyzer::clean("  <b>psicóloga</b>\n  em   SP ") === 'psicóloga em SP', 'entrada não foi limpa');
});

test('PageSpeed: itens reprovados viram achados e o que é de servidor não entra no prompt', function (): void {
    $json = [
        'lighthouseResult' => [
            'categories' => ['performance' => ['score' => 0.42, 'auditRefs' => [
                ['id' => 'largest-contentful-paint', 'weight' => 25, 'group' => 'metrics'],
                ['id' => 'render-blocking-resources', 'weight' => 0, 'group' => 'load-opportunities'],
                ['id' => 'uses-text-compression', 'weight' => 0, 'group' => 'load-opportunities'],
                ['id' => 'unused-css-rules', 'weight' => 0, 'group' => 'load-opportunities'],
            ]]],
            'audits' => [
                'largest-contentful-paint' => ['score' => 0.1, 'displayValue' => '5,2 s', 'title' => 'Maior elemento'],
                'render-blocking-resources' => ['score' => 0.3, 'scoreDisplayMode' => 'metricSavings', 'title' => 'Eliminar recursos que bloqueiam a renderização', 'displayValue' => 'Economia de 1.200 ms', 'description' => 'Texto [Saiba mais](https://web.dev/x).', 'details' => ['overallSavingsMs' => 1200, 'items' => [['url' => 'https://exemplo.com.br/a.css']]]],
                'uses-text-compression' => ['score' => 0, 'scoreDisplayMode' => 'numeric', 'title' => 'Ativar compressão de texto', 'details' => ['overallSavingsBytes' => 150000]],
                'unused-css-rules' => ['score' => 0.95, 'scoreDisplayMode' => 'numeric', 'title' => 'CSS não usado'],
            ],
        ],
        'loadingExperience' => ['metrics' => ['LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 4200, 'category' => 'SLOW']]],
    ];
    $fetcher = new class (json_encode($json), 200) implements PageFetcher {
        public function __construct(private string $body, private int $status)
        {
        }

        public function fetch(string $url, array $options = []): FetchResult
        {
            return fetch_of($url, $this->body, [], $this->status);
        }

        public function fetchMany(array $urls, array $options = []): array
        {
            return array_map(fn (string $url): FetchResult => fetch_of($url, $this->body, [], $this->status), $urls);
        }
    };
    $result = (new PageSpeedAnalyzer($fetcher, []))->analyze('https://exemplo.com.br/');
    check($result['data']['available'] === true && $result['data']['score'] === 42, 'nota do PageSpeed não foi lida');
    $score = find_title($result['findings'], 'Nota de desempenho no celular: 42/100');
    check($score instanceof Finding && $score->severity === 'informativo', 'a nota do laboratório deveria ser só informativa');
    $lcp = find_title($result['findings'], 'LCP acima do limite');
    check($lcp instanceof Finding && $lcp->severity === 'importante' && str_contains($lcp->evidence, 'visitantes'), 'LCP de campo (4,2 s) deveria ser Importante e usar dados reais');
    $blocking = find_title($result['findings'], 'Eliminar recursos');
    check($blocking instanceof Finding && $blocking->severity === 'importante' && $blocking->fixable, 'recurso bloqueante de 1,2 s não virou achado importante corrigível');
    check($blocking->layoutReview === true, 'CSS bloqueante deveria exigir revisão de layout');
    check(str_contains($blocking->evidence, 'a.css') && !str_contains($blocking->explanation, 'https://'), 'evidência ou explicação do PageSpeed mal formatada');
    check(find_title($result['findings'], 'CSS não usado') === null, 'item aprovado entrou como achado');
    check(find_title($result['findings'], 'compressão de texto') === null, 'item sem arquivos listados não deveria alertar');

    $selected = array_map(static fn (Finding $finding): string => $finding->title, ReportUi::actionableFindings($result['findings']));
    check(in_array('Eliminar recursos que bloqueiam a renderização', $selected, true), 'item do PageSpeed não entrou no botão');
    check(!in_array('Ativar compressão de texto', $selected, true), 'item de servidor entrou no botão');
    check(!in_array('Nota de desempenho no celular: 42/100', $selected, true), 'informativo entrou no botão');
    $prompt = (string) ReportUi::aiPrompt('https://exemplo.com.br/', $result['findings']);
    check(str_contains($prompt, 'REQUER REVISÃO DE LAYOUT'), 'prompt não marcou o item que exige revisão de layout');

    $limited = new class implements PageFetcher {
        public function fetch(string $url, array $options = []): FetchResult
        {
            return fetch_of($url, '{"error":{"code":429,"message":"Quota exceeded"}}', [], 429);
        }

        public function fetchMany(array $urls, array $options = []): array
        {
            return array_map(fn (string $url): FetchResult => $this->fetch($url), $urls);
        }
    };
    $failed = (new PageSpeedAnalyzer($limited, []))->analyze('https://exemplo.com.br/');
    check($failed['data']['available'] === false && $failed['findings'] === [] && str_contains((string) $failed['data']['error'], 'VITSEO_PAGESPEED_KEY'), 'limite de cota não foi tratado');
});

/**
 * @param array<string, mixed> $audits
 * @param list<array<string, mixed>> $refs
 * @param array<string, string> $scripts conteúdo de scripts servidos pelo próprio domínio
 * @return array{findings: list<Finding>, data: array<string, mixed>}
 */
function ps_result(array $audits, array $refs = [], array $scripts = []): array
{
    $body = json_encode(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.7, 'auditRefs' => $refs]], 'audits' => $audits]]);
    $fetcher = new class ((string) $body, $scripts) implements PageFetcher {
        public function __construct(private string $body, private array $scripts)
        {
        }

        public function fetch(string $url, array $options = []): FetchResult
        {
            if (str_contains($url, 'googleapis.com')) {
                return fetch_of($url, $this->body, [], 200);
            }
            if (isset($this->scripts[$url])) {
                return fetch_of($url, $this->scripts[$url], ['content-type' => 'application/javascript'], 200);
            }

            return fetch_of($url, '', [], 404);
        }

        public function fetchMany(array $urls, array $options = []): array
        {
            return array_map(fn (string $u): FetchResult => $this->fetch($u), $urls);
        }
    };

    return (new PageSpeedAnalyzer($fetcher, []))->analyze('https://exemplo.com.br/');
}

test('régua: limites vêm de config/rules.json e podem ser trocados', function (): void {
    check(\VitSeo\Support\Rules::get('title.max') === 65 && \VitSeo\Support\Rules::get('speed.lcp_ms.ok') === 2500, 'rules.json não foi lido');
    \VitSeo\Support\Rules::override(['title' => ['max' => 80]]);
    check(\VitSeo\Support\Rules::get('title.max') === 80 && \VitSeo\Support\Rules::get('title.min') === 30, 'override não mesclou com os padrões');
    \VitSeo\Support\Rules::override(null);
    check(\VitSeo\Support\Rules::get('inexistente.chave', 'padrao') === 'padrao', 'chave inexistente deveria devolver o padrão');
});

test('PageSpeed: LCP, TBT e CLS só alertam acima dos limites', function (): void {
    $run = static fn (float $lcp, float $cls = 0.05, float $tbt = 100.0): array => ps_result([
        'largest-contentful-paint' => ['score' => 0.5, 'numericValue' => $lcp],
        'cumulative-layout-shift' => ['score' => 0.9, 'numericValue' => $cls],
        'total-blocking-time' => ['score' => 0.9, 'numericValue' => $tbt],
    ])['findings'];

    check(find_title($run(2400), 'LCP') === null, 'LCP de 2,4 s não deveria alertar');
    $lcp = find_title($run(3000), 'LCP');
    check($lcp instanceof Finding && $lcp->severity === 'melhoria', 'LCP de 3,0 s deveria ser Melhoria');
    $lcp = find_title($run(4500), 'LCP');
    check($lcp instanceof Finding && $lcp->severity === 'importante', 'LCP de 4,5 s deveria ser Importante');
    $lcp = find_title($run(6500), 'LCP');
    check($lcp instanceof Finding && $lcp->severity === 'critico', 'LCP acima de 6 s deveria ser Crítico');

    check(find_title($run(2000, 0.05, 250), 'TBT') === null, 'TBT de 250 ms não deveria alertar');
    $tbt = find_title($run(2000, 0.05, 400), 'TBT');
    check($tbt instanceof Finding && $tbt->severity === 'melhoria', 'TBT de 400 ms deveria ser Melhoria');
    $tbt = find_title($run(2000, 0.05, 700), 'TBT');
    check($tbt instanceof Finding && $tbt->severity === 'importante', 'TBT de 700 ms deveria ser Importante');

    check(find_title($run(2000, 0.08), 'CLS') === null, 'CLS de 0,08 não deveria alertar');
    $cls = find_title($run(2000, 0.2), 'CLS');
    check($cls instanceof Finding && $cls->severity === 'melhoria', 'CLS de 0,2 deveria ser Melhoria');
    $cls = find_title($run(2000, 0.3), 'CLS');
    check($cls instanceof Finding && $cls->severity === 'importante', 'CLS de 0,3 deveria ser Importante');
});

test('PageSpeed: scripts de medição e terceiros (inclusive pelo conteúdo) nunca viram alerta', function (): void {
    $lcpSlow = ['largest-contentful-paint' => ['score' => 0.5, 'numericValue' => 3500]];
    $refs = [['id' => 'unused-javascript', 'group' => 'load-opportunities']];
    $gtm = ['url' => 'https://www.googletagmanager.com/gtag/js?id=G-1', 'totalBytes' => 150000, 'wastedBytes' => 109000];
    $gateway = ['url' => 'https://exemplo.com.br/4c0k/rblr', 'totalBytes' => 120000, 'wastedBytes' => 93000];
    $own = ['url' => 'https://exemplo.com.br/wp-content/app.js', 'totalBytes' => 300000, 'wastedBytes' => 180000];
    $audit = static fn (array $items): array => $lcpSlow + ['unused-javascript' => ['score' => 0.2, 'scoreDisplayMode' => 'numeric', 'title' => 'JS', 'details' => ['items' => $items]]];
    $scripts = ['https://exemplo.com.br/4c0k/rblr' => 'window.google_tag_manager=window.google_tag_manager||{};', 'https://exemplo.com.br/wp-content/app.js' => 'console.log(1);'];

    $onlyThird = ps_result($audit([$gtm, $gateway]), $refs, $scripts);
    check(find_title($onlyThird['findings'], 'JavaScript não usado') === null, 'script de medição (inclusive do próprio domínio) gerou alerta');
    check(count($onlyThird['data']['third_party']) === 2, 'scripts de terceiros não foram listados no informativo');
    $how = implode(' ', array_column($onlyThird['data']['third_party'], 'how'));
    check(str_contains($how, 'conteúdo do script'), 'GTM servido pelo próprio domínio não foi identificado pelo conteúdo');

    $mixed = ps_result($audit([$gtm, $gateway, $own]), $refs, $scripts);
    $finding = find_title($mixed['findings'], 'JavaScript não usado');
    check($finding instanceof Finding && $finding->severity === 'importante', 'JS próprio de 180 KB deveria ser Importante');
    check(!str_contains($finding->evidence, 'googletagmanager') && !str_contains($finding->evidence, '4c0k') && str_contains($finding->evidence, 'app.js'), 'a evidência deveria listar só o script próprio');

    $small = ['url' => 'https://exemplo.com.br/wp-content/small.js', 'wastedBytes' => 30000];
    check(find_title(ps_result($audit([$small]), $refs, $scripts)['findings'], 'JavaScript não usado') === null, 'JS próprio de 30 KB não deveria alertar');
    $medium = ['url' => 'https://exemplo.com.br/wp-content/medium.js', 'wastedBytes' => 80000];
    $m = find_title(ps_result($audit([$medium]), $refs, $scripts)['findings'], 'JavaScript não usado');
    check($m instanceof Finding && $m->severity === 'melhoria', 'JS próprio de 80 KB deveria ser Melhoria');
});

test('PageSpeed: oportunidades pequenas não alertam; LCP bom não impede a correção', function (): void {
    $slow = ['largest-contentful-paint' => ['score' => 0.5, 'numericValue' => 3500]];
    $fast = ['largest-contentful-paint' => ['score' => 0.9, 'numericValue' => 2000]];
    $blocking = static fn (int $ms): array => ['render-blocking-resources' => ['score' => 0.4, 'scoreDisplayMode' => 'metricSavings', 'title' => 'Bloqueio', 'details' => ['overallSavingsMs' => $ms, 'items' => [['url' => 'https://exemplo.com.br/a.css', 'wastedMs' => $ms]]]]];
    $refsBlocking = [['id' => 'render-blocking-resources', 'group' => 'load-opportunities']];

    check(find_title(ps_result($slow + $blocking(300), $refsBlocking)['findings'], 'Eliminar recursos') === null, 'economia de 0,3 s não deveria alertar');
    $m = find_title(ps_result($slow + $blocking(600), $refsBlocking)['findings'], 'Eliminar recursos');
    check($m instanceof Finding && $m->severity === 'melhoria' && $m->layoutReview, 'economia de 0,6 s deveria ser Melhoria com revisão de layout');
    $i = find_title(ps_result($slow + $blocking(1300), $refsBlocking)['findings'], 'Eliminar recursos');
    check($i instanceof Finding && $i->severity === 'importante', 'economia de 1,3 s deveria ser Importante');

    $demoted = find_title(ps_result($fast + $blocking(1300), $refsBlocking)['findings'], 'Eliminar recursos');
    check($demoted instanceof Finding && $demoted->severity === 'importante', 'com LCP bom a economia de 1,3 s ainda deveria ser Importante');
    check(find_title(ReportUi::actionableFindings([$demoted]), 'Eliminar recursos') instanceof Finding, 'LCP bom não deveria impedir a correção pela IA');

    $reflowRefs = [['id' => 'forced-reflow-insight', 'group' => 'insights']];
    $reflow = static fn (array $details): array => ['forced-reflow-insight' => ['score' => 0.3, 'scoreDisplayMode' => 'metricSavings', 'title' => 'Refluxo', 'details' => $details]];
    $noFiles = ps_result($slow + $reflow([]), $reflowRefs);
    check(find_title($noFiles['findings'], 'refluxo forçado') === null, 'refluxo forçado sem arquivos não deveria alertar');
    check(($noFiles['data']['opportunities'][0]['status'] ?? '') === 'informativo', 'refluxo sem arquivos deveria aparecer como informativo na aba');
    $thirdPartyReflow = ps_result($slow + $reflow(['items' => [['items' => [['source' => ['url' => 'https://www.googletagmanager.com/gtm.js'], 'totalReflowTime' => 400]]]]]), $reflowRefs);
    check(find_title($thirdPartyReflow['findings'], 'refluxo forçado') === null, 'refluxo causado por terceiros não deveria alertar');
    $ownReflow = find_title(ps_result($slow + $reflow(['items' => [['items' => [['source' => ['url' => 'https://exemplo.com.br/app.js'], 'totalReflowTime' => 150]]]]]), $reflowRefs)['findings'], 'refluxo forçado');
    check($ownReflow instanceof Finding && $ownReflow->severity === 'melhoria' && $ownReflow->layoutReview, 'refluxo de 150 ms em script próprio deveria alertar com revisão de layout');
});

test('PageSpeed: imagens só alertam acima de 50 KB por imagem ou 150 KB no total', function (): void {
    $slow = ['largest-contentful-paint' => ['score' => 0.5, 'numericValue' => 3500]];
    $refs = [['id' => 'uses-optimized-images', 'group' => 'load-opportunities']];
    $images = static fn (array $sizes): array => $slow + ['uses-optimized-images' => ['score' => 0.4, 'scoreDisplayMode' => 'numeric', 'title' => 'Imagens', 'details' => ['items' => array_map(static fn (int $b, int $i): array => ['url' => 'https://exemplo.com.br/img' . $i . '.jpg', 'wastedBytes' => $b], $sizes, array_keys($sizes))]]];

    check(find_title(ps_result($images([30000, 20000]), $refs)['findings'], 'Codificar imagens') === null, 'imagens pequenas não deveriam alertar');
    check(find_title(ps_result($images([60000]), $refs)['findings'], 'Codificar imagens') instanceof Finding, 'uma imagem de 60 KB deveria alertar');
    check(find_title(ps_result($images([49000, 49000, 49000, 49000]), $refs)['findings'], 'Codificar imagens') instanceof Finding, 'total de 196 KB deveria alertar');
});

test('varredura do site: sitemap, erros, redirecionamentos, links e metadados', function (): void {
    $o = 'https://exemplo.com.br';
    $page = static fn (string $title, string $extra = '', string $desc = 'Descrição específica desta página com texto suficiente para o teste.'): string => '<html><head><title>' . $title . '</title>'
        . ($desc !== '' ? '<meta name="description" content="' . $desc . '">' : '') . '</head><body><h1>Título</h1><p>' . str_repeat('texto de conteúdo ', 5) . '</p>' . $extra . '</body></html>';
    $home = $page('Início da empresa', '<a href="/a/">A</a><a href="/sumiu/">sumiu</a><a href="/a/ ">espaço</a><a href="tel:%207436510540%20">tel</a><a href="/x//y/">barras</a><a href="http://%20contato@exemplo.com.br%20">mail</a><img src="/logo.png"><img src="/ok.png" alt="ok"><img src="/foto-equipe.jpg" alt=""><img src="/enfeite.png" alt="" aria-hidden="true"><img height="1" width="1" style="display:none" src="https://www.facebook.com/tr?id=1&ev=PageView&noscript=1">');
    $index = '<?xml version="1.0"?><sitemapindex><sitemap><loc>' . $o . '/page-sitemap.xml</loc></sitemap><sitemap><loc>' . $o . '/post_tag-sitemap.xml</loc></sitemap></sitemapindex>';
    $pages = '<urlset><url><loc>' . $o . '/</loc></url><url><loc>' . $o . '/a/</loc></url><url><loc>' . $o . '/b/</loc></url><url><loc>' . $o . '/teste/</loc></url><url><loc>' . $o . '/home-teste/</loc></url><url><loc>' . $o . '/home3/</loc></url></urlset>';
    $map = [
        $o . '/sitemap_index.xml' => fetch_of($o . '/sitemap_index.xml', $index),
        $o . '/page-sitemap.xml' => fetch_of($o . '/page-sitemap.xml', $pages),
        $o . '/' => fetch_of($o . '/', $home, ['content-type' => 'text/html']),
        $o . '/a/' => fetch_of($o . '/a/', $page('Título muito longo para uma página que deveria ter no máximo sessenta caracteres', '', ''), ['content-type' => 'text/html']),
        $o . '/b/' => http_document($o . '/b/', 404),
        $o . '/teste/' => fetch_of($o . '/teste/', '', ['location' => $o . '/a/'], 301),
        $o . '/home-teste/' => fetch_of($o . '/home-teste/', str_replace('<head>', '<head><meta name="robots" content="noindex, follow">', $page('Teste interno da página')), ['content-type' => 'text/html']),
        $o . '/sumiu' => http_document($o . '/sumiu', 404),
        $o . '/home3/' => fetch_of($o . '/home3/', $page('Início da empresa cópia', '<img src="/logo.png"><img src="/foto-equipe.jpg" alt=""><img src="/enfeite.png" alt="" aria-hidden="true">'), ['content-type' => 'text/html']),
    ];
    $result = (new SiteCrawler(new MapFetcher($map), ['crawl_limit' => 20, 'crawl_batch' => 3]))->analyze($map[$o . '/']);
    check($result['data']['sitemap_found'] === true && $result['data']['crawled'] === 6, 'páginas do sitemap não foram varridas: ' . ($result['data']['crawled'] ?? '?'));
    check(find_title($result['findings'], 'respondem com erro') instanceof Finding, 'página 404 do sitemap não foi apontada');
    check(find_title($result['findings'], 'que redirecionam') instanceof Finding, 'redirecionamento no sitemap não foi apontado');
    check(find_title($result['findings'], 'noindex listadas no sitemap') instanceof Finding, 'noindex no sitemap não foi apontado');
    check(find_title($result['findings'], 'acima de 65 caracteres') instanceof Finding, 'title longo não foi apontado');
    check(find_title($result['findings'], 'sem meta description') instanceof Finding, 'página sem description não foi apontada');
    check(find_title($result['findings'], 'Links internos quebrados') instanceof Finding, 'link quebrado não foi apontado');
    $malformed = find_title($result['findings'], 'malformado');
    check($malformed instanceof Finding && str_contains($malformed->evidence, 'telefone com espaços') && str_contains($malformed->evidence, 'barras duplicadas') && str_contains($malformed->evidence, 'espaço no começo'), 'links malformados não foram todos apontados');
    check(str_contains($malformed->evidence, 'e-mail escrito como link http'), 'e-mail como link http não foi apontado');
    $alt = find_title($result['findings'], 'sem atributo alt');
    check($alt instanceof Finding && str_contains($alt->evidence, '/logo.png') && !str_contains($alt->evidence, '/ok.png') && !str_contains($alt->evidence, 'facebook.com/tr'), 'imagem sem alt não foi agrupada por arquivo ou o pixel de rastreamento foi contado');
    check($alt instanceof Finding && str_contains($alt->evidence, '1 arquivo(s)'), 'o mesmo logo em várias páginas deveria contar como 1 arquivo');
    $empty = find_title($result['findings'], 'alt vazio');
    check($empty instanceof Finding && $empty->classification === 'recomendacao' && str_contains($empty->evidence, '/foto-equipe.jpg') && !str_contains($empty->evidence, '/enfeite.png'), 'alt vazio deveria ser recomendação e ignorar imagem decorativa');
    $copy = find_title($result['findings'], 'páginas de teste ou cópia');
    check($copy instanceof Finding && str_contains($copy->evidence, '/home3/'), 'página /home3/ não foi apontada como cópia');
    foreach ($result['findings'] as $finding) {
        check($finding->fixable && $finding->category === 'site', $finding->title . ' deveria ser corrigível e da categoria site');
    }
    check(in_array('Páginas do sitemap que respondem com erro', array_map(static fn (Finding $f): string => $f->title, ReportUi::actionableFindings($result['findings'])), true), 'achado da varredura não entrou no prompt');
});

test('dados oficiais: entrada é normalizada e limpa', function (): void {
    $o = OfficialData::fromInput([
        'name' => '  <b>Contabilidade X</b> ', 'cnpj' => '06.049.521/0001-10', 'cep' => '44823020', 'whatsapp' => '(74) 99114-1192',
        'phone' => '123', 'years' => '24 anos', 'schema_type' => 'Qualquer', 'state' => 'ba!', 'same_as' => "https://instagram.com/x\njavascript:alert(1)\nhttp://a.com/b",
    ]);
    check($o['name'] === 'Contabilidade X' && $o['cnpj'] === '06049521000110' && $o['cep'] === '44823020', 'campos básicos não foram normalizados');
    check($o['whatsapp'] === '74991141192' && $o['phone'] === '', 'telefone válido/ inválido tratado errado');
    check($o['years'] === 24 && $o['schema_type'] === 'LocalBusiness' && $o['state'] === 'BA', 'anos, tipo ou UF tratados errado');
    check($o['same_as'] === ['https://instagram.com/x', 'http://a.com/b'], 'links de redes não foram filtrados');
    check(OfficialData::isEmpty(OfficialData::fromInput([])), 'dados vazios deveriam ser vazios');
    check(OfficialData::formatCnpj('06049521000110') === '06.049.521/0001-10' && OfficialData::formatPhone('7436510540') === '(74) 3651-0540', 'formatação errada');
});

test('dados oficiais: fatos da página e horário do JSON-LD', function (): void {
    $html = '<html><body><footer><p>Av. Tancredo Neves, 124 - CEP 44695-000. Atuamos há 21 anos no mercado. Fale: (74) 99114-1192</p>'
        . '<a href="tel:%207436510540%20">tel</a><a href="https://wa.me/5574991141192?text=Oi">zap</a>'
        . '<a href="https://www.google.com/maps/place/Av.+Tancredo,+44695-000/data">mapa</a></footer></body></html>';
    $facts = PageFacts::extract(new HtmlParser($html, 'https://exemplo.com.br/'));
    check($facts['ceps'] === ['44695-000'], 'CEP não foi extraído: ' . implode(',', $facts['ceps']));
    sort($facts['phones']);
    check($facts['phones'] === ['7436510540', '74991141192'], 'telefones extraídos errado: ' . implode(',', $facts['phones']));
    check(($facts['years'][0]['n'] ?? 0) === 21, 'tempo de atuação não foi extraído');
    $hours = LocalBusinessSchema::hours('Segunda a sexta, das 8h às 12h e das 13h30 às 17h30');
    check(count($hours) === 2 && $hours[0]['dayOfWeek'] === ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] && $hours[1]['opens'] === '13:30' && $hours[1]['closes'] === '17:30', 'horário não foi interpretado');
    check(LocalBusinessSchema::hours('atendimento sob agendamento') === [], 'horário inexistente deveria ficar vazio');
});

test('dados oficiais: divergências viram achados corrigíveis e entram no prompt', function (): void {
    $official = OfficialData::fromInput([
        'name' => 'Contabilidade X', 'cnpj' => '06.049.521/0001-10', 'registro' => 'CRC BA-005888/O', 'street' => 'Av. Tancredo Neves, 124', 'city' => 'Capim Grosso',
        'cep' => '44823-020', 'whatsapp' => '(74) 99114-1192', 'phone' => '(74) 3651-0540', 'years' => '24', 'schema_type' => 'AccountingService',
        'hours' => 'Segunda a sexta, das 8h às 12h', 'same_as' => 'https://www.instagram.com/x/',
    ]);
    $page = static fn (string $url, string $html): array => ['url' => $url, 'facts' => PageFacts::extract(new HtmlParser($html, $url))];
    $pages = [
        $page('https://exemplo.com.br/', '<html><body><p>Atuamos há 21 anos no mercado. CEP 44695-000. Ligue (74) 3300-0000 ou (74) 99114-1192.</p><a href="tel:+557436510540">t</a></body></html>'),
        $page('https://exemplo.com.br/contato/', '<html><body><p>Contato 44695-000</p></body></html>'),
    ];
    $result = (new OfficialDataAnalyzer())->analyze($official, $pages, ['WebPage', 'Organization'], 'https://exemplo.com.br/', null);
    foreach (['CEP diferente', 'Tempo de atuação diferente', 'Telefone diferente', 'CNPJ oficial não', 'Registro profissional não', 'Endereço completo não', 'Dados estruturados de negócio local', 'rede social oficial'] as $title) {
        check(find_title($result['findings'], $title) instanceof Finding, $title . ' não foi apontado');
    }
    $schema = find_title($result['findings'], 'Dados estruturados de negócio local');
    check(str_contains((string) $schema->recommendation, '"@type": "AccountingService"') && str_contains((string) $schema->recommendation, '"postalCode": "44823-020"'), 'JSON-LD pronto não está na recomendação');
    foreach ($result['findings'] as $finding) {
        check($finding->fixable && $finding->category === 'dados', $finding->title . ' deveria ser corrigível e da categoria dados');
    }

    $ok = [$page('https://exemplo.com.br/', '<html><body><footer><p>Contabilidade X Ltda CNPJ 06.049.521/0001-10 CRC BA-005888/O. Av. Tancredo Neves, 124, Capim Grosso - BA, CEP 44823-020. Atuamos há 24 anos no mercado. Segunda a sexta, das 8h às 12h. (74) 99114-1192 / (74) 3651-0540</p><a href="https://www.instagram.com/x">i</a></footer></body></html>')];
    $clean = (new OfficialDataAnalyzer())->analyze($official, $ok, ['AccountingService'], 'https://exemplo.com.br/', null);
    check($clean['findings'] === [], 'site correto gerou achados: ' . implode(' | ', titles($clean['findings'])));

    $prompt = ReportUi::aiPrompt('https://exemplo.com.br/', $result['findings'], null, $official);
    check(is_string($prompt) && str_contains($prompt, 'DADOS OFICIAIS DO NEGÓCIO') && str_contains($prompt, '- CNPJ: 06.049.521/0001-10') && str_contains($prompt, '- WhatsApp (contato principal): (74) 99114-1192'), 'dados oficiais não entraram no prompt');
});

test('medição: contêineres e identificadores duplicados viram achados corrigíveis', function (): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><head><meta name="generator" content="WordPress 7.1.4"><meta name="generator" content="Elementor 4.4.0; features: e_font_icon_svg">'
        . '<script src="https://www.googletagmanager.com/gtm.js?id=GTM-AAAA111"></script><script src="https://www.googletagmanager.com/gtm.js?id=GTM-BBBB222"></script>'
        . '<script async src="https://www.googletagmanager.com/gtag/js?id=G-AAAAAA1111"></script><script>gtag("config","G-AAAAAA1111");gtag("config","G-BBBBBB2222");gtag("config","UA-12345-1");</script>'
        . '<link rel="stylesheet" href="/wp-content/plugins/elementor/a.css"><link rel="stylesheet" href="/wp-content/themes/hello-child/style.css"></head><body><h1>Página</h1></body></html>';
    $result = (new AnalyticsAnalyzer())->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    foreach (['Mais de um contêiner do Google Tag Manager', 'Mais de um identificador do Google Analytics 4', 'Universal Analytics', 'ao mesmo tempo'] as $title) {
        check(find_title($result['findings'], $title) instanceof Finding, $title . ' não foi apontado');
    }
    $gtm = find_title($result['findings'], 'Mais de um contêiner');
    check(str_contains($gtm->evidence, 'GTM-AAAA111') && str_contains($gtm->evidence, 'GTM-BBBB222') && $gtm->fixable && $gtm->severity === 'importante', 'contêineres mal descritos');
    $stack = $result['data']['stack'];
    check(in_array('WordPress 7.1.4', $stack['generators'], true) && in_array('Elementor 4.4.0', $stack['generators'], true) && $stack['plugins'] === ['elementor'] && $stack['theme'] === ['hello-child'], 'tecnologia detectada errada');

    $single = '<html><head><script src="https://www.googletagmanager.com/gtm.js?id=GTM-AAAA111"></script></head><body><h1>Página</h1></body></html>';
    $ok = (new AnalyticsAnalyzer())->analyze(new HtmlParser($single, $url), fetch_of($url, $single));
    check($ok['findings'] === [], 'uma única tag gerou achado: ' . implode(' | ', titles($ok['findings'])));
});

test('blog: categorias vazias, repetidas, sem categoria e amostra de artigos', function (): void {
    $o = 'https://exemplo.com.br';
    $json = static fn (array $data): string => (string) json_encode($data, JSON_UNESCAPED_UNICODE);
    $categories = [
        ['id' => 1, 'name' => 'Sem categoria', 'count' => 4], ['id' => 2, 'name' => 'Uncategorized', 'count' => 0], ['id' => 3, 'name' => 'Prestadores', 'count' => 0],
        ['id' => 4, 'name' => 'Gest&atilde;o de neg&oacute;cio', 'count' => 11], ['id' => 5, 'name' => 'Gestão Empresarial', 'count' => 15], ['id' => 6, 'name' => 'Gestão Fiscal', 'count' => 6],
        ['id' => 7, 'name' => 'Comércio Atacadista', 'count' => 1], ['id' => 8, 'name' => 'Comércio Varejista', 'count' => 2],
    ];
    $tags = [];
    for ($i = 0; $i < 40; $i++) {
        $tags[] = ['id' => $i, 'name' => 'tag' . $i, 'count' => $i < 4 ? 5 : 1];
    }
    $map = [
        $o . '/wp-json/wp/v2/categories?per_page=100&_fields=id,name,slug,count' => fetch_of($o . '/x', $json($categories)),
        $o . '/wp-json/wp/v2/posts?per_page=1&_fields=id' => fetch_of($o . '/x', '[{"id":1}]', ['x-wp-total' => '170']),
        $o . '/wp-json/wp/v2/tags?per_page=100&orderby=count&order=desc&_fields=id,name,count' => fetch_of($o . '/x', $json($tags), ['x-wp-total' => '40']),
    ];
    $post = static fn (string $n, bool $whatsapp, bool $author): array => ['url' => $o . '/artigo-' . $n . '/', 'group' => 'other', 'html' => true, 'noindex' => false, 'whatsapp' => $whatsapp, 'article' => true, 'author' => $author];
    $rows = [array_merge($post('0', true, true), ['group' => 'page']), $post('1', false, false), $post('2', true, false), $post('3', true, true)];
    $result = (new BlogAnalyzer(new MapFetcher($map), []))->analyze(fetch_of($o . '/', '<html></html>'), $rows);

    $empty = find_title($result['findings'], 'Categorias do blog vazias');
    check($empty instanceof Finding && str_contains($empty->evidence, 'Uncategorized') && str_contains($empty->evidence, 'Prestadores'), 'categorias vazias não foram apontadas');
    $default = find_title($result['findings'], 'categoria padrão');
    check($default instanceof Finding && str_contains($default->evidence, '4 artigo'), 'artigos sem categoria não foram apontados');
    $overlap = find_title($result['findings'], 'possivelmente sobrepostas');
    check($overlap instanceof Finding && str_contains($overlap->evidence, 'Gestão Empresarial') && str_contains($overlap->evidence, 'Gestão de negócio') && !str_contains($overlap->evidence, 'Comércio'), 'sobreposição apontada errada');
    check(find_title($result['findings'], 'Muitas tags') instanceof Finding, 'excesso de tags não foi apontado');
    check(find_title($result['findings'], 'sem link de WhatsApp') instanceof Finding && find_title($result['findings'], 'sem autor') instanceof Finding, 'amostra de artigos não foi analisada');
    check($result['data']['posts_total'] === 170 && $result['data']['sample']['posts'] === 3, 'totais do blog errados');
    foreach ($result['findings'] as $finding) {
        check($finding->fixable && $finding->category === 'blog', $finding->title . ' deveria ser corrigível e da categoria blog');
    }

    $none = (new BlogAnalyzer(new MapFetcher([]), []))->analyze(fetch_of($o . '/', '<html></html>'), []);
    check($none['findings'] === [] && $none['data']['available'] === false, 'site sem WordPress gerou achados');
});

test('bloqueio a buscadores: robots.txt, noindex e User-Agent', function (): void {
    $url = 'https://exemplo.com.br/servicos/contabil';
    $html = '<html><head><title>Serviço de contabilidade completo</title></head><body><h1>Serviço</h1></body></html>';
    $wp = '<html><head><title>Site em WordPress</title><meta name="robots" content="noindex, nofollow"><link rel="stylesheet" href="/wp-content/a.css"></head><body><h1>Site</h1></body></html>';
    $build = static function (string $robots, ?int $robotsStatus = 200, ?callable $botStatus = null) use ($url, $html): PageFetcher {
        return new class ($robots, $robotsStatus, $botStatus, $html) implements PageFetcher {
            public function __construct(private string $robots, private ?int $robotsStatus, private $botStatus, private string $html)
            {
            }

            public function fetch(string $url, array $options = []): FetchResult
            {
                if (str_ends_with($url, '/robots.txt')) {
                    return fetch_of($url, $this->robots, [], (int) $this->robotsStatus);
                }
                $agent = (string) ($options['user_agent'] ?? '');
                $status = $this->botStatus !== null && $agent !== '' ? (int) ($this->botStatus)($agent) : 200;

                return fetch_of($url, $status === 200 ? $this->html : '<html><head><title>Just a moment...</title></head><body>captcha</body></html>', [], $status);
            }

            public function fetchMany(array $urls, array $options = []): array
            {
                return [];
            }
        };
    };
    $run = static fn (PageFetcher $fetcher, string $page = ''): array => (new CrawlAccessAnalyzer($fetcher, []))->analyze(new HtmlParser($page !== '' ? $page : $html, $url), fetch_of($url, $page !== '' ? $page : $html));

    $all = $run($build("User-agent: *\nDisallow: /\n"));
    $site = find_title($all['findings'], 'bloqueia o site inteiro');
    check($site instanceof Finding && $site->severity === 'critico' && $site->classification === 'comprovado' && $site->fixable, 'Disallow: / não virou problema crítico');
    check($all['data']['verdict'] === 'bloqueado', 'veredito deveria ser bloqueado');

    $exception = $run($build("User-agent: *\nDisallow: /\n\nUser-agent: Googlebot\nAllow: /\n"));
    $bing = find_title($exception['findings'], 'bloqueia o site inteiro');
    check($bing instanceof Finding && $bing->severity === 'importante' && str_contains($bing->evidence, 'Bing') && !str_contains($bing->evidence, 'Google'), 'exceção do Googlebot não foi respeitada');

    $pageOnly = $run($build("User-agent: *\nDisallow: /servicos/\nAllow: /servicos/publico/\n"));
    check(find_title($pageOnly['findings'], 'bloqueia esta página') instanceof Finding && find_title($pageOnly['findings'], 'site inteiro') === null, 'bloqueio só desta página não foi detectado');

    $resources = $run($build("User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\nDisallow: /wp-content/\nDisallow: /*.js\$\n"));
    $res = find_title($resources['findings'], 'arquivos que o Google usa');
    check($res instanceof Finding && str_contains($res->evidence, '/wp-content/') && str_contains($res->evidence, '.js') && !str_contains($res->evidence, 'wp-admin'), 'regras de CSS/JS/mídia mal avaliadas');
    check($resources['data']['verdict'] === 'atencao', 'bloqueio de recursos deveria ser atenção');

    $serverError = $run($build('', 503));
    check(find_title($serverError['findings'], 'robots.txt responde com erro') instanceof Finding, 'robots.txt 5xx não foi apontado');

    $noindex = $run($build("User-agent: *\nDisallow:\n"), $wp);
    $guess = find_title($noindex['findings'], 'Desencorajar mecanismos');
    check($guess instanceof Finding && $guess->classification === 'risco_potencial' && $noindex['data']['verdict'] === 'bloqueado', 'WordPress com noindex/nofollow não foi sinalizado');

    $ua = $run($build("User-agent: *\nDisallow:\n", 200, static fn (string $agent): int => str_contains($agent, 'Googlebot') ? 403 : 200));
    $uaFinding = find_title($ua['findings'], 'User-Agent de buscadores');
    check($uaFinding instanceof Finding && $uaFinding->classification === 'risco_potencial' && $uaFinding->severity === 'importante' && str_contains($uaFinding->evidence, 'Googlebot: HTTP 403') && !str_contains($uaFinding->evidence, 'Bingbot'), 'bloqueio por User-Agent não foi detectado');

    $clean = $run($build("User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\nSitemap: https://exemplo.com.br/sitemap.xml\n"));
    check($clean['findings'] === [] && $clean['data']['verdict'] === 'ok', 'site liberado gerou achados: ' . implode(' | ', titles($clean['findings'])));
});

test('prévia de compartilhamento: imagem ausente, genérica, pesada e boa', function (): void {
    $url = 'https://exemplo.com.br/';
    $png = static function (int $w, int $h, int $bytes): string {
        $data = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $w, $h) . "\x08\x02\x00\x00\x00" . pack('N', 0);

        return str_pad($data, $bytes, "\0");
    };
    $page = static fn (string $head): string => '<html><head><title>Agência Digital Exemplo</title><meta name="description" content="Criamos sites e cuidamos do Google."><meta property="og:title" content="Agência Digital Exemplo"><meta property="og:description" content="Criamos sites e cuidamos do Google."><meta property="og:site_name" content="Agência Exemplo"><meta property="og:url" content="https://exemplo.com.br/">' . $head . '</head><body><h1>Página</h1></body></html>';
    $run = static function (string $html, array $images, ?callable $robotStatus = null) use ($url): array {
        $fetcher = new class ($html, $images, $robotStatus) implements PageFetcher {
            public function __construct(private string $html, private array $images, private $robotStatus)
            {
            }

            public function fetch(string $url, array $options = []): FetchResult
            {
                if (isset($this->images[$url])) {
                    return fetch_of($url, $this->images[$url], ['content-type' => 'image/png']);
                }
                $agent = (string) ($options['user_agent'] ?? '');
                $status = $agent !== '' && $this->robotStatus !== null ? (int) ($this->robotStatus)($agent) : 200;

                return fetch_of($url, $this->html, [], $status);
            }

            public function fetchMany(array $urls, array $options = []): array
            {
                return [];
            }
        };

        return (new SharePreviewAnalyzer($fetcher, []))->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    };

    $missing = $run($page(''), []);
    $f = find_title($missing['findings'], 'imagem de compartilhamento precisa');
    check($f instanceof Finding && $f->severity === 'importante' && $f->classification === 'comprovado' && str_contains($f->evidence, 'Não há meta og:image'), 'og:image ausente não foi apontada');
    check(str_contains((string) $f->recommendation, '1200 × 630') && str_contains((string) $f->recommendation, 'CENTRALIZADO') && str_contains((string) $f->recommendation, 'Agência Exemplo') && str_contains((string) $f->recommendation, 'película escura'), 'o briefing de criação da imagem está incompleto');

    $generic = $run($page('<meta property="og:image" content="https://exemplo.com.br/assets/og-default.png">'), ['https://exemplo.com.br/assets/og-default.png' => $png(1200, 630, 3166)]);
    $g = find_title($generic['findings'], 'imagem de compartilhamento precisa');
    check($g instanceof Finding && $g->classification === 'risco_potencial' && str_contains($g->evidence, 'genérica') && str_contains($g->evidence, 'og-default.png'), 'imagem genérica (3 KB, og-default) não foi detectada');
    check(str_contains($g->recommendation, 'og-agencia-exemplo-2026.jpg'), 'nome sugerido para o arquivo novo ausente');

    $heavy = $run($page('<meta property="og:image" content="https://exemplo.com.br/big.png">'), ['https://exemplo.com.br/big.png' => $png(1200, 630, 900000)]);
    $h = find_title($heavy['findings'], 'imagem de compartilhamento precisa');
    check($h instanceof Finding && $h->severity === 'melhoria' && str_contains($h->evidence, 'KB; acima de'), 'imagem pesada não foi apontada');

    $small = $run($page('<meta property="og:image" content="http://exemplo.com.br/s.png">'), ['http://exemplo.com.br/s.png' => $png(300, 300, 40000)]);
    $s = find_title($small['findings'], 'imagem de compartilhamento precisa');
    check($s instanceof Finding && $s->severity === 'importante' && str_contains($s->evidence, 'pequena demais') && str_contains($s->evidence, 'HTTPS') && str_contains($s->evidence, 'proporção'), 'imagem pequena, http ou fora de proporção não apontada');

    $broken = $run($page('<meta property="og:image" content="https://exemplo.com.br/some.png">'), []);
    check(find_title($broken['findings'], 'imagem de compartilhamento precisa') instanceof Finding, 'imagem que não abre não foi apontada');

    $good = $run($page('<meta property="og:image" content="https://exemplo.com.br/og-agencia.jpg">'), ['https://exemplo.com.br/og-agencia.jpg' => $png(1200, 630, 160000)]);
    check(find_title($good['findings'], 'precisa ser criada') === null, 'imagem boa foi reprovada: ' . implode(' | ', titles($good['findings'])));
    $dims = find_title($good['findings'], 'Faltam dimensões');
    check($dims instanceof Finding && str_contains((string) $dims->recommendation, 'content="1200"') && str_contains((string) $dims->recommendation, 'content="630"'), 'dimensões e alt não foram sugeridos');

    $withAll = $run($page('<meta property="og:image" content="https://exemplo.com.br/og-agencia.jpg"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:alt" content="Logo da agência">'), ['https://exemplo.com.br/og-agencia.jpg' => $png(1200, 630, 160000)]);
    check($withAll['findings'] === [], 'prévia completa gerou achados: ' . implode(' | ', titles($withAll['findings'])));

    $blocked = $run($page('<meta property="og:image" content="https://exemplo.com.br/og-agencia.jpg"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:alt" content="Logo">'), ['https://exemplo.com.br/og-agencia.jpg' => $png(1200, 630, 160000)], static fn (string $agent): int => str_contains($agent, 'WhatsApp') ? 403 : 200);
    $robot = find_title($blocked['findings'], 'robôs de prévia');
    check($robot instanceof Finding && $robot->classification === 'risco_potencial' && str_contains($robot->evidence, 'WhatsApp: HTTP 403') && !str_contains($robot->evidence, 'Facebook'), 'bloqueio ao robô do WhatsApp não foi detectado');

    $prompt = ReportUi::aiPrompt($url, $missing['findings']);
    check(is_string($prompt) && str_contains($prompt, 'CRIE uma imagem de compartilhamento') && str_contains($prompt, 'Categoria:' . "\n" . 'Prévia de compartilhamento'), 'o briefing não chegou ao prompt do botão');
});

test('refazer teste: repete as opções e compara com o teste anterior', function (): void {
    $official = OfficialData::fromInput(['name' => 'Empresa X', 'cnpj' => '06.049.521/0001-10', 'whatsapp' => '(74) 99114-1192', 'years' => '24', 'same_as' => "https://instagram.com/x\nhttps://facebook.com/x"]);
    $fields = ReportUi::rerunFields(['url' => 'exemplo.com.br', 'keyword' => 'contabilidade na bahia', 'pagespeed' => true, 'crawl' => false, 'official' => $official]);
    $map = [];
    foreach ($fields as [$name, $value]) {
        $map[$name] = $value;
    }
    check($map['url'] === 'exemplo.com.br' && $map['keyword'] === 'contabilidade na bahia' && ($map['pagespeed'] ?? '') === '1' && !isset($map['crawl']), 'url, palavra-chave ou opções não foram repetidas');
    check($map['official[cnpj]'] === '06049521000110' && $map['official[whatsapp]'] === '74991141192' && $map['official[years]'] === '24' && $map['official[same_as]'] === "https://instagram.com/x\nhttps://facebook.com/x" && !isset($map['official[phone]']), 'dados oficiais não foram repetidos corretamente');
    $again = OfficialData::fromInput(['name' => $map['official[name]'], 'cnpj' => $map['official[cnpj]'], 'whatsapp' => $map['official[whatsapp]'], 'years' => $map['official[years]'], 'same_as' => $map['official[same_as]']]);
    check($again['cnpj'] === $official['cnpj'] && $again['whatsapp'] === $official['whatsapp'] && $again['years'] === 24 && $again['same_as'] === $official['same_as'], 'os campos repetidos não reproduzem os dados oficiais');

    $titleA = new Finding('Título muito longo (72 caracteres)', 'melhoria', 'recomendacao', 'x', 'y', null, 'seo');
    $titleB = new Finding('Título muito longo (58 caracteres)', 'melhoria', 'recomendacao', 'x', 'y', null, 'seo');
    check(ReportUi::findingKey($titleA) === ReportUi::findingKey($titleB), 'números no título não deveriam mudar a identidade do achado');

    $before = [
        new Finding('Title ausente', 'importante', 'comprovado', 'x', 'y', null, 'seo'),
        new Finding('Imagens sem alt', 'importante', 'comprovado', 'x', 'y', null, 'imagens'),
        new Finding('LCP ruim no celular (7.7 s)', 'importante', 'comprovado', 'x', 'y', null, 'velocidade'),
        new Finding('CNPJ não detectado', 'informativo', 'informativo', 'x', 'y', null, 'eeat', false),
    ];
    $snapshot = ReportUi::decodeSnapshot(rtrim(strtr(base64_encode((string) json_encode([
        'at' => '13/11/2026 16:56', 'score' => 7.2,
        'items' => array_combine(array_map([ReportUi::class, 'findingKey'], array_slice($before, 0, 3)), array_map(static fn (Finding $f): string => $f->title, array_slice($before, 0, 3))),
    ], JSON_UNESCAPED_UNICODE)), '+/', '-_'), '='));
    check($snapshot !== null && $snapshot['score'] === 7.2 && count($snapshot['items']) === 3, 'resumo do teste anterior não foi lido');

    $after = [
        new Finding('Title ausente', 'importante', 'comprovado', 'x', 'y', null, 'seo'),
        new Finding('LCP ruim no celular (4.1 s)', 'importante', 'comprovado', 'x', 'y', null, 'velocidade'),
        new Finding('Sem meta description', 'melhoria', 'recomendacao', 'x', 'y', null, 'seo'),
    ];
    $cmp = ReportUi::compare($snapshot, $after);
    check($cmp['resolved'] === ['Imagens sem alt'], 'item corrigido deveria aparecer como resolvido: ' . implode('|', $cmp['resolved']));
    check($cmp['pending'] === ['Title ausente', 'LCP ruim no celular (4.1 s)'], 'itens pendentes errados: ' . implode('|', $cmp['pending']));
    check($cmp['new'] === ['Sem meta description'] && $cmp['score_before'] === 7.2 && $cmp['at'] === '13/11/2026 16:56', 'itens novos ou dados do teste anterior errados');

    check(ReportUi::decodeSnapshot('') === null && ReportUi::decodeSnapshot('isso-nao-e-base64!!') === null && ReportUi::decodeSnapshot(str_repeat('A', 40000)) === null, 'resumo inválido deveria ser ignorado');
    $evil = rtrim(strtr(base64_encode('{"at":"x","score":"abc","items":{}}'), '+/', '-_'), '=');
    check(ReportUi::decodeSnapshot($evil) === null, 'resumo com nota inválida deveria ser ignorado');
});

test('larguras fixas: por padrão o CSS não é analisado por texto', function (): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><head><title>Página de teste do mobile</title><meta name="viewport" content="width=device-width, initial-scale=1"><style>.hero{width:960px}</style></head><body><h1>Teste</h1></body></html>';
    $result = (new MobileAnalyzer(new MapFetcher([]), []))->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    check(find_title($result['findings'], 'Larguras fixas') === null, 'a análise de CSS por texto deveria estar desligada por padrão');
    check($result['data']['fixed_widths'] === [], 'larguras fixas deveriam vir vazias com a análise desligada');
});

test('mobile renderizado: só rolagem horizontal real alerta', function (): void {
    $url = 'https://exemplo.com.br/';
    $html = '<html><head><title>Página de teste do mobile</title><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><h1>Teste</h1></body></html>';
    $run = static fn () => (new MobileAnalyzer(new MapFetcher([]), []))->analyze(new HtmlParser($html, $url), fetch_of($url, $html));

    \VitSeo\Support\Rules::override(['mobile' => ['render_test' => ['enabled' => true, 'widths' => [360, 390]]]]);
    MobileAnalyzer::$runner = static fn (): array => ['results' => [
        ['width' => 360, 'clientWidth' => 360, 'scrollWidth' => 540, 'overflow' => true, 'offenders' => [['el' => 'div.hero', 'right' => 540, 'width' => 540]]],
        ['width' => 390, 'clientWidth' => 390, 'scrollWidth' => 390, 'overflow' => false, 'offenders' => []],
    ]];
    $bad = $run();
    $f = find_title($bad['findings'], 'Rolagem horizontal');
    check($f instanceof Finding && $f->severity === 'importante' && str_contains($f->evidence, 'div.hero') && str_contains($f->evidence, '360 px') && !str_contains($f->evidence, 'Em 390'), 'rolagem real em 360 px deveria alertar só nessa largura');
    check($bad['data']['status'] === 'Rolagem horizontal', 'status do mobile deveria indicar rolagem horizontal');

    MobileAnalyzer::$runner = static fn (): array => ['results' => [['width' => 360, 'clientWidth' => 360, 'scrollWidth' => 360, 'overflow' => false, 'offenders' => []]]];
    check(find_title($run()['findings'], 'Rolagem horizontal') === null, 'sem rolagem não deveria alertar');

    MobileAnalyzer::$runner = static fn (): array => ['error' => 'Chrome não iniciou.'];
    $failed = $run();
    check(find_title($failed['findings'], 'Rolagem horizontal') === null && str_contains((string) $failed['data']['note'], 'Chrome não iniciou.'), 'falha do navegador não deve virar alerta e deve ser explicada');

    MobileAnalyzer::$runner = null;
    \VitSeo\Support\Rules::override(null);
});

test('larguras fixas: breakpoints e regras só para telas grandes não são falso positivo', function (): void {
    \VitSeo\Support\Rules::override(['mobile' => ['css_text_scan' => true]]);
    $url = 'https://exemplo.com.br/';
    $run = static function (string $css) use ($url): array {
        $html = '<html><head><title>Página de teste do mobile</title><meta name="viewport" content="width=device-width, initial-scale=1"><style>' . $css . '</style></head><body><h1>Teste</h1></body></html>';

        return (new MobileAnalyzer(new MapFetcher([]), []))->analyze(new HtmlParser($html, $url), fetch_of($url, $html));
    };
    $fixed = static fn (array $result): ?Finding => find_title($result['findings'], 'Larguras fixas');

    check($fixed($run('@media (min-width: 960px){.a{color:red}} @media (min-width:1000px) and (max-width:1200px){.b{margin:0}} @media (min-width: 700px){.c{padding:0}}')) === null, 'condição de media query foi contada como largura fixa');
    $top = $fixed($run('.hero{width:960px}'));
    check($top instanceof Finding && str_contains($top->evidence, '.hero { width: 960px }') && str_contains($top->evidence, 'CSS inline'), 'largura fixa de verdade não foi apontada com o seletor');
    check($fixed($run('.c{width:800px;max-width:100%}')) === null, 'largura protegida por max-width:100% foi contada');
    check($fixed($run('@media (min-width: 1024px){.d{width:1000px}} @media (min-width: 768px){.e{width:720px}}')) === null, 'regra que só vale em tela grande foi contada');
    $after = $fixed($run('@media (min-width: 1024px){.d{width:1000px}} .g{width:950px}'));
    check($after instanceof Finding && str_contains($after->evidence, '.g { width: 950px }') && !str_contains($after->evidence, '.d'), 'regra depois de um bloco @media não foi lida certo');
    $small = $fixed($run('@media (max-width: 600px){.s{width:800px}}'));
    check($small instanceof Finding && str_contains($small->evidence, '.s { width: 800px }'), 'largura fixa em tela pequena deveria ser apontada');
    check($fixed($run('@keyframes x{from{width:800px}to{width:900px}} @font-face{font-family:a;width:800px} @media print{.p{width:900px}}')) === null, 'keyframes, font-face ou impressão foram contados');
    $min = $fixed($run('.f{min-width:720px}'));
    check($min instanceof Finding && str_contains($min->evidence, '.f { min-width: 720px }'), 'min-width fixo grande deveria ser apontado');
    check($fixed($run('.ok{width:699px} .max{max-width:1200px} .pct{width:80%}')) === null, 'larguras abaixo de 700px, max-width ou % foram contadas');
    \VitSeo\Support\Rules::override(null);
});

test('title: de 30 a 65 caracteres não é erro; abaixo de 30 ou acima de 65 é', function () use ($seo): void {
    $url = 'https://exemplo.com.br/';
    $title62 = 'T' . str_repeat('x', 64); // 65 caracteres: ainda dentro da faixa
    $title63 = 'T' . str_repeat('x', 65); // 66 caracteres: acima
    $home = static fn (string $title): string => '<html><head><title>' . $title . '</title><meta name="description" content="Descrição específica desta página com texto suficiente para o teste."></head><body><h1>Página</h1></body></html>';
    $ok = $seo->analyze(new HtmlParser($home($title62), $url), fetch_of($url, $home($title62)));
    check(find_title($ok['findings'], 'Comprimento do title') === null, 'title de 65 caracteres foi apontado na página inicial');
    $long = $seo->analyze(new HtmlParser($home($title63), $url), fetch_of($url, $home($title63)));
    check(find_title($long['findings'], 'Comprimento do title') instanceof Finding, 'title de 66 caracteres deveria ser apontado');
    $title30 = str_repeat('y', 30);
    $title29 = str_repeat('y', 29);
    check(find_title($seo->analyze(new HtmlParser($home($title30), $url), fetch_of($url, $home($title30)))['findings'], 'Comprimento do title') === null, 'title de 30 caracteres foi apontado');
    check(find_title($seo->analyze(new HtmlParser($home($title29), $url), fetch_of($url, $home($title29)))['findings'], 'Comprimento do title') instanceof Finding, 'title de 29 caracteres deveria ser apontado');
    $descOf = static fn (int $n): string => '<html><head><title>' . str_repeat('t', 40) . '</title><meta name="description" content="' . str_repeat('palavra ', (int) ceil($n / 8)) . '"></head><body><h1>P</h1></body></html>';
    $d = static fn (string $text): ?Finding => find_title($seo->analyze(new HtmlParser($text, $url), fetch_of($url, $text))['findings'], 'Comprimento da meta description');
    check($d($descOf(100)) === null, 'description de ~100 caracteres foi apontada');
    check($d($descOf(200)) instanceof Finding, 'description de ~200 caracteres deveria ser apontada');

    $o = 'https://exemplo.com.br';
    $page = static fn (string $title): string => '<html><head><title>' . $title . '</title><meta name="description" content="Descrição específica desta página com texto suficiente para o teste.' . $title . '"></head><body><h1>Página</h1><p>' . str_repeat('texto de conteúdo ', 5) . '</p></body></html>';
    $map = [
        $o . '/sitemap_index.xml' => fetch_of($o . '/sitemap_index.xml', '<urlset><url><loc>' . $o . '/</loc></url><url><loc>' . $o . '/p62/</loc></url><url><loc>' . $o . '/p63/</loc></url></urlset>'),
        $o . '/' => fetch_of($o . '/', $page('Início'), ['content-type' => 'text/html']),
        $o . '/p62/' => fetch_of($o . '/p62/', $page($title62), ['content-type' => 'text/html']),
        $o . '/p63/' => fetch_of($o . '/p63/', $page($title63), ['content-type' => 'text/html']),
    ];
    $crawl = (new SiteCrawler(new MapFetcher($map), ['crawl_limit' => 10]))->analyze($map[$o . '/']);
    $titles = find_title($crawl['findings'], 'Títulos acima de 65 caracteres');
    check($titles instanceof Finding && str_contains($titles->evidence, '/p63/') && !str_contains($titles->evidence, '/p62/') && str_contains($titles->evidence, '1 página'), 'varredura deveria apontar só o title de 66 caracteres');
    $dupMap = [
        $o . '/sitemap_index.xml' => fetch_of($o . '/sitemap_index.xml', '<urlset><url><loc>' . $o . '/</loc></url><url><loc>' . $o . '/d1/</loc></url><url><loc>' . $o . '/d2/</loc></url></urlset>'),
        $o . '/' => fetch_of($o . '/', $page('Início da empresa com título completo'), ['content-type' => 'text/html']),
        $o . '/d1/' => fetch_of($o . '/d1/', $page('Título repetido entre duas páginas do site'), ['content-type' => 'text/html']),
        $o . '/d2/' => fetch_of($o . '/d2/', $page('Título repetido entre duas páginas do site'), ['content-type' => 'text/html']),
    ];
    $dup = (new SiteCrawler(new MapFetcher($dupMap), ['crawl_limit' => 10]))->analyze($dupMap[$o . '/']);
    $dupTitle = find_title($dup['findings'], 'Títulos repetidos');
    check($dupTitle instanceof Finding && $dupTitle->severity === 'importante', 'título repetido entre páginas deveria ser Importante');
});

echo "\n{$passes} passaram, {$failures} falharam.\n";
exit($failures > 0 ? 1 : 0);
